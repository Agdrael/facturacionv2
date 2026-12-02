<?php

use App\Http\Middleware\ResolvePuntoVentaById;
use App\Models\Role;
use App\Models\User;
use App\Services\Libreria\SaleService;
use App\Services\Reports\AccountingReportService;
use App\Services\Reports\DocumentReportService;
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
    DB::table('libreria.ventas')->update(['estado' => 'ANULADO']);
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

test('reports reject attempts to request V1 or combined origins', function () {
    $user = prepareDocumentReports($this);
    foreach (['v1', 'all'] as $origin) {
        $filters = documentReportFilters(['origin' => $origin]);
        $this->getJson(route('contaduria.reportes.download', ['kind' => 'ventas'] + $filters))
            ->assertUnprocessable()->assertJsonValidationErrors('origin');
        expect(fn () => app(DocumentReportService::class)->build($user, 'contaduria', 'ventas', $filters))->toThrow(ValidationException::class);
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
