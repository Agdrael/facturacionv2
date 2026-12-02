<?php

use Database\Seeders\MatriculasAcademicasSeeder;
use Database\Seeders\ProductosColegiaturaSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__.'/../../Fixtures/AcademicDatabase.php';

uses(TestCase::class);

beforeEach(function () {
    $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
    config(['database.default' => 'sqlite', 'database.connections.sqlite' => $sqlite, 'database.connections.plataforma' => $sqlite]);
    DB::purge('sqlite');
    DB::purge('plataforma');
});

function prepareMatriculaAssignments(): void
{
    $db = DB::connection();
    $db->statement("ATTACH DATABASE ':memory:' AS public");
    $db->statement("ATTACH DATABASE ':memory:' AS libreria");
    $db->statement('CREATE TABLE public.productos (id_producto INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT, descrip TEXT, abreviado TEXT, grupo TEXT, tipo_prod TEXT, tipo_prec TEXT, unidad TEXT, iva2 TEXT, c_ing TEXT, p_venta NUMERIC, ex_actual INTEGER, fecha_modificacion TEXT)');
    $db->statement('CREATE TABLE public.catalogo_contabilidad (id_catalogo INTEGER PRIMARY KEY AUTOINCREMENT, cuenta TEXT)');
    $db->getSchemaBuilder()->create('libreria.servicios_academicos', function (Blueprint $table) {
        $table->id();
        $table->integer('producto_id');
        $table->integer('grado_id');
        $table->string('especialidad');
        $table->string('financiamiento');
        $table->string('concepto');
        $table->timestamps();
        $table->unique(['grado_id', 'especialidad', 'financiamiento', 'concepto']);
    });
    foreach (ProductosColegiaturaSeeder::catalog() as [, $account]) {
        $db->table('public.catalogo_contabilidad')->insert(['cuenta' => $account]);
    }
    prepareAcademicCatalog(DB::connection('plataforma'));
}

test('matricula products use the supplied accounts and have independent links for every funding source', function () {
    prepareMatriculaAssignments();

    $this->seed(MatriculasAcademicasSeeder::class);

    $this->assertDatabaseCount('public.productos', 28);
    $this->assertDatabaseCount('libreria.servicios_academicos', 186);
    foreach (['MAT-001' => '51010101030102', 'MAT-002' => '51010101010102', 'MAT-003' => '51010101020102',
        'MAT-020' => '51010117030102', 'MAT-026' => '51010119030102', 'MAT-028' => '51010126020102'] as $code => $account) {
        $this->assertDatabaseHas('public.productos', ['codigo' => $code, 'c_ing' => $account, 'grupo' => 'COLEGIATURA', 'tipo_prod' => 'S', 'tipo_prec' => 'F', 'iva2' => 'E']);
    }
    $productId = DB::table('public.productos')->where('codigo', 'MAT-026')->value('id_producto');
    foreach (['normal', 'beca', 'bienhechor'] as $funding) {
        $this->assertDatabaseHas('libreria.servicios_academicos', ['producto_id' => $productId, 'grado_id' => 24,
            'especialidad' => 'diseno grafico', 'financiamiento' => $funding, 'concepto' => 'matricula']);
    }
    $this->assertDatabaseMissing('libreria.servicios_academicos', ['concepto' => 'colegiatura']);
});

test('repeating matricula setup preserves product identifiers prices stock and customized links', function () {
    prepareMatriculaAssignments();
    $this->seed(MatriculasAcademicasSeeder::class);
    $ids = DB::table('public.productos')->pluck('id_producto', 'codigo')->all();
    DB::table('public.productos')->where('codigo', 'MAT-026')->update(['p_venta' => 42, 'ex_actual' => 7]);
    DB::table('libreria.servicios_academicos')->where('grado_id', 24)->where('especialidad', 'diseno grafico')
        ->update(['producto_id' => $ids['MAT-025']]);
    $links = DB::table('libreria.servicios_academicos')->orderBy('id')->get()->toJson();

    $this->seed(MatriculasAcademicasSeeder::class);

    expect(DB::table('public.productos')->pluck('id_producto', 'codigo')->all())->toBe($ids);
    expect(DB::table('libreria.servicios_academicos')->orderBy('id')->get()->toJson())->toBe($links);
    $this->assertDatabaseHas('public.productos', ['codigo' => 'MAT-026', 'p_venta' => 42, 'ex_actual' => 7]);
});

test('a missing matricula account or incompatible product prevents partial setup', function (string $problem) {
    prepareMatriculaAssignments();
    if ($problem === 'missing account') {
        DB::table('public.catalogo_contabilidad')->where('cuenta', '51010126020102')->delete();
    } else {
        DB::table('public.productos')->insert(['codigo' => 'MAT-028', 'grupo' => 'LIBRERIA']);
    }

    expect(fn () => $this->seed(MatriculasAcademicasSeeder::class))->toThrow(RuntimeException::class);

    $this->assertDatabaseCount('public.productos', $problem === 'missing account' ? 0 : 1);
    $this->assertDatabaseCount('libreria.servicios_academicos', 0);
})->with(['missing account', 'incompatible product']);
