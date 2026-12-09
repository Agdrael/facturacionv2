<?php

namespace App\Http\Controllers\Libreria;

use App\Http\Controllers\Controller;
use App\Http\Requests\Libreria\StoreRequisitionRequest;
use App\Models\Libreria\CashSession;
use App\Services\Dte\DteStorageService;
use App\Services\Dte\DteTransmissionService;
use App\Services\Libreria\CashRegisterService;
use App\Services\Libreria\RequisitionService;
use App\Services\Libreria\SaleCatalogService;
use App\Services\Libreria\SaleResponseService;
use App\Services\Libreria\SaleService;
use App\Services\Libreria\SaleTicketService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class RequisitionController extends Controller
{
    public function index(Request $request, SaleCatalogService $catalogs, RequisitionService $requisitions, CashRegisterService $cash): View
    {
        $user = $request->user();
        $point = (string) $user->getAttribute('puntoventa');
        $closed = $cash->controlled($point) && ! CashSession::query()->whereHas('register', fn ($query) => $query->where('codigo', $point))->whereNull('cerrado_at')->exists();
        $canCreate = $user->can('libreria.requisiciones.crear') && $user->can('libreria.ventas.crear') && $user->can('libreria.ventas.transmitir');
        $options = ['requisition' => true, 'historyUrl' => route('libreria.requisiciones.history')];
        if (! $canCreate || $closed) {
            return view('libreria.historial', ['requisitionMode' => true, 'saleCatalogs' => $options, 'cashClosed' => $closed]);
        }

        $catalogOptions = $catalogs->options();
        $catalogOptions['operations'] = array_values(array_filter($catalogOptions['operations'], fn (array $option): bool => in_array($option['codigo'], ['1', '2'], true)));

        return view('libreria.venta', ['requisitionMode' => true, 'saleCatalogs' => [
            ...$catalogOptions, ...$options, 'defaultClient' => $requisitions->receiver(),
            'productSearchUrl' => route('libreria.requisiciones.products'),
            'packageSearchUrl' => route('libreria.requisiciones.packages'),
            'stockCheckUrl' => route('libreria.requisiciones.stock'),
            'quoteUrl' => route('libreria.requisiciones.quote'), 'generateUrl' => route('libreria.requisiciones.store'),
            'departmentSearchUrl' => route('libreria.requisiciones.departments'), 'employeeSearchUrl' => route('libreria.requisiciones.employees'),
            'dteEnvironment' => config('services.factec.environment', '00'),
        ]]);
    }

    public function quote(StoreRequisitionRequest $request, SaleService $sales, CashRegisterService $cash): JsonResponse
    {
        DB::transaction(fn () => $cash->saleSession($request->user()));
        $quote = $sales->quoteRequisition($request->validated(), $request->user());

        return response()->json(['total' => $quote['total']]);
    }

    public function store(StoreRequisitionRequest $request, SaleService $sales, SaleResponseService $responses, DteStorageService $storage, DteTransmissionService $transmitter): JsonResponse
    {
        $journal = $sales->generateRequisition($request->validated(), $request->user());
        $response = $responses->make($journal, $storage, $transmitter);
        $data = $response->getData(true);
        $id = DB::table('libreria.requisiciones')->where('venta_dte_id', $journal)->value('id');
        $data['ticketUrl'] = $request->user()->can('libreria.requisiciones.descargar') ? route('libreria.requisiciones.ticket', $id) : null;
        $data['requisitionId'] = $id;
        $response->setData($data);

        return $response;
    }

    public function departments(Request $request, RequisitionService $requisitions): JsonResponse
    {
        return $this->search($request, $requisitions, 'departments');
    }

    public function employees(Request $request, RequisitionService $requisitions): JsonResponse
    {
        return $this->search($request, $requisitions, 'employees');
    }

    private function search(Request $request, RequisitionService $requisitions, string $kind): JsonResponse
    {
        $requisitions->authorizeCreation($request->user());
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return response()->json(['data' => $requisitions->search($kind, $data['q'] ?? '')]);
    }

    public function history(Request $request, RequisitionService $requisitions): JsonResponse
    {
        $user = $request->user();
        $register = $requisitions->globalAccess($user) ? null : (string) $user->getAttribute('puntoventa');
        $rows = DB::table('libreria.requisiciones as r')->join('libreria.ventas as v', 'v.id', '=', 'r.venta_id')
            ->join('libreria.venta_dtes as d', 'd.id', '=', 'r.venta_dte_id')
            ->leftJoin('libreria.venta_invalidaciones as i', 'i.venta_dte_id', '=', 'd.id')
            ->when($register !== null, fn ($query) => $query->where('v.caja', $register))->orderByDesc('r.id')->limit(50)
            ->get(['r.*', 'v.caja', 'v.total', 'v.estado as sale_state', 'd.numero_control', 'd.user_id as operator_id', 'd.transmision_estado', 'd.sello_recepcion', 'd.guardado_externo_at', 'i.estado as invalidation_state', 'i.aplicada_at']);
        $result = $rows->map(function ($row) use ($request): array {
            $user = $request->user();
            $owner = (int) $row->operator_id === (int) $user->id;
            $annulled = $row->aplicada_at !== null || $row->sale_state === 'ANULADO';
            $state = $annulled ? 'Anulada' : ($row->guardado_externo_at === null ? 'Guardado pendiente' : match ($row->transmision_estado) {
                'ACEPTADO' => 'Aceptado', 'ACEPTADO_PRUEBA' => 'Aceptado (pruebas)', 'RECHAZADO' => 'Rechazado', 'REVISION' => 'Requiere revisión', default => 'Pendiente',
            });

            return ['id' => $row->numero_control, 'client' => RequisitionService::RECEIVER,
                'date' => CarbonImmutable::parse($row->created_at)->setTimezone('America/El_Salvador')->toDateString(),
                'time' => CarbonImmutable::parse($row->created_at)->setTimezone('America/El_Salvador')->format('H:i'),
                'total' => BigDecimal::of((string) $row->total)->multipliedBy(100)->toScale(0, RoundingMode::HalfUp)->toInt(),
                'status' => $state, 'register' => $row->caja, 'operator' => $row->actor_name,
                'detailUrl' => route('libreria.requisiciones.show', $row->id), 'folio' => 'REQ-'.str_pad((string) $row->id, 6, '0', STR_PAD_LEFT),
                'ticketUrl' => route('libreria.requisiciones.ticket', $row->id), 'canPrint' => $user->can('libreria.requisiciones.descargar'),
                'canRetry' => $owner && $user->can('libreria.ventas.reintentar') && $user->can('libreria.ventas.transmitir'),
                'canManage' => $owner, 'canTransmit' => $owner && $user->can('libreria.ventas.transmitir'), 'canDownload' => $owner && $user->can('libreria.ventas.descargar'),
                'pending' => $row->guardado_externo_at === null, 'transmissionState' => $row->transmision_estado, 'seal' => $row->sello_recepcion,
                'retryUrl' => route('libreria.ventas.retry', $row->venta_dte_id), 'downloadUrl' => route('libreria.ventas.download', $row->venta_dte_id),
                'transmitUrl' => route('libreria.ventas.transmit', $row->venta_dte_id), 'invalidationState' => $row->invalidation_state,
                'invalidationUrl' => route('libreria.ventas.invalidacion.show', $row->venta_dte_id),
                'canInvalidate' => $user->can('libreria.ventas.invalidar') && ($row->invalidation_state !== null || (! $annulled && in_array($row->transmision_estado, ['ACEPTADO', 'ACEPTADO_PRUEBA'], true)))];
        });

        return response()->json(['register' => $register, 'data' => $result]);
    }

    public function show(Request $request, int $requisition, RequisitionService $requisitions): JsonResponse
    {
        return response()->json($requisitions->detail($requisitions->authorized($request->user(), $requisition)));
    }

    public function ticket(Request $request, int $requisition, RequisitionService $requisitions, SaleTicketService $tickets): Response
    {
        $row = $requisitions->authorized($request->user(), $requisition);
        $journal = DB::table('libreria.venta_dtes')->where('id', $row->venta_dte_id)->first();
        $journal->anulado = DB::table('libreria.venta_invalidaciones')->where('venta_dte_id', $journal->id)->whereNotNull('aplicada_at')->exists();
        $journal->requisitionState = $journal->anulado ? 'ANULADO' : $journal->transmision_estado;

        return response($tickets->render($journal, $requisitions->detail($row)), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="REQ-'.$row->id.'.pdf"', 'Cache-Control' => 'private, no-store',
        ]);
    }
}
