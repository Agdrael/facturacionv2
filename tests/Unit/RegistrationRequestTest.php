<?php

use App\Models\Role;
use App\Models\User;
use App\Services\Libreria\RegistrationRequestService;
use App\Services\Libreria\RegistrationVoucherService;
use Database\Seeders\CashControlSeeder;
use Database\Seeders\RegistrationControlSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

require_once __DIR__.'/../Fixtures/DteDatabase.php';
require_once __DIR__.'/../Fixtures/AcademicDatabase.php';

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

function prepareRegistration(TestCase $test): array
{
    prepareDteGeneration($test);
    (require database_path('migrations/2026_12_02_115859_create_registration_request_tables.php'))->up();
    (require database_path('migrations/2026_12_02_132548_add_observation_to_registration_requests_table.php'))->up();
    $test->seed(RegistrationControlSeeder::class);
    DB::table('public.productos')->insert(['id_producto' => 2, 'codigo' => 'REG-01', 'descrip' => 'Constancia de notas', 'grupo' => 'registro_academico',
        'tipo_prod' => 'S', 'tipo_prec' => 'F', 'unidad' => '99', 'iva2' => 'A', 'p_venta' => '1', 'descuento' => false, 'c_ing' => '5101']);
    $owner = User::factory()->create(['name' => 'Registro Uno']);
    $other = User::factory()->create(['name' => 'Registro Dos']);
    foreach ([$owner, $other] as $user) {
        $user->roles()->attach(Role::query()->where('code', 'registro')->sole());
    }

    return [auth()->user(), $owner, $other];
}

function registrationInput(): array
{
    return ['requestKey' => (string) Str::uuid(), 'version' => 1, 'student' => ['mode' => 'manual', 'name' => 'Alumno de prueba', 'code' => '20250161', 'year' => 2027, 'grade' => 'Tercero', 'section' => null],
        'observation' => "Entregar en Registro, con firma.\nRetira la madre.",
        'lines' => [['productId' => 2, 'quantity' => 2, 'observation' => "Para universidad, año 2027.\nCon firma."], ['productId' => 2, 'quantity' => 1, 'observation' => 'Otra constancia, período 2026.']]];
}

function registrationSale(int $id, User $cashier): array
{
    $request = app(RegistrationRequestService::class)->billingDetail($cashier, $id);
    $input = dteSalePayload();
    $input['registrationRequestId'] = $id;
    $input['registrationRequestVersion'] = $request['version'];
    $input['items'] = array_map(fn ($line): array => ['productId' => $line['productId'], 'quantity' => (string) $line['quantity'], 'registrationRequestLineId' => $line['lineId']], $request['items']);
    $input['total'] = '3.39';
    $input['payments'] = [['method' => '01', 'amount' => '3.39']];

    return $input;
}

test('registration is idempotent restricts the catalogue and preserves observations in normalized details', function () {
    [, $owner] = prepareRegistration($this);
    $service = app(RegistrationRequestService::class);
    $input = registrationInput();

    $id = $service->save($owner, $input);
    expect($service->save($owner, $input))->toBe($id);
    expect($service->history($owner, 'REG-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT))->total())->toBe(1);
    expect(array_column($service->products(), 'id'))->toBe([2]);
    expect($service->details($id)[0]->observation)->toBe("Para universidad, año 2027.\nCon firma.");
    expect($service->find($owner, $id)->observation)->toBe($input['observation']);
    $this->assertDatabaseCount('libreria.registro_solicitudes', 1);
    $this->assertDatabaseCount('libreria.registro_solicitud_detalles', 2);
    $input['requestKey'] = (string) Str::uuid();
    $input['lines'][0]['productId'] = 1;
    expect(fn () => $service->save($owner, $input))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('libreria.registro_solicitudes', 1);
});

test('registry student lookup uses academic years without requiring balances or old enrollment', function () {
    [, $owner] = prepareRegistration($this);
    $platform = DB::connection('plataforma');
    $platform->statement("ATTACH DATABASE ':memory:' AS public");
    $platform->statement('CREATE TABLE public.students (student_id INTEGER PRIMARY KEY, first_name TEXT, middle_name TEXT, last_name TEXT)');
    prepareAcademicCatalog($platform);
    $platform->table('public.students')->insert(['student_id' => 501, 'first_name' => 'Alumno', 'last_name' => 'Catálogo']);
    $platform->table('academico.matriculas')->insert(['student_id' => 501, 'anio' => 2027, 'grado_id' => 12, 'especialidad_id' => 4]);
    $service = app(RegistrationRequestService::class);

    $students = $service->students('501', 2027);
    expect($students)->toHaveCount(1);
    expect($students[0])->toMatchArray(['name' => 'Alumno Catálogo', 'year' => 2027, 'grade' => 'B3', 'section' => null]);
    expect($service->students('alumno catalogo', 2027))->toBe($students);
    Livewire::actingAs($owner)->test('pages::registro.solicitudes')->set('lookupYear', 2027)->call('selectStudent', '501')
        ->assertSet('student.name', 'Alumno Catálogo')->assertDispatched('registry-student-selected');
    $input = registrationInput();
    $input['student'] = ['mode' => 'catalog', 'id' => '501', 'name' => 'Nombre falsificado', 'year' => 2027];
    $id = $service->save($owner, $input);
    expect(json_decode($service->find($owner, $id)->student_data, true)['name'])->toBe('Alumno Catálogo');
    expect($service->history($owner, 'alumno catalogo')->total())->toBe(1);
});

test('owners can edit and cancel pending requests and stale edits are rejected', function () {
    [, $owner] = prepareRegistration($this);
    $service = app(RegistrationRequestService::class);
    $input = registrationInput();
    $id = $service->save($owner, $input);
    $input['lines'][0]['observation'] = 'Observación corregida';
    $input['observation'] = 'Retira el padre.';
    $service->save($owner, $input, $id);
    expect($service->find($owner, $id)->observation)->toBe('Retira el padre.');
    $event = json_decode(DB::table('libreria.registro_solicitud_eventos')->where('action', 'EDITADA')->value('data'), true);
    expect($event['before']['observation'])->toBe("Entregar en Registro, con firma.\nRetira la madre.");
    expect($event['observation'])->toBe('Retira el padre.');

    expect(fn () => $service->save($owner, $input, $id))->toThrow(ValidationException::class);
    expect(fn () => $service->cancel($owner, $id, 2, ''))->toThrow(ValidationException::class);
    $service->cancel($owner, $id, 2, 'El alumno no necesita el documento');
    $this->assertDatabaseHas('libreria.registro_solicitudes', ['id' => $id, 'estado' => 'CANCELADA', 'version' => 3]);
    $this->assertDatabaseCount('libreria.registro_solicitud_eventos', 3);
});

test('registry history livewire actions and voucher routes enforce ownership and access changes', function () {
    [$admin, $owner, $other] = prepareRegistration($this);
    $id = app(RegistrationRequestService::class)->save($owner, registrationInput());

    Livewire::actingAs($owner)->test('pages::registro.solicitudes')->assertSee('Alumno de prueba');
    Livewire::actingAs($other)->test('pages::registro.solicitudes')->assertDontSee('Alumno de prueba')->call('edit', $id)->assertNotFound();
    $this->actingAs($other)->get(route('registro.solicitudes.vale', $id))->assertNotFound();
    $this->actingAs($owner)->get(route('registro.solicitudes.vale', $id))->assertConflict();
    $component = Livewire::actingAs($owner)->test('pages::registro.solicitudes');
    $owner->roles()->detach();
    $component->call('$refresh')->assertForbidden();
    $this->actingAs($admin);
});

test('livewire sends manual requests and shows validation errors in a popup', function () {
    [, $owner] = prepareRegistration($this);
    $component = Livewire::actingAs($owner)->test('pages::registro.solicitudes')->call('save')
        ->assertHasErrors(['student.name', 'lines'])->assertDispatched('registry-notice');
    $input = registrationInput();
    $component->set('student', $input['student'])->set('observation', $input['observation'])->call('addProduct', 2)->call('addProduct', 2)->call('save')
        ->assertHasNoErrors()->assertDispatched('registry-notice')->assertSet('observation', '');
    $this->assertDatabaseCount('libreria.registro_solicitudes', 1);
    $id = DB::table('libreria.registro_solicitudes')->value('id');
    $component->call('edit', $id)->assertSet('observation', $input['observation'])->assertDispatched('registry-editing')
        ->call('viewRequest', $id)->assertSee('Retira la madre.');
    $component->set('observation', str_repeat('a', 3001))->call('save')->assertHasErrors('observation');
});

test('a request is invoiced once with repeated products and frozen voucher data before DTE acceptance', function () {
    [$cashier, $owner] = prepareRegistration($this);
    $service = app(RegistrationRequestService::class);
    $input = registrationInput();
    $id = $service->save($owner, $input);
    $sale = registrationSale($id, $cashier);
    $this->actingAs($cashier)->getJson(route('libreria.registro.index'))->assertOk()->assertJsonPath('data.0.details.0.quantity', 2)->assertJsonPath('data.0.observation', $input['observation']);
    $this->getJson(route('libreria.registro.show', $id))->assertOk()->assertJsonPath('observation', $input['observation']);
    $response = $this->postJson(route('libreria.ventas.store'), $sale)->assertCreated();
    $this->postJson(route('libreria.ventas.store'), $sale)->assertCreated()->assertJsonPath('id', $response->json('id'));
    $this->assertDatabaseCount('libreria.ventas', 1);
    $this->assertDatabaseCount('libreria.venta_detalles', 2);
    expect(fn () => $service->save($owner, $input, $id))->toThrow(ValidationException::class);
    DB::table('public.productos')->where('id_producto', 2)->update(['descrip' => 'Nombre cambiado']);
    DB::table('libreria.registro_solicitudes')->where('id', $id)->update(['observation' => 'No debe cambiar el vale original.']);
    $voucher = app(RegistrationVoucherService::class)->document($owner, $id);
    expect($voucher['details'][0]['product_name'])->toBe('Constancia de notas');
    expect($voucher['state'])->toBe('PENDIENTE');
    expect($voucher['observation'])->toBe($input['observation']);
    $pdf = $this->actingAs($owner)->get(route('registro.solicitudes.vale', $id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-');
    if (getenv('REGISTRY_PREVIEW') === '1') {
        File::ensureDirectoryExists(storage_path('framework/testing'));
        file_put_contents(storage_path('framework/testing/registration-voucher-preview.pdf'), $pdf->getContent());
    }
    $this->actingAs($owner)->getJson(route('libreria.registro.index'))->assertForbidden();
    DB::table('libreria.venta_invalidaciones')->insert(['venta_dte_id' => $response->json('id'), 'aplicada_at' => now()]);
    expect(app(RegistrationVoucherService::class)->document($owner, $id)['state'])->toBe('ANULADO');
    $this->assertDatabaseHas('libreria.registro_solicitudes', ['id' => $id, 'estado' => 'FACTURADA']);
    Http::assertNothingSent();
});

test('server rejects changed missing duplicated and foreign request lines', function (string $manipulation) {
    [$cashier, $owner] = prepareRegistration($this);
    $id = app(RegistrationRequestService::class)->save($owner, registrationInput());
    $input = registrationSale($id, $cashier);
    match ($manipulation) {
        'quantity' => $input['items'][0]['quantity'] = '3',
        'product' => $input['items'][0]['productId'] = 1,
        'missing' => array_pop($input['items']),
        'duplicated' => $input['items'][1] = $input['items'][0],
        'foreign' => $input['items'][0]['registrationRequestLineId'] = 999,
        'version' => $input['registrationRequestVersion'] = 99,
        'no request' => $input['registrationRequestId'] = null,
    };

    $this->actingAs($cashier)->postJson(route('libreria.ventas.store'), $input)->assertUnprocessable();

    $this->assertDatabaseCount('libreria.ventas', 0);
    $this->assertDatabaseHas('libreria.registro_solicitudes', ['id' => $id, 'estado' => 'PENDIENTE']);
})->with(['quantity', 'product', 'missing', 'duplicated', 'foreign', 'version', 'no request']);

test('billing respects current prices and a cancelled or changed request cannot be charged', function () {
    [$cashier, $owner] = prepareRegistration($this);
    $service = app(RegistrationRequestService::class);
    $request = registrationInput();
    $id = $service->save($owner, $request);
    $input = registrationSale($id, $cashier);
    DB::table('public.productos')->where('id_producto', 2)->update(['p_venta' => '2']);
    $this->actingAs($cashier)->postJson(route('libreria.ventas.quote'), $input)->assertOk()->assertJsonPath('total', '6.78');
    $this->postJson(route('libreria.ventas.store'), $input)->assertUnprocessable()->assertJsonValidationErrors('total');
    $service->cancel($owner, $id, 1, 'Corrección solicitada');
    $this->postJson(route('libreria.ventas.store'), $input)->assertUnprocessable();
    $this->assertDatabaseCount('libreria.ventas', 0);
});

test('request linkage rolls back when issuing fails and seed reruns preserve revoked permissions', function () {
    [$cashier, $owner] = prepareRegistration($this);
    $id = app(RegistrationRequestService::class)->save($owner, registrationInput());
    $input = registrationSale($id, $cashier);
    $input['total'] = '9.99';
    $this->actingAs($cashier)->postJson(route('libreria.ventas.store'), $input)->assertUnprocessable();
    $this->assertDatabaseHas('libreria.registro_solicitudes', ['id' => $id, 'venta_dte_id' => null, 'estado' => 'PENDIENTE']);
    $role = Role::query()->where('code', 'registro')->sole();
    $role->permissions()->detach();
    $library = Role::query()->where('code', 'libreria')->sole();
    $library->permissions()->detach(DB::table('permissions')->where('code', 'libreria.solicitudes_registro.facturar')->value('id'));
    $this->seed(RegistrationControlSeeder::class);
    expect($role->permissions()->count())->toBe(0);
    expect($library->permissions()->where('code', 'libreria.solicitudes_registro.facturar')->exists())->toBeFalse();
});

test('closed cash registers block registration requests without consuming the request', function () {
    [$cashier, $owner] = prepareRegistration($this);
    (require database_path('migrations/2026_11_18_135412_create_cash_control_tables.php'))->up();
    $this->seed(CashControlSeeder::class);
    $id = app(RegistrationRequestService::class)->save($owner, registrationInput());
    $input = registrationSale($id, $cashier);
    $cashier->setAttribute('puntoventa', 'P001');

    $this->actingAs($cashier)->postJson(route('libreria.ventas.store'), $input)->assertUnprocessable();

    $this->assertDatabaseCount('libreria.ventas', 0);
    $this->assertDatabaseHas('libreria.registro_solicitudes', ['id' => $id, 'estado' => 'PENDIENTE', 'venta_dte_id' => null]);
});
