<style>
    h1 { font-size: 21pt; color: #171717; } h2 { font-size: 13pt; }
    .muted { color: #666; font-size: 9pt; } th { background-color: #eeeae0; font-weight: bold; }
    td, th { padding: 8px; border-bottom: 1px solid #ddd; }
    .annulled { color: #b91c1c; font-size: 24pt; font-weight: bold; }
</style>
<h1>Colegio Santa Cecilia</h1><h2>CFP · Vale {{ $voucher['folio'] }}</h2>
@if ($voucher['state'] === 'ANULADO')<p class="annulled">ANULADO</p>@endif
<p class="muted">Solicitud: {{ $voucher['requestedAt'] }} · Cobro: {{ $voucher['invoicedAt'] }}</p>
<p><strong>Persona solicitada:</strong> {{ $voucher['person']['name'] }}<br><strong>Documento:</strong> {{ ($voucher['person']['document'] ?? null) ?: 'Sin especificar' }}</p>
<p class="muted">Receptor facturado: {{ $voucher['receiver']['name'] }} · {{ ($voucher['receiver']['document'] ?? null) ?: 'Sin documento' }}</p>
<table width="100%" cellpadding="8"><thead><tr><th width="10%">Cant.</th><th width="54%">Concepto / observaciones</th><th width="18%">Precio con IVA</th><th width="18%">Importe final</th></tr></thead><tbody>
    @foreach ($voucher['details'] as $index => $detail)
        <tr><td width="10%">{{ $detail['quantity'] }}</td><td width="54%"><strong>{{ $detail['product_name'] }}</strong><br>{!! nl2br(e($detail['observation'] ?: '')) !!}</td><td width="18%">${{ $detail['gross_price'] }}</td><td width="18%">${{ \Brick\Math\BigDecimal::of($voucher['billedLines'][$detail['id']]['finalAmount'])->toScale(2, \Brick\Math\RoundingMode::HalfUp) }}</td></tr>
    @endforeach
</tbody></table>
<p><strong>Subtotal:</strong> ${{ $voucher['totals']['subtotal'] }}<br><strong>Descuento general:</strong> {{ $voucher['discount'] }}% · ${{ $voucher['totals']['discount'] }}
@if (($voucher['totals']['roundingAdjustment'] ?? '0.00') !== '0.00')<br><strong>Ajuste por redondeo fiscal:</strong> ${{ $voucher['totals']['roundingAdjustment'] }}@endif
<br><strong>Total:</strong> ${{ $voucher['totals']['total'] }}</p>
@if ($voucher['observation'])<h2>Observaciones</h2><p>{!! nl2br(e($voucher['observation'])) !!}</p>@endif
<p><strong>DTE:</strong> {{ $voucher['number'] }}<br><strong>Estado DTE:</strong> {{ $voucher['state'] }}</p>
<p class="muted">Solicitado por: {{ $voucher['requester'] }}<br>Documento de control de CFP. Consulta el comprobante fiscal para el detalle tributario.</p>
