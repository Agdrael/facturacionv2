<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

test('PDF reports finish under the production memory limit when their tables span multiple batches', function (string $kind, int $count) {
    File::ensureDirectoryExists(storage_path('framework/testing'));
    $target = storage_path('framework/testing/pdf-memory-'.$kind.'.pdf');
    $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
[$kind, $count, $target] = array_slice($argv, 1);
$count = (int) $count;
$report = ['kind' => 'ventas', 'area' => 'contaduria', 'title' => 'Prueba de reporte extenso',
    'filters' => ['from' => '2026-01-01', 'to' => '2026-12-14', 'register' => 'all', 'origin' => 'v2', 'status' => 'vigentes', 'document_type' => '01'],
    'generatedAt' => '14/12/2026 10:00:00', 'generatedBy' => 'Prueba aislada', 'rows' => [], 'methodLabels' => ['01' => 'Efectivo'],
    'summary' => ['unverified' => 0, 'total' => $count * 11300, 'collected' => $count * 11300, 'credit' => 0, 'methods' => ['01' => $count * 11300], 'annulled' => 0],
    'issuer' => ['nombre' => 'Emisor de prueba', 'nit' => '05113004570014', 'nrc' => '406023'], 'environment' => '00', 'count' => $count, 'annulled' => 0,
    'excluded' => ['PENDIENTE' => 0, 'RECHAZADO' => 0], 'scope' => 'Prueba aislada sin modificaciones de datos.', 'summaries' => [],
    'totals' => ['nonSubject' => 0, 'exempt' => 0, 'taxed' => $count * 11300, 'vat' => $count * 1300, 'total' => $count * 11300]];
for ($index = 0; $index < $count; $index++) {
    $marker = 'ROW-'.str_pad((string) $index, 5, '0', STR_PAD_LEFT);
    $report['rows'][] = ['date' => '2026-12-09', 'type' => '01', 'source' => 'V2', 'register' => 'P001',
        'number' => 'DTE-01-S004P001-'.str_pad((string) ($index + 1), 15, '0', STR_PAD_LEFT),
        'uuid' => '12345678-1234-4234-8234-'.str_pad((string) ($index + 1), 12, '0', STR_PAD_LEFT),
        'nrc' => '', 'client' => 'Cliente '.$marker, 'concept' => 'Producto de prueba con descripción y detalle de la venta.', 'description' => 'Producto de prueba',
        'annulled' => false, 'student' => '', 'observation' => '', 'state' => 'ACEPTADO', 'payments' => ['01' => 11300],
        'nonSubject' => 0, 'exempt' => 0, 'taxed' => 11300, 'vat' => 1300, 'total' => 11300, 'collected' => 11300, 'credit' => 0,
        'paymentIssue' => null, 'fiscalIssue' => null];
    $inventory[] = ['SKU'.($index + 1), 'Producto '.$marker, '1.00', '1101', '5101', '4110', '5.00', '10.00'];
    $journal[] = ['11010101', $marker, 'Prueba de partidas', '', '113.00', '113.00'];
}
if ($kind === 'inventory') {
    $report['inventory'] = ['quantity' => (string) $count, 'table' => ['headers' => ['codigo', 'nombre', 'existencia', 'c_inv', 'c_ing', 'c_cos', 'precio_costo', 'precio_venta'], 'rows' => $inventory, 'moneyColumns' => [7, 8]]];
} elseif ($kind === 'journal') {
    $report['journal'] = ['rows' => $journal];
    $report['journalTotal'] = $count * 11300;
}
$class = $kind === 'vat' ? App\Services\Reports\VatBookExportService::class : App\Services\Reports\ReportExportService::class;
$pdf = $app->make($class)->pdf($report);
file_put_contents($target, $pdf);
echo json_encode(['peak' => memory_get_peak_usage(true), 'bytes' => strlen($pdf), 'complete' => str_starts_with($pdf, '%PDF-') && str_ends_with(trim($pdf), '%%EOF')], JSON_THROW_ON_ERROR);
PHP;
    $process = new Process([PHP_BINARY, '-d', 'memory_limit=128M', '-r', $code, $kind, (string) $count, $target], base_path(),
        ['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '']);
    $process->setTimeout(180);
    $process->mustRun();
    $result = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    expect($result['complete'])->toBeTrue();
    expect($result['bytes'])->toBeGreaterThan(10000);
    expect($result['peak'])->toBeLessThan(128 * 1024 * 1024);
    File::put(storage_path('framework/testing/pdf-memory-'.$kind.'.json'), json_encode($result, JSON_THROW_ON_ERROR));
})->with(['vat' => ['vat', 1200], 'documents' => ['documents', 85], 'journal' => ['journal', 85], 'inventory' => ['inventory', 85]]);
