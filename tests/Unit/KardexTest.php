<?php

use App\Http\Middleware\EnsureUserIsEmpleado;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Contaduria\KardexService;
use Illuminate\Support\Facades\DB;
use Laravel\WorkOS\Http\Middleware\ValidateSessionWithWorkOS;
use Livewire\Livewire;
use Tests\TestCase;

require_once __DIR__.'/../Fixtures/AccessDatabase.php';

uses(TestCase::class);

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
    DB::purge('sqlite');
    DB::statement("ATTACH DATABASE ':memory:' AS public");
    DB::statement("ATTACH DATABASE ':memory:' AS inv");
    DB::statement('CREATE TABLE public.productos (id_producto INTEGER PRIMARY KEY, codigo TEXT, descrip TEXT, c_inv TEXT, c_ing TEXT, c_gas TEXT, p_costo NUMERIC)');
    DB::statement('CREATE TABLE public.catalogo_contabilidad (id_catalogo INTEGER PRIMARY KEY, cuenta TEXT, descripcion TEXT)');
    DB::statement('CREATE TABLE inv.inv_bodegas (bodega_id INTEGER PRIMARY KEY, codigo TEXT, nombre TEXT, activo BOOLEAN)');
    DB::statement('CREATE TABLE inv.inv_cat_tipo_mov (tipo_mov TEXT PRIMARY KEY, descripcion TEXT)');
    DB::statement('CREATE TABLE inv.inv_kardex (kardex_id INTEGER PRIMARY KEY, linea_global INTEGER, fecha_mov TEXT, producto_id INTEGER,
        bodega_id INTEGER, propiedad TEXT, tipo_mov TEXT, doc_id INTEGER, doc_tipo TEXT, doc_numero TEXT,
        cantidad_entrada TEXT, cantidad_salida TEXT, stock_antes TEXT, stock_despues TEXT, cpp_antes TEXT, cpp_despues TEXT,
        costo_unit_mov TEXT, costo_total_mov TEXT, precio_venta_unit TEXT, precio_venta_total TEXT, motivo TEXT, usuario TEXT, creado_at TEXT)');
    DB::table('public.productos')->insert([
        ['id_producto' => 1, 'codigo' => '001', 'descrip' => 'Lápiz técnico', 'c_inv' => '001105', 'c_ing' => '005101', 'c_gas' => '004110', 'p_costo' => 999],
        ['id_producto' => 2, 'codigo' => '002', 'descrip' => 'Cuaderno', 'c_inv' => null, 'c_ing' => null, 'c_gas' => null, 'p_costo' => 500],
    ]);
    DB::table('public.catalogo_contabilidad')->insert([
        ['id_catalogo' => 1, 'cuenta' => '001105', 'descripcion' => 'Inventario de lápices'],
        ['id_catalogo' => 2, 'cuenta' => '005101', 'descripcion' => 'Ingreso de lápices'],
        ['id_catalogo' => 3, 'cuenta' => '004110', 'descripcion' => 'Costo de lápices'],
        ['id_catalogo' => 4, 'cuenta' => '001105', 'descripcion' => 'Descripción alternativa'],
    ]);
    DB::table('inv.inv_bodegas')->insert([
        ['bodega_id' => 1, 'codigo' => 'PRINCIPAL', 'nombre' => 'Librería', 'activo' => true],
        ['bodega_id' => 2, 'codigo' => 'OTRA', 'nombre' => 'Bodega anterior', 'activo' => false],
    ]);
    DB::table('inv.inv_cat_tipo_mov')->insert([
        ['tipo_mov' => 'VENTA', 'descripcion' => 'Venta'], ['tipo_mov' => 'COMPRA', 'descripcion' => 'Compra'],
    ]);
    foreach ([
        ['kardex_id' => 1, 'fecha_mov' => '2026-12-11T05:59:59+00:00', 'tipo_mov' => 'COMPRA', 'cantidad_entrada' => '10.1256', 'cantidad_salida' => '0', 'stock_antes' => '0', 'stock_despues' => '10.1256'],
        ['kardex_id' => 2, 'fecha_mov' => '2026-12-11T06:00:00+00:00', 'doc_numero' => 'VENTA-001'],
        ['kardex_id' => 3, 'fecha_mov' => '2026-12-12T05:59:59+00:00', 'bodega_id' => 2, 'propiedad' => 'CONSIGNADO', 'tipo_mov' => 'COMPRA', 'cantidad_entrada' => '3.5000', 'cantidad_salida' => '0', 'doc_numero' => 'CONSIG-002'],
        ['kardex_id' => 4, 'fecha_mov' => '2026-12-12T06:00:00+00:00', 'producto_id' => 2],
        ['kardex_id' => 5, 'fecha_mov' => '2026-12-11T12:00:00+00:00', 'producto_id' => 999, 'bodega_id' => 3, 'tipo_mov' => 'AJUSTE_COSTO', 'cantidad_entrada' => '0', 'cantidad_salida' => '0', 'costo_unit_mov' => null, 'costo_total_mov' => null],
    ] as $data) {
        DB::table('inv.inv_kardex')->insert(kardexMovement($data));
    }
    $this->withoutVite();
    $this->withoutMiddleware([ValidateSessionWithWorkOS::class, EnsureUserIsEmpleado::class]);
    $this->travelTo(now('America/El_Salvador')->setDate(2026, 12, 11)->setTime(12, 0));
});

function kardexMovement(array $overrides = []): array
{
    return [...['kardex_id' => 1, 'linea_global' => $overrides['kardex_id'] ?? 1, 'fecha_mov' => '2026-12-11T13:00:00+00:00',
        'producto_id' => 1, 'bodega_id' => 1, 'propiedad' => 'PROPIO', 'tipo_mov' => 'VENTA', 'doc_id' => 10,
        'doc_tipo' => 'DTE-01', 'doc_numero' => 'VENTA-PRUEBA', 'cantidad_entrada' => '0', 'cantidad_salida' => '2.1256',
        'stock_antes' => '10.1256', 'stock_despues' => '8.0000', 'cpp_antes' => '2.123456', 'cpp_despues' => '2.123456',
        'costo_unit_mov' => '2.123456', 'costo_total_mov' => '4.513618', 'precio_venta_unit' => '3.500001', 'precio_venta_total' => '7.439602',
        'motivo' => 'Movimiento de prueba', 'usuario' => 'Operador de prueba', 'creado_at' => '2026-12-11T13:00:01+00:00'], ...$overrides];
}

function kardexUser(TestCase $test): User
{
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    $user = User::factory()->create();
    grantTestRoles($user);
    $test->actingAs($user);

    return $user;
}

function kardexFilters(array $overrides = []): array
{
    return [...['search' => '', 'from' => '2026-12-11', 'to' => '2026-12-11', 'warehouse' => '', 'property' => '', 'movement' => ''], ...$overrides];
}

test('kardex preserves historical values and date limits while relating current product accounts without duplicating movements', function () {
    $user = kardexUser($this);
    $before = DB::table('inv.inv_kardex')->get()->all();
    $service = app(KardexService::class);

    $result = $service->search($user, kardexFilters());
    $detail = $service->detail($user, 2);

    expect($result['movements']->pluck('kardex_id')->all())->toBe([3, 5, 2]);
    expect($service->search($user, kardexFilters(['search' => '   ']))['movements']->pluck('kardex_id')->all())->toBe([3, 5, 2]);
    expect($result['summary'])->toBe(['movements' => 3, 'products' => 2, 'incoming' => 1, 'outgoing' => 1]);
    expect($detail)->toMatchArray(['stock_despues' => '8.0000', 'costo_unit_mov' => '2.123456', 'costo_total_mov' => '4.513618', 'c_inv' => '001105', 'c_ing' => '005101', 'c_gas' => '004110']);
    expect($detail['accounts'][0])->toBe(['label' => 'Inventario', 'code' => '001105', 'description' => 'Inventario de lápices / Descripción alternativa']);
    expect($service->date($detail['fecha_mov']))->toBe('11/12/2026 00:00:00');
    expect($service->detail($user, 5)['accounts'][0]['code'])->toBeNull();
    expect($service->detail($user, 4)['accounts'][1]['code'])->toBeNull();
    expect(DB::table('inv.inv_kardex')->get()->all())->toEqual($before);
});

test('kardex filters product names without accents and searches accounts documents warehouses and ownership', function () {
    $user = kardexUser($this);
    $service = app(KardexService::class);

    expect($service->search($user, kardexFilters(['search' => 'LAPIZ']))['movements']->pluck('kardex_id')->all())->toBe([2, 3]);
    expect($service->search($user, kardexFilters(['search' => '001105']))['movements']->pluck('kardex_id')->all())->toBe([2, 3]);
    expect($service->search($user, kardexFilters(['search' => 'CONSIG-002']))['movements']->pluck('kardex_id')->all())->toBe([3]);
    expect($service->search($user, kardexFilters(['warehouse' => '1', 'property' => 'PROPIO', 'movement' => 'VENTA']))['movements']->pluck('kardex_id')->all())->toBe([2]);
    expect($service->search($user, kardexFilters(['property' => 'CONSIGNADO']))['movements']->pluck('kardex_id')->all())->toBe([3]);
    expect($service->search($user, kardexFilters(['search' => "' OR 1=1 --"]))['summary']['movements'])->toBe(0);
    expect($service->options($user)['warehouses'][0]['label'])->toContain('(inactiva)');
});

test('kardex pagination is stable when movement timestamps match', function () {
    $user = kardexUser($this);
    foreach (range(100, 125) as $id) {
        DB::table('inv.inv_kardex')->insert(kardexMovement(['kardex_id' => $id]));
    }

    $result = app(KardexService::class)->search($user, kardexFilters(), 2);

    expect($result['movements']->total())->toBe(29);
    expect($result['movements']->pluck('kardex_id')->all())->toBe([101, 100, 5, 2]);
    $searched = app(KardexService::class)->search($user, kardexFilters(['search' => 'LAPIZ']), 2);
    expect($searched['movements']->total())->toBe(28);
    expect($searched['movements']->pluck('kardex_id')->all())->toBe([124, 125, 3]);
});

test('kardex is accessible with product consultation only and immediately blocks revoked access', function () {
    $this->get(route('contaduria.kardex'))->assertRedirect(route('login'));
    $user = kardexUser($this);
    $role = Role::query()->create(['code' => 'kardex-reader', 'name' => 'Consulta de productos']);
    $role->permissions()->attach(Permission::query()->where('code', 'contaduria.productos.ver')->sole());
    $user->roles()->sync([$role->id]);
    $user->unsetRelation('roles');
    $this->get(route('contaduria.kardex'))->assertOk()->assertSee('Kardex')->assertSee('001105')->assertSee('$2.123456');
    $component = Livewire::test('pages::contaduria.kardex')->set('search', 'VENTA-001')->call('applyFilters')
        ->assertSee('VENTA-001')->assertDontSee('CONSIG-002')->call('openMovement', 2)
        ->assertSet('selectedMovement.c_inv', '001105')->assertSet('selectedMovement.stock_despues', '8.0000')->assertSee('Costo de lápices');
    $component->call('openMovement', 999999)->assertNotFound();
    $active = Livewire::test('pages::contaduria.kardex')->assertSet('from', '2026-01-01')->assertSet('to', '2026-12-11');
    $active->call('allDates')->call('clearFilters')->assertSet('from', '2026-01-01')->assertSet('to', '2026-12-11');
    $role->permissions()->detach();
    $active->call('refresh')->assertForbidden();
    $this->get(route('contaduria.kardex'))->assertForbidden();
    Livewire::test('pages::contaduria.kardex')->assertForbidden();
});

test('invalid periods display a Spanish popup and unavailable inventory never produces misleading zero totals', function () {
    kardexUser($this);
    Livewire::test('pages::contaduria.kardex')->set('from', '2026-12-12')->set('to', '2026-12-11')->call('applyFilters')
        ->assertSee('La fecha final debe ser igual o posterior a la inicial.');
    DB::statement('DROP TABLE inv.inv_kardex');

    Livewire::test('pages::contaduria.kardex')->assertSee('No se pudo consultar el kardex.')->assertSee('Consulta no disponible')->assertSet('lastConsulted', '');
});
