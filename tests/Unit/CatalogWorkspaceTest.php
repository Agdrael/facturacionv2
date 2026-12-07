<?php

use App\Models\Role;
use App\Models\User;
use App\Services\Contaduria\WorkspaceModuleRegistry;
use App\Services\Dte\DteCounterService;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

require_once __DIR__.'/../Fixtures/CatalogDatabase.php';
uses(TestCase::class);

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true], 'database.connections.dtesantacecilia' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'services.factec.environment' => '00']);
    DB::purge('sqlite');
    DB::purge('dtesantacecilia');
    $this->withoutVite();
});

function prepareWorkspace(TestCase $test): Connection
{
    $db = prepareLegacyCatalogs();
    authenticateCatalogUser($test);

    return $db;
}

function workspaceCatalog(string $slug = 'productos', string $side = 'left')
{
    return Livewire::test('workspace.catalog', ['workspaceId' => 'workspace-test', 'panelId' => $side, 'moduleSlug' => $slug]);
}

function restrictWorkspaceAccess(array $codes): void
{
    $role = Role::query()->create(['code' => 'workspace-tester', 'name' => 'Workspace tester']);
    $role->permissions()->sync(DB::table('permissions')->whereIn('code', $codes)->pluck('id')->all());
    auth()->user()->roles()->sync([$role->id]);
}

function workspacePackages(): void
{
    $schema = DB::connection()->getSchemaBuilder();
    $schema->create('public.paquetes_productos', function (Blueprint $t) {
        $t->increments('id_paquete');
        $t->string('codigo_paquete')->unique();
        $t->string('nombre_paquete');
        $t->decimal('p_venta', 26, 6);
        $t->date('fecha_creacion');
        $t->integer('id_usuario');
    });
    $schema->create('public.paquetes_desgloce', function (Blueprint $t) {
        $t->increments('id');
        $t->integer('id_paquete');
        $t->integer('producto_id');
        $t->decimal('cantidad', 12, 2);
    });
    DB::table('public.catalogo_contabilidad')->insert(['cuenta' => '5101', 'descripcion' => 'Ingresos']);
    DB::table('public.productos')->insert(['id_producto' => 1, 'codigo' => 'P-1', 'descrip' => 'Servicio de prueba', 'tipo_prod' => 'S', 'tipo_prec' => 'F', 'p_venta' => '2.50', 'iva2' => 'E', 'c_ing' => '5101', 'libreria' => 'S']);
}

test('workspace route mounts only the selected catalog and keeps stable independent panel keys', function () {
    $this->db = prepareWorkspace($this);
    $this->get(route('contaduria.workspace'))->assertOk()->assertSee('Área de trabajo')->assertSee('workspace-grid', false);
    $c = Livewire::test('pages::contaduria.workspace')->assertSet('leftModule', 'productos')->assertSet('rightModule', null);
    $left = $c->get('leftVersion');
    $id = $c->get('workspaceId');
    $c->call('changeModule', 'right', 'cuentas')->assertSet('rightModule', 'cuentas')->assertSet('leftVersion', $left)->assertSet('workspaceId', $id)
        ->call('changeModule', 'right', 'recibos')->assertSet('leftVersion', $left)
        ->call('closeRight')->assertSet('rightModule', null)->assertSet('leftVersion', $left);
});

test('registry rejects unknown modules and duplicate panels', function () {
    $this->db = prepareWorkspace($this);
    Livewire::test('pages::contaduria.workspace')->call('changeModule', 'right', 'productos')->assertHasErrors('module');
    Livewire::test('pages::contaduria.workspace')->call('changeModule', 'right', 'pages::administracion.usuarios')->assertForbidden();
    Livewire::test('pages::contaduria.workspace')->call('changeModule', 'center', 'cuentas')->assertStatus(422);
});

test('workspace selection and mounting use current permissions', function () {
    $this->db = prepareWorkspace($this);
    restrictWorkspaceAccess(['contaduria.cuentas.ver']);
    expect(array_keys(app(WorkspaceModuleRegistry::class)->available(auth()->user())))->toBe(['cuentas']);
    Livewire::test('pages::contaduria.workspace')->assertSet('leftModule', 'cuentas')->call('changeModule', 'right', 'productos')->assertForbidden();
    workspaceCatalog('productos')->assertForbidden();
    workspaceCatalog('cuentas')->call('newRecord')->assertForbidden();
});

test('workspace denies guests and users without any readable catalog', function () {
    prepareWorkspace($this);
    restrictWorkspaceAccess(['contaduria.cuentas.crear']);
    $this->get(route('contaduria.workspace'))->assertForbidden();
    auth()->setUser(User::query()->findOrFail(auth()->id()));
    auth()->logout();
    $this->get(route('contaduria.workspace'))->assertRedirect(route('login'));
});

test('catalog drafts validate in Spanish and persist through related refreshes', function () {
    $this->db = prepareWorkspace($this);
    $left = workspaceCatalog()->call('newRecord')->assertSee('wire:model="form.codigo"', false)->set('form.codigo', 'P-01')->set('form.descrip', 'Borrador')->set('form.p_venta', '4.123456');
    $draft = $left->get('form');
    $right = workspaceCatalog('cuentas', 'right')->call('newRecord')->set('form.cuenta', '5109')->set('form.descripcion', 'Nueva cuenta')->call('save')->assertHasNoErrors()->assertDispatched('workspace-catalog-changed');
    $left->call('refreshRelated', 'cuentas')->assertSet('form', $draft);
    expect(collect($left->get('references.accounts'))->pluck('value')->all())->toContain('5109');
    $left->call('save')->assertHasNoErrors()->assertSet('mode', 'list');
    expect(DB::table('public.productos')->where('codigo', 'P-01')->value('descrip'))->toBe('Borrador');
    workspaceCatalog('cuentas')->call('newRecord')->call('save')->assertHasErrors(['form.cuenta', 'form.descripcion'])->assertSet('mode', 'form')->assertSet('noticeKind', 'error');
    $right->assertSet('mode', 'list');
});

test('supplier options refresh without replacing edited fields or a vanished selection', function () {
    $this->db = prepareWorkspace($this);
    $c = workspaceCatalog()->call('newRecord')->set('form.codigo', 'DRAFT')->set('form.cod_prov', '2201');
    $this->db->table('public.proveedores')->insert(['nombre_proveedor' => 'Proveedor nuevo', 'id_nacionalidad' => 1, 'cuenta' => '2201']);
    $c->call('refreshRelated', 'proveedores')->assertSet('form.codigo', 'DRAFT')->assertSet('form.cod_prov', '2201');
    expect(collect($c->get('references.supplierAccounts'))->pluck('value')->all())->toContain('2201');
    $this->db->table('public.proveedores')->delete();
    $c->call('refreshRelated', 'proveedores')->assertSet('form.cod_prov', '2201')->set('form.descrip', 'Producto')->call('save')->assertHasErrors('form.cod_prov');
});

test('used accounts stay protected in workspace actions', function () {
    $this->db = prepareWorkspace($this);
    $id = $this->db->table('public.catalogo_contabilidad')->insertGetId(['cuenta' => '5101', 'descripcion' => 'En uso'], 'id_catalogo');
    $this->db->table('public.productos')->insert(['codigo' => 'P1', 'descrip' => 'Producto', 'c_ing' => '5101']);
    workspaceCatalog('cuentas')->call('editRecord', (string) $id)->set('form.cuenta', '5102')->call('save')->assertHasErrors('form.cuenta')
        ->call('askDelete', (string) $id)->call('deleteRecord')->assertHasErrors('form.catalog');
    expect($this->db->table('public.catalogo_contabilidad')->where('cuenta', '5101')->exists())->toBeTrue();
});

test('pagination stays local and a second form remains independent', function () {
    $this->db = prepareWorkspace($this);
    for ($i = 1; $i <= 25; $i++) {
        $this->db->table('public.catalogo_contabilidad')->insert(['cuenta' => (string) $i, 'descripcion' => 'Cuenta '.$i]);
    }
    $draft = workspaceCatalog('recibos', 'right')->call('newRecord')->set('form.nombre_recibo', 'Sin guardar');
    workspaceCatalog('cuentas')->call('setPage', 2)->assertSet('paginators.page', 2)->set('search', 'Cuenta 1')->assertSet('paginators.page', 1);
    $draft->assertSet('form.nombre_recibo', 'Sin guardar')->assertSet('mode', 'form');
});

test('revocation blocks only the affected component on its next action', function () {
    $this->db = prepareWorkspace($this);
    restrictWorkspaceAccess(['contaduria.productos.ver', 'contaduria.productos.crear', 'contaduria.cuentas.ver']);
    $product = workspaceCatalog()->call('newRecord')->set('form.codigo', 'NO-SAVE');
    $accounts = workspaceCatalog('cuentas', 'right');
    Role::where('code', 'workspace-tester')->first()->permissions()->sync(DB::table('permissions')->where('code', 'contaduria.cuentas.ver')->pluck('id')->all());
    $product->call('save')->assertSet('denied', true)->assertSee('Ya no tienes permiso')->assertDispatched('workspace-permission-lost');
    $accounts->call('refreshPanel')->assertSet('denied', false)->assertStatus(200);
    expect($this->db->table('public.productos')->count())->toBe(0);
});

test('package estimates refresh while quantities and fields stay intact and saves use current prices', function () {
    $this->db = prepareWorkspace($this);
    workspacePackages();
    $c = Livewire::test('workspace.packages', ['workspaceId' => 'workspace-test', 'panelId' => 'right', 'moduleSlug' => 'paquetes'])
        ->call('newRecord')->set('form.code', 'PACK')->set('form.name', 'Paquete')->call('addProduct', 1)->set('form.items.0.quantity', '3');
    $this->db->table('public.productos')->where('id_producto', 1)->update(['p_venta' => '4.75']);
    $c->call('refreshRelated', 'productos')->assertSet('form.items.0.quantity', '3')->assertSet('form.code', 'PACK')->assertViewHas('total', '14.250000')
        ->call('save')->assertHasNoErrors()->assertSet('mode', 'list');
    expect((string) $this->db->table('public.paquetes_productos')->value('p_venta'))->toBe('14.25');
});

test('packages retain missing products and require correction before saving', function () {
    $this->db = prepareWorkspace($this);
    workspacePackages();
    $c = Livewire::test('workspace.packages', ['workspaceId' => 'workspace-test', 'panelId' => 'right', 'moduleSlug' => 'paquetes'])->call('newRecord')->set('form.code', 'PACK')->set('form.name', 'Paquete')->call('addProduct', 1);
    $this->db->table('public.productos')->delete();
    $c->call('refreshRelated', 'productos')->assertSet('form.items.0.productId', 1)->assertSee('Producto no disponible')->call('save')->assertHasErrors('form.items.0.productId');
});

test('counter workspace retains optimistic checks environment and audit without accessing real sequences', function () {
    $this->db = prepareWorkspace($this);
    $fake = new class extends DteCounterService
    {
        public int $next = 40;

        public function current(string $type): int
        {
            return $this->next;
        }

        public function update(string $type, int $next, int $expected): void
        {
            if ($expected !== $this->next || $next < $expected) {
                throw ValidationException::withMessages(['next' => 'El contador cambió mientras editabas.']);
            }
            $this->next = $next;
        }
    };
    app()->instance(DteCounterService::class, $fake);
    Log::spy();
    $c = Livewire::test('workspace.counters', ['workspaceId' => 'workspace-test', 'panelId' => 'right', 'moduleSlug' => 'contadores'])->call('editCounter', '01');
    $c->set('form.next', '000000000000075')->call('save')->assertHasErrors('form.confirmed');
    $fake->next = 41;
    $c->set('form.confirmed', true)->call('save')->assertHasErrors('form.next')->assertSet('mode', 'form');
    $c->call('backToList')->call('editCounter', '01')->set('form.next', '000000000000075')->set('form.confirmed', true)->call('save')->assertHasNoErrors()->assertSet('mode', 'list');
    expect($fake->next)->toBe(75);
    Log::shouldHaveReceived('info')->withArgs(fn ($message, $data) => $message === 'Contador DTE actualizado.' && $data['previous_next'] === 41 && $data['next'] === '75')->once();
});
