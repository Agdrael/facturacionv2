<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolvePuntoVentaById;
use App\Http\Requests\Reports\DownloadInventoryReportRequest;
use App\Http\Requests\Reports\DownloadReportRequest;
use App\Http\Requests\Reports\DownloadVatBookRequest;
use App\Services\Reports\AccountingReportService;
use App\Services\Reports\DocumentReportService;
use App\Services\Reports\InventoryReportService;
use App\Services\Reports\ReportExportService;
use App\Services\Reports\VatBookDownloadService;
use App\Services\Reports\VatBookExportService;
use App\Services\Reports\VatBookService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(Request $request, ResolvePuntoVentaById $points): View
    {
        $area = (string) $request->route('area');
        $kinds = array_values(array_filter(['ventas', 'recibos'], fn (string $kind): bool => $request->user()->can($area.'.reportes.'.$kind)));
        $canInventory = $area === 'contaduria' && $request->user()->can('contaduria.productos.ver');
        abort_if($kinds === [] && ! $canInventory, 403);

        return view('reportes.index', ['area' => $area, 'kinds' => $kinds, 'canInventory' => $canInventory, 'register' => $points->resolve($request),
            'today' => now('America/El_Salvador')->toDateString()]);
    }

    public function download(DownloadReportRequest $request, DocumentReportService $reports, ReportExportService $export, AccountingReportService $accounting): Response|StreamedResponse
    {
        $report = $reports->build($request->user(), (string) $request->route('area'), (string) $request->route('kind'), $request->validated());
        if ($request->validated('view') === 'partidas') {
            $report = $accounting->build($report);
        }
        $format = $request->validated('format');
        $filename = ($request->validated('view') === 'partidas' ? 'partidas-' : '').$report['kind'].'-'.$report['filters']['from'].'-'.$report['filters']['to'].'-'.$report['filters']['register'].'-'.$report['filters']['origin'].'.'.$format;

        return $this->respond($report, $format, $filename, $export);
    }

    public function inventory(DownloadInventoryReportRequest $request, InventoryReportService $reports, ReportExportService $export): Response|StreamedResponse
    {
        $report = $reports->build($request->user(), $request->validated('property'));
        $format = $request->validated('format');
        $filename = 'InventarioCuentas_'.$report['inventory']['property'].'_'.str_replace(['-', ':', ' '], ['', '', '_'], $report['generatedAt']).'.'.$format;

        return $this->respond($report, $format, $filename, $export);
    }

    public function vatBook(DownloadVatBookRequest $request, VatBookService $reports, VatBookExportService $export): Response|StreamedResponse|BinaryFileResponse
    {
        $report = $reports->build($request->user(), $request->validated());
        $format = $request->validated('format');
        $filename = 'libro-iva-'.$report['filters']['document_type'].'-'.$report['filters']['from'].'-'.$report['filters']['to'].'.'.$format;
        if ($report['summaries'] !== []) {
            $started = hrtime(true);
            $path = $export->archive($report);
            $this->logExport($report, $format, $started, true);
            $filename = 'libro-iva-'.$report['filters']['document_type'].'-'.$report['filters']['from'].'-'.$report['filters']['to'].'.zip';

            return response()->download($path, $filename, ['Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store'])->deleteFileAfterSend(true);
        }

        return $this->respond($report, $format, $filename, $export);
    }

    public function vatBookReview(DownloadVatBookRequest $request, VatBookService $reports): JsonResponse
    {
        return response()->json($reports->review($request->user(), $request->validated()))->header('Cache-Control', 'private, no-store');
    }

    public function vatBookStart(DownloadVatBookRequest $request, VatBookDownloadService $downloads): JsonResponse
    {
        return response()->json($downloads->start($request->user(), $request->validated()), 202)->header('Cache-Control', 'private, no-store');
    }

    public function vatBookStatus(Request $request, string $export, VatBookDownloadService $downloads): JsonResponse
    {
        return response()->json($downloads->status($request->user(), $export))->header('Cache-Control', 'private, no-store');
    }

    public function vatBookFile(Request $request, string $export, VatBookDownloadService $downloads): BinaryFileResponse
    {
        return $downloads->download($request->user(), $export);
    }

    public function vatBookDiagnostic(DownloadVatBookRequest $request, VatBookService $reports): Response
    {
        $diagnostic = $reports->review($request->user(), $request->validated());
        $filename = 'diagnostico-libro-iva-'.$request->validated('document_type').'-'.$request->validated('from').'-'.$request->validated('to').'.json';

        return response(json_encode($diagnostic, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 200,
            ['Content-Type' => 'application/json; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$filename.'"', 'Cache-Control' => 'private, no-store']);
    }

    public function vatBookDocument(DownloadVatBookRequest $request, VatBookService $reports, int $id): JsonResponse
    {
        return response()->json($reports->document($request->user(), $request->validated(), $id))->header('Cache-Control', 'private, no-store');
    }

    /** @param array<string, mixed> $report */
    private function respond(array $report, string $format, string $filename, ReportExportService $export): Response|StreamedResponse
    {
        if ($format === 'pdf') {
            $started = hrtime(true);
            $content = $export->pdf($report);
            $this->logExport($report, $format, $started);

            return response($content, 200, ['Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$filename.'"', 'Cache-Control' => 'private, no-store']);
        }

        return response()->streamDownload(function () use ($export, $format, $report): void {
            $started = hrtime(true);
            if ($format === 'xlsx') {
                $export->xlsx($report, 'php://output');
            } else {
                $stream = fopen('php://output', 'wb');
                if ($stream === false) {
                    throw new \RuntimeException('No se pudo abrir la descarga del reporte.');
                }
                $export->csv($report, $stream);
                fclose($stream);
            }
            $this->logExport($report, $format, $started);
        }, $filename, ['Content-Type' => $format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** @param array<string, mixed> $report */
    private function logExport(array $report, string $format, int $started, bool $archive = false): void
    {
        Log::channel('reports')->info('REPORT_EXPORT', [
            'from' => $report['filters']['from'] ?? null, 'to' => $report['filters']['to'] ?? null,
            'document_type' => $report['filters']['document_type'] ?? null, 'format' => $format, 'archive' => $archive,
            'documents' => count($report['rows'] ?? []), 'generation_ms' => round((hrtime(true) - $started) / 1e6, 2),
        ]);
    }
}
