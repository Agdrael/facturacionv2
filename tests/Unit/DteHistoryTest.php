<?php

use App\Http\Middleware\EnsureUserIsEmpleado;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Libreria\DteDiscountBreakdownService;
use App\Services\Libreria\DteHistoryDocumentService;
use App\Services\Libreria\DteHistoryService;
use App\Services\Libreria\DtePrintService;
use App\Services\Libreria\SaleTicketService;
use Database\Seeders\DteHistoryControlSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\WorkOS\Http\Middleware\ValidateSessionWithWorkOS;
use Livewire\Livewire;
use Tests\TestCase;

require_once __DIR__.'/../Fixtures/AccessDatabase.php';

uses(TestCase::class);

beforeEach(function () {
    $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false];
    config(['database.default' => 'sqlite', 'database.connections.sqlite' => $sqlite, 'database.connections.dtesantacecilia' => $sqlite,
        'services.factec.environment' => '01', 'libreria.dte_history_cache_store' => 'array',
        'puntoventa' => ['127.0.0.1' => 'P001', '10.0.0.2' => 'P002']]);
    foreach (['sqlite', 'dtesantacecilia'] as $connection) {
        DB::purge($connection);
    }
    Cache::store('array')->flush();
    $this->withoutVite();
    $this->withoutMiddleware([ValidateSessionWithWorkOS::class, EnsureUserIsEmpleado::class]);
    $this->travelTo(now('America/El_Salvador')->setDate(2026, 12, 9)->setTime(10, 0));
    Http::preventStrayRequests();
});

afterEach(function () {
    Http::assertNothingSent();
});

function prepareDteHistory(TestCase $test, array $roles = ['libreria']): User
{
    DB::statement("ATTACH DATABASE ':memory:' AS libreria");
    DB::statement('CREATE TABLE libreria.venta_dtes (id INTEGER PRIMARY KEY AUTOINCREMENT, venta_id INTEGER, codigo_generacion TEXT UNIQUE, numero_control TEXT, documento TEXT)');
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    (require database_path('migrations/2026_12_02_135558_create_report_settings_table.php'))->up();
    $remote = DB::connection('dtesantacecilia');
    $remote->statement("ATTACH DATABASE ':memory:' AS public");
    $remote->getPdo()->sqliteCreateFunction('regexp', fn ($pattern, $value): int => preg_match('~'.$pattern.'~D', (string) $value));
    $remote->getPdo()->sqliteCreateFunction('normalize_search', fn ($value): string => strtr(mb_strtoupper((string) $value), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']));
    $remote->statement('CREATE TABLE public.dte_json (id INTEGER PRIMARY KEY AUTOINCREMENT, dte_id TEXT, resultado TEXT, respuesta2 TEXT, respuesta_hacienda TEXT, procesado BOOLEAN, invalidado BOOLEAN, error TEXT)');
    foreach (['CAT-012' => [['05', 'La Libertad']], 'CAT-014' => [['59', 'Unidad']], 'CAT-022' => [['13', 'DUI'], ['36', 'NIT']]] as $table => $values) {
        $remote->statement('CREATE TABLE public."'.$table.'" (codigo TEXT, valores TEXT)');
        foreach ($values as [$code, $name]) {
            $remote->table('public.'.$table)->insert(['codigo' => $code, 'valores' => $name]);
        }
    }
    $remote->statement('CREATE TABLE public."CAT-013" (codigo TEXT, valores TEXT, departamento TEXT)');
    $remote->table('public.CAT-013')->insert(['codigo' => '11', 'valores' => 'Municipio de prueba', 'departamento' => '05']);
    $user = User::factory()->create();
    grantTestRoles($user, $roles);
    $test->seed(DteHistoryControlSeeder::class);
    $test->actingAs($user);

    return $user;
}

function dteHistoryDocument(array $options = []): array
{
    $type = $options['type'] ?? '01';
    $number = $options['number'] ?? 'DTE-'.$type.'-S004'.($options['register'] ?? 'P001').'-'.str_pad((string) (DB::connection('dtesantacecilia')->table('public.dte_json')->count() + 1), 15, '0', STR_PAD_LEFT);
    $taxed = $type === '03' ? 10 : 11.30;

    return [
        'identificacion' => ['version' => $type === '03' ? 4 : 1, 'ambiente' => $options['environment'] ?? '01', 'tipoDte' => $type,
            'numeroControl' => $number, 'codigoGeneracion' => $options['uuid'] ?? Str::upper((string) Str::uuid()),
            'fecEmi' => $options['date'] ?? '2026-12-09', 'horEmi' => '08:24:58', 'tipoModelo' => 1, 'tipoOperacion' => 1],
        'emisor' => ['nombre' => 'Asociación de prueba', 'nombreComercial' => 'Colegio de prueba', 'nit' => '06140000000000', 'nrc' => '1234567',
            'descActividad' => 'Enseñanza de prueba', 'direccion' => ['departamento' => '05', 'municipio' => '11', 'complemento' => 'Calle de prueba'],
            'telefono' => '22223333', 'correo' => 'emisor@example.test'],
        'receptor' => ['nombre' => $options['client'] ?? 'Ana Pérez', 'tipoDocumento' => '13', 'numDocumento' => '000000000', 'nrc' => null, 'descActividad' => null,
            'direccion' => ['departamento' => '05', 'municipio' => '11', 'complemento' => 'Dirección de prueba'], 'telefono' => '22224444', 'correo' => 'cliente@example.test'],
        'cuerpoDocumento' => [['numItem' => 1, 'tipoItem' => 2, 'codigo' => 'P-001', 'descripcion' => 'Servicio de prueba', 'cantidad' => 1,
            'uniMedida' => 59, 'precioUni' => $taxed, 'montoDescu' => 0, 'ventaNoSuj' => 0, 'ventaExenta' => 0, 'ventaGravada' => $taxed]],
        'resumen' => ['totalNoSuj' => 0, 'totalExenta' => 0, 'totalGravada' => $taxed, 'subTotalVentas' => $taxed, 'totalDescu' => 0, 'subTotal' => $taxed,
            'totalIva' => $type === '03' ? null : 1.30, 'tributos' => $type === '03' ? [['codigo' => '20', 'descripcion' => 'IVA débito fiscal', 'valor' => 1.30]] : null,
            'ivaPerci1' => 0, 'ivaRete1' => 0, 'reteRenta' => 0, 'montoTotalOperacion' => 11.30, 'totalNoGravado' => 0, 'totalPagar' => 11.30,
            'totalLetras' => 'ONCE DÓLARES CON TREINTA CENTAVOS', 'saldoFavor' => 0, 'condicionOperacion' => $options['operation'] ?? 1,
            'observaciones' => $options['observation'] ?? null],
    ];
}

function insertHistoryDte(array $options = []): int
{
    $doc = $options['document'] ?? dteHistoryDocument($options);
    $id = $doc['identificacion'];
    $mh = ['estado' => $options['responseState'] ?? 'PROCESADO', 'ambiente' => $id['ambiente'], 'codigoGeneracion' => $options['responseUuid'] ?? $id['codigoGeneracion'],
        'selloRecibido' => ($options['responseState'] ?? '') === 'RECHAZADO' ? null : str_repeat('A', 40), 'descripcionMsg' => 'Prueba aislada'];
    $response = ['status' => 'OK', 'body' => [...$doc, 'firma' => 'No mostrar', 'respuestaHacienda' => $mh, 'estadoProceso' => 'Proceso completado con éxito']];

    return DB::connection('dtesantacecilia')->table('public.dte_json')->insertGetId([
        'dte_id' => $options['recordUuid'] ?? $id['codigoGeneracion'], 'resultado' => json_encode($options['storedDocument'] ?? $doc),
        'respuesta2' => ($options['pending'] ?? false) || ($options['direct'] ?? false) ? null : json_encode($response),
        'respuesta_hacienda' => ($options['direct'] ?? false) ? json_encode($mh) : null,
        'procesado' => ! ($options['pending'] ?? false), 'invalidado' => $options['annulled'] ?? false, 'error' => $options['error'] ?? null,
    ]);
}

function dteHistoryFilters(array $overrides = []): array
{
    return [...['search' => '', 'from' => '', 'to' => '', 'status' => '', 'environment' => '01', 'register' => 'all'], ...$overrides];
}

test('history offers invalidation only for native V2 documents to authorized admin and contador roles', function (array $roles, bool $allowed) {
    $user = prepareDteHistory($this, $roles);
    $doc = dteHistoryDocument();
    $id = insertHistoryDte(['document' => $doc]);
    $legacy = insertHistoryDte();
    $journal = DB::table('libreria.venta_dtes')->insertGetId([
        'codigo_generacion' => strtolower($doc['identificacion']['codigoGeneracion']), 'numero_control' => $doc['identificacion']['numeroControl'],
    ]);
    $history = app(DteHistoryService::class);
    $rows = $history->search($user, dteHistoryFilters())->keyBy('id');

    expect($rows[$id]['canInvalidate'])->toBe($allowed)
        ->and($rows[$legacy]['canInvalidate'])->toBeFalse()
        ->and($rows[$id]['invalidationUrl'])->toBe($allowed ? route('libreria.ventas.invalidacion.show', $journal) : null);
    if ($allowed) {
        Role::query()->whereIn('code', $roles)->each(fn ($role) => $role->permissions()->detach(Permission::query()->where('code', 'libreria.ventas.invalidar')->value('id')));
        expect($history->search($user, dteHistoryFilters())->keyBy('id')[$id]['canInvalidate'])->toBeFalse();
    }
})->with([[['admin'], true], [['contador'], true], [['libreria'], false], [['libreria', 'contador'], true]]);

test('downloading JSON uses the history permissions and IP scope without requiring printing permission', function () {
    prepareDteHistory($this);
    $own = insertHistoryDte(['pending' => true]);
    $foreign = insertHistoryDte(['register' => 'P002']);
    Role::query()->where('code', 'libreria')->sole()->permissions()->detach(Permission::query()->where('code', 'libreria.dtes.imprimir')->value('id'));

    $number = json_decode(DB::connection('dtesantacecilia')->table('public.dte_json')->where('id', $own)->value('resultado'), true)['identificacion']['numeroControl'];
    $this->getJson(route('libreria.dtes.json', $own))->assertOk()->assertJsonPath('receptor.nombre', 'Ana Pérez')
        ->assertJsonPath('identificacion.tipoDte', '01')->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('Content-Disposition', 'attachment; filename="'.$number.'.json"');
    $this->getJson(route('libreria.dtes.json', $foreign))->assertNotFound();
    $this->getJson(route('libreria.dtes.json', 9999))->assertNotFound();
    Role::query()->where('code', 'libreria')->sole()->permissions()->detach(Permission::query()->where('code', 'libreria.dtes.ver')->value('id'));
    $this->getJson(route('libreria.dtes.json', $own))->assertForbidden();
});

function rememberDteDiscountDetails(array $doc, array $discounts, array $prices): void
{
    DB::statement('CREATE TABLE libreria.venta_detalles (id INTEGER PRIMARY KEY, venta_id INTEGER, nombre TEXT, cantidad NUMERIC, valor_unitario NUMERIC, valor_descuento NUMERIC)');
    DB::table('libreria.venta_dtes')->insert(['venta_id' => 1, 'codigo_generacion' => $doc['identificacion']['codigoGeneracion'], 'documento' => json_encode($doc)]);
    foreach (array_values($doc['cuerpoDocumento']) as $index => $line) {
        DB::table('libreria.venta_detalles')->insert(['id' => $index + 1, 'venta_id' => 1, 'nombre' => $line['descripcion'], 'cantidad' => $line['cantidad'],
            'valor_unitario' => $prices[$index], 'valor_descuento' => $discounts[$index]]);
    }
}

test('A4 discount breakdown includes individual and general discounts only on historically eligible products', function (string $type) {
    $user = prepareDteHistory($this);
    $doc = dteHistoryDocument(['type' => $type]);
    $base = $doc['cuerpoDocumento'][0];
    $doc['cuerpoDocumento'] = [
        [...$base, 'numItem' => 1, 'codigo' => 'P-001', 'descripcion' => 'Producto con ambos descuentos', 'cantidad' => 2,
            'precioUni' => $type === '01' ? 11.30 : 10, 'montoDescu' => $type === '01' ? 2.26 : 2, 'ventaGravada' => $type === '01' ? 20.34 : 18],
        [...$base, 'numItem' => 2, 'codigo' => 'P-002', 'descripcion' => 'Producto sin descuento', 'precioUni' => $type === '01' ? 11.30 : 10],
        [...$base, 'numItem' => 3, 'codigo' => 'P-003', 'descripcion' => 'Servicio exento con descuento general', 'cantidad' => 3, 'precioUni' => 5,
            'ventaGravada' => 0, 'ventaExenta' => 15],
    ];
    $doc['resumen'] = [...$doc['resumen'], 'totalExenta' => 15, 'totalGravada' => $type === '01' ? 31.64 : 28,
        'subTotalVentas' => $type === '01' ? 46.64 : 43, 'descuExenta' => 3, 'descuGravada' => $type === '01' ? 4.068 : 3.6,
        'porcentajeDescuento' => 20, 'totalDescu' => $type === '01' ? 9.328 : 8.6, 'subTotal' => $type === '01' ? 39.572 : 36.4,
        'totalIva' => $type === '01' ? 3.17 : null, 'tributos' => $type === '03' ? [['codigo' => '20', 'descripcion' => 'IVA débito fiscal', 'valor' => 3.17]] : null,
        'montoTotalOperacion' => 39.57, 'totalPagar' => 39.57, 'totalLetras' => 'TREINTA Y NUEVE DÓLARES CON CINCUENTA Y SIETE CENTAVOS'];
    rememberDteDiscountDetails($doc, ['5.6', '0', '3'], ['10', '10', '5']);
    $before = $doc;
    $result = app(DteDiscountBreakdownService::class)->forDocument($doc);
    expect($result['lines'])->toBe([
        ['individual' => $type === '01' ? '2.26' : '2', 'general' => $type === '01' ? '4.07' : '3.60', 'total' => $type === '01' ? '6.33' : '5.60'],
        ['individual' => '0', 'general' => '0.00', 'total' => '0.00'],
        ['individual' => '0', 'general' => '3.00', 'total' => '3.00'],
    ]);
    expect($result['unallocated'])->toBe('0.00');
    expect($doc)->toBe($before);
    $id = insertHistoryDte(['document' => $doc]);
    $record = app(DteHistoryService::class)->printing($user, $id);
    $html = view('libreria.dtes.pdf', ['doc' => $doc, 'record' => $record, 'discounts' => $result, 'printer' => app(DtePrintService::class),
        'catalogs' => ['units' => [], 'documents' => [], 'departments' => [], 'municipalities' => []]])->fragment('items');
    expect($html)->toContain($type === '01' ? 'General $4.07' : 'General $3.60');
    expect($html)->toContain('General $3.00', 'ya considerada en el total a pagar');
    if (getenv('DTE_HISTORY_PREVIEW') === '1') {
        File::put(storage_path('framework/testing/dte-history-discounts-'.$type.'.pdf'), app(DtePrintService::class)->render($record));
    }
    DB::table('libreria.venta_detalles')->where('id', 1)->update(['valor_descuento' => 0]);
    $unverified = app(DteDiscountBreakdownService::class)->forDocument($doc);
    expect($unverified['unallocated'])->toBe($type === '01' ? '4.07' : '3.60');
    expect($unverified['lines'][0]['general'])->toBeNull();
    expect($unverified['lines'][1]['total'])->toBe('0.00');
})->with(['01', '03']);

test('a general discount in old fiscal documents is only assigned when its product is unambiguous', function () {
    prepareDteHistory($this);
    $doc = dteHistoryDocument();
    $doc['resumen']['descuGravada'] = 2;
    $service = app(DteDiscountBreakdownService::class);
    $single = $service->forDocument($doc);
    expect($single['lines'][0]['general'])->toBe('2.00');
    $doc['cuerpoDocumento'][] = [...$doc['cuerpoDocumento'][0], 'numItem' => 2, 'codigo' => 'P-002'];
    $ambiguous = $service->forDocument($doc);
    expect($ambiguous['unallocated'])->toBe('2.00');
    expect(array_column($ambiguous['lines'], 'general'))->toBe([null, null]);
});

test('discount cent allocation is deterministic and reconciles with the fiscal summary', function () {
    prepareDteHistory($this);
    $doc = dteHistoryDocument();
    $base = [...$doc['cuerpoDocumento'][0], 'precioUni' => 0.05, 'ventaExenta' => 0.05, 'ventaGravada' => 0];
    $doc['cuerpoDocumento'] = [$base, [...$base, 'numItem' => 2], [...$base, 'numItem' => 3]];
    $doc['resumen']['descuExenta'] = '0.00999999';
    rememberDteDiscountDetails($doc, ['0.00333333', '0.00333333', '0.00333333'], ['0.05', '0.05', '0.05']);
    $service = app(DteDiscountBreakdownService::class);
    $result = $service->forDocument($doc);
    expect(array_column($result['lines'], 'general'))->toBe(['0.01', '0.00', '0.00']);
    expect($result['unallocated'])->toBe('0.00');
    expect($service->forDocument($doc))->toBe($result);
});

test('DTE history is a separate authorized screen and guests cannot print fiscal documents', function () {
    $this->get(route('libreria.dtes.index'))->assertRedirect(route('login'));
    $this->get(route('libreria.dtes.imprimir', 1))->assertRedirect(route('login'));
    $user = prepareDteHistory($this);
    insertHistoryDte();
    $this->get(route('libreria.dtes.index'))->assertOk()->assertSee('Historial de DTE')->assertSee('Ana Pérez')->assertSee('Imprimir A4');
    $user->roles()->detach();
    $role = Role::query()->create(['code' => 'sin-historial', 'name' => 'Sin historial']);
    $user->roles()->attach($role);
    $this->get(route('libreria.dtes.index'))->assertForbidden();
});

test('Libreria sees all operators of its IP register and cannot select or print another register', function () {
    $user = prepareDteHistory($this);
    $own = insertHistoryDte(['register' => 'P001']);
    $foreign = insertHistoryDte(['register' => 'P002']);
    insertHistoryDte(['register' => 'P004']);
    $user->setAttribute('puntoventa', 'P002');
    $rows = app(DteHistoryService::class)->search($user, dteHistoryFilters(['register' => 'P002']));
    expect($rows->pluck('id')->all())->toBe([$own]);
    $this->get(route('libreria.dtes.imprimir', $foreign))->assertNotFound();
    $this->get(route('libreria.dtes.imprimir', $own))->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

test('admin contador and combined roles can query P004 and all fiscal history without local sales or sessions', function (array $roles) {
    $user = prepareDteHistory($this, $roles);
    $id = insertHistoryDte(['register' => 'P004', 'date' => '2021-03-02']);
    insertHistoryDte(['register' => 'P002']);
    $history = app(DteHistoryService::class);
    expect($history->search($user, dteHistoryFilters())->total())->toBe(2);
    expect($history->search($user, dteHistoryFilters(['register' => 'P004']))->pluck('id')->all())->toBe([$id]);
    expect($history->printing($user, $id)['date'])->toBe('2021-03-02');
    expect(DB::getSchemaBuilder()->hasTable('libreria.ventas'))->toBeFalse();
})->with([[['admin']], [['contador']], [['libreria', 'contador']]]);

test('history lists individual records and resolves equivalent UUID copies only when printing', function () {
    $user = prepareDteHistory($this);
    $document = dteHistoryDocument();
    insertHistoryDte(['document' => $document, 'pending' => true]);
    $accepted = insertHistoryDte(['document' => $document]);
    $copy = $document;
    $copy['identificacion']['codigoGeneracion'] = ' '.strtolower($copy['identificacion']['codigoGeneracion']).' ';
    insertHistoryDte(['document' => $copy]);
    $rows = app(DteHistoryService::class)->search($user, dteHistoryFilters(['status' => 'ACEPTADO']));
    expect($rows->total())->toBe(2);
    expect($rows->pluck('id')->all())->toContain($accepted);
    expect($rows->first()['uuid'])->toBe($document['identificacion']['codigoGeneracion']);
    expect(app(DteHistoryService::class)->printing($user, $accepted)['id'])->toBe($accepted);
});

test('history shows recorded states while printing rejects contradictory copies and responses', function () {
    $user = prepareDteHistory($this);
    $doc = dteHistoryDocument();
    $id = insertHistoryDte(['document' => $doc]);
    $doc['receptor']['nombre'] = 'Contenido contradictorio';
    insertHistoryDte(['document' => $doc]);
    insertHistoryDte(['responseUuid' => (string) Str::uuid()]);
    $rows = app(DteHistoryService::class)->search($user, dteHistoryFilters());
    expect($rows->total())->toBe(3);
    expect($rows->pluck('state')->unique()->all())->toBe(['ACEPTADO']);
    $this->get(route('libreria.dtes.imprimir', $id))->assertUnprocessable()->assertSee('Requiere revisión', false);
});

test('fiscal response fields take precedence over later edits of the stored payload and current catalogs', function () {
    $user = prepareDteHistory($this);
    $doc = dteHistoryDocument();
    $stored = $doc;
    $stored['receptor']['nombre'] = 'Nombre modificado después';
    $stored['cuerpoDocumento'][0]['precioUni'] = 999;
    $id = insertHistoryDte(['document' => $doc, 'storedDocument' => $stored]);
    $data = app(DteHistoryService::class)->printing($user, $id);
    expect($data['document']['receptor']['nombre'])->toBe('Ana Pérez');
    expect($data['document']['cuerpoDocumento'][0]['precioUni'])->toBe(11.3);
    expect($data['seal'])->toBe(str_repeat('A', 40));
});

test('a conflicting record identity blocks a previously printable document without relying on list caches', function () {
    $user = prepareDteHistory($this);
    $document = dteHistoryDocument();
    $id = insertHistoryDte(['document' => $document]);
    $history = app(DteHistoryService::class);
    expect($history->search($user, dteHistoryFilters())->first()['canPrint'])->toBeTrue();
    insertHistoryDte(['recordUuid' => $document['identificacion']['codigoGeneracion']]);
    $this->get(route('libreria.dtes.imprimir', $id))->assertUnprocessable();
    $history->refresh($user);
    $rows = $history->search($user, dteHistoryFilters());
    expect($rows->total())->toBe(2);
    expect($rows->pluck('state')->unique()->all())->toBe(['ACEPTADO']);
});

test('pending rejected and mismatched documents remain visible and cannot pass print verification', function () {
    $user = prepareDteHistory($this);
    insertHistoryDte(['pending' => true]);
    insertHistoryDte(['responseState' => 'RECHAZADO', 'error' => 'Respuesta de prueba']);
    insertHistoryDte(['recordUuid' => (string) Str::uuid()]);
    $history = app(DteHistoryService::class);
    foreach (['PENDIENTE', 'RECHAZADO', 'ACEPTADO'] as $state) {
        $rows = $history->search($user, dteHistoryFilters(['status' => $state]));
        expect($rows->total())->toBe(1);
        expect($rows->first()['canPrint'])->toBe($state === 'ACEPTADO');
        $this->get(route('libreria.dtes.imprimir', $rows->first()['id']))->assertUnprocessable();
    }
});

test('a fresh print request immediately respects an invalidation even when the list has cached exceptions', function () {
    $user = prepareDteHistory($this);
    $id = insertHistoryDte(['direct' => true]);
    expect(app(DteHistoryService::class)->search($user, dteHistoryFilters())->first()['state'])->toBe('ACEPTADO');
    DB::connection('dtesantacecilia')->table('public.dte_json')->where('id', $id)->update(['invalidado' => true]);
    expect(app(DteHistoryService::class)->printing($user, $id)['state'])->toBe('ANULADO');
});

test('repeated history searches reuse lightweight pages and omit fiscal bodies from the SQL fallback payload', function () {
    $user = prepareDteHistory($this);
    $doc = dteHistoryDocument();
    $doc['cuerpoDocumento'][0]['descripcion'] = str_repeat('FISCAL_BODY_NOT_NEEDED_BY_LIST ', 100);
    insertHistoryDte(['document' => $doc, 'direct' => true]);
    $db = DB::connection('dtesantacecilia');
    $db->enableQueryLog();
    $history = app(DteHistoryService::class);

    $first = $history->search($user, dteHistoryFilters());
    $cold = $db->getQueryLog();
    $db->flushQueryLog();
    $second = $history->search($user, dteHistoryFilters());
    $warm = $db->getQueryLog();
    $db->disableQueryLog();

    expect($first->total())->toBe(1);
    expect($second->items())->toBe($first->items());
    expect($warm)->toHaveCount(1);
    expect(count($cold))->toBeGreaterThan(count($warm));
    expect(count($cold))->toBeLessThanOrEqual(3);
    expect(json_encode(array_column($cold, 'bindings')))->not->toContain('FISCAL_BODY_NOT_NEEDED_BY_LIST');
});

test('cached pages detect new documents and respect printing permissions on every request', function () {
    $user = prepareDteHistory($this);
    insertHistoryDte();
    $history = app(DteHistoryService::class);
    expect($history->search($user, dteHistoryFilters())->total())->toBe(1);
    insertHistoryDte();
    expect($history->search($user, dteHistoryFilters())->total())->toBe(2);
    Role::query()->where('code', 'libreria')->sole()->permissions()->detach(Permission::query()->where('code', 'libreria.dtes.imprimir')->value('id'));

    $rows = $history->search($user, dteHistoryFilters());

    expect($rows->pluck('canPrint')->unique()->all())->toBe([false]);
});

test('file cache stores history pages as plain data compatible with secure serialization', function () {
    $user = prepareDteHistory($this);
    insertHistoryDte();
    config(['libreria.dte_history_cache_store' => 'dte_history_file_test',
        'cache.stores.dte_history_file_test' => ['driver' => 'file', 'path' => storage_path('framework/testing/dte-history-cache-'.Str::uuid())]]);
    $history = app(DteHistoryService::class);

    $first = $history->search($user, dteHistoryFilters());
    $cached = $history->search($user, dteHistoryFilters());

    expect($cached->items())->toBe($first->items());
    expect($cached->first()['canPrint'])->toBeTrue();
});

test('manual refresh and short cache expiry reveal changes to existing DTE states', function () {
    $user = prepareDteHistory($this);
    $id = insertHistoryDte(['direct' => true]);
    $history = app(DteHistoryService::class);
    expect($history->search($user, dteHistoryFilters())->first()['state'])->toBe('ACEPTADO');
    DB::connection('dtesantacecilia')->table('public.dte_json')->where('id', $id)->update(['invalidado' => true]);
    expect($history->search($user, dteHistoryFilters())->first()['state'])->toBe('ACEPTADO');

    $history->refresh($user);

    expect($history->search($user, dteHistoryFilters())->first()['state'])->toBe('ANULADO');
    DB::connection('dtesantacecilia')->table('public.dte_json')->where('id', $id)->update(['invalidado' => false]);
    $this->travel(31)->seconds();
    expect($history->search($user, dteHistoryFilters())->first()['state'])->toBe('ACEPTADO');
});

test('history does not reconcile other periods and printing blocks identity conflicts across date boundaries', function () {
    $user = prepareDteHistory($this, ['admin']);
    $doc = dteHistoryDocument(['date' => '2020-05-03']);
    insertHistoryDte(['document' => $doc, 'direct' => true]);
    $id = insertHistoryDte(['recordUuid' => $doc['identificacion']['codigoGeneracion'], 'date' => '2026-12-09']);
    $history = app(DteHistoryService::class);

    $rows = $history->search($user, dteHistoryFilters(['from' => '2026-12-01']));

    expect($rows->total())->toBe(1);
    expect($rows->first()['state'])->toBe('ACEPTADO');
    $this->get(route('libreria.dtes.imprimir', $id))->assertUnprocessable();
});

test('search dates environments supported types and pagination are applied on the server', function () {
    $user = prepareDteHistory($this);
    foreach (range(1, 27) as $number) {
        insertHistoryDte(['client' => 'Cliente '.str_pad((string) $number, 2, '0', STR_PAD_LEFT)]);
    }
    $old = insertHistoryDte(['date' => '2020-05-03', 'client' => 'José Núñez']);
    insertHistoryDte(['type' => '14']);
    insertHistoryDte(['environment' => '00']);
    $history = app(DteHistoryService::class);
    $first = $history->search($user, dteHistoryFilters());
    expect($first->total())->toBe(29);
    expect($first->count())->toBe(25);
    expect($history->search($user, dteHistoryFilters(), 2)->count())->toBe(4);
    $outside = $history->search($user, dteHistoryFilters(), 3);
    expect($outside->count())->toBe(0);
    expect($outside->total())->toBe(29);
    expect($history->search($user, dteHistoryFilters(['search' => 'JOSE NUNEZ']))->pluck('id')->all())->toBe([$old]);
    expect($history->search($user, dteHistoryFilters(['from' => '2026-12-01', 'to' => '2026-12-09']))->total())->toBe(28);
    expect($history->search($user, dteHistoryFilters(['environment' => '00']))->total())->toBe(1);
    expect($history->search($user, dteHistoryFilters(['search' => "' OR 1=1 --"]))->total())->toBe(0);
    expect($history->search($user, dteHistoryFilters(['to' => '2021-01-01']))->total())->toBe(1);
});

test('all DTE types can be listed and filtered without changing the assigned register scope', function () {
    $user = prepareDteHistory($this);
    $history = app(DteHistoryService::class);
    foreach (array_keys(DteHistoryDocumentService::TYPES) as $type) {
        insertHistoryDte(['type' => (string) $type]);
    }
    insertHistoryDte(['type' => '14', 'register' => 'P002']);

    expect($history->search($user, dteHistoryFilters())->total())->toBe(11);
    $rows = $history->search($user, dteHistoryFilters(['type' => '14']));
    expect($rows->total())->toBe(1);
    expect($rows->first()['register'])->toBe('P001');
    expect($rows->first()['typeLabel'])->toBe('Factura de sujeto excluido');
    Livewire::test('pages::libreria.dtes')->set('type', '14')->call('applyFilters')->assertSee('DTE-14-')->assertDontSee('DTE-03-');
});

test('other DTE types print their available data with the shared A4 layout and preserve original documents', function (string $type, string $recipient, string $total) {
    $user = prepareDteHistory($this);
    $doc = dteHistoryDocument(['type' => $type]);
    $receiver = $doc['receptor'];
    unset($doc['receptor']);
    $doc[$recipient] = $receiver;
    $line = $doc['cuerpoDocumento'][0];
    if ($type === '14') {
        unset($line['ventaNoSuj'], $line['ventaExenta'], $line['ventaGravada']);
        $doc['cuerpoDocumento'] = [[...$line, 'cantidad' => 2, 'precioUni' => 50, 'compra' => 100]];
        $doc['resumen'] = ['totalCompra' => 100, 'totalDescu' => 0, 'subTotal' => 100, 'reteRenta' => 10, 'totalPagar' => 90, 'totalLetras' => 'NOVENTA DÓLARES'];
    } elseif ($type === '15') {
        $doc['cuerpoDocumento'] = [['numItem' => 1, 'codigo' => 'DONACION', 'cantidad' => 2, 'uniMedida' => 59, 'descripcion' => 'Donación de prueba', 'valorUni' => 50, 'valor' => 100]];
        $doc['resumen'] = ['valorTotal' => 100, 'totalLetras' => 'CIEN DÓLARES'];
    } elseif ($type === '07') {
        $doc['cuerpoDocumento'] = [['numItem' => 1, 'numDocumento' => 'DTE-03-S004P001-000000000000001', 'fechaEmision' => '2026-12-09', 'descripcion' => 'Retención de prueba', 'montoSujetoGrav' => 100, 'ivaRetenido' => 1]];
        $doc['resumen'] = ['totalSujetoRetencion' => 100, 'totalIVAretenido' => 1, 'totalIVAretenidoLetras' => 'UN DÓLAR'];
    } elseif ($type === '09') {
        $doc['cuerpoDocumento'] = ['periodoLiquidacionInicio' => '2026-12-01', 'periodoLiquidacionFin' => '2026-12-09', 'cantidadDoc' => 2, 'valorOperaciones' => 100, 'comision' => 10, 'liquidoApagar' => 90];
        unset($doc['resumen']);
    } else {
        unset($doc['resumen']['totalPagar'], $doc['resumen']['totalIva']);
        $doc['resumen']['tributos'] = [['codigo' => '20', 'descripcion' => 'IVA débito fiscal', 'valor' => 1.30]];
    }
    $id = insertHistoryDte(['document' => $doc]);
    $original = DB::connection('dtesantacecilia')->table('public.dte_json')->find($id);

    $record = app(DteHistoryService::class)->printing($user, $id);
    $response = $this->get(route('libreria.dtes.imprimir', $id));

    expect($record['total'])->toBe($total);
    expect($record['document'][$recipient])->toBe($receiver);
    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($response->getContent())->toStartWith('%PDF-');
    expect(DB::connection('dtesantacecilia')->table('public.dte_json')->find($id))->toEqual($original);
    if (getenv('DTE_HISTORY_PREVIEW') === '1') {
        File::put(storage_path('framework/testing/dte-history-other-'.$type.'.pdf'), $response->getContent());
    }
    $doc[$recipient]['nombre'] = 'Otra persona en una copia contradictoria';
    insertHistoryDte(['document' => $doc]);
    $this->get(route('libreria.dtes.imprimir', $id))->assertUnprocessable();
})->with([['05', 'receptor', '11.3'], ['07', 'sujetoDeRetencion', '1'], ['09', 'afiliado', '90'], ['14', 'sujetoExcluido', '90'], ['15', 'donante', '100']]);

test('Livewire updates recheck permissions and the current IP instead of trusting hydrated register values', function () {
    $user = prepareDteHistory($this);
    insertHistoryDte(['client' => 'Caja propia', 'register' => 'P001']);
    insertHistoryDte(['client' => 'Caja ajena', 'register' => 'P002']);
    $component = Livewire::test('pages::libreria.dtes')->assertSee('Caja propia')->assertDontSee('Caja ajena');
    $component->set('register', 'P002')->call('applyFilters')->assertSee('Caja propia')->assertDontSee('Caja ajena');
    config(['puntoventa' => ['127.0.0.1' => 'P002']]);
    $component->call('refresh')->assertSee('Caja ajena')->assertDontSee('Caja propia');
    Role::query()->where('code', 'libreria')->sole()->permissions()->detach(Permission::query()->where('code', 'libreria.dtes.ver')->value('id'));
    $component->call('refresh')->assertForbidden();
});

test('the module seeder grants initial permissions once and never restores revoked access', function () {
    prepareDteHistory($this);
    $role = Role::query()->where('code', 'libreria')->sole();
    $permission = Permission::query()->where('code', 'libreria.dtes.imprimir')->value('id');
    $role->permissions()->detach($permission);
    $this->seed(DteHistoryControlSeeder::class);
    expect($role->permissions()->where('code', 'libreria.dtes.imprimir')->exists())->toBeFalse();
    $id = insertHistoryDte();
    $this->get(route('libreria.dtes.imprimir', $id))->assertForbidden();
    $this->get(route('libreria.dtes.index'))->assertOk()->assertSee('Sin permiso');
});

test('invalid JSON is diagnosed safely and an unavailable source is never shown as an empty successful query', function () {
    $user = prepareDteHistory($this, ['admin']);
    DB::connection('dtesantacecilia')->table('public.dte_json')->insert(['dte_id' => 'unparseable', 'resultado' => '{broken', 'respuesta2' => null, 'invalidado' => false]);
    $rows = app(DteHistoryService::class)->search($user, dteHistoryFilters());
    expect($rows->total())->toBe(1);
    expect($rows->first()['state'])->toBe('REVISION');
    config(['database.connections.dtesantacecilia.database' => '/unavailable-dte-history-test.sqlite']);
    DB::purge('dtesantacecilia');
    expect(fn () => app(DteHistoryService::class)->search($user, dteHistoryFilters()))->toThrow(ValidationException::class);
});

test('A4 printing preserves fiscal values QR brand images annulments and multi page content for both invoice types', function (string $type) {
    $user = prepareDteHistory($this);
    $doc = dteHistoryDocument(['type' => $type, 'operation' => 2, 'observation' => 'Observación fiscal de prueba']);
    $id = insertHistoryDte(['document' => $doc, 'annulled' => true]);
    $original = DB::connection('dtesantacecilia')->table('public.dte_json')->where('id', $id)->first();
    $record = app(DteHistoryService::class)->printing($user, $id);
    $printer = app(DtePrintService::class);
    $pdf = $printer->render($record);
    expect($pdf)->toStartWith('%PDF-')->toContain('/Subtype /Image');
    expect($printer->amount('11.30'))->toBe('$11.30');
    expect($printer->amount('1.15000', 5))->toBe('$1.15000');
    $query = [];
    parse_str(parse_url(app(SaleTicketService::class)->consultationUrl($doc), PHP_URL_QUERY), $query);
    expect($query)->toBe(['ambiente' => '01', 'codGen' => $doc['identificacion']['codigoGeneracion'], 'fechaEmi' => '2026-12-09']);
    $record['document']['cuerpoDocumento'] = array_fill(0, 65, [...$doc['cuerpoDocumento'][0], 'descripcion' => str_repeat('Detalle fiscal extenso, con tildes y saltos. ', 4)]);
    $record['document']['resumen']['observaciones'] = str_repeat("Observaciones extensas de prueba.\n", 60);
    $long = $printer->render($record);
    preg_match_all('~/Type\\s*/Page\\b~', $long, $pages);
    expect(count($pages[0]))->toBeGreaterThan(1);
    if (getenv('DTE_HISTORY_PREVIEW') === '1') {
        File::ensureDirectoryExists(storage_path('framework/testing'));
        File::put(storage_path('framework/testing/dte-history-'.$type.'.pdf'), $pdf);
        File::put(storage_path('framework/testing/dte-history-'.$type.'-long.pdf'), $long);
    }
    expect(DB::connection('dtesantacecilia')->table('public.dte_json')->count())->toBe(1);
    expect(DB::connection('dtesantacecilia')->table('public.dte_json')->where('id', $id)->first())->toEqual($original);
})->with(['01', '03']);
