<?php

use App\Http\Middleware\EnsureUserIsEmpleado;
use App\Jobs\GenerateVatBook;
use App\Models\Role;
use App\Models\User;
use App\Services\Reports\VatBookExportService;
use App\Services\Reports\VatBookService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\WorkOS\Http\Middleware\ValidateSessionWithWorkOS;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Process\Process;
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

test('large fiscal queries and CSV generation finish below 128 MB without loading archived payloads', function () {
    $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
config(['database.default' => 'sqlite', 'database.connections.sqlite' => $sqlite, 'database.connections.dtesantacecilia' => $sqlite,
    'services.factec.environment' => '01', 'logging.channels.reports' => ['driver' => 'null']]);
Illuminate\Support\Facades\DB::purge('dtesantacecilia');
$db = Illuminate\Support\Facades\DB::connection('dtesantacecilia');
$db->statement("ATTACH DATABASE ':memory:' AS public");
$db->statement('CREATE TABLE public.dte_json (id INTEGER PRIMARY KEY, dte_id TEXT, resultado TEXT, respuesta2 TEXT, respuesta_hacienda TEXT, procesado BOOLEAN, invalidado BOOLEAN, error TEXT, json_invalid TEXT, respuesta_invalid TEXT, archived_payload TEXT)');
$archived = str_repeat('A', 524288);
$lines = array_fill(0, 100, ['tipoItem' => 2, 'codigo' => 'SERV', 'descripcion' => 'Servicio de prueba con descripción extensa para verificar memoria',
    'cantidad' => 1, 'precioUni' => 1.13, 'ventaGravada' => 1.13, 'ventaExenta' => 0, 'ventaNoSuj' => 0]);
$db->transaction(function () use ($db, $archived, $lines): void {
    for ($index = 1; $index <= 400; $index++) {
        $uuid = sprintf('12345678-1234-4234-8234-%012d', $index);
        $document = ['identificacion' => ['ambiente' => '01', 'tipoDte' => '01', 'fecEmi' => '2026-12-09', 'horEmi' => '08:00:00', 'codigoGeneracion' => $uuid,
            'numeroControl' => 'DTE-01-S004P001-'.str_pad((string) $index, 15, '0', STR_PAD_LEFT)],
            'emisor' => ['nit' => '05113004570014', 'nrc' => '406023', 'nombre' => 'Emisor de prueba'], 'receptor' => ['nombre' => 'Persona de prueba'],
            'cuerpoDocumento' => $lines, 'resumen' => ['totalNoSuj' => 0, 'totalExenta' => 0, 'totalGravada' => 113, 'totalIva' => 13, 'totalPagar' => 113, 'montoTotalOperacion' => 113]];
        $reply = ['body' => [...$document, 'respuestaHacienda' => ['estado' => 'PROCESADO', 'ambiente' => '01', 'codigoGeneracion' => $uuid, 'selloRecibido' => str_repeat('B', 40)]]];
        $db->table('public.dte_json')->insert(['id' => $index, 'dte_id' => $uuid, 'resultado' => json_encode($document), 'respuesta2' => json_encode($reply),
            'procesado' => true, 'invalidado' => false, 'archived_payload' => $archived]);
    }
});
unset($archived, $lines);
Illuminate\Support\Facades\Gate::define('contaduria.reportes.ventas', fn (): bool => true);
$user = App\Models\User::factory()->make(['id' => 1, 'name' => 'Prueba aislada']);
$report = $app->make(App\Services\Reports\VatBookService::class)->build($user, ['from' => '2026-12-01', 'to' => '2026-12-14', 'document_type' => '01', 'format' => 'csv']);
$stream = fopen('php://temp', 'w+');
$app->make(App\Services\Reports\VatBookExportService::class)->csv($report, $stream);
$bytes = ftell($stream);
fclose($stream);
echo json_encode(['peak' => memory_get_peak_usage(true), 'count' => $report['count'], 'total' => $report['totals']['total'], 'bytes' => $bytes], JSON_THROW_ON_ERROR);
PHP;
    $process = new Process([PHP_BINARY, '-d', 'memory_limit=128M', '-r', $code], base_path(),
        ['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '']);
    $process->setTimeout(180);
    $process->mustRun();
    $result = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    expect($result['count'])->toBe(400);
    expect($result['total'])->toBe(4520000);
    expect($result['bytes'])->toBeGreaterThan(10000);
    expect($result['peak'])->toBeLessThan(128 * 1024 * 1024);
    File::ensureDirectoryExists(storage_path('framework/testing'));
    File::put(storage_path('framework/testing/vat-query-memory.json'), json_encode($result, JSON_THROW_ON_ERROR));
});

test('background VAT exports return immediately reuse pending work and deliver all three protected files', function (string $format) {
    $user = vatBookUser($this);
    config(['cache.default' => 'array']);
    Queue::fake();
    Storage::fake('reports');
    storeVatBookDte(vatBookDocument(['type' => '01']));
    $filters = vatBookFilters(['document_type' => '01', 'format' => $format, 'include_daily_summary' => true, 'include_dte_range' => true]);
    $start = $this->postJson(route('contaduria.reportes.libro-iva.preparar'), $filters)->assertAccepted()->assertJsonPath('status', 'queued');
    $id = $start->json('id');
    $this->postJson(route('contaduria.reportes.libro-iva.preparar'), $filters)->assertAccepted()->assertJsonPath('id', $id);
    Queue::assertPushed(GenerateVatBook::class, 1);
    $this->getJson($start->json('statusUrl'))->assertOk()->assertJsonPath('status', 'queued');
    $this->get(route('contaduria.reportes.libro-iva.archivo', $id))->assertNotFound();
    app()->call([new GenerateVatBook($id), 'handle']);
    $ready = $this->getJson($start->json('statusUrl'))->assertOk()->assertJsonPath('status', 'ready');
    $file = $this->get($ready->json('downloadUrl'))->assertOk()->assertDownload('libro-iva-01-2026-12-01-2026-12-14.zip');
    $response = $file->baseResponse;
    expect($response)->toBeInstanceOf(BinaryFileResponse::class);
    $zip = new ZipArchive;
    expect($zip->open($response->getFile()->getPathname()))->toBeTrue();
    expect($zip->numFiles)->toBe(3);
    expect($zip->getNameIndex(0))->toEndWith('-detalle.'.$format);
    $zip->close();
    $other = User::factory()->create();
    grantTestRoles($other, ['admin']);
    $this->actingAs($other)->getJson($start->json('statusUrl'))->assertNotFound();
    $this->get($ready->json('downloadUrl'))->assertNotFound();
    $this->actingAs($user);
    $user->roles()->detach();
    $this->getJson($start->json('statusUrl'))->assertForbidden();
    $this->getJson($ready->json('downloadUrl'))->assertForbidden();
    Http::assertNothingSent();
})->with(['pdf', 'csv', 'xlsx']);

test('background VAT failures expose their diagnosis and expired downloads stay unavailable', function () {
    vatBookUser($this);
    config(['cache.default' => 'array']);
    Queue::fake();
    Storage::fake('reports');
    $id = storeVatBookDte(vatBookDocument(), ['pending' => true]);
    DB::connection('dtesantacecilia')->table('public.dte_json')->where('id', $id)->update(['procesado' => true]);
    $start = $this->postJson(route('contaduria.reportes.libro-iva.preparar'), vatBookFilters())->assertAccepted();
    app()->call([new GenerateVatBook($start->json('id')), 'handle']);
    $this->getJson($start->json('statusUrl'))->assertOk()->assertJsonPath('status', 'failed')->assertJsonPath('review.ready', false);
    $this->get(route('contaduria.reportes.libro-iva.archivo', $start->json('id')))->assertNotFound();
    $second = $this->postJson(route('contaduria.reportes.libro-iva.preparar'), vatBookFilters())->assertAccepted();
    (new GenerateVatBook($second->json('id')))->failed(new RuntimeException('Timeout'));
    $this->getJson($second->json('statusUrl'))->assertOk()->assertJsonPath('status', 'failed');
    $this->travel(25)->hours();
    $this->getJson($second->json('statusUrl'))->assertNotFound();
    Http::assertNothingSent();
});

function vatBookUser(TestCase $test): User
{
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    $db = DB::connection('dtesantacecilia');
    $db->statement("ATTACH DATABASE ':memory:' AS public");
    $db->statement('CREATE TABLE public.dte_json (id INTEGER PRIMARY KEY AUTOINCREMENT, dte_id TEXT, resultado TEXT, respuesta2 TEXT, respuesta_hacienda TEXT, procesado BOOLEAN, invalidado BOOLEAN, error TEXT, json_invalid TEXT, respuesta_invalid TEXT)');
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
            'horEmi' => $options['time'] ?? '08:00:00', 'codigoGeneracion' => $options['uuid'] ?? Str::upper((string) Str::uuid()),
            'numeroControl' => 'DTE-'.$type.'-S004'.($options['register'] ?? 'P001').'-'.str_pad((string) $number, 15, '0', STR_PAD_LEFT)],
        'emisor' => ['nit' => '05113004570014', 'nrc' => '406023', 'nombre' => 'Asociación Institución Salesiana'],
        'receptor' => ['nombre' => $options['client'] ?? 'Cliente de prueba', 'nrc' => $type === '03' ? '0123456' : null],
        'ventaTercero' => $options['thirdParty'] ?? null,
        'cuerpoDocumento' => [['descripcion' => $options['concept'] ?? 'Servicio de prueba', 'cantidad' => 1, 'ventaGravada' => $taxed, 'ventaExenta' => 0, 'ventaNoSuj' => 0]],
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
        'json_invalid' => ($options['annulled'] ?? false) ? json_encode(['documento' => ['codigoGeneracion' => $id['codigoGeneracion']], 'identificacion' => ['fecAnula' => $options['annulmentDate'] ?? $id['fecEmi']]]) : null,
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

test('same month VAT annulments keep both dates and pair the positive document with its negative movement', function () {
    $user = vatBookUser($this);
    $document = vatBookDocument(['type' => '01', 'date' => '2026-12-01']);
    storeVatBookDte($document, ['annulled' => true, 'annulmentDate' => '2026-12-03']);
    storeVatBookDte(vatBookDocument(['type' => '01', 'date' => '2026-12-02']));
    $report = app(VatBookService::class)->build($user, vatBookFilters(['document_type' => '01']));

    expect(array_column($report['rows'], 'total'))->toBe([11300, -11300, 11300]);
    expect(array_column($report['rows'], 'date'))->toBe(['2026-12-01', '2026-12-03', '2026-12-02']);
    expect($report['rows'][1])->toMatchArray(['uuid' => $document['identificacion']['codigoGeneracion'], 'reversal' => true, 'previousMonth' => false]);
    expect($report['totals'])->toMatchArray(['total' => 11300, 'vat' => 1300, 'taxed' => 11300]);
    $day = app(VatBookService::class)->build($user, vatBookFilters(['document_type' => '01', 'from' => '2026-12-03', 'to' => '2026-12-03']));
    expect(array_column($day['rows'], 'total'))->toBe([-11300]);
});

test('cross month VAT reversals affect only their annulment period and are blue in Excel and PDF', function () {
    $user = vatBookUser($this);
    $document = vatBookDocument(['type' => '01', 'date' => '2026-11-25']);
    $id = storeVatBookDte($document, ['annulled' => true, 'annulmentDate' => '2026-12-02']);
    $service = app(VatBookService::class);
    $november = $service->build($user, vatBookFilters(['document_type' => '01', 'from' => '2026-11-01', 'to' => '2026-11-30']));
    $december = $service->build($user, vatBookFilters(['document_type' => '01']));
    expect($november['totals']['total'])->toBe(11300);
    expect($december['rows'])->toHaveCount(1);
    expect($december['rows'][0])->toMatchArray(['total' => -11300, 'vat' => -1300, 'date' => '2026-12-02', 'originalDate' => '2026-11-25', 'previousMonth' => true]);
    expect($december['totals']['total'])->toBe(-11300);
    $this->getJson(route('contaduria.reportes.libro-iva.documento', ['id' => $id] + vatBookFilters(['document_type' => '01'])))->assertOk();
    $export = app(VatBookExportService::class);
    File::ensureDirectoryExists(storage_path('framework/testing'));
    $target = storage_path('framework/testing/vat-annulment.xlsx');
    $export->xlsx($december, $target);
    $book = IOFactory::load($target);
    expect($book->getActiveSheet()->getCell('N7')->getCalculatedValue())->toEqual(-113);
    expect($book->getActiveSheet()->getStyle('A7')->getFill()->getStartColor()->getARGB())->toBe('FFDDF2FC');
    $book->disconnectWorksheets();
    $stream = fopen('php://temp', 'w+');
    $export->csv($december, $stream);
    rewind($stream);
    $csv = stream_get_contents($stream);
    fclose($stream);
    expect($csv)->toContain('ANULACIÓN DE OTRO MES')->toContain('-113.00')->not->toContain("'-113.00");
    expect(view('reportes.iva-pdf', ['report' => $december])->render())->toContain('bgcolor="#DDF2FC"');
    File::put(storage_path('framework/testing/vat-annulment.pdf'), $export->pdf($december));
});

test('VAT review blocks an annulment without a verifiable date instead of inventing one', function () {
    $user = vatBookUser($this);
    $id = storeVatBookDte(vatBookDocument(), ['annulled' => true]);
    DB::connection('dtesantacecilia')->table('public.dte_json')->where('id', $id)->update(['json_invalid' => null]);
    $review = app(VatBookService::class)->review($user, vatBookFilters());
    expect($review['ready'])->toBeFalse();
    expect(implode(' ', $review['issues'][0]['messages']))->toContain('fecha de anulación');
});

test('CCF annulments use the confirmed processing date instead of the original date embedded in the event', function () {
    $user = vatBookUser($this);
    $document = vatBookDocument(['type' => '03', 'date' => '2026-11-25']);
    $id = storeVatBookDte($document, ['annulled' => true]);
    $eventUuid = (string) Str::uuid();
    DB::connection('dtesantacecilia')->table('public.dte_json')->where('id', $id)->update([
        'json_invalid' => json_encode(['identificacion' => ['codigoGeneracion' => $eventUuid, 'fecEmi' => '2026-11-25'], 'documento' => ['codigoGeneracion' => $document['identificacion']['codigoGeneracion']]]),
        'respuesta_invalid' => json_encode(['body' => ['estado' => 'PROCESADO', 'codigoGeneracion' => $eventUuid, 'fhProcesamiento' => '02/12/2026 09:00:00']]),
    ]);
    $report = app(VatBookService::class)->build($user, vatBookFilters());
    expect($report['rows'])->toHaveCount(1);
    expect($report['rows'][0])->toMatchArray(['date' => '2026-12-02', 'originalDate' => '2026-11-25', 'previousMonth' => true, 'total' => -11300, 'taxed' => -10000, 'vat' => -1300]);
});

test('consumer books preserve recipients and concepts and optionally summarize all registers together by issue time', function () {
    $user = vatBookUser($this);
    $first = vatBookDocument(['type' => '01', 'sequence' => 1, 'client' => 'Ana Rodríguez', 'concept' => 'Cuaderno', 'time' => '08:00:00']);
    $last = vatBookDocument(['type' => '01', 'register' => 'P004', 'sequence' => 2, 'client' => 'José Pérez', 'concept' => 'Lapicero', 'time' => '16:00:00']);
    storeVatBookDte($last);
    storeVatBookDte($first);
    storeVatBookDte(vatBookDocument(['type' => '01', 'sequence' => 9, 'time' => '15:00:00']), ['annulled' => true]);
    storeVatBookDte(vatBookDocument(['type' => '01', 'sequence' => 8, 'time' => '12:00:00']));
    storeVatBookDte(vatBookDocument(['type' => '01', 'date' => '2026-12-10']));
    storeVatBookDte(vatBookDocument(['type' => '01', 'date' => '2026-12-11']), ['pending' => true]);
    storeVatBookDte(vatBookDocument(['type' => '01', 'date' => '2026-12-12']), ['state' => 'RECHAZADO']);
    storeVatBookDte(vatBookDocument(['type' => '01', 'environment' => '00']));
    storeVatBookDte(vatBookDocument(['type' => '11']));
    $report = app(VatBookService::class)->build($user, vatBookFilters(['document_type' => '01', 'include_daily_summary' => true, 'include_dte_range' => true]));

    expect($report['rows'])->toHaveCount(6);
    expect($report['count'])->toBe(5);
    expect($report['annulled'])->toBe(1);
    expect($report['rows'][0])->toMatchArray(['number' => $first['identificacion']['numeroControl'], 'client' => 'Ana Rodríguez', 'concept' => 'Cuaderno']);
    expect($report['summaries'][0]['rows'])->toHaveCount(2);
    expect($report['summaries'][0]['rows'][0])->toBe(['09/12/2026', '4', '1', '0.00', '0.00', '339.00', '39.00', '339.00']);
    expect($report['summaries'][1]['rows'][0])->toBe(['09/12/2026', $first['identificacion']['numeroControl'], $first['identificacion']['codigoGeneracion'],
        $last['identificacion']['numeroControl'], $last['identificacion']['codigoGeneracion'], '0.00', '0.00', '339.00', '39.00', '339.00']);
    expect($report['table']['headers'])->not->toContain('Caja');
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

test('consumer details keep daily totals in PDF and only the final total in CSV and Excel', function () {
    $user = vatBookUser($this);
    for ($index = 0; $index < 41; $index++) {
        storeVatBookDte(vatBookDocument(['type' => '01']), ['annulled' => $index === 40]);
    }
    storeVatBookDte(vatBookDocument(['type' => '01', 'date' => '2026-12-10', 'register' => 'P002']));
    storeVatBookDte(vatBookDocument(['type' => '01', 'date' => '2026-12-10', 'register' => 'P004']));
    $report = app(VatBookService::class)->build($user, vatBookFilters(['document_type' => '01']));

    expect($report['count'])->toBe(43);
    expect($report['rows'])->toHaveCount(44);
    expect($report['rows'][39])->not->toHaveKey('dayTotal');
    expect($report['rows'][41]['dayTotal'])->toMatchArray(['taxed' => 452000, 'vat' => 52000, 'total' => 452000]);
    expect($report['rows'][43]['dayTotal'])->toMatchArray(['taxed' => 22600, 'vat' => 2600, 'total' => 22600]);
    expect($report['totals']['total'])->toBe(474600);
    $first = array_replace($report, ['rows' => array_slice($report['rows'], 0, 40)]);
    $last = array_replace($report, ['rows' => array_slice($report['rows'], 40)]);
    expect(view('reportes.iva-pdf', ['report' => $first, 'pdfLast' => false])->render())->not->toContain('TOTAL DEL DÍA');
    $html = view('reportes.iva-pdf', ['report' => $last, 'pdfOffset' => 40, 'pdfFirst' => false])->render();
    expect(substr_count($html, 'TOTAL DEL DÍA'))->toBe(2);
    expect($html)->toContain('TOTAL DEL DÍA 09/12/2026')->toContain('TOTAL DEL DÍA 10/12/2026')->toContain('TOTAL GENERAL');
    $export = app(VatBookExportService::class);
    $stream = fopen('php://temp', 'w+');
    $export->csv($report, $stream);
    rewind($stream);
    $days = [];
    $finalTotals = 0;
    $documents = 0;
    while (($line = fgetcsv($stream, null, ',', '"', '')) !== false) {
        if (str_starts_with($line[0] ?? '', 'TOTAL DEL DÍA ')) {
            $days[] = [$line[0], $line[13]];
        }
        if (($line[0] ?? '') === 'TOTAL GENERAL') {
            $finalTotals++;
        }
        if (ctype_digit($line[0] ?? '')) {
            $documents++;
        }
    }
    fclose($stream);
    expect($days)->toBe([]);
    expect($finalTotals)->toBe(1);
    expect($documents)->toBe(44);
    File::ensureDirectoryExists(storage_path('framework/testing'));
    $path = storage_path('framework/testing/consumer-day-totals.xlsx');
    $export->xlsx($report, $path);
    $book = IOFactory::load($path);
    $sheet = $book->getActiveSheet();
    expect($sheet->getCell('A51')->getValue())->toBe('TOTAL GENERAL');
    expect($sheet->getCell('N51')->getCalculatedValue())->toEqual(4746);
    $labels = array_column($sheet->toArray(), 0);
    expect(count(array_filter($labels, fn ($label): bool => is_string($label) && str_starts_with($label, 'TOTAL DEL DÍA '))))->toBe(0);
    expect(count(array_filter($labels, fn ($label): bool => $label === 'TOTAL GENERAL')))->toBe(1);
    $book->disconnectWorksheets();
    File::put(storage_path('framework/testing/consumer-day-totals.pdf'), $export->pdf($report));
});

test('consumer summaries are optional independent documents and are never appended to the detail', function () {
    $user = vatBookUser($this);
    storeVatBookDte(vatBookDocument(['type' => '01', 'client' => 'María Flores', 'concept' => 'Libro de lectura']));
    $service = app(VatBookService::class);
    $export = app(VatBookExportService::class);
    File::ensureDirectoryExists(storage_path('framework/testing'));
    foreach ([[false, false, []], [true, false, ['Resumen diario']], [false, true, ['Primer y último DTE']], [true, true, ['Resumen diario', 'Primer y último DTE']]] as $index => [$daily, $range, $sheets]) {
        $filters = vatBookFilters(['document_type' => '01', 'include_daily_summary' => $daily, 'include_dte_range' => $range]);
        $report = $service->build($user, $filters);
        expect($report['rows'])->toHaveCount(1);
        expect(array_column($report['summaries'], 'sheet'))->toBe($sheets);
        $html = view('reportes.iva-pdf', compact('report'))->render();
        expect($html)->toContain('María Flores')->toContain('Libro de lectura');
        expect($html)->not->toContain('Resumen por día')->not->toContain('Primer y último DTE del día');
        $stream = fopen('php://temp', 'w+');
        $export->csv($report, $stream);
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        expect($csv)->toContain('María Flores')->toContain('Libro de lectura');
        expect($csv)->not->toContain('Resumen por día')->not->toContain('Primer y último DTE del día');
        $path = storage_path('framework/testing/consumer-options-'.$index.'.xlsx');
        $export->xlsx($report, $path);
        $book = IOFactory::load($path);
        expect($book->getSheetNames())->toBe(['Consumidor final']);
        expect($book->getActiveSheet()->getCell('G7')->getValue())->toBe('María Flores');
        expect($book->getActiveSheet()->getCell('H7')->getValue())->toBe('Libro de lectura');
        $book->disconnectWorksheets();
        foreach ($report['summaries'] as $summaryIndex => $summary) {
            $separate = $export->summaryDocument($report, $summary);
            expect($separate['table']['headers'])->not->toContain('Cliente del primer DTE')->not->toContain('Concepto del último DTE');
            $summaryHtml = view('reportes.iva-summary-pdf', ['report' => $separate])->render();
            expect($summaryHtml)->toContain($summary['title'])->toContain('TOTAL GENERAL')->not->toContain('María Flores')->not->toContain('Libro de lectura');
            $summaryPath = storage_path('framework/testing/consumer-summary-'.$index.'-'.$summaryIndex.'.xlsx');
            $export->xlsx($separate, $summaryPath);
            $book = IOFactory::load($summaryPath);
            expect($book->getSheetNames())->toBe([$summary['sheet']]);
            $book->disconnectWorksheets();
        }
        if ($daily && $range) {
            File::put(storage_path('framework/testing/consumer-options.pdf'), $export->pdf($export->summaryDocument($report, $report['summaries'][1])));
        }
    }
    $this->getJson(route('contaduria.reportes.libro-iva.revisar', vatBookFilters(['document_type' => '01', 'include_daily_summary' => 'invalid'])))->assertUnprocessable()->assertJsonValidationErrors('include_daily_summary');
    $this->getJson(route('contaduria.reportes.libro-iva.revisar', vatBookFilters(['include_daily_summary' => 1, 'include_dte_range' => 1])))->assertOk()
        ->assertJsonMissingPath('filters.include_daily_summary')->assertJsonMissingPath('filters.include_dte_range');
});

test('selected consumer summaries download in separate PDF CSV and Excel files inside a ZIP', function (string $format) {
    $user = vatBookUser($this);
    storeVatBookDte(vatBookDocument(['type' => '01', 'client' => 'María Flores', 'concept' => 'Libro de lectura']));
    $filters = vatBookFilters(['document_type' => '01', 'format' => $format, 'include_daily_summary' => true, 'include_dte_range' => true]);
    $report = app(VatBookService::class)->build($user, $filters);
    $path = app(VatBookExportService::class)->archive($report);
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    try {
        expect($zip->numFiles)->toBe(3);
        foreach (['detalle', 'resumen-diario', 'primer-ultimo-dte'] as $index => $name) {
            $entry = 'libro-iva-01-2026-12-01-2026-12-14-'.$name.'.'.$format;
            $bytes = $zip->getFromName($entry);
            expect($bytes)->toBeString();
            File::ensureDirectoryExists(storage_path('framework/testing'));
            $file = storage_path('framework/testing/separate-'.$name.'.'.$format);
            File::put($file, $bytes);
            if ($format === 'pdf') {
                expect($bytes)->toStartWith('%PDF-');
            } elseif ($format === 'csv') {
                expect($bytes)->toContain('113.00');
                if ($name === 'detalle') {
                    expect($bytes)->toContain('María Flores')->not->toContain('Primer DTE');
                } else {
                    expect($bytes)->not->toContain('María Flores')->not->toContain('Libro de lectura');
                }
                if ($name === 'primer-ultimo-dte') {
                    expect($bytes)->toContain('Primer DTE')->toContain('Último DTE')->toContain('Gravado (IVA incluido)')->toContain('Exento');
                }
            } else {
                $book = IOFactory::load($file);
                expect($book->getSheetNames())->toBe([['Consumidor final', 'Resumen diario', 'Primer y último DTE'][$index]]);
                if ($name === 'primer-ultimo-dte') {
                    expect($book->getActiveSheet()->getCell('J4')->getCalculatedValue())->toEqual(113);
                    expect($book->getActiveSheet()->getCell('J5')->getCalculatedValue())->toEqual(113);
                }
                $book->disconnectWorksheets();
            }
        }
    } finally {
        $zip->close();
        unlink($path);
    }
    $response = $this->get(route('contaduria.reportes.libro-iva', $filters))->assertOk()->assertDownload()->assertHeader('Content-Type', 'application/zip');
    $download = $response->baseResponse;
    expect($download)->toBeInstanceOf(BinaryFileResponse::class);
    $response->assertHeader('Content-Length', (string) filesize($download->getFile()->getPathname()));
    unlink($download->getFile()->getPathname());
})->with(['pdf', 'csv', 'xlsx']);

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
    expect($book->getActiveSheet()->getCell('N7')->getCalculatedValue())->toEqual(113);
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

test('VAT review lists every inconsistent DTE with precise stored comparisons and blocks direct exports', function () {
    vatBookUser($this);
    $first = vatBookDocument();
    $firstId = storeVatBookDte($first, ['uuid' => Str::upper((string) Str::uuid())]);
    $second = vatBookDocument(['type' => '01', 'summary' => ['totalIva' => null]]);
    $secondId = storeVatBookDte($second);
    $third = vatBookDocument();
    $thirdId = storeVatBookDte($third);
    $db = DB::connection('dtesantacecilia');
    $reply = json_decode($db->table('public.dte_json')->where('id', $thirdId)->value('respuesta2'), true);
    unset($reply['body']['respuestaHacienda']['selloRecibido']);
    $db->table('public.dte_json')->where('id', $thirdId)->update(['respuesta2' => json_encode($reply)]);
    $before = $db->table('public.dte_json')->orderBy('id')->get()->toJson();

    $response = $this->getJson(route('contaduria.reportes.libro-iva.revisar', vatBookFilters()))
        ->assertOk()->assertJsonPath('ready', false)->assertJsonCount(3, 'issues')->assertHeader('Cache-Control', 'no-store, private');
    $issues = collect($response->json('issues'))->keyBy('id');
    expect(collect($issues->get($firstId)['checks'])->firstWhere('label', 'UUID del registro y del documento'))->toBe(['label' => 'UUID del registro y del documento', 'ok' => false,
        'expected' => $first['identificacion']['codigoGeneracion'], 'actual' => $db->table('public.dte_json')->where('id', $firstId)->value('dte_id'),
        'hint' => 'Comparar dte_id con identificacion.codigoGeneracion.']);
    expect(implode(' ', $issues->get($secondId)['messages']))->toContain('no conserva el IVA incluido');
    expect(implode(' ', $issues->get($thirdId)['messages']))->toContain('Sello de recepción: sin dato');
    $this->getJson(route('contaduria.reportes.libro-iva', vatBookFilters(['format' => 'csv'])))->assertUnprocessable()->assertJsonValidationErrors('vat_book_review');
    expect($db->table('public.dte_json')->orderBy('id')->get()->toJson())->toBe($before);
    Http::assertNothingSent();
});

test('VAT review reports differing fiscal fields and both documents sharing an ambiguous control', function () {
    vatBookUser($this);
    $doc = vatBookDocument();
    storeVatBookDte($doc);
    $copy = $doc;
    $copy['resumen']['totalPagar'] = 114;
    storeVatBookDte($copy);
    $other = vatBookDocument();
    storeVatBookDte($other);
    $duplicate = $other;
    $duplicate['identificacion']['codigoGeneracion'] = Str::upper((string) Str::uuid());
    storeVatBookDte($duplicate);

    $response = $this->getJson(route('contaduria.reportes.libro-iva.revisar', vatBookFilters()))->assertOk()->assertJsonPath('ready', false)->assertJsonCount(3, 'issues');

    expect(implode(' ', $response->json('issues.0.messages')))->toContain('resumen.totalPagar');
    expect($response->json('issues.0.copies'))->toHaveCount(2);
    expect(implode(' ', $response->json('issues.1.messages')))->toContain('más de un código de generación');
    expect(implode(' ', $response->json('issues.2.messages')))->toContain('más de un código de generación');
});

test('VAT rechecking rereads corrected source data without retransmitting or mutating fiscal records', function () {
    vatBookUser($this);
    $doc = vatBookDocument();
    $id = storeVatBookDte($doc, ['uuid' => (string) Str::uuid()]);
    $this->getJson(route('contaduria.reportes.libro-iva.revisar', vatBookFilters()))->assertOk()->assertJsonPath('ready', false);
    DB::connection('dtesantacecilia')->table('public.dte_json')->where('id', $id)->update(['dte_id' => $doc['identificacion']['codigoGeneracion']]);

    $this->getJson(route('contaduria.reportes.libro-iva.revisar', vatBookFilters()))->assertOk()->assertJsonPath('ready', true)->assertJsonCount(0, 'issues');
    $this->get(route('contaduria.reportes.libro-iva', vatBookFilters(['format' => 'csv'])))->assertOk()->assertStreamed();
    Http::assertNothingSent();
});

test('VAT diagnostic and read only DTE endpoints enforce permissions period type and environment and omit signatures', function () {
    $this->getJson(route('contaduria.reportes.libro-iva.revisar', vatBookFilters()))->assertUnauthorized();
    $user = vatBookUser($this);
    $doc = vatBookDocument();
    $id = storeVatBookDte($doc, ['uuid' => (string) Str::uuid()]);
    $reply = json_decode(DB::connection('dtesantacecilia')->table('public.dte_json')->where('id', $id)->value('respuesta2'), true);
    $reply['body']['firma'] = 'SIGNATURE_MUST_NOT_BE_EXPOSED';
    DB::connection('dtesantacecilia')->table('public.dte_json')->where('id', $id)->update(['respuesta2' => json_encode($reply)]);
    $detail = $this->getJson(route('contaduria.reportes.libro-iva.documento', ['id' => $id] + vatBookFilters()))->assertOk()
        ->assertJsonPath('document.identificacion.numeroControl', $doc['identificacion']['numeroControl'])
        ->assertJsonMissingPath('document.firma')->assertJsonMissingPath('document.respuestaHacienda')->assertHeader('Cache-Control', 'no-store, private');
    expect($detail->getContent())->not->toContain('SIGNATURE_MUST_NOT_BE_EXPOSED');
    $diagnostic = $this->get(route('contaduria.reportes.libro-iva.diagnostico', vatBookFilters()))->assertOk()->assertDownload()
        ->assertJsonPath('ready', false)->assertJsonCount(1, 'issues');
    expect($diagnostic->json('issues.0.copies.0.checks'))->not->toBeEmpty();
    $outside = storeVatBookDte(vatBookDocument(['date' => '2026-11-01']));
    $testEnvironment = storeVatBookDte(vatBookDocument(['environment' => '00']));
    foreach ([$outside, $testEnvironment, 999999] as $unavailable) {
        $this->getJson(route('contaduria.reportes.libro-iva.documento', ['id' => $unavailable] + vatBookFilters()))->assertNotFound();
    }
    $user->roles()->sync([Role::query()->where('code', 'libreria')->sole()->id]);
    foreach (['revisar', 'diagnostico', 'documento'] as $endpoint) {
        $this->getJson(route('contaduria.reportes.libro-iva.'.$endpoint, ['id' => $id] + vatBookFilters()))->assertForbidden();
    }
    Http::assertNothingSent();
});
