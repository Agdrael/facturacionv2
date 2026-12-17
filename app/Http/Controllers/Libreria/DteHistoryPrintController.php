<?php

namespace App\Http\Controllers\Libreria;

use App\Http\Controllers\Controller;
use App\Services\Libreria\DteHistoryService;
use App\Services\Libreria\DtePrintService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class DteHistoryPrintController extends Controller
{
    public function json(Request $request, int $id, DteHistoryService $history): JsonResponse
    {
        $document = $history->json($request->user(), $id);
        $filename = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) data_get($document, 'identificacion.numeroControl', '')) ?: 'DTE-'.$id;

        return response()->json($document, 200, [
            'Content-Disposition' => 'attachment; filename="'.$filename.'.json"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function __invoke(Request $request, int $id, DteHistoryService $history, DtePrintService $printer): Response
    {
        try {
            $document = $history->printing($request->user(), $id);
            $pdf = $printer->render($document);
        } catch (ValidationException $error) {
            return response()->view('libreria.dtes.unavailable', ['message' => collect($error->errors())->flatten()->implode(' ')], 422, ['Cache-Control' => 'private, no-store']);
        } catch (Throwable $error) {
            if ($error instanceof AuthorizationException || $error instanceof HttpExceptionInterface) {
                throw $error;
            }
            report($error);

            return response()->view('libreria.dtes.unavailable', ['message' => 'No se pudo generar la copia A4. Revisa el documento e intenta nuevamente.'], 422, ['Cache-Control' => 'private, no-store']);
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$document['number'].'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
