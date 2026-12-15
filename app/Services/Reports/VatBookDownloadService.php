<?php

namespace App\Services\Reports;

use App\Jobs\GenerateVatBook;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class VatBookDownloadService
{
    /** @param array<string, mixed> $filters
     * @return array<string, mixed> */
    public function start(User $actor, array $filters): array
    {
        Gate::forUser($actor)->authorize('contaduria.reportes.ventas');
        ksort($filters);
        $key = 'vat-book-pending:'.$actor->id.':'.config('services.factec.environment').':'.hash('sha256', json_encode($filters, JSON_THROW_ON_ERROR));

        return Cache::lock($key.':lock', 10)->block(3, function () use ($actor, $filters, $key): array {
            $previous = Cache::get($key);
            $state = is_string($previous) ? Cache::get('vat-book-export:'.$previous) : null;
            if (is_array($state) && in_array($state['status'], ['queued', 'processing'], true)) {
                return $this->status($actor, $state['id']);
            }
            $id = (string) Str::uuid();
            Cache::put('vat-book-export:'.$id, ['id' => $id, 'user_id' => $actor->id, 'filters' => $filters, 'environment' => config('services.factec.environment'),
                'status' => 'queued', 'created_at' => now()->timestamp, 'expires_at' => now()->addDay()->timestamp], now()->addDay());
            Cache::put($key, $id, now()->addDay());
            try {
                Bus::dispatch(new GenerateVatBook($id));
            } catch (Throwable $error) {
                Cache::forget('vat-book-export:'.$id);
                Cache::forget($key);
                report($error);
                throw ValidationException::withMessages(['report' => 'No se pudo poner el reporte en la cola de generación. Revisa la configuración del procesador de reportes.']);
            }

            return $this->status($actor, $id);
        });
    }

    /** @return array<string, mixed> */
    public function status(User $actor, string $id): array
    {
        $state = $this->authorized($actor, $id);

        return ['id' => $id, 'status' => $state['status'], 'message' => $state['message'] ?? match ($state['status']) {
            'queued' => 'En cola. Esperando al procesador de reportes.',
            'processing' => 'Generando el libro y sus archivos seleccionados.',
            'ready' => 'El reporte está listo para descargar.',
            default => 'No se pudo generar el reporte.',
        }, 'statusUrl' => route('contaduria.reportes.libro-iva.estado', $id),
            'downloadUrl' => $state['status'] === 'ready' ? route('contaduria.reportes.libro-iva.archivo', $id) : null,
            'review' => $state['review'] ?? null];
    }

    public function download(User $actor, string $id): BinaryFileResponse
    {
        $state = $this->authorized($actor, $id);
        abort_unless($state['status'] === 'ready' && Storage::disk('reports')->exists($state['path']), 404);

        return response()->download(Storage::disk('reports')->path($state['path']), $state['filename'], ['Cache-Control' => 'private, no-store']);
    }

    /** @return array<string, mixed> */
    private function authorized(User $actor, string $id): array
    {
        Gate::forUser($actor)->authorize('contaduria.reportes.ventas');
        $state = Cache::get('vat-book-export:'.$id);
        abort_unless(is_array($state) && (int) $state['user_id'] === (int) $actor->id && $state['expires_at'] > now()->timestamp
            && $state['environment'] === config('services.factec.environment'), 404);

        return $state;
    }

    public function generate(string $id, VatBookService $reports, VatBookExportService $export): void
    {
        $state = Cache::get('vat-book-export:'.$id);
        if (! is_array($state) || $state['status'] === 'ready') {
            return;
        }
        $actor = User::query()->whereKey($state['user_id'])->firstOrFail();
        $this->authorized($actor, $id);
        $this->update($id, ['status' => 'processing']);
        $started = hrtime(true);
        $temporary = null;
        $archive = null;
        try {
            $report = $reports->build($actor, $state['filters']);
            $format = $state['filters']['format'];
            $extension = $report['summaries'] !== [] ? 'zip' : $format;
            $path = $id.'.'.$extension;
            $temporary = $id.'.part';
            $disk = Storage::disk('reports');
            $disk->makeDirectory('');
            if ($extension === 'zip') {
                $archive = $export->archive($report);
                $stream = fopen($archive, 'rb');
                if ($stream === false) {
                    throw new RuntimeException('No se pudo abrir el ZIP generado.');
                }
                try {
                    $disk->put($temporary, $stream);
                } finally {
                    fclose($stream);
                }
            } elseif ($format === 'pdf') {
                $disk->put($temporary, $export->pdf($report));
            } elseif ($format === 'xlsx') {
                $export->xlsx($report, $disk->path($temporary));
            } else {
                $stream = fopen($disk->path($temporary), 'wb');
                if ($stream === false) {
                    throw new RuntimeException('No se pudo preparar el CSV.');
                }
                try {
                    $export->csv($report, $stream);
                } finally {
                    fclose($stream);
                }
            }
            $disk->move($temporary, $path);
            clearstatcache(true, $disk->path($path));
            $this->update($id, ['status' => 'ready', 'path' => $path,
                'filename' => 'libro-iva-'.$state['filters']['document_type'].'-'.$state['filters']['from'].'-'.$state['filters']['to'].'.'.$extension]);
            Log::channel('reports')->info('REPORT_EXPORT_BACKGROUND', ['id' => $id, 'format' => $format,
                'documents' => $report['count'], 'generation_ms' => round((hrtime(true) - $started) / 1e6, 2)]);
        } catch (ValidationException $error) {
            $this->update($id, ['status' => 'failed', 'message' => collect($error->errors())->flatten()->implode(' '),
                'review' => isset($error->errors()['vat_book_review']) ? $reports->review($actor, $state['filters']) : null]);
        } finally {
            if ($temporary !== null) {
                Storage::disk('reports')->delete($temporary);
            }
            if ($archive !== null && is_file($archive)) {
                unlink($archive);
            }
        }
    }

    /** @param array<string, mixed> $values */
    public function update(string $id, array $values): void
    {
        $state = Cache::get('vat-book-export:'.$id);
        if (is_array($state)) {
            Cache::put('vat-book-export:'.$id, [...$state, ...$values], max(1, $state['expires_at'] - now()->timestamp));
        }
    }
}
