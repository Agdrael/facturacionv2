<?php

namespace App\Http\Controllers\Libreria;

use App\Http\Controllers\Controller;
use App\Services\Libreria\RegistrationRequestService;
use App\Services\Libreria\RegistrationVoucherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class RegistrationRequestController extends Controller
{
    public function index(Request $request, RegistrationRequestService $requests): JsonResponse
    {
        $input = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $page = $requests->history($request->user(), $input['q'] ?? '', '', (int) ($input['page'] ?? 1), true);

        $lines = DB::table('libreria.registro_solicitud_detalles')->whereIn('solicitud_id', $page->getCollection()->pluck('id')->all())->orderBy('id')->get()->groupBy('solicitud_id');
        $rows = $page->getCollection()->map(fn ($row): array => ['id' => $row->id, 'student_name' => $row->student_name, 'student_code' => $row->student_code,
            'requester_name' => $row->requester_name, 'created_at' => $row->created_at, 'observation' => $row->observation,
            'details' => ($lines->get($row->id) ?? collect())->map(fn ($line): array => ['name' => $line->product_name, 'quantity' => $line->quantity, 'observation' => $line->observation])->all(),
        ])->all();

        return response()->json(['data' => $rows, 'page' => $page->currentPage(), 'pages' => $page->lastPage()])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $registration, RegistrationRequestService $requests): JsonResponse
    {
        return response()->json($requests->billingDetail($request->user(), $registration))->header('Cache-Control', 'private, no-store');
    }

    public function voucher(Request $request, int $registration, RegistrationVoucherService $vouchers): Response
    {
        return response($vouchers->render($request->user(), $registration), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="vale-registro-'.$registration.'.pdf"',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
