<?php

use App\Http\Middleware\ResolvePuntoVentaById;
use App\Models\Role;
use App\Models\User;
use App\Services\Libreria\SaleService;
use App\Services\Reports\AccountingReportService;
use App\Services\Reports\DocumentReportService;
use App\Services\Reports\JournalGroupingService;
use App\Services\Reports\ReportExportService;
use Database\Seeders\ReportControlSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

require_once __DIR__.'/../Fixtures/ReceiptDatabase.php';

uses(TestCase::class);

beforeEach(function () {
    $this->withoutVite();
});

function prepareDocumentReports(TestCase $test): User
{
    $user = prepareReceipts($test);
    app()->instance(ResolvePuntoVentaById::class, new ResolvePuntoVentaById);
    (require database_path('migrations/2026_12_02_135558_create_report_settings_table.php'))->up();
    $test->seed(ReportControlSeeder::class);
    $legacy = DB::connection('receipt_legacy');
    $legacy->statement('ALTER TABLE public.ventas ADD COLUMN fecha_sistema TEXT');
    $legacy->statement('ALTER TABLE public.ventas ADD COLUMN id_usuario INTEGER');
    $legacy->statement('ALTER TABLE public.ventas ADD COLUMN id_cliente INTEGER');
    $legacy->statement('ALTER TABLE public.ventas ADD COLUMN sello_recepcion TEXT');
    $legacy->statement('CREATE TABLE public.metodos_pago_venta (id INTEGER PRIMARY KEY, id_venta INTEGER, forma_pago TEXT, efectivo NUMERIC, remesa NUMERIC, tarjetac NUMERIC, tarjetad NUMERIC, cheque NUMERIC, bitcoin NUMERIC, linea NUMERIC, qr NUMERIC)');
    $legacy->statement('CREATE TABLE public.productos (id_producto INTEGER PRIMARY KEY, p_costo NUMERIC, c_ing TEXT, c_inv TEXT, tipo_prod TEXT, iva2 TEXT)');
    $legacy->statement('ALTER TABLE public.productos_vendidos ADD COLUMN id_producto INTEGER');
    $legacy->statement('ALTER TABLE public.productos_vendidos ADD COLUMN precio_individual NUMERIC');
    $legacy->statement('ALTER TABLE public.productos_vendidos ADD COLUMN cantidad_vendida NUMERIC');
    $legacy->statement('ALTER TABLE public.productos_vendidos ADD COLUMN cuenta_cargo TEXT');
    $legacy->statement('ALTER TABLE public.productos_vendidos ADD COLUMN cuenta_abono TEXT');

    return $user;
}

function documentReportFilters(array $overrides = []): array
{
    return array_replace(['from' => '2026-11-20', 'to' => '2026-11-20', 'register' => 'all', 'origin' => 'v2', 'status' => 'vigentes', 'format' => 'pdf', 'view' => 'detalle'], $overrides);
}

function documentReportSale(User $user, array $overrides = []): int
{
    $input = dteSalePayload();
    $input['requestKey'] = (string) Str::uuid();
    $input['document']['date'] = '2026-11-20';
    $input['payments'] = [['method' => '01', 'amount' => '30'], ['method' => '02', 'amount' => '30']];

    return app(SaleService::class)->generate(array_replace($input, $overrides), $user);
}

function legacyDocumentReportSale(string $uuid, string $number = 'DTE-01-S004P001-000000000000001'): int
{
    $db = DB::connection('receipt_legacy');
    $id = $db->table('public.ventas')->insertGetId(['numero_factura' => $uuid, 'numero_control' => $number, 'fecha_sistema' => '2026-11-20',
        'operacion' => '1', 'total' => 10, 'id_cliente' => 8, 'id_usuario' => 1]);
    $db->table('public.metodos_pago_venta')->insert(['id' => $id, 'id_venta' => $id, 'forma_pago' => '01', 'efectivo' => 10]);
    $db->table('public.productos_vendidos')->insert(['id_ventas' => $id, 'nombre_producto' => 'Servicio anterior', 'id_producto' => 1,
        'precio_individual' => 10, 'cantidad_vendida' => 1, 'cuenta_cargo' => '11010101', 'cuenta_abono' => '5101']);

    return $id;
}

function annulDocumentReportSale(int $journalId, User $user, string $date = '2026-11-20'): void
{
    $journal = DB::table('libreria.venta_dtes')->find($journalId);
    DB::table('libreria.ventas')->where('id', $journal->venta_id)->update(['estado' => 'ANULADO']);
    DB::table('libreria.venta_invalidaciones')->insert(['venta_dte_id' => $journalId, 'user_id' => $user->id,
        'codigo_generacion' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64), 'documento' => '{}', 'estado' => 'ACEPTADO',
        'sello_recepcion' => str_repeat('A', 40), 'confirmada_at' => $date.' 12:00:00', 'aplicada_at' => $date.' 12:00:00']);
}

test('sales reports use only V2 payments and show annulments without counting refunds', function () {
    $user = prepareDocumentReports($this);
    $id = documentReportSale($user);
    $journal = DB::table('libreria.venta_dtes')->find($id);
    legacyDocumentReportSale(' '.strtolower($journal->codigo_generacion).' ', $journal->numero_control);
    legacyDocumentReportSale((string) Str::uuid());
    $service = app(DocumentReportService::class);

    $report = $service->build($user, 'contaduria', 'ventas', documentReportFilters());

    expect($report['rows'])->toHaveCount(1);
    expect($report['summary'])->toMatchArray(['total' => 5650, 'collected' => 5650, 'credit' => 0, 'unverified' => 0, 'methods' => ['01' => 2650, '02' => 3000]]);
    expect($report['rows'][0])->toMatchArray(['exempt' => 0, 'taxed' => 5650, 'vat' => 650, 'fiscalIssue' => null]);
    annulDocumentReportSale($id, $user);
    $annulled = $service->build($user, 'contaduria', 'ventas', documentReportFilters(['status' => 'todos']));
    expect($annulled['summary'])->toMatchArray(['total' => 0, 'collected' => 0, 'annulled' => 1, 'annulledAmount' => 5650]);
    Http::assertNothingSent();
});

test('credit reports show the amount pending at issue independently from collections', function () {
    $user = prepareDocumentReports($this);
    DB::table('libreria.clientes')->where('id', 1)->update(['credito' => true, 'cuenta_contable' => '110201010101']);
    documentReportSale($user, ['operation' => '2', 'payments' => [['method' => '01', 'amount' => '10']]]);
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'v2']));

    expect($report['summary'])->toMatchArray(['total' => 5650, 'collected' => 1000, 'credit' => 4650]);
});

test('sale annulments retain historical costs and create balanced negative entries in their own period', function () {
    $user = prepareDocumentReports($this);
    DB::table('public.productos')->where('id_producto', 1)->update(['c_inv' => '11030101']);
    $id = documentReportSale($user);
    $inventory = DB::table('libreria.venta_dtes')->where('id', $id)->value('inventario_doc_id');
    DB::statement('CREATE TABLE inv.inv_kardex (doc_id INTEGER, producto_id INTEGER, tipo_mov TEXT, propiedad TEXT, costo_total_mov NUMERIC)');
    DB::table('inv.inv_kardex')->insert(['doc_id' => $inventory, 'producto_id' => 1, 'tipo_mov' => 'VENTA', 'propiedad' => 'PROPIO', 'costo_total_mov' => '7.50']);
    annulDocumentReportSale($id, $user, '2026-12-02');
    $service = app(DocumentReportService::class);
    $november = $service->build($user, 'contaduria', 'ventas', documentReportFilters());
    $december = $service->build($user, 'contaduria', 'ventas', documentReportFilters(['from' => '2026-12-01', 'to' => '2026-12-14']));
    expect($november['summary']['total'])->toBe(5650);
    expect($december['rows'])->toHaveCount(1);
    expect($december['rows'][0])->toMatchArray(['date' => '2026-12-02', 'total' => -5650, 'vat' => -650, 'previousMonth' => true, 'originalDate' => '2026-11-20']);
    $journal = app(AccountingReportService::class)->build($december);
    expect($journal['journalTotal'])->toBe(-6400);
    $cost = collect($journal['journal']['rows'])->firstWhere('0', config('reports.cost_account'));
    expect($cost[4])->toBe('-7.50');
    foreach ($journal['journal']['rows'] as $entry) {
        expect($entry[2])->toContain('ANULACIÓN DE OTRO MES')->toContain('2026-11-20')->toContain('2026-12-02');
    }
    $combined = $service->build($user, 'contaduria', 'ventas', documentReportFilters(['to' => '2026-12-14']));
    expect($combined['summary']['total'])->toBe(0);
    expect(app(AccountingReportService::class)->build($combined)['journalTotal'])->toBe(0);
    $library = $service->build($user, 'libreria', 'ventas', documentReportFilters(['register' => 'P004', 'status' => 'todos']));
    expect($library['rows'])->toHaveCount(1);
    expect($library['summary']['total'])->toBe(0);
});

test('receipt annulments pair within a month and appear alone in blue when reversing an earlier month', function (string $date, string $from, string $to, bool $previousMonth) {
    $user = prepareDocumentReports($this);
    $this->postJson(route('libreria.recibos.store'), receiptPayload())->assertCreated();
    DB::table('libreria.receipts')->update(['status' => 'ANULADO', 'annulled_at' => $date.' 12:00:00']);
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'recibos', documentReportFilters(['from' => $from, 'to' => $to]));
    expect(array_column($report['rows'], 'total'))->toBe($previousMonth ? [-1000] : [1000, -1000]);
    $negative = $report['rows'][$previousMonth ? 0 : 1];
    expect($negative)->toMatchArray(['date' => $date, 'reversal' => true, 'previousMonth' => $previousMonth]);
    $journal = app(AccountingReportService::class)->build($report);
    expect($journal['journalTotal'])->toBe($previousMonth ? -1000 : 0);
    if ($previousMonth) {
        $export = app(ReportExportService::class);
        File::ensureDirectoryExists(storage_path('framework/testing'));
        $target = storage_path('framework/testing/receipt-annulment.xlsx');
        $export->xlsx($report, $target);
        $book = IOFactory::load($target);
        expect($book->getActiveSheet()->getStyle('A6')->getFill()->getStartColor()->getARGB())->toBe('FFDDF2FC');
        expect($book->getActiveSheet()->getCell('M6')->getCalculatedValue())->toEqual(-10);
        $book->disconnectWorksheets();
        File::put(storage_path('framework/testing/receipt-annulment.pdf'), $export->pdf($report));
        expect(view('reportes.pdf', ['report' => $journal, 'export' => $export])->render())->toContain('bgcolor="#DDF2FC"');
    }
})->with([
    'same month' => ['2026-11-23', '2026-11-20', '2026-11-25', false],
    'another month' => ['2026-12-02', '2026-12-01', '2026-12-14', true],
]);

test('receipts include original mixed payments once and never count their legacy integration copies', function () {
    $user = prepareDocumentReports($this);
    $input = receiptPayload();
    $input['recipient']['name'] = 'Persona, con observación';
    $input['payments'] = [['method' => '01', 'amount' => '8'], ['method' => '02', 'amount' => '5']];
    $this->postJson(route('libreria.recibos.store'), $input)->assertCreated();
    expect(DB::connection('receipt_legacy')->table('public.recibos')->count())->toBe(2);
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'recibos', documentReportFilters());

    expect($report['rows'])->toHaveCount(1);
    expect($report['summary'])->toMatchArray(['total' => 1000, 'collected' => 1000, 'methods' => ['01' => 500, '02' => 500]]);
    $journal = app(AccountingReportService::class)->build($report);
    expect($journal['journalTotal'])->toBe(1000);
    expect($journal['journal']['headers'])->toBe(['CUENTA', 'CONCEPTO1', 'CONCEPTO2', 'CONTRA', 'CARGO', 'ABONO']);
    expect($journal['journal']['rows'][0][0])->toBe('11010101');
});

test('V2 reports ignore historical documents and do not require legacy or external DTE connections', function () {
    $user = prepareDocumentReports($this);
    documentReportSale($user);
    $this->postJson(route('libreria.recibos.store'), receiptPayload())->assertCreated();
    legacyDocumentReportSale((string) Str::uuid());
    DB::connection('receipt_legacy')->table('public.recibos')->insert(['fecha_sistema' => '2026-11-20', 'numero_caja' => 'P003', 'precio' => 99,
        'tarjeta' => false, 'codigo_recibo' => 'Legacy payment', 'nombre_cliente' => 'Legacy person']);
    config(['receipts.legacy_connection' => 'missing_reports_connection',
        'database.connections.dtesantacecilia' => ['driver' => 'sqlite', 'database' => '/nonexistent/report-dte.sqlite', 'prefix' => '']]);
    DB::purge('dtesantacecilia');
    $service = app(DocumentReportService::class);
    $sales = $service->build($user, 'contaduria', 'ventas', documentReportFilters());
    $receipts = $service->build($user, 'contaduria', 'recibos', documentReportFilters());

    expect($sales['rows'])->toHaveCount(1);
    expect($sales['summary']['total'])->toBe(5650);
    expect($receipts['rows'])->toHaveCount(1);
    expect($receipts['summary']['total'])->toBe(1000);
    expect(array_column($sales['rows'], 'source'))->toBe(['V2']);
    expect(array_column($receipts['rows'], 'source'))->toBe(['V2']);
});

test('library report downloads enforce the current IP register permission and PDF restriction', function () {
    prepareDocumentReports($this);
    $user = User::factory()->create();
    $user->roles()->attach(Role::query()->where('code', 'libreria')->sole());
    config(['puntoventa' => ['127.0.0.1' => 'P002']]);
    $this->actingAs($user)->get(route('libreria.reportes.index'))->assertOk()->assertSee('P002');
    $this->getJson(route('libreria.reportes.download', ['kind' => 'ventas'] + documentReportFilters(['register' => 'P001'])))->assertForbidden();
    $this->getJson(route('libreria.reportes.download', ['kind' => 'ventas'] + documentReportFilters(['register' => 'P002', 'format' => 'csv'])))->assertUnprocessable();
    $this->getJson(route('contaduria.reportes.download', ['kind' => 'ventas'] + documentReportFilters()))->assertForbidden();
    $user->roles()->detach();
    $this->getJson(route('libreria.reportes.download', ['kind' => 'ventas'] + documentReportFilters(['register' => 'P002'])))->assertForbidden();
});

test('report filters reject invalid dates formats periods and a document limit without returning partial exports', function () {
    $user = prepareDocumentReports($this);
    $route = fn (array $filters): string => route('contaduria.reportes.download', ['kind' => 'ventas'] + $filters);
    $this->getJson($route(documentReportFilters(['from' => '2026-11-21'])))->assertUnprocessable();
    $this->getJson($route(documentReportFilters(['to' => '2027-01-01'])))->assertUnprocessable();
    $this->getJson($route(documentReportFilters(['origin' => 'arbitrary', 'format' => 'html'])))->assertUnprocessable();
    $this->getJson($route(documentReportFilters(['from' => '2020-01-01'])))->assertUnprocessable();
    $this->from(route('contaduria.reportes.index'))->get($route(documentReportFilters(['format' => ['invalid']])))
        ->assertRedirect(route('contaduria.reportes.index'))->assertSessionHasErrors('format');
    $this->get(route('contaduria.reportes.index'))->assertOk();
    documentReportSale($user);
    config(['reports.max_documents' => 0]);
    $this->getJson($route(documentReportFilters(['origin' => 'v2'])))->assertUnprocessable();
});

test('CSV Excel and PDF use the same documents and protect identifiers and spreadsheet text', function () {
    $user = prepareDocumentReports($this);
    $input = receiptPayload();
    $input['recipient']['name'] = '=SUM(1+2)';
    $input['observation'] = "Con comas, y salto\nde línea.";
    $this->postJson(route('libreria.recibos.store'), $input)->assertCreated();
    $service = app(DocumentReportService::class);
    $report = $service->build($user, 'contaduria', 'recibos', documentReportFilters(['origin' => 'v2']));
    $export = app(ReportExportService::class);
    $stream = fopen('php://temp', 'w+b');
    $export->csv($report, $stream);
    rewind($stream);
    $csv = stream_get_contents($stream);
    fclose($stream);
    expect($csv)->toContain("'=SUM(1+2)")->toContain('Con comas, y salto');
    $directory = storage_path('framework/testing');
    File::ensureDirectoryExists($directory);
    $path = $directory.'/report-'.Str::uuid().'.xlsx';
    $export->xlsx($report, $path);
    try {
        $book = IOFactory::load($path);
        expect($book->getSheet(0)->getCell('F6')->getValue())->toBe('=SUM(1+2)');
        expect($book->getSheet(0)->getCell('F6')->getDataType())->toBe(DataType::TYPE_STRING);
        expect($book->getSheet(0)->getCell('M6')->getValue())->toEqual(10);
        expect($book->getSheet(0)->getCell('I6')->getValue())->toBe($input['observation']);
        $book->disconnectWorksheets();
    } finally {
        File::delete($path);
    }
    $pdf = $this->get(route('contaduria.reportes.download', ['kind' => 'recibos'] + documentReportFilters(['origin' => 'v2'])))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-');
    if (getenv('REPORT_PREVIEW') === '1') {
        file_put_contents($directory.'/report-receipts-preview.pdf', $pdf->getContent());
    }
});

test('report seed reruns preserve revocations and report only users see their menu without unrelated catalogues', function () {
    prepareDocumentReports($this);
    $role = Role::query()->where('code', 'libreria')->sole();
    $role->permissions()->detach(DB::table('permissions')->where('code', 'libreria.reportes.ventas')->value('id'));
    $this->seed(ReportControlSeeder::class);
    expect($role->permissions()->where('code', 'libreria.reportes.ventas')->exists())->toBeFalse();
    $user = User::factory()->create();
    $custom = Role::query()->create(['code' => 'reportes', 'name' => 'Reportes']);
    $custom->permissions()->attach(DB::table('permissions')->where('code', 'contaduria.reportes.recibos')->value('id'));
    $user->roles()->attach($custom);
    $this->actingAs($user)->get(route('contaduria.reportes.index'))->assertOk()->assertSee('Reporte de recibos')->assertDontSee('Catálogos');
});

test('native accounting uses historical kardex cost and posts the initial credit payment exactly once', function () {
    $user = prepareDocumentReports($this);
    DB::table('libreria.clientes')->where('id', 1)->update(['credito' => true, 'cuenta_contable' => '110201010101']);
    DB::table('public.productos')->where('id_producto', 1)->update(['c_inv' => '11030101']);
    $journalId = documentReportSale($user, ['operation' => '2', 'payments' => [['method' => '01', 'amount' => '10']]]);
    $inventory = DB::table('libreria.venta_dtes')->where('id', $journalId)->value('inventario_doc_id');
    DB::statement('CREATE TABLE inv.inv_kardex (doc_id INTEGER, producto_id INTEGER, tipo_mov TEXT, propiedad TEXT, costo_total_mov NUMERIC)');
    DB::table('inv.inv_kardex')->insert([
        ['doc_id' => $inventory, 'producto_id' => 1, 'tipo_mov' => 'VENTA', 'propiedad' => 'PROPIO', 'costo_total_mov' => '7.50'],
        ['doc_id' => $inventory, 'producto_id' => 1, 'tipo_mov' => 'VENTA', 'propiedad' => 'CONSIGNA', 'costo_total_mov' => '999'],
    ]);
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'v2']));
    $journal = app(AccountingReportService::class)->build($report);

    expect($journal['journalTotal'])->toBe(7400);
    $entries = collect($journal['journal']['rows']);
    expect($entries->firstWhere(0, '21090101')[5])->toBe('6.50');
    expect($entries->firstWhere(0, '11030101')[5])->toBe('7.50');
    expect($entries->firstWhere(0, '11010101')[4])->toBe('10.00');
    $stream = fopen('php://temp', 'w+b');
    app(ReportExportService::class)->csv($journal, $stream);
    rewind($stream);
    expect(stream_get_contents($stream))->toStartWith("\xEF\xBB\xBFCUENTA,CONCEPTO1,CONCEPTO2,CONTRA,CARGO,ABONO");
    fclose($stream);
    if (getenv('REPORT_PREVIEW') === '1') {
        File::ensureDirectoryExists(storage_path('framework/testing'));
        file_put_contents(storage_path('framework/testing/report-sales-preview.pdf'), app(ReportExportService::class)->pdf($report));
        file_put_contents(storage_path('framework/testing/report-journal-preview.pdf'), app(ReportExportService::class)->pdf($journal));
    }
    DB::table('inv.inv_kardex')->delete();
    expect(fn () => app(AccountingReportService::class)->build($report))->toThrow(ValidationException::class);
});

test('V2 accounting preserves credit fiscal VAT and blocks inconsistent fiscal documents', function () {
    $user = prepareDocumentReports($this);
    DB::table('public.productos')->where('id_producto', 1)->update(['tipo_prod' => 'S', 'unidad' => '99']);
    $document = dteSalePayload()['document'];
    $document['type'] = '03';
    $document['date'] = '2026-11-20';
    $client = ['id' => 1, 'name' => 'Fiscal client', 'documentType' => '36', 'document' => '06140000000000', 'nrc' => '1234567',
        'activity' => '12345', 'address' => 'Test address', 'department' => '05', 'municipality' => '01', 'district' => '96', 'phone' => '22223333', 'email' => 'client@example.test'];
    $id = documentReportSale($user, ['document' => $document, 'client' => $client]);
    $service = app(DocumentReportService::class);
    $report = $service->build($user, 'contaduria', 'ventas', documentReportFilters());
    $journal = app(AccountingReportService::class)->build($report);

    expect($report['rows'][0])->toMatchArray(['type' => '03', 'taxed' => 5000, 'vat' => 650, 'total' => 5650]);
    expect($journal['journalTotal'])->toBe(5650);
    expect(collect($journal['journal']['rows'])->firstWhere(0, '5101')[5])->toBe('50.00');
    expect(collect($journal['journal']['rows'])->firstWhere(0, '21090101')[5])->toBe('6.50');
    $stored = json_decode(DB::table('libreria.venta_dtes')->where('id', $id)->value('documento'), true);
    $stored['identificacion']['codigoGeneracion'] = (string) Str::uuid();
    DB::table('libreria.venta_dtes')->where('id', $id)->update(['documento' => json_encode($stored)]);
    $invalid = $service->build($user, 'contaduria', 'ventas', documentReportFilters());
    expect($invalid['rows'][0]['fiscalIssue'])->not->toBeNull();
    expect(fn () => app(AccountingReportService::class)->build($invalid))->toThrow(ValidationException::class);
    $report['filters']['status'] = 'anulados';
    expect(fn () => app(AccountingReportService::class)->build($report))->toThrow(ValidationException::class);
});

test('library keeps V2 only while accounting accepts V1 and combined origins', function () {
    $user = prepareDocumentReports($this);
    foreach (['v1', 'all'] as $origin) {
        $filters = documentReportFilters(['origin' => $origin]);
        $this->getJson(route('contaduria.reportes.download', ['kind' => 'ventas'] + $filters))->assertOk();
        $this->getJson(route('libreria.reportes.download', ['kind' => 'ventas'] + $filters))
            ->assertUnprocessable()->assertJsonValidationErrors('origin');
        expect(fn () => app(DocumentReportService::class)->build($user, 'libreria', 'ventas', $filters))->toThrow(ValidationException::class);
    }
});

test('accounting downloads stream real CSV and Excel files for the selected content', function () {
    prepareDocumentReports($this);
    $this->postJson(route('libreria.recibos.store'), receiptPayload())->assertCreated();
    $parameters = ['kind' => 'recibos'] + documentReportFilters(['origin' => 'v2', 'format' => 'csv', 'view' => 'partidas']);
    $csv = $this->get(route('contaduria.reportes.download', $parameters))->assertOk()->assertDownload();
    expect($csv->streamedContent())->toContain('CUENTA,CONCEPTO1,CONCEPTO2,CONTRA,CARGO,ABONO');
    $parameters['format'] = 'xlsx';
    $xlsx = $this->get(route('contaduria.reportes.download', $parameters))->assertOk()->assertDownload();
    expect($xlsx->streamedContent())->toStartWith('PK');
});

function prepareLegacyAccounting(TestCase $test): User
{
    $user = prepareDocumentReports($test);
    DB::table('public.productos')->where('id_producto', 1)->update(['tipo_prod' => 'S', 'unidad' => '99']);
    $db = DB::connection('receipt_legacy');
    $db->statement('ALTER TABLE public.productos ADD COLUMN codigo TEXT');
    $db->statement('ALTER TABLE public.productos_vendidos ADD COLUMN codigo_producto TEXT');
    $db->statement("ATTACH DATABASE ':memory:' AS inv");
    $db->statement('CREATE TABLE inv.inv_documentos (doc_id INTEGER PRIMARY KEY, doc_tipo TEXT, doc_numero TEXT, tipo_mov TEXT)');
    $db->statement('CREATE TABLE inv.inv_kardex (doc_id INTEGER, producto_id INTEGER, tipo_mov TEXT, propiedad TEXT, costo_total_mov NUMERIC, cantidad_salida NUMERIC)');
    $db->table('public.productos')->insert(['id_producto' => 1, 'codigo' => 'P1', 'p_costo' => 999, 'c_ing' => '5101', 'c_inv' => '11030101', 'tipo_prod' => 'S', 'iva2' => 'E']);
    $db->table('public.clientes')->updateOrInsert(['id' => 8], ['nombre' => 'Cliente V1']);

    return $user;
}

function legacyAccountingInvoice(array $options = []): int
{
    $db = DB::connection('receipt_legacy');
    $options += ['uuid' => (string) Str::uuid(), 'number' => 'DTE-01-S004P004-'.str_pad((string) ($db->table('public.ventas')->count() + 1), 15, '0', STR_PAD_LEFT),
        'date' => '2026-11-20', 'total' => '10.00', 'operation' => '1', 'goods' => false, 'cost' => null, 'debit' => '11010101', 'credit' => '5101'];
    $document = $options['document'] ?? ['identificacion' => ['tipoDte' => '01', 'codigoGeneracion' => trim($options['uuid']), 'numeroControl' => trim($options['number']), 'fecEmi' => $options['date']],
        'receptor' => ['nombre' => 'Cliente V1'],
        'cuerpoDocumento' => [['tipoItem' => $options['goods'] ? 1 : 2, 'codigo' => 'P1', 'cantidad' => 1, 'precioUni' => (float) $options['total'],
            'montoDescu' => 0, 'ventaExenta' => (float) $options['total'], 'ventaGravada' => 0, 'ventaNoSuj' => 0]],
        'resumen' => ['totalExenta' => (float) $options['total'], 'totalGravada' => 0, 'totalIva' => 0, 'montoTotalOperacion' => (float) $options['total']]];
    $id = $db->table('public.ventas')->insertGetId(['numero_factura' => $options['uuid'], 'numero_control' => $options['number'], 'fecha_sistema' => $options['date'],
        'operacion' => $options['operation'], 'total' => $options['total'], 'id_cliente' => 8, 'id_usuario' => 1, 'anulado' => $options['annulled'] ?? false], 'id_venta');
    $db->table('public.metodos_pago_venta')->insert(['id' => $id, 'id_venta' => $id, 'forma_pago' => '01', 'efectivo' => $options['total']]);
    $db->table('public.productos_vendidos')->insert(['id_ventas' => $id, 'nombre_producto' => 'Servicio V1', 'id_producto' => 1, 'codigo_producto' => 'P1',
        'precio_individual' => $options['total'], 'cantidad_vendida' => $document['cuerpoDocumento'][0]['cantidad'], 'cuenta_cargo' => $options['debit'], 'cuenta_abono' => $options['credit']]);
    if ($options['uuid'] !== '' && ! ($options['noFiscal'] ?? false)) {
        DB::connection('dtesantacecilia')->table('public.dte_json')->insert(['dte_id' => trim($options['uuid']), 'resultado' => json_encode($document)]);
    }
    if ($options['cost'] !== null) {
        $db->table('inv.inv_documentos')->insert(['doc_id' => $id, 'doc_tipo' => 'DTE-'.$document['identificacion']['tipoDte'], 'doc_numero' => $options['uuid'], 'tipo_mov' => 'VENTA']);
        $db->table('inv.inv_kardex')->insert(['doc_id' => $id, 'producto_id' => 1, 'tipo_mov' => 'VENTA', 'propiedad' => 'PROPIO',
            'cantidad_salida' => $document['cuerpoDocumento'][0]['cantidad'], 'costo_total_mov' => $options['cost']]);
    }

    return $id;
}

test('V1 negative sale copies identify the annulment date without being subtracted twice', function () {
    $user = prepareLegacyAccounting($this);
    $id = legacyAccountingInvoice(['annulled' => true]);
    $db = DB::connection('receipt_legacy');
    $original = $db->table('public.ventas')->where('id_venta', $id)->first();
    $db->table('public.ventas')->insert(['id_venta' => $id + 1, 'numero_control' => $original->numero_control, 'numero_factura' => $original->numero_factura,
        'total' => -10, 'anulado' => true, 'fecha_sistema' => '2026-12-02', 'operacion' => '05']);
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'all', 'from' => '2026-12-01', 'to' => '2026-12-14']));
    expect($report['rows'])->toHaveCount(1);
    expect($report['rows'][0])->toMatchArray(['source' => 'V1', 'total' => -1000, 'date' => '2026-12-02', 'previousMonth' => true]);
    expect($report['summary']['total'])->toBe(-1000);
    expect(app(AccountingReportService::class)->build($report)['journalTotal'])->toBe(-1000);
});

test('V1 receipt annulments use their audit date and remain distinct from V2 integration copies', function () {
    $user = prepareLegacyAccounting($this);
    $db = DB::connection('receipt_legacy');
    $id = $db->table('public.recibos')->insertGetId(['nombre_cliente' => 'Persona anterior', 'numero_caja' => 'P004', 'fecha_sistema' => '2026-11-20',
        'cuenta_cargo' => '11010101', 'cuenta_abono' => '5101', 'codigo_recibo' => 'Donación', 'precio' => 10, 'anulado' => true, 'tarjeta' => false]);
    $db->table('public.recibos_anulados')->insert(['id_recibo' => $id, 'fecha' => '2026-12-02 08:00:00']);
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'recibos', documentReportFilters(['origin' => 'all', 'from' => '2026-12-01', 'to' => '2026-12-14']));
    expect($report['rows'])->toHaveCount(1);
    expect($report['rows'][0])->toMatchArray(['source' => 'V1', 'total' => -1000, 'date' => '2026-12-02', 'previousMonth' => true]);
    expect(app(AccountingReportService::class)->build($report)['journalTotal'])->toBe(-1000);
});

test('combined accounting includes P004 V1 before bridge activation and groups the shared cash and income accounts', function () {
    $user = prepareLegacyAccounting($this);
    documentReportSale($user);
    legacyAccountingInvoice(['number' => 'DTE-01-S004P001-000000000000001']);
    legacyAccountingInvoice();
    $filters = documentReportFilters();
    unset($filters['origin']);
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'ventas', $filters);
    expect($report['rows'])->toHaveCount(3);
    expect($report['filters']['origin'])->toBe('all');
    expect($report['summary']['total'])->toBe(7650);
    $journal = app(AccountingReportService::class)->build($report);
    $entries = collect($journal['journal']['rows']);
    expect($entries->where(0, '11010101'))->toHaveCount(1);
    expect($entries->firstWhere(0, '11010101'))->toMatchArray([1 => 'Caja General', 4 => '76.50']);
    expect($entries->firstWhere(0, '5101')[5])->toBe('70.00');
    expect($entries->firstWhere(0, '21090101')[5])->toBe('6.50');
    expect($journal['journalTotal'])->toBe(7650);
    expect($entries->first()[2])->toContain('P001/P004', 'V1/V2');
    $v1 = app(DocumentReportService::class)->build($user, 'contaduria', 'ventas', array_replace($filters, ['origin' => 'v1', 'register' => 'P004']));
    expect($v1['rows'])->toHaveCount(1);
    Http::assertNothingSent();
});

test('V2 owns copies by normalized UUID and unique control even when V1 has another date', function () {
    $user = prepareLegacyAccounting($this);
    $id = documentReportSale($user);
    $native = DB::table('libreria.venta_dtes')->find($id);
    $document = json_decode($native->documento, true);
    legacyAccountingInvoice(['uuid' => ' '.strtolower($native->codigo_generacion).' ', 'number' => $native->numero_control, 'date' => '2026-11-19', 'total' => '56.50', 'document' => $document]);
    legacyAccountingInvoice(['uuid' => '', 'number' => ' '.$native->numero_control.' ', 'date' => '2026-11-19', 'total' => '56.50']);
    $service = app(DocumentReportService::class);
    foreach (['all', 'v1'] as $origin) {
        $report = $service->build($user, 'contaduria', 'ventas', documentReportFilters(['from' => '2026-11-19', 'to' => '2026-11-19', 'origin' => $origin]));
        expect($report['rows'])->toHaveCount(0);
    }
    $report = $service->build($user, 'contaduria', 'ventas', documentReportFilters(['from' => '2026-11-19', 'origin' => 'all']));
    expect($report['rows'])->toHaveCount(1);
    expect($report['summary']['total'])->toBe(5650);
    annulDocumentReportSale($id, $user);
    $report = $service->build($user, 'contaduria', 'ventas', documentReportFilters(['from' => '2026-11-19', 'origin' => 'all', 'status' => 'todos']));
    expect($report['summary']['annulled'])->toBe(1);
    expect($report['summary']['total'])->toBe(0);
});

test('contradictory identities are visible without counting their money and block the full journal', function () {
    $user = prepareLegacyAccounting($this);
    $id = documentReportSale($user);
    $native = DB::table('libreria.venta_dtes')->find($id);
    legacyAccountingInvoice(['uuid' => $native->codigo_generacion, 'number' => $native->numero_control, 'total' => '12.00']);
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'all']));
    expect($report['summary']['unverified'])->toBe(2);
    expect($report['summary']['total'])->toBe(0);
    expect($report['rows'][0]['identityIssue'])->not->toBeNull();
    expect(fn () => app(AccountingReportService::class)->build($report))->toThrow(ValidationException::class);
    expect(app(ReportExportService::class)->table($report)['rows'][0])->toContain($report['rows'][0]['identityIssue']);
});

test('receipt integration copies are excluded but separate V1 abonos sharing invoice name date and amount remain', function () {
    $user = prepareLegacyAccounting($this);
    $input = receiptPayload();
    $input['payments'] = [['method' => '01', 'amount' => '8'], ['method' => '02', 'amount' => '5']];
    $this->postJson(route('libreria.recibos.store'), $input)->assertCreated();
    $db = DB::connection('receipt_legacy');
    foreach ([1, 2] as $index) {
        $db->table('public.recibos')->insert(['uuid_asignado' => 'MISMA-FACTURA', 'nombre_cliente' => 'Misma persona', 'fecha_sistema' => '2026-11-20',
            'numero_caja' => 'P004', 'precio' => '5.00', 'tarjeta' => false, 'cuenta_cargo' => '11010101', 'cuenta_abono' => '110201010101', 'codigo_recibo' => 'Abono']);
    }
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'recibos', documentReportFilters(['origin' => 'all']));
    expect($report['rows'])->toHaveCount(3);
    expect($report['summary']['total'])->toBe(2000);
    $entries = collect(app(AccountingReportService::class)->build($report)['journal']['rows']);
    expect($entries->where(0, '11010101'))->toHaveCount(1);
    expect($entries->firstWhere(0, '11010101')[4])->toBe('20.00');
    expect($entries->where(0, '110201010101'))->toHaveCount(2);
    expect($db->table('public.recibos')->count())->toBe(4);
});

test('V1 uses historical costs and reports missing costs instead of replacing them with current product prices', function () {
    $user = prepareLegacyAccounting($this);
    $id = legacyAccountingInvoice(['goods' => true, 'cost' => '4.25']);
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'v1']));
    expect($report['rows'][0]['accountingIssue'])->toBeNull();
    $journal = app(AccountingReportService::class)->build($report);
    $entries = collect($journal['journal']['rows']);
    expect($entries->firstWhere(0, '411002010901')[4])->toBe('4.25');
    expect($entries->firstWhere(0, '11030101')[5])->toBe('4.25');
    expect($entries->pluck(0)->all())->toBe(['11010101', '411002010901', '11030101', '5101']);
    DB::connection('receipt_legacy')->table('inv.inv_kardex')->delete();
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'v1']));
    expect($report['rows'][0]['accountingIssue'])->not->toBeNull();
    expect(fn () => app(AccountingReportService::class)->build($report))->toThrow(ValidationException::class);
});

test('V1 credit reference payments are not collected again and missing fiscal data blocks the journal', function () {
    $user = prepareLegacyAccounting($this);
    legacyAccountingInvoice(['operation' => '2', 'debit' => '110201010101']);
    $service = app(DocumentReportService::class);
    $report = $service->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'v1']));
    expect($report['summary'])->toMatchArray(['total' => 1000, 'collected' => 0, 'credit' => 1000]);
    DB::connection('dtesantacecilia')->table('public.dte_json')->delete();
    $report = $service->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'v1']));
    expect($report['rows'][0]['fiscalIssue'])->not->toBeNull();
    expect(fn () => app(AccountingReportService::class)->build($report))->toThrow(ValidationException::class);
});

test('grouping preserves bank and V1 auxiliary details and keeps dates and debit credit natures separate', function () {
    prepareDocumentReports($this);
    $entry = ['account' => '11010101', 'concept' => 'Cliente', 'debit' => 100, 'credit' => 0, 'stage' => 0, 'date' => '2026-11-20',
        'register' => 'P001', 'source' => 'V2', 'number' => 'DTE1', 'student' => '', 'references' => []];
    $input = [];
    foreach (['2026-11-20', '2026-11-21'] as $date) {
        foreach (['11010101', '110102010501', '110201010101', '2107010116', '5101'] as $account) {
            foreach ([1, 2] as $copy) {
                $input[] = array_replace($entry, ['date' => $date, 'account' => $account, 'number' => 'DTE'.$copy]);
                $input[] = array_replace($entry, ['date' => $date, 'account' => $account, 'number' => 'DTE'.$copy, 'stage' => 4, 'debit' => 0, 'credit' => 100]);
            }
        }
    }
    $rows = app(JournalGroupingService::class)->group($input, 'ventas');
    $rows = collect($rows);
    expect($rows->where(0, '11010101'))->toHaveCount(4);
    expect($rows->where(0, '5101'))->toHaveCount(4);
    foreach (['110102010501', '110201010101', '2107010116'] as $account) {
        expect($rows->where(0, $account))->toHaveCount(8);
    }
    expect($rows->where(0, '11010101')->first()[4])->toBe('2.00');
});

test('combined source availability never silently falls back to V2', function () {
    $user = prepareLegacyAccounting($this);
    documentReportSale($user);
    config(['receipts.legacy_connection' => 'missing_reports_connection']);
    $service = app(DocumentReportService::class);
    expect(fn () => $service->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'all'])))->toThrow(ValidationException::class, 'No se pudo consultar V1');
    expect($service->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'v2']))['rows'])->toHaveCount(1);
});

test('legacy catalogue income accounts and academic stored accounts follow the two original V1 flows', function () {
    $user = prepareLegacyAccounting($this);
    $regular = legacyAccountingInvoice();
    $academic = legacyAccountingInvoice();
    $db = DB::connection('receipt_legacy');
    $db->table('public.productos_vendidos')->where('id_ventas', $regular)->update(['cuenta_abono' => null]);
    $db->table('public.productos_vendidos')->where('id_ventas', $academic)->update(['id_producto' => null, 'codigo_producto' => null,
        'nombre_producto' => 'Colegiatura noviembre', 'cuenta_abono' => '51010102010102']);
    $uuid = $db->table('public.ventas')->where('id_venta', $academic)->value('numero_factura');
    $remote = DB::connection('dtesantacecilia')->table('public.dte_json')->where('dte_id', $uuid);
    $document = json_decode($remote->value('resultado'), true);
    $document['cuerpoDocumento'][0]['descripcion'] = 'Colegiatura noviembre';
    $document['cuerpoDocumento'][0]['codigo'] = '02020202002';
    $remote->update(['resultado' => json_encode($document)]);
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'v1']));
    expect(array_column($report['rows'], 'accountingIssue'))->toBe([null, null]);
    $entries = collect(app(AccountingReportService::class)->build($report)['journal']['rows']);
    expect($entries->firstWhere(0, '11010101')[4])->toBe('20.00');
    expect($entries->firstWhere(0, '5101')[5])->toBe('10.00');
    expect($entries->firstWhere(0, '51010102010102')[5])->toBe('10.00');
});

test('a control without independent fiscal evidence cannot hide a document just because its total matches V2', function () {
    $user = prepareLegacyAccounting($this);
    $id = documentReportSale($user);
    $native = DB::table('libreria.venta_dtes')->find($id);
    DB::connection('dtesantacecilia')->table('public.dte_json')->delete();
    legacyAccountingInvoice(['uuid' => '', 'number' => $native->numero_control, 'total' => '56.50']);
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'all']));
    expect($report['rows'])->toHaveCount(2);
    expect($report['summary']['unverified'])->toBe(2);
    expect(fn () => app(AccountingReportService::class)->build($report))->toThrow(ValidationException::class);
});

test('V1 copies are collapsed by fiscal identity but contradictory controls retain every affected document', function () {
    $user = prepareLegacyAccounting($this);
    $uuid = (string) Str::uuid();
    $number = 'DTE-01-S004P004-000000000000001';
    legacyAccountingInvoice(['uuid' => $uuid, 'number' => $number]);
    legacyAccountingInvoice(['uuid' => ' '.strtolower($uuid).' ', 'number' => $number]);
    legacyAccountingInvoice(['uuid' => '', 'number' => $number]);
    $service = app(DocumentReportService::class);
    $report = $service->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'v1']));
    expect($report['rows'])->toHaveCount(1);
    expect($report['summary']['total'])->toBe(1000);
    legacyAccountingInvoice(['number' => $number, 'total' => '12.00']);
    $report = $service->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'v1']));
    expect($report['rows'])->toHaveCount(4);
    expect($report['summary']['unverified'])->toBe(4);
    expect($report['summary']['total'])->toBe(0);
    expect(fn () => app(AccountingReportService::class)->build($report))->toThrow(ValidationException::class);
});

test('V1 credit fiscal mixed payment change VAT and historical cost produce the same journal in every format', function () {
    $user = prepareLegacyAccounting($this);
    $uuid = (string) Str::uuid();
    $number = 'DTE-03-S004P004-000000000000001';
    $document = ['identificacion' => ['tipoDte' => '03', 'codigoGeneracion' => $uuid, 'numeroControl' => $number, 'fecEmi' => '2026-11-20'],
        'receptor' => ['nombre' => 'Empresa V1', 'nit' => '06140000000000'],
        'cuerpoDocumento' => [['tipoItem' => 1, 'codigo' => 'P1', 'cantidad' => 1, 'precioUni' => 10, 'montoDescu' => 0, 'ventaExenta' => 0, 'ventaGravada' => 10, 'ventaNoSuj' => 0]],
        'resumen' => ['totalExenta' => 0, 'totalGravada' => 10, 'montoTotalOperacion' => 11.30, 'tributos' => [['codigo' => '20', 'valor' => 1.30]]]];
    $id = legacyAccountingInvoice(['uuid' => $uuid, 'number' => $number, 'total' => '11.30', 'document' => $document, 'cost' => '4.25']);
    $db = DB::connection('receipt_legacy');
    $db->table('public.metodos_pago_venta')->where('id_venta', $id)->update(['forma_pago' => '01,03', 'efectivo' => 10, 'tarjetac' => 5]);
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'all']));
    expect($report['summary'])->toMatchArray(['total' => 1130, 'collected' => 1130, 'methods' => ['01' => 630, '03' => 500]]);
    $journal = app(AccountingReportService::class)->build($report);
    $rows = $journal['journal']['rows'];
    expect(array_column($rows, 0))->toBe(['11010101', '411002010901', '21090101', '11030101', '5101']);
    expect($rows[2][5])->toBe('1.30');
    expect($journal['journalTotal'])->toBe(1555);
    $export = app(ReportExportService::class);
    $stream = fopen('php://temp', 'w+b');
    $export->csv($journal, $stream);
    rewind($stream);
    fgetcsv($stream, escape: '');
    $csv = [];
    while (($row = fgetcsv($stream, escape: '')) !== false) {
        $csv[] = $row;
    }
    fclose($stream);
    expect($csv)->toBe($rows);
    $path = tempnam(sys_get_temp_dir(), 'journal-');
    try {
        $export->xlsx($journal, $path);
        $book = IOFactory::load($path);
        foreach ($rows as $index => $row) {
            expect($book->getSheet(0)->getCell('A'.($index + 6))->getValue())->toBe($row[0]);
            expect($book->getSheet(0)->getCell('B'.($index + 6))->getValue())->toBe($row[1]);
            expect($book->getSheet(0)->getCell('C'.($index + 6))->getValue())->toBe($row[2]);
            foreach ([4 => 'E', 5 => 'F'] as $field => $column) {
                expect((float) $book->getSheet(0)->getCell($column.($index + 6))->getValue())->toBe((float) $row[$field]);
            }
        }
        $book->disconnectWorksheets();
    } finally {
        File::delete($path);
    }
    expect($export->pdf($journal))->toStartWith('%PDF-');
    $db->table('inv.inv_kardex')->update(['cantidad_salida' => 2]);
    $report = app(DocumentReportService::class)->build($user, 'contaduria', 'ventas', documentReportFilters(['origin' => 'v1']));
    expect($report['rows'][0]['accountingIssue'])->not->toBeNull();
    expect(fn () => app(AccountingReportService::class)->build($report))->toThrow(ValidationException::class);
});

test('bridge confirmations can complete V1 receipt amounts without a turn but contradictory amounts block accounting', function () {
    $user = prepareLegacyAccounting($this);
    DB::statement('CREATE TABLE libreria.legacy_cash_movements (legacy_id INTEGER, kind TEXT, register TEXT, confirmed_at TEXT, confirmed_amount NUMERIC, confirmed_method TEXT, excluded BOOLEAN)');
    $legacy = DB::connection('receipt_legacy');
    $id = $legacy->table('public.recibos')->insertGetId(['nombre_cliente' => 'Recibo conciliado', 'fecha_sistema' => '2026-11-20', 'numero_caja' => 'P004',
        'precio' => null, 'tarjeta' => null, 'cuenta_cargo' => '11010101', 'cuenta_abono' => '5101']);
    DB::table('libreria.legacy_cash_movements')->insert(['legacy_id' => $id, 'kind' => 'recibo', 'register' => 'P004', 'confirmed_at' => '2026-11-20 12:00:00',
        'confirmed_amount' => 10, 'confirmed_method' => '01', 'excluded' => true]);
    $service = app(DocumentReportService::class);
    $report = $service->build($user, 'contaduria', 'recibos', documentReportFilters(['origin' => 'v1']));
    expect($report['summary']['total'])->toBe(1000);
    expect(app(AccountingReportService::class)->build($report)['journalTotal'])->toBe(1000);
    $legacy->table('public.recibos')->where('id', $id)->update(['precio' => 12]);
    $report = $service->build($user, 'contaduria', 'recibos', documentReportFilters(['origin' => 'v1']));
    expect($report['rows'][0]['paymentIssue'])->not->toBeNull();
    expect($report['summary']['unverified'])->toBe(1);
    expect(fn () => app(AccountingReportService::class)->build($report))->toThrow(ValidationException::class);
});
