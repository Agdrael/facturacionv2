<?php

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Libreria\CashRegisterService;
use App\Services\Libreria\CashSnapshotService;
use App\Services\Libreria\RequisitionService;
use App\Services\Libreria\SaleReversalService;
use App\Services\Libreria\SaleService;
use Database\Seeders\CashControlSeeder;
use Database\Seeders\RequisitionControlSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__.'/../Fixtures/DteDatabase.php';

uses(TestCase::class);

beforeEach(function () {
    $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false];
    config(['database.default' => 'sqlite', 'database.connections.sqlite' => $sqlite,
        'database.connections.dtesantacecilia' => $sqlite, 'database.connections.plataforma' => $sqlite,
        'services.factec.transmission_enabled' => false, 'services.factec.environment' => '00', 'employee-access.allowed_domain' => 'example.test', 'receipts.enabled' => false]);
    foreach (['sqlite', 'plataforma', 'dtesantacecilia'] as $connection) {
        DB::purge($connection);
    }
    Http::preventStrayRequests();
    $this->withoutVite();
    $this->travelTo(now('America/El_Salvador')->setDate(2026, 12, 8)->setTime(10, 30));
    prepareDteGeneration($this);
    (require database_path('migrations/2026_12_08_143236_create_requisition_tables.php'))->up();
    $this->seed(RequisitionControlSeeder::class);
    foreach (['dui', 'nit', 'registro_fiscal', 'direccion', 'departamento', 'distrito', 'municipio', 'email', 'telefono_1', 'telefono_2', 'actividad_economica'] as $column) {
        DB::statement('ALTER TABLE libreria.clientes ADD COLUMN '.$column.' TEXT');
    }
    $remote = DB::connection('dtesantacecilia');
    $remote->statement('CREATE TABLE public.departamentos (id INTEGER PRIMARY KEY, nombre TEXT)');
    $remote->statement('CREATE TABLE public.empleados (empleado_id TEXT PRIMARY KEY, codigo TEXT, nombre_completo TEXT, estado BOOLEAN, correo TEXT)');
    $remote->table('public.departamentos')->insert(['id' => 42, 'nombre' => 'Innovación y Tecnología']);
    $remote->table('public.empleados')->insert([
        ['empleado_id' => 'E-1', 'codigo' => '001', 'nombre_completo' => 'José Solís', 'estado' => true, 'correo' => auth()->user()->email],
        ['empleado_id' => 'E-2', 'codigo' => '002', 'nombre_completo' => 'María Gómez', 'estado' => false, 'correo' => null],
    ]);
});

function requisitionInput(): array
{
    $data = dteSalePayload();
    $data['document']['date'] = '2026-12-08';
    $data['total'] = '45.20';
    $data['internalObservation'] = 'Solo para contabilidad, no publicar';
    $data['items'][0] += ['lineKey' => (string) Str::uuid(), 'departmentId' => 42, 'requesterId' => 'E-1', 'authorizerId' => 'E-2', 'internalObservation' => 'Entrega en oficina privada'];

    return $data;
}

test('requisitions enforce fiscal constants and keep all internal data private with one sale', function () {
    $data = requisitionInput();
    $data['client'] = ['id' => 999, 'name' => 'Cliente manipulado'];
    $data['document']['type'] = '03';
    $data['document']['discount'] = 99;
    $response = $this->postJson(route('libreria.requisiciones.store'), $data)->assertCreated();
    $journal = DB::table('libreria.venta_dtes')->sole();
    $fiscal = json_decode($journal->documento, true);
    expect($fiscal['receptor']['nombre'])->toBe(RequisitionService::RECEIVER)
        ->and($fiscal['identificacion']['tipoDte'])->toBe('01')
        ->and($fiscal['resumen']['condicionOperacion'])->toBe(1)
        ->and((float) $fiscal['resumen']['totalPagar'])->toBe(45.2)
        ->and($fiscal['resumen']['observaciones'])->toBeNull()
        ->and($journal->documento)->not->toContain('oficina privada', 'contabilidad', 'Solís', 'departmentId', 'E-2')
        ->and(DB::table('libreria.clientes')->value('nombre'))->toBe('CLIENTES VARIOS')
        ->and(DB::table('libreria.requisicion_detalles')->value('requester_name'))->toBe('José Solís');
    $this->postJson(route('libreria.requisiciones.store'), $data)->assertCreated()->assertJsonPath('id', $response->json('id'));
    expect(DB::table('libreria.ventas')->count())->toBe(1)
        ->and(DB::table('libreria.requisiciones')->count())->toBe(1)
        ->and(DB::table('inv.inv_documentos')->count())->toBe(1)
        ->and(DB::connection('dtesantacecilia')->table('public.dte_json')->count())->toBe(1);
    $this->get($response->json('ticketUrl'))->assertOk()->assertHeader('content-type', 'application/pdf');
    $detail = $this->getJson(route('libreria.requisiciones.show', 1))->assertOk()->json();
    expect($detail['lines'][0]['observation'])->toBe('Entrega en oficina privada');
    $fiscalTicket = view('libreria.ticket', ['document' => $fiscal, 'journal' => $journal, 'payments' => json_decode($journal->pagos, true)])->render();
    expect($fiscalTicket)->not->toContain('José Solís', 'Entrega en oficina privada');
});

test('repeated product lines share stock and weighted inventory price but ordinary sales reject repeats', function () {
    DB::table('public.productos')->where('id_producto', 1)->update(['tipo_prec' => 'V']);
    $data = requisitionInput();
    $data['items'][0]['quantity'] = '2';
    $data['items'][0]['netPrice'] = '10';
    $data['items'][1] = [...$data['items'][0], 'quantity' => '1', 'netPrice' => '20', 'lineKey' => (string) Str::uuid()];
    $data['total'] = '36.16';
    $this->postJson(route('libreria.requisiciones.store'), $data)->assertCreated();
    expect(DB::table('libreria.venta_detalles')->count())->toBe(2)
        ->and(DB::table('libreria.requisicion_detalles')->count())->toBe(2)
        ->and((float) DB::table('inv.inv_documentos_det')->value('precio_unit'))->toBe(13.33333333);
    $ordinary = dteSalePayload();
    $ordinary['requestKey'] = (string) Str::uuid();
    $ordinary['document']['date'] = '2026-12-08';
    $ordinary['items'][] = $ordinary['items'][0];
    $this->postJson(route('libreria.ventas.quote'), $ordinary)->assertUnprocessable()->assertJsonValidationErrors('items');
    $data['requestKey'] = (string) Str::uuid();
    $data['items'][0]['quantity'] = '5';
    $data['items'][1]['quantity'] = '4';
    $this->postJson(route('libreria.requisiciones.quote'), $data)->assertUnprocessable();
    expect(DB::table('libreria.ventas')->count())->toBe(1);
});

test('discount is restricted to eligible products and line discounts and missing internal data are rejected', function () {
    DB::table('public.productos')->where('id_producto', 1)->update(['descuento' => false]);
    $data = requisitionInput();
    $this->postJson(route('libreria.requisiciones.quote'), $data)->assertOk()->assertJsonPath('total', '56.50');
    $data['items'][0]['discount'] = 1;
    $this->postJson(route('libreria.requisiciones.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('items.0.discount');
    $data['items'][0]['discount'] = 0;
    $data['items'][0]['authorizerId'] = 'unknown';
    $this->postJson(route('libreria.requisiciones.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('items.0');
    $data['items'][0]['authorizerId'] = '';
    $this->postJson(route('libreria.requisiciones.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('items.0.authorizerId');
    expect(DB::table('libreria.ventas')->count())->toBe(0);
});

test('department and employee lookups use the institutional connection and ignore accents', function () {
    $this->getJson(route('libreria.requisiciones.departments', ['q' => 'innovacion tecnologia']))->assertOk()->assertJsonPath('data.0.id', 42);
    $this->getJson(route('libreria.requisiciones.employees', ['q' => 'jose solis']))->assertOk()->assertJsonPath('data.0.id', 'E-1');
    $this->getJson(route('libreria.requisiciones.employees', ['q' => '002']))->assertOk()->assertJsonPath('data.0.id', 'E-2');
});

test('requisition copies and history are scoped to the current register and permissions remain revocable', function () {
    $this->postJson(route('libreria.requisiciones.store'), requisitionInput())->assertCreated();
    $user = User::factory()->create();
    grantTestRoles($user, ['libreria']);
    $this->actingAs($user);
    $user->setAttribute('puntoventa', 'P001');
    $this->getJson(route('libreria.requisiciones.history'))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson(route('libreria.requisiciones.show', 1))->assertNotFound();
    $this->get(route('libreria.requisiciones.ticket', 1))->assertNotFound();
    $user->setAttribute('puntoventa', 'P004');
    $this->getJson(route('libreria.requisiciones.history'))->assertOk()->assertJsonCount(1, 'data');
    $this->get(route('libreria.requisiciones.ticket', 1))->assertOk();
    $role = Role::query()->where('code', 'libreria')->sole();
    $role->permissions()->detach(Permission::query()->where('code', 'libreria.requisiciones.descargar')->value('id'));
    $this->seed(RequisitionControlSeeder::class);
    $this->get(route('libreria.requisiciones.ticket', 1))->assertForbidden();
    $accountant = User::factory()->create();
    grantTestRoles($accountant, ['contador', 'libreria']);
    $accountant->setAttribute('puntoventa', 'P001');
    $this->actingAs($accountant)->getJson(route('libreria.requisiciones.history'))->assertOk()->assertJsonCount(1, 'data');
    $this->get(route('libreria.requisiciones.ticket', 1))->assertOk();
});

test('closed registers and inventory failures leave no partial requisition', function () {
    (require database_path('migrations/2026_11_18_135412_create_cash_control_tables.php'))->up();
    $this->seed(CashControlSeeder::class);
    auth()->user()->setAttribute('puntoventa', 'P001');
    $this->postJson(route('libreria.requisiciones.store'), requisitionInput())->assertUnprocessable();
    expect(DB::table('libreria.requisiciones')->count())->toBe(0);
    app(CashRegisterService::class)->open(auth()->user());
    DB::table('inv.inv_cat_tipo_mov')->delete();
    $this->postJson(route('libreria.requisiciones.store'), requisitionInput())->assertUnprocessable();
    expect(DB::table('libreria.ventas')->count())->toBe(0)
        ->and(DB::table('libreria.requisiciones')->count())->toBe(0);
});

test('requisitions render the sales layout without academic imports or editable fiscal settings', function () {
    $remote = DB::connection('dtesantacecilia');
    foreach (['CAT-002' => ['01', '03'], 'CAT-012' => ['05']] as $table => $codes) {
        $remote->statement('CREATE TABLE public."'.$table.'" (codigo TEXT, valores TEXT)');
        foreach ($codes as $code) {
            $remote->table('public.'.$table)->insert(['codigo' => $code, 'valores' => 'Opción de prueba']);
        }
    }
    $remote->statement('ALTER TABLE public.municipios ADD COLUMN nombre TEXT');
    $response = $this->get(route('libreria.requisiciones.index'))->assertOk();
    $response->assertSee('Nueva requisición')->assertSee('Datos del producto')
        ->assertDontSee('Solicitudes Registro')->assertDontSee('Solicitudes CFP')
        ->assertDontSee('Matrícula / Colegiatura');

    $html = new DOMDocument;
    $html->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($html);
    $documents = $xpath->query('//select[@x-model="document.type"]');
    expect($documents->length)->toBe(2);
    foreach ($documents as $select) {
        expect($select->hasAttribute('disabled'))->toBeTrue();
    }
    $operation = $xpath->query('//select[@x-model="operation"]')->item(0);
    expect($operation)->not->toBeNull();
    expect($operation->hasAttribute('disabled'))->toBeFalse();
    foreach ($xpath->query('//input[@x-model="document.date"]') as $date) {
        expect($date->hasAttribute('readonly'))->toBeTrue();
    }
    expect($xpath->query('//aside[@aria-label="Resumen de requisición"]')->length)->toBe(1);

});

test('revoking transmission or module permissions blocks requisition helpers and issuing', function () {
    $user = User::factory()->create();
    grantTestRoles($user, ['libreria']);
    $user->setAttribute('puntoventa', 'P004');
    $this->actingAs($user);
    $role = Role::query()->where('code', 'libreria')->sole();
    $role->permissions()->detach(Permission::query()->where('code', 'libreria.ventas.transmitir')->value('id'));
    $this->postJson(route('libreria.requisiciones.store'), requisitionInput())->assertForbidden();
    $this->getJson(route('libreria.requisiciones.products'))->assertForbidden();
    $role->permissions()->detach(Permission::query()->where('code', 'libreria.requisiciones.ver')->value('id'));
    $this->getJson(route('libreria.requisiciones.history'))->assertForbidden();
    expect(DB::table('libreria.ventas')->count())->toBe(0);
});

test('automatic transmission failure preserves a single operation and its internal snapshots for recovery', function () {
    config(['services.factec.transmission_enabled' => true, 'services.factec.base_url' => 'https://factec.example.test',
        'services.factec.username' => 'test', 'services.factec.password' => 'test']);
    Http::fake(['https://factec.example.test/api/login/' => Http::response(['message' => 'No disponible'], 503)]);
    $data = requisitionInput();
    $this->postJson(route('libreria.requisiciones.store'), $data)->assertCreated()->assertJsonPath('transmissionState', 'PENDIENTE');
    Http::assertSentCount(1);
    DB::connection('dtesantacecilia')->table('public.empleados')->where('empleado_id', 'E-1')->update(['nombre_completo' => 'Nombre nuevo']);
    DB::connection('dtesantacecilia')->table('public.departamentos')->where('id', 42)->delete();
    $this->travel(1)->days();
    $this->postJson(route('libreria.requisiciones.store'), $data)->assertCreated()->assertJsonPath('id', 1);
    expect(DB::table('libreria.requisiciones')->count())->toBe(1)
        ->and(DB::table('libreria.requisicion_detalles')->value('requester_name'))->toBe('José Solís')
        ->and(DB::table('inv.inv_documentos')->count())->toBe(1);
    $data['items'][0]['internalObservation'] = 'Datos cambiados';
    $this->postJson(route('libreria.requisiciones.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('requestKey');
});

test('packages use requisition routes and expand into products requiring their own internal data', function () {
    DB::statement('CREATE TABLE public.paquetes_productos (id_paquete INTEGER PRIMARY KEY, codigo_paquete TEXT, nombre_paquete TEXT)');
    DB::statement('CREATE TABLE public.paquetes_desgloce (id INTEGER PRIMARY KEY, id_paquete INTEGER, producto_id INTEGER, cantidad NUMERIC)');
    DB::table('public.paquetes_productos')->insert(['id_paquete' => 1, 'codigo_paquete' => 'PK1', 'nombre_paquete' => 'Paquete de prueba']);
    DB::table('public.paquetes_desgloce')->insert(['id' => 1, 'id_paquete' => 1, 'producto_id' => 1, 'cantidad' => 2]);
    $list = $this->getJson(route('libreria.requisiciones.packages'))->assertOk();
    expect($list->json('data.0.detailUrl'))->toContain('/requisiciones/paquetes/1');
    $package = $this->getJson($list->json('data.0.detailUrl'))->assertOk()->json('products.0');
    $data = requisitionInput();
    $data['items'][0]['productId'] = $package['productId'];
    $data['items'][0]['quantity'] = (string) $package['quantity'];
    $data['total'] = '18.08';
    $this->postJson(route('libreria.requisiciones.store'), $data)->assertCreated();
    expect(DB::table('libreria.requisicion_detalles')->count())->toBe(1);
});

test('the requisition is counted once in the cash snapshot and invalidation preserves its historical information', function () {
    (require database_path('migrations/2026_11_18_135412_create_cash_control_tables.php'))->up();
    $this->seed(CashControlSeeder::class);
    auth()->user()->setAttribute('puntoventa', 'P001');
    $session = app(CashRegisterService::class)->open(auth()->user());
    $data = requisitionInput();
    $response = $this->postJson(route('libreria.requisiciones.store'), $data)->assertCreated();
    $this->postJson(route('libreria.requisiciones.store'), $data)->assertCreated();
    $session->cerrado_at = now();
    $snapshot = app(CashSnapshotService::class)->build($session);
    expect($snapshot['total'])->toBe('45.20')
        ->and($snapshot['collections'])->toBe('45.20')
        ->and(count($snapshot['sales']))->toBe(1)
        ->and(DB::table('libreria.ventas')->value('caja_sesion_id'))->toBe($session->id);
    DB::table('inv.inv_cat_doc_tipo')->insert(['doc_tipo' => 'AJP', 'activo' => true]);
    DB::table('inv.inv_cat_tipo_mov')->insert(['tipo_mov' => 'AJUSTE_POS', 'afecta_existencia' => true, 'afecta_cpp_global' => false]);
    DB::table('libreria.venta_invalidaciones')->insert(['venta_dte_id' => $response->json('id'), 'estado' => 'ACEPTADO_PRUEBA', 'codigo_generacion' => (string) Str::uuid(), 'sello_recepcion' => str_repeat('B', 40)]);
    $reversal = app(SaleReversalService::class);
    $reversal->apply($response->json('id'));
    $reversal->apply($response->json('id'));
    $this->getJson(route('libreria.requisiciones.history'))->assertOk()->assertJsonPath('data.0.status', 'Anulada')->assertJsonPath('data.0.canInvalidate', true);
    $row = app(RequisitionService::class)->authorized(auth()->user(), 1);
    $internal = app(RequisitionService::class)->detail($row);
    $journal = DB::table('libreria.venta_dtes')->sole();
    $journal->anulado = true;
    $journal->requisitionState = 'ANULADO';
    $html = view('libreria.ticket', ['document' => json_decode($journal->documento, true), 'payments' => json_decode($journal->pagos, true), 'journal' => $journal, 'requisition' => $internal])->render();
    expect($html)->toContain('DOCUMENTO ANULADO', 'José Solís', 'Entrega en oficina privada')
        ->and(DB::table('libreria.requisiciones')->count())->toBe(1)
        ->and(DB::table('inv.inv_documentos')->count())->toBe(2);
});

test('failure while saving internal lines rolls back the entire sale and allows a clean retry', function () {
    DB::statement("CREATE TRIGGER libreria.requisition_insert_failure BEFORE INSERT ON requisicion_detalles BEGIN SELECT RAISE(ABORT, 'Controlled test failure'); END");
    expect(fn () => app(SaleService::class)->generateRequisition(requisitionInput(), auth()->user()))
        ->toThrow(QueryException::class);
    foreach (['libreria.ventas', 'libreria.venta_detalles', 'libreria.venta_dtes', 'libreria.requisiciones', 'libreria.requisicion_detalles', 'inv.inv_documentos', 'public.historial_dte'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
    expect(DB::connection('dtesantacecilia')->table('public.dte_json')->count())->toBe(0);
    DB::statement('DROP TRIGGER libreria.requisition_insert_failure');
    $this->postJson(route('libreria.requisiciones.store'), requisitionInput())->assertCreated();
});

test('an ordinary fiscal credit sale after a requisition preserves its authorized credit customer discounts and fiscal observation', function () {
    $requisition = requisitionInput();
    $requisition['items'][0]['quantity'] = '1';
    $requisition['total'] = '9.04';
    $requisition['payments'][0]['amount'] = '9.04';
    $this->postJson(route('libreria.requisiciones.store'), $requisition)->assertCreated();
    DB::table('public.catalogo_contabilidad')->insert(['cuenta' => '110201010101']);
    DB::table('libreria.clientes')->insert(['id' => 2, 'nombre' => 'Empresa receptora', 'credito' => true, 'cuenta_contable' => '110201010101']);
    $input = dteSalePayload();
    $input['requestKey'] = (string) Str::uuid();
    $input['document'] = [...$input['document'], 'date' => '2026-12-08', 'type' => '03', 'discount' => 5];
    $input['client'] = [...$input['client'], 'id' => 2, 'name' => 'Empresa receptora', 'documentType' => '36', 'document' => '0614-000000-000-0',
        'nrc' => '1234567', 'activity' => '12345', 'department' => '05', 'municipality' => '01', 'district' => '96', 'address' => 'Dirección de prueba'];
    $input['items'][0]['quantity'] = '2';
    $input['items'][0]['discount'] = 10;
    $input['operation'] = '2';
    $input['installments'] = 3;
    $input['term'] = '01';
    $input['payments'] = [['method' => '02', 'amount' => '5']];
    $input['total'] = '19.32';
    $input['observation'] = 'Observación fiscal de venta';

    $response = $this->postJson(route('libreria.ventas.store'), $input)->assertCreated();

    $journal = DB::table('libreria.venta_dtes')->where('id', $response->json('id'))->sole();
    $document = json_decode($journal->documento, true);
    $this->assertDatabaseHas('libreria.ventas', ['id' => $journal->venta_id, 'cliente_id' => 2, 'tipo_documento' => '03', 'operacion' => '2', 'pagos' => 3, 'total' => '19.32']);
    $this->assertDatabaseHas('libreria.venta_detalles', ['venta_id' => $journal->venta_id, 'cuenta_cargo' => '110201010101', 'porcentaje_descuento' => 10]);
    expect($document['identificacion']['tipoDte'])->toBe('03');
    expect($document['receptor']['nombre'])->toBe('Empresa receptora');
    expect($document['resumen']['condicionOperacion'])->toBe(2);
    expect($document['resumen']['porcentajeDescuento'])->toBe(5.0);
    expect($document['resumen']['observaciones'])->toBe($input['observation']);
    expect(DB::table('libreria.requisiciones')->count())->toBe(1);
    Http::assertNothingSent();
});

test('credit requisitions retain terms initial payments CXC accounts and a unique invoice on retries', function (string $initial) {
    DB::table('public.catalogo_contabilidad')->insert(['cuenta' => '110204010122']);
    DB::table('libreria.clientes')->where('id', 1)->update(['credito' => false, 'cuenta_contable' => null]);
    $data = requisitionInput();
    $data['operation'] = '2';
    $data['installments'] = 3;
    $data['term'] = '01';
    $data['payments'] = [['method' => '02', 'amount' => $initial]];
    $this->postJson(route('libreria.requisiciones.quote'), $data)->assertOk()->assertJsonPath('total', '45.20');

    $response = $this->postJson(route('libreria.requisiciones.store'), $data)->assertCreated();

    $journal = DB::table('libreria.venta_dtes')->where('id', $response->json('id'))->sole();
    $document = json_decode($journal->documento, true);
    $this->assertDatabaseHas('libreria.ventas', ['id' => $journal->venta_id, 'tipo_documento' => '01', 'operacion' => '2', 'pagos' => 3, 'plazos' => '01']);
    $this->assertDatabaseHas('libreria.venta_detalles', ['venta_id' => $journal->venta_id, 'cuenta_cargo' => '110204010122']);
    $this->assertDatabaseHas('libreria.clientes', ['id' => 1, 'nombre' => 'CLIENTES VARIOS', 'credito' => false, 'cuenta_contable' => null]);
    expect($document['resumen']['condicionOperacion'])->toBe(2);
    expect($document['receptor']['nombre'])->toBe(RequisitionService::RECEIVER);
    expect($document['resumen']['observaciones'])->toBeNull();
    expect(json_decode($journal->pagos, true))->toMatchArray(['paid' => $initial, 'change' => '0']);
    $this->postJson(route('libreria.requisiciones.store'), $data)->assertCreated()->assertJsonPath('id', $response->json('id'));
    $changed = $data;
    $changed['installments'] = 4;
    $this->postJson(route('libreria.requisiciones.store'), $changed)->assertUnprocessable()->assertJsonValidationErrors('requestKey');
    $changed['operation'] = '1';
    $this->postJson(route('libreria.requisiciones.store'), $changed)->assertUnprocessable()->assertJsonValidationErrors('requestKey');
    DB::connection('dtesantacecilia')->table('public.CAT-018')->insert(['codigo' => '02', 'valores' => 'Meses']);
    $changed = [...$data, 'term' => '02'];
    $this->postJson(route('libreria.requisiciones.store'), $changed)->assertUnprocessable()->assertJsonValidationErrors('requestKey');
    expect(DB::table('libreria.requisiciones')->count())->toBe(1);
    expect(DB::table('libreria.ventas')->count())->toBe(1);
    expect(DB::table('inv.inv_documentos')->count())->toBe(1);
    Http::assertNothingSent();
})->with(['without initial payment' => ['0'], 'with an initial payment' => ['10']]);

test('credit requisitions explain a missing default CXC account regardless of the default customers credit flag', function (bool $authorized) {
    DB::table('libreria.clientes')->where('id', 1)->update(['credito' => $authorized, 'cuenta_contable' => null]);
    $data = requisitionInput();
    $data['operation'] = '2';
    $data['installments'] = 3;
    $data['term'] = '01';

    $this->postJson(route('libreria.requisiciones.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('operation')
        ->assertJsonPath('errors.operation.0', 'No existe la cuenta CXC 110204010122 en el catálogo contable. Configúrala antes de emitir una requisición al crédito.');

    expect(DB::table('libreria.ventas')->count())->toBe(0);
    expect(DB::table('libreria.requisiciones')->count())->toBe(0);
    expect(DB::table('libreria.venta_dtes')->count())->toBe(0);
    Http::assertNothingSent();
})->with(['without customer credit' => [false], 'with customer credit' => [true]]);

test('requisitions validate credit terms and reject unsupported operations before storing', function () {
    $data = requisitionInput();
    $data['operation'] = '2';
    unset($data['installments'], $data['term']);
    $this->postJson(route('libreria.requisiciones.store'), $data)->assertUnprocessable()->assertJsonValidationErrors(['installments', 'term']);
    $data['installments'] = 2;
    $data['term'] = '99';
    $this->postJson(route('libreria.requisiciones.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('term');
    $data['operation'] = '3';
    $data['term'] = '01';
    $this->postJson(route('libreria.requisiciones.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('operation');
    expect(DB::table('libreria.ventas')->count())->toBe(0);
});

test('the requisition default CXC account does not replace normal customers accounts or bypass the ordinary sales restriction', function () {
    DB::table('public.catalogo_contabilidad')->insert([['cuenta' => '110204010122'], ['cuenta' => '110201010101']]);
    DB::table('libreria.clientes')->insert(['id' => 2, 'nombre' => 'Cliente con crédito', 'credito' => true, 'cuenta_contable' => '110201010101']);
    $data = dteSalePayload();
    $data['document']['date'] = '2026-12-08';
    $data['client'] = [...$data['client'], 'id' => 2, 'name' => 'Cliente con crédito'];
    $data['operation'] = '2';
    $data['installments'] = 2;
    $data['term'] = '01';
    $data['payments'] = [['method' => '01', 'amount' => '0']];

    $response = $this->postJson(route('libreria.ventas.store'), $data)->assertCreated();

    $saleId = DB::table('libreria.venta_dtes')->where('id', $response->json('id'))->value('venta_id');
    $this->assertDatabaseHas('libreria.venta_detalles', ['venta_id' => $saleId, 'cuenta_cargo' => '110201010101']);
    DB::table('libreria.clientes')->where('id', 2)->update(['credito' => false]);
    $data['requestKey'] = (string) Str::uuid();
    $this->postJson(route('libreria.ventas.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('operation');
    DB::table('libreria.clientes')->where('id', 2)->update(['credito' => true]);
    DB::table('libreria.clientes')->where('id', 2)->update(['cuenta_contable' => '110204010122']);
    $data['requestKey'] = (string) Str::uuid();
    $this->postJson(route('libreria.ventas.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('operation');
    expect(DB::table('libreria.ventas')->count())->toBe(1);
    expect(DB::table('libreria.requisiciones')->count())->toBe(0);
    Http::assertNothingSent();
});
