<?php

use App\Services\Libreria\CfpRequestService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

require_once __DIR__.'/../Fixtures/LegacyCashDatabase.php';

uses(TestCase::class);

afterEach(function () {
    if (isset($this->legacyDatabase, $this->legacyAdmin) && preg_match('/^codex_cash_bridge_[a-f0-9]{16}$/', $this->legacyDatabase)) {
        DB::purge('legacy_bridge_test');
        DB::purge('legacy_bridge_competing');
        DB::purge('dtesantacecilia');
        $this->legacyAdmin->exec('DROP DATABASE '.$this->legacyDatabase.' WITH (FORCE)');
    }
});

test('postgres CFP request locks serialize two cashiers and a committed invoice cannot be claimed again', function () {
    $user = prepareLegacyCashDatabase($this);
    config(['database.connections.plataforma' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    DB::purge('plataforma');
    DB::statement('CREATE TABLE libreria.venta_detalles (id bigserial PRIMARY KEY)');
    DB::statement('CREATE TABLE public.catalogo_contabilidad (id_catalogo serial PRIMARY KEY, cuenta text)');
    DB::statement('CREATE TABLE public.productos (id_producto bigserial PRIMARY KEY, codigo text, descrip text, grupo text, tipo_prod text, tipo_prec text, unidad text, iva2 text, p_venta numeric, descuento boolean, c_inv text, c_gas text, c_ing text)');
    DB::table('public.catalogo_contabilidad')->insert(['cuenta' => '5101']);
    DB::table('public.productos')->insert(['id_producto' => 1, 'codigo' => 'REG', 'descrip' => 'Constancia', 'grupo' => 'CFP', 'tipo_prod' => 'S', 'tipo_prec' => 'F', 'unidad' => '99', 'iva2' => 'E', 'p_venta' => 1, 'c_ing' => '5101']);
    (require database_path('migrations/2026_12_03_141521_create_cfp_request_tables.php'))->up();
    $service = app(CfpRequestService::class);
    $id = $service->save($user, ['requestKey' => (string) Str::uuid(), 'person' => ['name' => 'Persona CFP'], 'discount' => '0',
        'lines' => [['productId' => 1, 'quantity' => 1, 'price' => '1.00']]]);
    $line = $service->details($id)[0];
    $input = ['document' => ['type' => '01'], 'client' => ['name' => 'Persona CFP'], 'cfpRequestId' => $id, 'cfpRequestVersion' => 1, 'items' => [['productId' => 1, 'quantity' => '1', 'cfpRequestLineId' => $line->id]]];
    $main = DB::connection('legacy_bridge_test');
    config(['database.connections.legacy_bridge_competing' => config('database.connections.legacy_bridge_test')]);
    $other = DB::connection('legacy_bridge_competing');

    $main->beginTransaction();
    $service->prepareSale($input, $user, true);
    $other->beginTransaction();
    $other->statement("SET LOCAL lock_timeout='100ms'");
    DB::setDefaultConnection('legacy_bridge_competing');
    expect(fn () => $service->prepareSale($input, $user, true))->toThrow(QueryException::class, 'lock timeout');
    $other->rollBack();
    $other->beginTransaction();
    $other->statement("SET LOCAL lock_timeout='100ms'");
    expect(fn () => $other->table('public.productos')->where('id_producto', 1)->update(['iva2' => 'A']))->toThrow(QueryException::class, 'lock timeout');
    $other->rollBack();
    DB::setDefaultConnection('legacy_bridge_test');
    $journal = DB::table('libreria.venta_dtes')->insertGetId(['numero_control' => 'DTE-TEST', 'user_id' => $user->id]);
    $service->complete($input, $journal, $user, ['lines' => [], 'total' => '1.00']);
    $main->commit();
    DB::setDefaultConnection('legacy_bridge_competing');
    expect(fn () => $service->prepareSale($input, $user, true))->toThrow(ValidationException::class);
    expect(DB::table('libreria.cfp_solicitudes')->where('id', $id)->value('venta_dte_id'))->toBe($journal);
    expect(DB::table('libreria.venta_dtes')->count())->toBe(1);
    DB::setDefaultConnection('legacy_bridge_test');
});
