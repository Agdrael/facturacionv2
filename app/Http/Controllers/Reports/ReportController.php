<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolvePuntoVentaById;
use App\Http\Requests\Reports\DownloadReportRequest;
use App\Services\Reports\AccountingReportService;
use App\Services\Reports\DocumentReportService;
use App\Services\Reports\ReportExportService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(Request $request, ResolvePuntoVentaById $points): View
    {
        $area = (string) $request->route('area');
        $kinds = array_values(array_filter(['ventas', 'recibos'], fn (string $kind): bool => $request->user()->can($area.'.reportes.'.$kind)));
        abort_if($kinds === [], 403);

        return view('reportes.index', ['area' => $area, 'kinds' => $kinds, 'register' => $points->resolve($request),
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
        if ($format === 'pdf') {
            return response($export->pdf($report), 200, ['Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$filename.'"', 'Cache-Control' => 'private, no-store']);
        }

        return response()->streamDownload(function () use ($export, $format, $report): void {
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
        }, $filename, ['Content-Type' => $format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
