<?php

namespace App\Services\Libreria;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use TCPDF;

class CfpVoucherService
{
    public function __construct(private CfpRequestService $requests) {}

    /** @return array<string, mixed> */
    public function document(User $user, int $id): array
    {
        Gate::forUser($user)->authorize('cfp.solicitudes.descargar');
        $row = $this->requests->find($user, $id);
        abort_if($row->venta_dte_id === null || $row->invoiced_data === null, 409, 'El vale estará disponible después de registrar el cobro.');
        $snapshot = json_decode($row->invoiced_data, true, 512, JSON_THROW_ON_ERROR);

        return ['id' => $id, 'folio' => 'CFP-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT), 'person' => $snapshot['person'], 'receiver' => $snapshot['receiver'], 'discount' => $snapshot['discount'], 'totals' => $snapshot['totals'], 'billedLines' => $snapshot['billed_lines'], 'details' => $snapshot['details'],
            'observation' => $snapshot['observation'] ?? null,
            'requestedAt' => CarbonImmutable::parse($row->created_at)->setTimezone('America/El_Salvador')->format('d/m/Y H:i'),
            'invoicedAt' => CarbonImmutable::parse($row->invoiced_at)->setTimezone('America/El_Salvador')->format('d/m/Y H:i'),
            'requester' => $row->requester_name, 'number' => $row->numero_control,
            'state' => $row->invalidated_at !== null ? 'ANULADO' : ($row->transmision_estado ?: 'PENDIENTE')];
    }

    public function render(User $user, int $id): string
    {
        $document = $this->document($user, $id);
        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(14, 14, 14);
        $pdf->SetAutoPageBreak(true, 15);
        $pdf->SetCreator('Santa Cecilia');
        $pdf->SetTitle('Vale '.$document['folio']);
        $pdf->SetFont('dejavusans', '', 10);
        $pdf->AddPage();
        $pdf->writeHTML(view('cfp.vale', ['voucher' => $document])->render(), true, false, true, false, '');

        return $pdf->Output('', 'S');
    }
}
