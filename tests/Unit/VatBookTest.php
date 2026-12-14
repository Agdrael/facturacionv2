<?php

use App\Http\Middleware\EnsureUserIsEmpleado;
use App\Models\Role;
use App\Models\User;
use App\Services\Reports\VatBookExportService;
use App\Services\Reports\VatBookService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\WorkOS\Http\Middleware\ValidateSessionWithWorkOS;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

require_once __DIR__.'/../Fixtures/AccessDatabase.php';

uses(TestCase::class);

beforeEach(function () {
    $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false];
    config(['database.default' => 'sqlite', 'database.connections.sqlite' => $sqlite, 'database.connections.dtesantacecilia' => $sqlite,
        'services.factec.environment' => '01', 'services.factec.transmission_enabled' => false, 'puntoventa' => ['127.0.0.1' => 'P001']]);
    DB::purge('sqlite');
    DB::purge('dtesantacecilia');
    $this->withoutVite();
    $this->withoutMiddleware([ValidateSessionWithWorkOS::class, EnsureUserIsEmpleado::class]);
    $this->travelTo(now('America/El_Salvador')->setDate(2026, 12, 14)->setTime(10, 0));
    Http::preventStrayRequests();
});

function vatBookUser(TestCase $test): User
{
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    $db = DB::connection('dtesantacecilia');
    $db->statement("ATTACH DATABASE ':memory:' AS public");
    $db->statement('CREATE TABLE public.dte_json (id INTEGER PRIMARY KEY AUTOINCREMENT, dte_id TEXT, resultado TEXT, respuesta2 TEXT, respuesta_hacienda TEXT, procesado BOOLEAN, invalidado BOOLEAN, error TEXT)');
    $user = User::factory()->create();
    grantTestRoles($user, ['admin']);
    $test->actingAs($user);

    return $user;
}

function vatBookFilters(array $overrides = []): array
{
    return array_replace(['from' => '2026-12-01', 'to' => '2026-12-14', 'document_type' => '03', 'format' => 'pdf'], $overrides);
}

function vatBookDocument(array $options = []): array
{
    $type = $options['type'] ?? '03';
    $number = $options['sequence'] ?? (DB::connection('dtesantacecilia')->table('public.dte_json')->count() + 1);
    $taxed = $type === '01' ? 113 : 100;

    return [
        'identificacion' => ['ambiente' => $options['environment'] ?? '01', 'tipoDte' => $type, 'fecEmi' => $options['date'] ?? '2026-12-09',
            'horEmi' => '08:00:00', 'codigoGeneracion' => $options['uuid'] ?? Str::upper((string) Str::uuid()),
            'numeroControl' => 'DTE-'.$type.'-S004'.($options['register'] ?? 'P001').'-'.str_pad((string) $number, 15, '0', STR_PAD_LEFT)],
        'emisor' => ['nit' => '05113004570014', 'nrc' => '406023', 'nombre' => 'Asociación Institución Salesiana'],
        'receptor' => ['nombre' => $options['client'] ?? 'Cliente de prueba', 'nrc' => $type === '03' ? '0123456' : null],
        'ventaTercero' => $options['thirdParty'] ?? null,
        'cuerpoDocumento' => [['descripcion' => 'Servicio de prueba', 'cantidad' => 1, 'ventaGravada' => $taxed, 'ventaExenta' => 0, 'ventaNoSuj' => 0]],
        'resumen' => array_replace(['totalNoSuj' => 0, 'totalExenta' => 0, 'totalGravada' => $taxed, 'totalIva' => $type === '01' ? 13 : null,
            'tributos' => $type === '03' ? [['codigo' => '20', 'valor' => 13]] : null, 'ivaRete1' => 0, 'ivaPerci1' => 0,
            'montoTotalOperacion' => 113, 'totalPagar' => 113], $options['summary'] ?? []),
    ];
}

function storeVatBookDte(array $document, array $options = []): int
{
    $id = $document['identificacion'];
    $response = ['estado' => $options['state'] ?? 'PROCESADO', 'ambiente' => $id['ambiente'],
        'codigoGeneracion' => $id['codigoGeneracion'], 'selloRecibido' => str_repeat('A', 40)];

    return DB::connection('dtesantacecilia')->table('public.dte_json')->insertGetId([
        'dte_id' => $options['uuid'] ?? $id['codigoGeneracion'], 'resultado' => json_encode($document),
        'respuesta2' => ($options['pending'] ?? false) ? null : json_encode(['status' => 'OK', 'body' => [...$document, 'respuestaHacienda' => $response]]),
        'procesado' => ! ($options['pending'] ?? false), 'invalidado' => $options['annulled'] ?? false, 'error' => null,
    ]);
}

test('VAT books deduplicate fiscal copies and distinguish VAT included in 01 from the base in 03', function () {
    $user = vatBookUser($this);
    $doc = vatBookDocument(['summary' => ['totalGravada' => 120, 'descuGravada' => 20, 'ivaRete1' => 1, 'ivaPerci1' => 2, 'totalPagar' => 114]]);
    storeVatBookDte($doc);
    $copy = $doc;
    $copy['identificacion']['codigoGeneracion'] = strtolower($doc['identificacion']['codigoGeneracion']);
    storeVatBookDte($copy, ['uuid' => ' '.strtolower($doc['identificacion']['codigoGeneracion']).' ']);
    storeVatBookDte(vatBookDocument(['type' => '01']));
    storeVatBookDte(vatBookDocument(['thirdParty' => ['nit' => '06140000000000', 'nombre' => 'Tercero']]));
    $report = app(VatBookService::class)->build($user, vatBookFilters());

    expect($report['rows'])->toHaveCount(2);
    expect($report['totals'])->toMatchArray(['taxed' => 20000, 'vat' => 2600, 'retention' => 100, 'perception' => 200, 'total' => 22700]);
    expect($report['rows'][0]['nrc'])->toBe('0123456');
    expect($report['operations'][0]['values'])->toBe([10000, 1300, 10000, 1300, 100]);
    expect($report['operations'][2]['values'])->toBe([10000, 1300, 0, 0, 0]);
    expect($report['operations'][1]['values'])->toBe([null, null, null, null, null]);
    expect(end($report['operations'])['values'])->toBe([20000, 2600, 10000, 1300, 100]);
    Http::assertNothingSent();
});

test('consumer books summarize each day and point of sale and preserve first last and annulled identities', function () {
    $user = vatBookUser($this);
    $first = vatBookDocument(['type' => '01', 'sequence' => 1]);
    $last = vatBookDocument(['type' => '01', 'sequence' => 8]);
    storeVatBookDte($last);
    storeVatBookDte($first);
    storeVatBookDte(vatBookDocument(['type' => '01', 'sequence' => 9]), ['annulled' => true]);
    storeVatBookDte(vatBookDocument(['type' => '01', 'register' => 'P004']));
    storeVatBookDte(vatBookDocument(['type' => '01', 'date' => '2026-12-10']));
    storeVatBookDte(vatBookDocument(['type' => '01', 'date' => '2026-12-11']), ['pending' => true]);
    storeVatBookDte(vatBookDocument(['type' => '01', 'date' => '2026-12-12']), ['state' => 'RECHAZADO']);
    storeVatBookDte(vatBookDocument(['type' => '01', 'environment' => '00']));
    storeVatBookDte(vatBookDocument(['type' => '11']));
    $report = app(VatBookService::class)->build($user, vatBookFilters(['document_type' => '01']));

    expect($report['rows'])->toHaveCount(3);
    expect($report['count'])->toBe(5);
    expect($report['annulled'])->toBe(1);
    expect($report['rows'][0])->toMatchArray(['first' => $first['identificacion']['numeroControl'], 'firstUuid' => $first['identificacion']['codigoGeneracion'],
        'last' => 'DTE-01-S004P001-000000000000009', 'documents' => 3, 'annulledCount' => 1, 'taxed' => 22600, 'vat' => 2600]);
    expect($report['totals'])->toMatchArray(['taxed' => 45200, 'vat' => 5200, 'total' => 45200]);
    expect($report['excluded'])->toBe(['PENDIENTE' => 1, 'RECHAZADO' => 1]);
});

test('VAT books block conflicting copies including a copy with another issue date', function (string $change) {
    $user = vatBookUser($this);
    $doc = vatBookDocument();
    storeVatBookDte($doc);
    $copy = $doc;
    if ($change === 'date') {
        $copy['identificacion']['fecEmi'] = '2026-11-01';
    } else {
        $copy['resumen']['totalPagar'] = 114;
    }
    storeVatBookDte($copy);

    expect(fn () => app(VatBookService::class)->build($user, vatBookFilters()))->toThrow(ValidationException::class, 'copias contradictorias');
})->with(['date', 'amount']);

test('VAT books reject fiscal totals that cannot be reconciled instead of estimating tax', function () {
    $user = vatBookUser($this);
    storeVatBookDte(vatBookDocument(['type' => '01', 'summary' => ['totalIva' => null]]));

    expect(fn () => app(VatBookService::class)->build($user, vatBookFilters()))->toThrow(ValidationException::class, 'no conserva el IVA');
});

test('consumer books do not depend on unrelated CCF amounts and use confirmed invalidation flags across copies', function () {
    $user = vatBookUser($this);
    $doc = vatBookDocument(['type' => '01']);
    storeVatBookDte($doc);
    storeVatBookDte($doc, ['pending' => true, 'annulled' => true]);
    storeVatBookDte(vatBookDocument(['type' => '03', 'summary' => ['totalPagar' => 999]]));

    $report = app(VatBookService::class)->build($user, vatBookFilters(['document_type' => '01']));

    expect($report['count'])->toBe(1);
    expect($report['annulled'])->toBe(1);
    expect($report['totals']['total'])->toBe(0);
});

test('VAT book downloads enforce permissions filters and a bounded date range', function () {
    $this->get(route('contaduria.reportes.libro-iva'))->assertRedirect(route('login'));
    $user = vatBookUser($this);
    $this->get(route('contaduria.reportes.index'))->assertOk()->assertSee('Libro de IVA');
    $this->getJson(route('contaduria.reportes.libro-iva', vatBookFilters(['document_type' => '05', 'format' => 'exe'])))->assertUnprocessable()->assertJsonValidationErrors(['document_type', 'format']);
    $this->getJson(route('contaduria.reportes.libro-iva', vatBookFilters(['from' => '2026-12-15'])))->assertUnprocessable()->assertJsonValidationErrors('from');
    $this->getJson(route('contaduria.reportes.libro-iva', vatBookFilters(['from' => '2024-01-01'])))->assertUnprocessable();
    $user->roles()->sync([Role::query()->where('code', 'libreria')->sole()->id]);
    $this->getJson(route('contaduria.reportes.libro-iva', vatBookFilters()))->assertForbidden();
    $this->get(route('libreria.reportes.index'))->assertOk()->assertDontSee('Libro de IVA');
});

test('VAT books export matching totals in PDF CSV and Excel with a final operations summary', function (string $type) {
    $user = vatBookUser($this);
    storeVatBookDte(vatBookDocument(['type' => $type, 'client' => '=Cliente con fórmula']));
    $report = app(VatBookService::class)->build($user, vatBookFilters(['document_type' => $type]));
    $export = app(VatBookExportService::class);
    File::ensureDirectoryExists(storage_path('framework/testing'));
    $base = storage_path('framework/testing/libro-iva-'.$type);
    $stream = fopen('php://temp', 'w+');
    $export->csv($report, $stream);
    rewind($stream);
    $csv = stream_get_contents($stream);
    fclose($stream);
    expect($csv)->toContain('113.00')->toContain(VatBookService::SCOPE);
    if ($type === '03') {
        expect($csv)->toContain("'=Cliente con fórmula")->toContain('RESUMEN DE OPERACIONES DE VENTA');
    }
    File::put($base.'.csv', $csv);
    $export->xlsx($report, $base.'.xlsx');
    $book = IOFactory::load($base.'.xlsx');
    expect($book->getActiveSheet()->getCell($type === '03' ? 'N7' : 'Q7')->getCalculatedValue())->toEqual(113);
    if ($type === '03') {
        expect($book->getSheetNames())->toBe(['Contribuyentes', 'Resumen de operaciones']);
        expect($book->getActiveSheet()->getCell('G7')->getDataType())->toBe(DataType::TYPE_STRING);
        expect($book->getSheetByName('Resumen de operaciones')->getCell('B5')->getCalculatedValue())->toEqual(100);
    }
    $book->disconnectWorksheets();
    $pdf = $export->pdf($report);
    expect($pdf)->toStartWith('%PDF-');
    File::put($base.'.pdf', $pdf);
    $this->get(route('contaduria.reportes.libro-iva', vatBookFilters(['document_type' => $type, 'format' => 'csv'])))->assertOk()->assertStreamed();
    Http::assertNothingSent();
})->with(['01', '03']);

test('VAT books keep an empty period explicit and allow production documents to remain untouched', function () {
    $user = vatBookUser($this);
    $report = app(VatBookService::class)->build($user, vatBookFilters());

    expect($report['rows'])->toBe([]);
    expect($report['totals']['total'])->toBe(0);
    expect(view('reportes.iva-pdf', compact('report'))->render())->toContain('No hay documentos del tipo seleccionado');
    expect(DB::connection('dtesantacecilia')->table('public.dte_json')->count())->toBe(0);
});
