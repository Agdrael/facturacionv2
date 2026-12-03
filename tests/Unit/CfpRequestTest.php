<?php

use App\Models\Role;
use App\Models\User;
use App\Services\Libreria\CfpRequestService;
use App\Services\Libreria\CfpVoucherService;
use Database\Seeders\CashControlSeeder;
use Database\Seeders\CfpControlSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

require_once __DIR__.'/../Fixtures/DteDatabase.php';

uses(TestCase::class);

beforeEach(function () {
    $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false];
    config(['database.default' => 'sqlite', 'database.connections.sqlite' => $sqlite, 'database.connections.dtesantacecilia' => $sqlite,
        'database.connections.plataforma' => $sqlite, 'services.factec.transmission_enabled' => false, 'receipts.enabled' => false]);
    foreach (['sqlite', 'plataforma', 'dtesantacecilia'] as $connection) {
        DB::purge($connection);
    }
    $this->travelTo(now('America/El_Salvador')->setDate(2026, 11, 11)->setTime(10, 30));
    $this->withoutVite();
    Http::preventStrayRequests();
});

function prepareCfp(TestCase $test): array
{
    prepareDteGeneration($test);
    (require database_path('migrations/2026_12_03_141521_create_cfp_request_tables.php'))->up();
    $test->seed(CfpControlSeeder::class);
    foreach (['dui', 'nit', 'registro_fiscal', 'direccion', 'departamento', 'distrito', 'municipio', 'email', 'telefono_1', 'actividad_economica'] as $field) {
        DB::statement('ALTER TABLE libreria.clientes ADD COLUMN '.$field.' TEXT');
    }
    DB::table('public.productos')->insert(['id_producto' => 2, 'codigo' => 'CFP-01', 'descrip' => 'Curso de cocina', 'grupo' => ' CFP ',
        'tipo_prod' => 'S', 'tipo_prec' => 'F', 'unidad' => '99', 'iva2' => 'A', 'p_venta' => '100', 'descuento' => true, 'c_ing' => '5101']);
    DB::table('public.productos')->insert(['id_producto' => 3, 'codigo' => 'CFP-02', 'descrip' => 'Materiales', 'grupo' => 'cfp',
        'tipo_prod' => 'S', 'tipo_prec' => 'F', 'unidad' => '99', 'iva2' => 'E', 'p_venta' => '2', 'descuento' => false, 'c_ing' => '5101']);
    $owner = User::factory()->create(['name' => 'CFP Uno']);
    $other = User::factory()->create(['name' => 'CFP Dos']);
    foreach ([$owner, $other] as $user) {
        $user->roles()->attach(Role::query()->where('code', 'cfp')->sole());
    }

    return [auth()->user(), $owner, $other];
}

function cfpInput(): array
{
    return ['requestKey' => (string) Str::uuid(), 'version' => 1, 'person' => ['name' => 'María Pérez', 'document' => '012345678', 'documentType' => '13'],
        'discount' => '10', 'observation' => "Retira en CFP, por la tarde.\nCon copia.",
        'lines' => [['productId' => 2, 'quantity' => 2, 'price' => '11.30', 'observation' => "Curso, diciembre.\nTurno A"],
            ['productId' => 2, 'quantity' => 1, 'price' => '5.65', 'observation' => 'Turno B'],
            ['productId' => 3, 'quantity' => 1, 'price' => '2.00', 'observation' => 'Sin descuento']]];
}

function cfpSale(int $id, User $cashier): array
{
    $request = app(CfpRequestService::class)->billingDetail($cashier, $id);
    $input = dteSalePayload();
    $input['cfpRequestId'] = $id;
    $input['cfpRequestVersion'] = $request['version'];
    $input['items'] = array_map(fn ($line): array => ['productId' => $line['productId'], 'quantity' => (string) $line['quantity'], 'cfpRequestLineId' => $line['lineId']], $request['items']);
    $input['document']['discount'] = 99;
    $input['total'] = $request['totals']['total'];
    $input['payments'] = [['method' => '01', 'amount' => '20'], ['method' => '02', 'amount' => '10']];

    return $input;
}

test('cfp stores personal data and agreed prices without creating clients or students', function () {
    [, $owner] = prepareCfp($this);
    $service = app(CfpRequestService::class);
    $input = cfpInput();
    $id = $service->save($owner, $input);
    expect($service->save($owner, $input))->toBe($id);
    expect(array_column($service->products(), 'id'))->toBe([2, 3]);
    expect(json_decode($service->find($owner, $id)->totals, true))->toBe(['subtotal' => '30.25', 'discount' => '2.83', 'total' => '27.42']);
    expect($service->details($id)[0]->observation)->toBe($input['lines'][0]['observation']);
    $this->assertDatabaseCount('libreria.clientes', 1);
    $this->assertDatabaseCount('libreria.cfp_solicitudes', 1);
    $this->assertDatabaseCount('libreria.cfp_solicitud_detalles', 3);
    $input['requestKey'] = (string) Str::uuid();
    $input['lines'][0]['productId'] = 1;
    expect(fn () => $service->save($owner, $input))->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

test('cfp client search ignores accents and saves a copy without updating the client', function () {
    [, $owner] = prepareCfp($this);
    DB::table('libreria.clientes')->where('id', 1)->update(['nombre' => 'José Martínez', 'dui' => '012345678', 'email' => 'original@example.test']);
    $service = app(CfpRequestService::class);
    $matches = $service->clients('jose martinez');
    expect($matches)->toHaveCount(1);
    $input = cfpInput();
    $input['person'] = $matches[0];
    $input['person']['email'] = 'copia@example.test';
    $id = $service->save($owner, $input);
    expect(json_decode($service->find($owner, $id)->person_data, true)['source'])->toBe('catalog');
    $this->assertDatabaseHas('libreria.clientes', ['id' => 1, 'email' => 'original@example.test']);
});

test('cfp livewire confirms saves isolates ownership and respects access changes', function () {
    [$admin, $owner, $other] = prepareCfp($this);
    $component = Livewire::actingAs($owner)->test('pages::cfp.solicitudes')->call('askSave')->assertDispatched('cfp-confirm');
    $component->call('save')->assertHasErrors(['person.name', 'lines'])->assertDispatched('cfp-notice')
        ->assertSet('notice', 'Escribe el nombre de la persona. Agrega al menos un producto o curso de CFP.');
    $component->set('person.name', 'Persona manual')->call('addProduct', 2)->set('lines.0.price', '11.30')->call('save')
        ->assertHasNoErrors()->assertDispatched('cfp-saved');
    $id = DB::table('libreria.cfp_solicitudes')->value('id');
    Livewire::actingAs($other)->test('pages::cfp.solicitudes')->assertDontSee('Persona manual')->call('edit', $id)->assertNotFound();
    $this->actingAs($other)->get(route('cfp.solicitudes.vale', $id))->assertNotFound();
    $this->actingAs($owner)->get(route('cfp.solicitudes.vale', $id))->assertConflict();
    Livewire::actingAs($owner)->test('pages::cfp.solicitudes')->call('edit', $id)->assertSet('person.name', 'Persona manual');
    $component = Livewire::actingAs($owner)->test('pages::cfp.solicitudes');
    $owner->roles()->detach();
    $component->call('$refresh')->assertForbidden();
    $this->actingAs($admin)->get(route('cfp.solicitudes'))->assertOk();
});

test('cfp bills stored prices despite forged prices discounts and catalog price changes and preserves a historical voucher', function () {
    [$cashier, $owner] = prepareCfp($this);
    $service = app(CfpRequestService::class);
    $id = $service->save($owner, cfpInput());
    $input = cfpSale($id, $cashier);
    foreach ($input['items'] as &$line) {
        $line['netPrice'] = '0.01';
        $line['discount'] = 99;
    }
    unset($line);
    DB::table('public.productos')->where('id_producto', 2)->update(['p_venta' => '999']);
    $this->actingAs($cashier)->getJson(route('libreria.cfp.index'))->assertOk()->assertJsonPath('data.0.person_name', 'María Pérez');
    $this->postJson(route('libreria.ventas.quote'), $input)->assertOk()->assertJsonPath('total', '27.42');
    $response = $this->postJson(route('libreria.ventas.store'), $input)->assertCreated();
    $this->postJson(route('libreria.ventas.store'), $input)->assertCreated()->assertJsonPath('id', $response->json('id'));
    $this->assertDatabaseCount('libreria.ventas', 1);
    $this->assertDatabaseCount('libreria.venta_detalles', 3);
    $this->assertDatabaseHas('libreria.venta_detalles', ['producto_id' => 2, 'valor_unitario' => 10, 'porcentaje_descuento' => 0, 'origen' => 'CFP']);
    $journal = DB::table('libreria.venta_dtes')->first();
    expect(json_decode($journal->pagos, true)['change'])->toBe('2.58');
    expect(json_decode($journal->documento, true)['resumen']['descuGravada'])->toBe(2.83);
    expect(fn () => $service->save($owner, cfpInput(), $id))->toThrow(ValidationException::class);
    $voucher = app(CfpVoucherService::class)->document($owner, $id);
    expect($voucher['person']['name'])->toBe('María Pérez')->and($voucher['receiver']['name'])->toBe('Cliente de la factura');
    expect($voucher['totals']['total'])->toBe('27.42');
    $pdf = $this->actingAs($owner)->get(route('cfp.solicitudes.vale', $id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-');
    if (getenv('CFP_PREVIEW') === '1') {
        File::ensureDirectoryExists(storage_path('framework/testing'));
        file_put_contents(storage_path('framework/testing/cfp-voucher-preview.pdf'), $pdf->getContent());
    }
    DB::table('libreria.cfp_solicitudes')->where('id', $id)->update(['person_name' => 'Cambio posterior', 'observation' => 'Cambio posterior']);
    expect(app(CfpVoucherService::class)->document($owner, $id)['person']['name'])->toBe('María Pérez');
    DB::table('libreria.venta_invalidaciones')->insert(['venta_dte_id' => $journal->id, 'aplicada_at' => now()]);
    expect(app(CfpVoucherService::class)->document($owner, $id)['state'])->toBe('ANULADO');
    $this->assertDatabaseHas('libreria.cfp_solicitudes', ['id' => $id, 'estado' => 'FACTURADA']);
    Http::assertNothingSent();
});

test('cfp rejects manipulated stale and incompatible requests before creating sales', function (string $change) {
    [$cashier, $owner] = prepareCfp($this);
    $service = app(CfpRequestService::class);
    $id = $service->save($owner, cfpInput());
    $input = cfpSale($id, $cashier);
    match ($change) {
        'quantity' => $input['items'][0]['quantity'] = '3',
        'product' => $input['items'][0]['productId'] = 1,
        'missing' => array_pop($input['items']),
        'duplicate' => $input['items'][1] = $input['items'][0],
        'foreign' => $input['items'][0]['cfpRequestLineId'] = 999,
        'version' => $input['cfpRequestVersion'] = 99,
        'no request' => $input['cfpRequestId'] = null,
        'mixed requests' => $input['registrationRequestId'] = 1,
        'tax' => DB::table('public.productos')->where('id_producto', 2)->update(['iva2' => 'E']),
    };
    $this->actingAs($cashier)->postJson(route('libreria.ventas.store'), $input)->assertUnprocessable();
    $this->assertDatabaseCount('libreria.ventas', 0);
    $this->assertDatabaseHas('libreria.cfp_solicitudes', ['id' => $id, 'estado' => 'PENDIENTE']);
})->with(['quantity', 'product', 'missing', 'duplicate', 'foreign', 'version', 'no request', 'mixed requests', 'tax']);

test('cfp editing invalidates imports cancellation needs a reason and seeding preserves revoked permissions', function () {
    [$cashier, $owner] = prepareCfp($this);
    $service = app(CfpRequestService::class);
    $input = cfpInput();
    $id = $service->save($owner, $input);
    $sale = cfpSale($id, $cashier);
    $input['lines'][0]['price'] = '12.00';
    $service->save($owner, $input, $id);
    $this->actingAs($cashier)->postJson(route('libreria.ventas.store'), $sale)->assertUnprocessable();
    expect(fn () => $service->cancel($owner, $id, 2, ''))->toThrow(ValidationException::class);
    $service->cancel($owner, $id, 2, 'La persona canceló el curso');
    $this->assertDatabaseHas('libreria.cfp_solicitudes', ['id' => $id, 'estado' => 'CANCELADA', 'version' => 3]);
    $role = Role::query()->where('code', 'cfp')->sole();
    $role->permissions()->detach();
    $library = Role::query()->where('code', 'libreria')->sole();
    $library->permissions()->detach(DB::table('permissions')->where('code', 'libreria.solicitudes_cfp.facturar')->value('id'));
    $this->seed(CfpControlSeeder::class);
    expect($role->permissions()->count())->toBe(0);
    expect($library->permissions()->where('code', 'libreria.solicitudes_cfp.facturar')->exists())->toBeFalse();
});

test('cfp billing requires permissions and an open controlled register', function () {
    [$cashier, $owner] = prepareCfp($this);
    $id = app(CfpRequestService::class)->save($owner, cfpInput());
    $sale = cfpSale($id, $cashier);
    $this->actingAs($owner)->getJson(route('libreria.cfp.index'))->assertForbidden();
    $this->postJson(route('libreria.ventas.store'), $sale)->assertForbidden();
    (require database_path('migrations/2026_11_18_135412_create_cash_control_tables.php'))->up();
    $this->seed(CashControlSeeder::class);
    $cashier->setAttribute('puntoventa', 'P001');
    $this->actingAs($cashier)->postJson(route('libreria.ventas.store'), $sale)->assertUnprocessable();
    $this->assertDatabaseCount('libreria.ventas', 0);
    $this->assertDatabaseHas('libreria.cfp_solicitudes', ['id' => $id, 'venta_dte_id' => null]);
});

test('manual CFP receivers can be invoiced without adding a client and repeated stock goods keep weighted inventory prices', function () {
    [$cashier, $owner] = prepareCfp($this);
    DB::table('public.productos')->where('id_producto', 2)->update(['tipo_prod' => 'B', 'unidad' => 59]);
    DB::table('inv.inv_existencias')->insert(['producto_id' => 2, 'bodega_id' => 10, 'propiedad' => 'PROPIO', 'stock_actual' => 10]);
    $service = app(CfpRequestService::class);
    $id = $service->save($owner, cfpInput());
    $input = cfpSale($id, $cashier);
    $input['client'] = ['id' => null, 'name' => 'Persona CFP manual'];
    $this->actingAs($cashier)->postJson(route('libreria.ventas.store'), $input)->assertCreated();
    $this->assertDatabaseCount('libreria.clientes', 1);
    $this->assertDatabaseHas('libreria.ventas', ['cliente_id' => 1, 'total' => 27.42]);
    expect(DB::table('inv.inv_documentos_det')->where('producto_id', 2)->value('precio_unit'))->toBe(8.33333333);
    expect(app(CfpVoucherService::class)->document($owner, $id)['receiver']['name'])->toBe('Persona CFP manual');
    Http::assertNothingSent();
});

test('CFP credit fiscal uses current fiscal rounding and the voucher discloses the adjustment', function () {
    [$cashier, $owner] = prepareCfp($this);
    DB::table('libreria.clientes')->insert(['id' => 2, 'nombre' => 'Empresa de prueba', 'credito' => false]);
    $id = app(CfpRequestService::class)->save($owner, cfpInput());
    $input = cfpSale($id, $cashier);
    $input['document']['type'] = '03';
    $input['client'] = ['id' => 2, 'name' => 'Empresa de prueba', 'documentType' => '36', 'document' => '06141234567890', 'nrc' => '1234567',
        'activity' => '12345', 'address' => 'Dirección de prueba', 'department' => '05', 'municipality' => '01', 'district' => '96'];
    $this->actingAs($cashier)->postJson(route('libreria.ventas.quote'), $input)->assertOk()->assertJsonPath('total', '27.43');
    $input['total'] = '27.43';
    $this->postJson(route('libreria.ventas.store'), $input)->assertCreated();
    $totals = app(CfpVoucherService::class)->document($owner, $id)['totals'];
    expect($totals)->toMatchArray(['subtotal' => '30.25', 'discount' => '2.83', 'total' => '27.43', 'roundingAdjustment' => '0.01']);
    Http::assertNothingSent();
});
