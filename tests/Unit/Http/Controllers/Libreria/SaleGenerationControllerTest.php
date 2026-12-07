<?php

use App\Http\Middleware\ResolvePuntoVentaById;
use App\Models\User;
use App\Services\Libreria\AcademicPaymentService;
use App\Services\Libreria\SaleTicketService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;

require_once __DIR__.'/../../../../Fixtures/DteDatabase.php';

uses(TestCase::class);

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
        'database.connections.dtesantacecilia' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'services.factec.transmission_enabled' => false, 'receipts.enabled' => false]);
    Http::preventStrayRequests();
    DB::purge('sqlite');
    DB::purge('dtesantacecilia');
    $this->withoutVite();
    $this->travelTo(now('America/El_Salvador')->setDate(2026, 11, 11)->setTime(10, 30));
});

test('guests cannot generate download or retry a DTE', function () {
    $this->postJson(route('libreria.ventas.store'), dteSalePayload())->assertUnauthorized();
    $this->postJson(route('libreria.ventas.retry', 1))->assertUnauthorized();
    $this->getJson(route('libreria.ventas.download', 1))->assertUnauthorized();
});

function historyInvoice(string $register, string $number, int $operator = 7): void
{
    $sale = DB::table('libreria.ventas')->insertGetId(['cliente_id' => 1, 'caja' => $register, 'total' => '10.25', 'estado' => 'ACTIVO']);
    DB::table('libreria.venta_dtes')->insert(['venta_id' => $sale, 'user_id' => $operator, 'numero_control' => $number,
        'cliente' => json_encode(['name' => 'Cliente '.$number]), 'created_at' => now(), 'guardado_externo_at' => now(), 'transmision_estado' => 'ACEPTADO_PRUEBA']);
}

test('P001 and P002 sales history uses the server IP before limiting rows and ignores a forged register', function (string $register) {
    prepareDteGeneration($this);
    $operator = User::factory()->make(['id' => 8, 'name' => 'Operador de caja']);
    grantTestRoles($operator, ['libreria']);
    $this->actingAs($operator)->withMiddleware(ResolvePuntoVentaById::class);
    config(['puntoventa' => ['198.51.100.20' => $register]]);
    DB::table('public.users')->insert(['id' => 8, 'name' => $operator->name]);
    historyInvoice($register, 'PROPIA', 8);
    historyInvoice($register, 'OTRO-OPERADOR');
    $other = $register === 'P001' ? 'P002' : 'P001';
    for ($i = 0; $i < 51; $i++) {
        historyInvoice($other, 'OTRA-CAJA-'.$i);
    }
    historyInvoice('P004', 'SIN-CONTROL');

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])->getJson(route('libreria.ventas.history').'?register='.$other.'&caja='.$other)
        ->assertOk()->assertJsonPath('register', $register)->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', 'OTRO-OPERADOR')->assertJsonPath('data.0.register', $register)->assertJsonPath('data.0.canPrint', false)
        ->assertJsonPath('data.1.id', 'PROPIA')->assertJsonPath('data.1.canPrint', true)->assertJsonPath('data.1.canInvalidate', false);
    Http::assertNothingSent();
})->with(['P001', 'P002']);

test('admin and accounting retain global sales history and foreign invoice invalidation', function (array $roles) {
    prepareDteGeneration($this);
    $operator = User::factory()->make(['id' => 8, 'name' => 'Consulta global']);
    grantTestRoles($operator, $roles);
    $this->actingAs($operator)->withMiddleware(ResolvePuntoVentaById::class);
    config(['puntoventa' => ['198.51.100.20' => 'P001']]);
    DB::table('public.users')->insert(['id' => 8, 'name' => $operator->name]);
    historyInvoice('P001', 'CAJA-1', 8);
    historyInvoice('P002', 'CAJA-2');
    historyInvoice('P004', 'CAJA-4', 8);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])->getJson(route('libreria.ventas.history'))
        ->assertOk()->assertJsonPath('register', null)->assertJsonCount(3, 'data')
        ->assertJsonPath('data.1.register', 'P002')->assertJsonPath('data.1.canPrint', true)
        ->assertJsonPath('data.1.canInvalidate', true)->assertJsonPath('data.1.canManage', false);
    Http::assertNothingSent();
})->with(['admin' => [['admin']], 'contador' => [['contador']], 'multiple roles' => [['libreria', 'contador']]]);

test('issuing a sale automatically transmits once and returns its seal without another operator action', function () {
    prepareDteGeneration($this);
    config(['services.factec.transmission_enabled' => true, 'services.factec.environment' => '00',
        'services.factec.base_url' => 'https://factec.example.test', 'services.factec.username' => 'test-user', 'services.factec.password' => 'test-password']);
    Http::fake(['https://factec.example.test/api/login/' => Http::response(['token' => 'fake-token']),
        'https://factec.example.test/api/hacienda/' => fn ($request) => Http::response(['status' => 'OK', 'body' => ['estado' => 'PROCESADO',
            'codigoGeneracion' => $request['codigo_generacion'], 'ambiente' => '00', 'selloRecibido' => 'AUTO-SEAL']])]);

    $result = $this->postJson(route('libreria.ventas.store'), dteSalePayload())->assertCreated()
        ->assertJsonPath('transmissionState', 'ACEPTADO_PRUEBA')->assertJsonPath('seal', 'AUTO-SEAL');
    $this->postJson(route('libreria.ventas.store'), dteSalePayload())->assertCreated()->assertJsonPath('uuid', $result->json('uuid'));

    Http::assertSentCount(2);
    $this->assertDatabaseCount('libreria.ventas', 1);
    $this->assertDatabaseCount('inv.inv_documentos', 1);
    $this->assertDatabaseHas('libreria.venta_dtes', ['id' => $result->json('id'), 'transmision_estado' => 'ACEPTADO_PRUEBA', 'sello_recepcion' => 'AUTO-SEAL']);
});

test('an uncertain automatic transmission preserves the sale and does not resend a repeated generation request', function () {
    prepareDteGeneration($this);
    config(['services.factec.transmission_enabled' => true, 'services.factec.environment' => '00',
        'services.factec.base_url' => 'https://factec.example.test', 'services.factec.username' => 'test-user', 'services.factec.password' => 'test-password']);
    Http::fake(['https://factec.example.test/api/login/' => Http::response(['token' => 'fake-token']),
        'https://factec.example.test/api/hacienda/' => Http::failedConnection()]);

    $this->postJson(route('libreria.ventas.store'), dteSalePayload())->assertCreated()
        ->assertJsonPath('saved', true)->assertJsonPath('transmissionState', 'REVISION')->assertJsonPath('seal', null);
    $this->postJson(route('libreria.ventas.store'), dteSalePayload())->assertCreated()->assertJsonPath('transmissionState', 'REVISION');

    Http::assertSentCount(2);
    $this->assertDatabaseCount('libreria.ventas', 1);
    $this->assertDatabaseCount('inv.inv_documentos', 1);
});

test('issuing without transmission permission is forbidden before registering a sale', function () {
    prepareDteGeneration($this);
    Gate::define('libreria.ventas.transmitir', fn (): bool => false);

    $this->postJson(route('libreria.ventas.store'), dteSalePayload())->assertForbidden();

    $this->assertDatabaseCount('libreria.ventas', 0);
    $this->assertDatabaseCount('inv.inv_documentos', 0);
    Http::assertNothingSent();
});

test('generated invoices provide a private printable PDF ticket with the original Hacienda consultation data', function () {
    prepareDteGeneration($this);
    $result = $this->postJson(route('libreria.ventas.store'), dteSalePayload())->assertCreated();
    $ticket = $this->get($result->json('ticketUrl'))->assertOk()->assertHeader('content-type', 'application/pdf');
    expect($ticket->getContent())->toStartWith('%PDF-');
    $row = DB::table('libreria.venta_dtes')->first();
    $document = json_decode($row->documento, true);
    $header = view('libreria.ticket', ['document' => $document, 'journal' => $row, 'payments' => json_decode($row->pagos, true)])->fragment('header');
    expect($header)->toContain('N.º DTE:', $document['identificacion']['numeroControl'], 'Fecha de emisión:', '11/11/2026');
    $url = app(SaleTicketService::class)->consultationUrl($document);
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    expect($query)->toBe(['ambiente' => $document['identificacion']['ambiente'], 'codGen' => $result->json('uuid'), 'fechaEmi' => '2026-11-11']);
    $code = <<<'PHP'
define('K_PATH_CACHE', getcwd().'/artisan/');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo $app->make(App\Services\Libreria\SaleTicketService::class)->render(json_decode(stream_get_contents(STDIN)));
PHP;
    $process = new Process([PHP_BINARY, '-r', $code], base_path(), null, json_encode($row, JSON_THROW_ON_ERROR));
    $process->mustRun();
    expect($process->getOutput())->toStartWith('%PDF-')->not->toContain('/Subtype /Image');
    $this->actingAs(User::factory()->make(['id' => 8]));
    grantTestRoles(auth()->user(), ['libreria']);
    $this->get($result->json('ticketUrl'))->assertForbidden();
    $this->getJson(route('libreria.ventas.history'))->assertOk()->assertJsonPath('data.0.canPrint', false);
    foreach (['admin', 'contador'] as $role) {
        grantTestRoles(auth()->user(), [$role]);
        $this->getJson(route('libreria.ventas.history'))->assertOk()->assertJsonPath('data.0.canPrint', true)
            ->assertJsonPath('data.0.canManage', false)->assertJsonPath('data.0.canDownload', false);
        $this->get($result->json('ticketUrl'))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get(route('libreria.ventas.download', $result->json('id')))->assertForbidden();
    }
});

test('a generation writes one sale and separates consigned and own stock in one inventory document', function () {
    prepareDteGeneration($this);
    $result = $this->postJson(route('libreria.ventas.store'), dteSalePayload())->assertCreated()->assertJsonPath('saved', true)->assertJsonPath('status', 'GENERADO');
    $this->assertDatabaseHas('libreria.ventas', ['total' => 56.5, 'estado' => 'GENERADO', 'caja' => 'P004']);
    $this->assertDatabaseHas('libreria.venta_detalles', ['valor_unitario' => 10, 'cantidad' => 5]);
    $this->assertDatabaseCount('inv.inv_documentos', 1);
    $this->assertDatabaseHas('inv.inv_documentos_det', ['propiedad' => 'CONSIGNADO', 'cantidad' => 3, 'tipo_mov' => 'VENTA']);
    $this->assertDatabaseHas('inv.inv_documentos_det', ['propiedad' => 'PROPIO', 'cantidad' => 2, 'tipo_mov' => 'VENTA']);
    expect(DB::connection('dtesantacecilia')->table('public.dte_json')->count())->toBe(1);
    $document = json_decode(DB::connection('dtesantacecilia')->table('public.dte_json')->value('resultado'), true);
    expect($document['identificacion']['version'])->toBe(2)
        ->and($document['resumen']['pagos'][0]['montoPago'])->toBe(56.5)
        ->and($document)->not->toHaveKey('extension');
    $this->get($result->json('downloadUrl'))->assertOk()->assertHeader('content-type', 'application/json; charset=utf-8');
    $this->getJson(route('libreria.ventas.history'))->assertOk()->assertJsonPath('data.0.client', 'Cliente de la factura');
});

test('repeating a successful request returns the same DTE without another sale or inventory output', function () {
    prepareDteGeneration($this);
    $first = $this->postJson(route('libreria.ventas.store'), dteSalePayload())->assertCreated();
    $this->postJson(route('libreria.ventas.store'), dteSalePayload())->assertCreated()->assertJsonPath('uuid', $first->json('uuid'));
    $this->assertDatabaseCount('libreria.ventas', 1);
    $this->assertDatabaseCount('inv.inv_documentos_det', 2);
    expect(DB::connection('dtesantacecilia')->table('public.dte_json')->count())->toBe(1);
});

test('a changed payload cannot reuse a saved generation key', function () {
    prepareDteGeneration($this);
    $this->postJson(route('libreria.ventas.store'), dteSalePayload())->assertCreated();
    $input = dteSalePayload();
    $input['client']['name'] = 'Otro receptor';
    $this->postJson(route('libreria.ventas.store'), $input)->assertUnprocessable()->assertJsonValidationErrors('requestKey');
    $this->assertDatabaseCount('libreria.ventas', 1);
});

test('a remote failure leaves a recoverable copy and retry does not sell the products again', function () {
    prepareDteGeneration($this);
    $remote = DB::connection('dtesantacecilia');
    $remote->statement("CREATE TRIGGER public.fail_remote BEFORE INSERT ON dte_json BEGIN SELECT RAISE(ABORT,'Unavailable'); END");
    $result = $this->postJson(route('libreria.ventas.store'), dteSalePayload())->assertAccepted()->assertJsonPath('saved', false);
    $this->assertDatabaseCount('libreria.venta_dtes', 1);
    $remote->statement('DROP TRIGGER public.fail_remote');
    $this->postJson($result->json('retryUrl'))->assertCreated()->assertJsonPath('saved', true);
    $this->postJson($result->json('retryUrl'))->assertCreated();
    $this->assertDatabaseCount('libreria.ventas', 1);
    $this->assertDatabaseCount('inv.inv_documentos_det', 2);
    expect($remote->table('public.dte_json')->count())->toBe(1);
});

test('a local inventory failure rolls back the sale details and the DTE before touching the other connection', function () {
    prepareDteGeneration($this);
    DB::statement("CREATE TRIGGER inv.fail_detail BEFORE INSERT ON inv_documentos_det BEGIN SELECT RAISE(ABORT,'Unavailable'); END");
    $this->postJson(route('libreria.ventas.store'), dteSalePayload())->assertInternalServerError();
    $this->assertDatabaseCount('libreria.ventas', 0);
    $this->assertDatabaseCount('libreria.venta_detalles', 0);
    $this->assertDatabaseCount('libreria.venta_dtes', 0);
    expect(DB::connection('dtesantacecilia')->table('public.dte_json')->count())->toBe(0);
});

test('the server rejects insufficient inventory invalid totals and unsupported discounts before saving', function (string $field, mixed $value, string $error) {
    prepareDteGeneration($this);
    $input = dteSalePayload();
    data_set($input, $field, $value);
    if ($error === 'discount') {
        DB::table('public.productos')->update(['descuento' => false]);
        $error = 'items.0';
    }
    $this->postJson(route('libreria.ventas.store'), $input)->assertUnprocessable()->assertJsonValidationErrors($error);
    $this->assertDatabaseCount('libreria.ventas', 0);
})->with(['stock' => ['items.0.quantity', '9', 'items'], 'total' => ['total', '1', 'total'], 'discount' => ['items.0.discount', 5, 'discount'], 'payment' => ['payments.0.amount', '1', 'payments'], 'noncash change' => ['payments.0.method', '02', 'payments'], 'credit' => ['operation', '2', 'operation']]);

test('preparation recalculates fixed prices without creating a sale or consuming a control number', function () {
    prepareDteGeneration($this);
    $this->postJson(route('libreria.ventas.quote'), dteSalePayload())->assertOk()->assertJsonPath('total', '56.50');
    $this->assertDatabaseCount('libreria.ventas', 0);
    $this->assertDatabaseCount('public.historial_dte', 0);
});

test('credit invoices require a NIT fiscal registration economic activity and complete geography', function () {
    prepareDteGeneration($this);
    $input = dteSalePayload();
    $input['document']['type'] = '03';
    $this->postJson(route('libreria.ventas.store'), $input)->assertUnprocessable()->assertJsonValidationErrors('client');
    $this->assertDatabaseCount('libreria.ventas', 0);
});

test('credit fiscal rejects the default client despite edited billing details', function (string $route, ?int $clientId) {
    prepareDteGeneration($this);
    $input = dteSalePayload();
    $input['document']['type'] = '03';
    $input['client'] = ['id' => $clientId, 'name' => 'Empresa con datos editados', 'documentType' => '36', 'document' => '0614-000000-000-0',
        'nrc' => '1234567', 'activity' => '12345', 'department' => '05', 'municipality' => '01', 'district' => '96', 'address' => 'Dirección del receptor'];

    $this->postJson(route($route), $input)->assertUnprocessable()->assertJsonValidationErrors('client.id');

    $this->assertDatabaseCount('libreria.ventas', 0);
    $this->assertDatabaseCount('libreria.venta_dtes', 0);
    $this->assertDatabaseCount('inv.inv_documentos', 0);
    $this->assertDatabaseCount('public.historial_dte', 0);
})->with([
    'quote with default ID' => ['libreria.ventas.quote', 1],
    'generation with default ID' => ['libreria.ventas.store', 1],
    'generation with fallback client' => ['libreria.ventas.store', null],
]);

test('another operator cannot download or retry a saved DTE', function () {
    prepareDteGeneration($this);
    $result = $this->postJson(route('libreria.ventas.store'), dteSalePayload())->assertCreated();
    $this->actingAs(User::factory()->make(['id' => 8]));
    grantTestRoles(auth()->user(), ['libreria']);
    $this->get($result->json('downloadUrl'))->assertForbidden();
    $this->postJson($result->json('retryUrl'))->assertForbidden();
});

test('credit fiscal generation uses version four with net prices and the IVA summary', function () {
    prepareDteGeneration($this);
    DB::table('libreria.clientes')->insert(['id' => 2, 'nombre' => 'Empresa receptora', 'credito' => false]);
    $input = dteSalePayload();
    $input['document']['type'] = '03';
    $input['client'] = [...$input['client'], 'id' => 2, 'name' => 'Empresa receptora', 'documentType' => '36', 'document' => '0614-000000-000-0', 'nrc' => '1234567', 'activity' => '12345', 'department' => '05', 'municipality' => '01', 'district' => '96', 'address' => 'Dirección de prueba'];
    $this->postJson(route('libreria.ventas.store'), $input)->assertCreated();
    $this->assertDatabaseHas('libreria.ventas', ['cliente_id' => 2, 'tipo_documento' => '03']);
    $json = json_decode(DB::connection('dtesantacecilia')->table('public.dte_json')->value('resultado'), true);
    expect($json['identificacion']['version'])->toBe(4)->and($json['cuerpoDocumento'][0]['precioUni'])->toBe(10.0)
        ->and($json['resumen']['totalGravada'])->toBe(50.0)->and($json['resumen']['tributos'][0]['valor'])->toBe(6.5);
});

test('variable prices and sequential discounts are recalculated on the server', function () {
    prepareDteGeneration($this);
    DB::table('public.productos')->update(['tipo_prec' => 'V']);
    $input = dteSalePayload();
    $input['items'][0]['netPrice'] = '20';
    $input['items'][0]['discount'] = 10;
    $input['document']['discount'] = 5;
    $this->postJson(route('libreria.ventas.quote'), $input)->assertOk()->assertJsonPath('total', '96.61');
    $input['total'] = '96.61';
    $input['payments'][0]['amount'] = '100';
    $this->postJson(route('libreria.ventas.store'), $input)->assertCreated();
    $this->assertDatabaseHas('libreria.venta_detalles', ['valor_unitario' => 20, 'valor_descuento' => 14.5]);
    $this->assertDatabaseHas('public.productos', ['p_venta' => 10]);
});

test('a next year sale uses the academic enrollment and settles only the selected years balance and refuses a forged period', function () {
    prepareDteGeneration($this);
    prepareAcademicGeneration();
    $this->travelTo(now('America/El_Salvador')->setDate(2026, 12, 2)->setTime(10, 0));
    config(['services.factec.environment' => '01']);
    $platform = DB::connection('plataforma');
    $platform->table('academico.matriculas')->insert(['student_id' => 101, 'anio' => 2027, 'grado_id' => 1, 'seccion' => 'B']);
    $platform->table('saldo_pagos')->insert(['id_saldo' => 201, 'student_id' => 101, 'syear' => 2026, 'mes' => 2, 'cuota' => 70, 'pago' => 0, 'saldo' => 70]);
    $input = dteSalePayload();
    $input['document']['date'] = '2026-12-02';
    $input['items'] = [['productId' => 2, 'quantity' => '1', 'tuition' => ['studentId' => '101', 'balanceId' => '201',
        'fundingType' => 'normal', 'responsibleType' => 'clientes_varios', 'schoolYear' => 2027]]];
    $input['total'] = '70.00';
    $input['payments'][0]['amount'] = '70.00';
    $this->postJson(route('libreria.ventas.store'), $input)->assertUnprocessable()->assertJsonValidationErrors('year');
    $input['items'][0]['tuition']['schoolYear'] = 2025;
    $this->postJson(route('libreria.ventas.store'), $input)->assertUnprocessable()->assertJsonValidationErrors('items.0');
    $this->assertDatabaseCount('libreria.ventas', 0);
    $input['items'][0]['tuition']['schoolYear'] = 2026;

    $result = $this->postJson(route('libreria.ventas.store'), $input)->assertCreated();

    $this->assertDatabaseHas('libreria.venta_cuotas', ['saldo_id' => 201, 'anio' => 2026, 'mes' => 2, 'monto' => 70]);
    $journal = DB::table('libreria.venta_dtes')->where('id', $result->json('id'))->first();
    $this->assertDatabaseHas('libreria.venta_detalles', ['venta_id' => $journal->venta_id, 'cuenta_abono' => '210601020201']);
    expect(json_decode($journal->documento, true)['cuerpoDocumento'][0]['descripcion'])->toContain('Año escolar 2027');
    DB::table('libreria.venta_dtes')->where('id', $journal->id)->update(['transmision_estado' => 'ACEPTADO', 'sello_recepcion' => 'SEAL']);
    $journal = DB::table('libreria.venta_dtes')->where('id', $journal->id)->first();
    app(AcademicPaymentService::class)->apply($journal);
    app(AcademicPaymentService::class)->apply($journal);
    $this->assertDatabaseHas('saldo_pagos', ['id_saldo' => 201, 'syear' => 2026, 'saldo' => 0, 'pago' => 70], 'plataforma');
    $this->assertDatabaseHas('saldo_pagos', ['id_saldo' => 101, 'syear' => 2025, 'saldo' => 50, 'pago' => 0], 'plataforma');
    $this->assertDatabaseHas('detalle_pagos', ['student_id' => 101, 'syear' => 2026, 'mes_pagado' => 2, 'monto' => 70], 'plataforma');
    $this->assertDatabaseCount('detalle_pagos', 1, 'plataforma');
    Http::assertNothingSent();
});

test('one DTE keeps monthly income and next year deferred tuition in separate accounts for the same product', function () {
    prepareDteGeneration($this);
    prepareAcademicGeneration();
    $platform = DB::connection('plataforma');
    $platform->table('academico.matriculas')->insert(['student_id' => 101, 'anio' => 2027, 'grado_id' => 1]);
    $platform->table('saldo_pagos')->insert(['id_saldo' => 201, 'student_id' => 101, 'syear' => 2026, 'mes' => 2, 'cuota' => 70, 'pago' => 0, 'saldo' => 70]);
    $input = dteSalePayload();
    $input['items'] = [];
    foreach ([[101, 2025], [201, 2026]] as [$balanceId, $year]) {
        $input['items'][] = ['productId' => 2, 'quantity' => '1', 'tuition' => ['studentId' => '101', 'balanceId' => (string) $balanceId,
            'fundingType' => 'normal', 'responsibleType' => 'clientes_varios', 'schoolYear' => $year]];
    }
    $input['total'] = '120.00';
    $input['payments'][0]['amount'] = '120.00';

    $this->postJson(route('libreria.ventas.store'), $input)->assertCreated();

    $this->assertDatabaseHas('libreria.venta_detalles', ['producto_id' => 2, 'valor_unitario' => 50, 'cuenta_abono' => '5101']);
    $this->assertDatabaseHas('libreria.venta_detalles', ['producto_id' => 2, 'valor_unitario' => 70, 'cuenta_abono' => '210601020201']);
    $this->assertDatabaseHas('public.productos', ['id_producto' => 2, 'c_ing' => '5101']);
    Http::assertNothingSent();
});

test('different students and funding types share one DTE using authoritative balances and source references', function () {
    prepareDteGeneration($this);
    prepareAcademicGeneration();
    $input = dteSalePayload();
    $input['items'] = [];
    $input['client']['id'] = null;
    foreach ([['101', 'normal', 'clientes_varios'], ['102', 'beca', 'beca']] as [$student,$funding,$responsible]) {
        $input['items'][] = ['productId' => 2, 'quantity' => '1', 'netPrice' => '0.01', 'tuition' => ['studentId' => $student, 'balanceId' => $student, 'fundingType' => $funding, 'responsibleType' => $responsible]];
    }
    $input['total'] = '75.00';
    $input['payments'][0]['amount'] = '75';
    $this->postJson(route('libreria.ventas.store'), $input)->assertCreated();
    $this->assertDatabaseHas('libreria.venta_detalles', ['carnet_estudiante' => '101', 'valor_unitario' => 50]);
    $this->assertDatabaseHas('libreria.venta_detalles', ['carnet_estudiante' => '102', 'valor_unitario' => 25]);
    $this->assertDatabaseCount('libreria.venta_cuotas', 2);
    $this->assertDatabaseCount('inv.inv_documentos', 0);
    $this->assertDatabaseHas('saldo_pagos', ['id_saldo' => 101, 'pago' => 0, 'saldo' => 50], 'plataforma');
    $this->assertDatabaseHas('saldo_pagos', ['id_saldo' => 102, 'pago_beca' => 0, 'saldo_beca' => 25], 'plataforma');
    $input['requestKey'] = '91d32456-e927-46f1-ad24-0d9c9fa4871f';
    $this->postJson(route('libreria.ventas.store'), $input)->assertUnprocessable()->assertJsonValidationErrors('items.0');
    $this->assertDatabaseCount('libreria.ventas', 1);
});

test('scholarship and sponsor sales ignore family CXC but still reserve their own quota once', function (string $funding) {
    prepareDteGeneration($this);
    prepareAcademicGeneration();
    config(['receipts.enabled' => true, 'receipts.legacy_connection' => 'sqlite']);
    (require __DIR__.'/../../../../../database/migrations/2026_11_20_161442_create_receipt_control_tables.php')->up();
    $platform = DB::connection('plataforma');
    $platform->statement("ATTACH DATABASE ':memory:' AS public");
    $platform->statement('CREATE TABLE public.cxc (id INTEGER PRIMARY KEY, student_id TEXT, syear INTEGER, item_pago TEXT, monto NUMERIC, parciales NUMERIC, facturado BOOLEAN)');
    $platform->statement('CREATE TABLE public.detalle_pagos (id_detalle INTEGER PRIMARY KEY, student_id TEXT, syear INTEGER, mes_pagado INTEGER, monto NUMERIC, uid_dte TEXT, numero_dte TEXT, facturado BOOLEAN, lugar TEXT, estado TEXT, pago_beca BOOLEAN, pago_bienhechor BOOLEAN)');
    $platform->table('public.cxc')->insert(['id' => 1, 'student_id' => '102', 'syear' => 2025, 'item_pago' => '11', 'monto' => 50, 'parciales' => 50, 'facturado' => true]);
    if ($funding === 'bienhechor') {
        $platform->table('saldo_pagos')->where('id_saldo', 102)->update(['cuota_bienhechor' => 25, 'pago_bienhechor' => 0, 'saldo_bienhechor' => 25]);
        DB::table('libreria.servicios_academicos')->insert(['grado_id' => 2, 'especialidad' => '', 'financiamiento' => 'bienhechor', 'concepto' => 'colegiatura', 'producto_id' => 2]);
    }
    $input = dteSalePayload();
    $input['items'] = [['productId' => 2, 'quantity' => '1', 'discount' => 0, 'tuition' => [
        'studentId' => '102', 'balanceId' => '102', 'fundingType' => $funding, 'responsibleType' => $funding]]];
    $input['total'] = '25.00';
    $input['payments'][0]['amount'] = '25';

    $this->postJson(route('libreria.ventas.store'), $input)->assertCreated();

    $this->assertDatabaseHas('libreria.venta_cuotas', ['carnet_estudiante' => '102', 'financiamiento' => $funding, 'monto' => 25, 'reserva_activa' => true]);
    $this->assertDatabaseHas('public.cxc', ['id' => 1, 'monto' => 50, 'parciales' => 50], 'plataforma');
    $this->assertDatabaseHas('saldo_pagos', ['id_saldo' => 102, 'pago' => 0, 'saldo' => 50], 'plataforma');
    $input['requestKey'] = '91d32456-e927-46f1-ad24-0d9c9fa4871f';
    $this->postJson(route('libreria.ventas.store'), $input)->assertUnprocessable()->assertJsonValidationErrors('items.0')
        ->assertJsonFragment(['items.0' => ['Esta cuota ya está vinculada a un DTE generado.']]);
    $this->assertDatabaseCount('libreria.ventas', 1);
    Http::assertNothingSent();
})->with(['beca', 'bienhechor']);

test('academic generation remains blocked while its platform payment timing is undecided', function () {
    prepareDteGeneration($this);
    config(['libreria.academic_payment_timing' => null]);
    $input = dteSalePayload();
    $input['items'][0]['tuition'] = ['studentId' => '101', 'balanceId' => '101', 'fundingType' => 'normal', 'responsibleType' => 'clientes_varios'];

    $this->postJson(route('libreria.ventas.store'), $input)->assertUnprocessable()->assertJsonValidationErrors('items');

    $this->assertDatabaseCount('libreria.ventas', 0);
    $this->assertDatabaseCount('libreria.venta_dtes', 0);
    $this->assertDatabaseCount('inv.inv_documentos', 0);
});
