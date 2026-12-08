<?php

namespace App\Services\Libreria;

use App\Services\Dte\DteStorageService;
use App\Services\Dte\DteTransmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class SaleResponseService
{
    public function make(int $id, DteStorageService $storage, DteTransmissionService $transmitter): JsonResponse
    {
        $transmissionMessage = null;
        try {
            $storage->save($id);
            if (config('services.factec.transmission_enabled')) {
                $transmissionMessage = $transmitter->transmit($id)['message'];
            }
        } catch (ValidationException $error) {
            $transmissionMessage = 'DTE registrado. No se completó la transmisión: '.collect($error->errors())->flatten()->implode(' ');
        } catch (Throwable $error) {
            report($error);
            $transmissionMessage = 'DTE registrado. No se pudo confirmar la transmisión; revisa su estado en el historial sin repetir la venta.';
        }
        $row = DB::table('libreria.venta_dtes')->where('id', $id)->first();
        abort_if($row === null, 404);
        $invalidation = DB::table('libreria.venta_invalidaciones')->where('venta_dte_id', $id)->first(['estado', 'aplicada_at']);

        return response()->json(['id' => $id, 'number' => $row->numero_control, 'uuid' => $row->codigo_generacion,
            'ticketUrl' => route('libreria.ventas.ticket', $id),
            'saved' => $row->guardado_externo_at !== null, 'status' => $invalidation?->aplicada_at !== null ? 'ANULADO' : 'GENERADO',
            'invalidationState' => $invalidation?->estado,
            'transmitUrl' => route('libreria.ventas.transmit', $id), 'transmissionState' => $row->transmision_estado, 'seal' => $row->sello_recepcion,
            'retryUrl' => route('libreria.ventas.retry', $id), 'downloadUrl' => route('libreria.ventas.download', $id),
            'message' => $invalidation !== null ? 'Este DTE tiene una solicitud de invalidación. Consulta su estado desde el historial.' : ($row->guardado_externo_at === null ? 'DTE registrado. Falta completar el guardado; puedes recuperarlo desde el historial sin duplicar la venta.' : ($transmissionMessage ?? (config('services.factec.transmission_enabled') ? 'DTE registrado. Consulta el estado de transmisión en el historial.' : 'DTE registrado. La transmisión está deshabilitada; revisa la configuración de FactEC.')))], $row->guardado_externo_at === null ? 202 : 201);
    }
}
