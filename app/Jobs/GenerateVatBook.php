<?php

namespace App\Jobs;

use App\Services\Reports\VatBookDownloadService;
use App\Services\Reports\VatBookExportService;
use App\Services\Reports\VatBookService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class GenerateVatBook implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public string $exportId)
    {
        $this->onConnection('reports')->onQueue('reports');
    }

    /**
     * Execute the job.
     */
    public function handle(VatBookDownloadService $downloads, VatBookService $reports, VatBookExportService $export): void
    {
        $downloads->generate($this->exportId, $reports, $export);
    }

    public function failed(?Throwable $error): void
    {
        app(VatBookDownloadService::class)->update($this->exportId, ['status' => 'failed',
            'message' => 'No se pudo completar el reporte en segundo plano. Revisa el registro del servidor y el procesador de la cola reports.']);
    }
}
