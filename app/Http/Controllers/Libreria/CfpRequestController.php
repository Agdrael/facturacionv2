<?php

namespace App\Http\Controllers\Libreria;

use App\Http\Controllers\Controller;
use App\Services\Libreria\CfpRequestService;
use App\Services\Libreria\CfpVoucherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class CfpRequestController extends Controller
{
    public function index(Request $request, CfpRequestService $requests): JsonResponse
    {
        $input = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $page = $requests->history($request->user(), $input['q'] ?? '', '', (int) ($input['page'] ?? 1), true);

        $lines = DB::table('libreria.cfp_solicitud_detalles')->whereIn('solicitud_id', $page->getCollection()->pluck('id')->all())->orderBy('id')->get()->groupBy('solicitud_id');
        $rows = $page->getCollection()->map(fn ($row): array => ['id' => $row->id, 'person_name' => $row->person_name, 'person_document' => $row->person_document,
            'requester_name' => $row->requester_name, 'created_at' => $row->created_at, 'observation' => $row->observation,
            'total' => json_decode($row->totals, true, 512, JSON_THROW_ON_ERROR)['total'], 'discount' => $row->discount,
            'details' => ($lines->get($row->id) ?? collect())->map(fn ($line): array => ['name' => $line->product_name, 'quantity' => $line->quantity, 'observation' => $line->observation])->all(),
        ])->all();

        return response()->json(['data' => $rows, 'page' => $page->currentPage(), 'pages' => $page->lastPage()])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $cfp, CfpRequestService $requests): JsonResponse
    {
        return response()->json($requests->billingDetail($request->user(), $cfp))->header('Cache-Control', 'private, no-store');
    }

    public function voucher(Request $request, int $cfp, CfpVoucherService $vouchers): Response
    {
        return response($vouchers->render($request->user(), $cfp), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="vale-cfp-'.$cfp.'.pdf"',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
