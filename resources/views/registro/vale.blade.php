<style>
    h1 { font-size: 21pt; color: #171717; }
    h2 { font-size: 13pt; }
    .muted { color: #666; font-size: 9pt; }
    th { background-color: #eeeae0; font-weight: bold; }
    td, th { padding: 8px; border-bottom: 1px solid #ddd; }
    .annulled { color: #b91c1c; font-size: 24pt; font-weight: bold; }
</style>
<h1>Colegio Santa Cecilia</h1>
<h2>Registro académico · Vale {{ $voucher['folio'] }}</h2>
@if ($voucher['state'] === 'ANULADO')<p class="annulled">ANULADO</p>@endif
<p class="muted">Solicitud: {{ $voucher['requestedAt'] }} · Cobro: {{ $voucher['invoicedAt'] }}</p>
<table width="100%" cellpadding="6">
    <tr><td width="70%"><strong>Alumno:</strong> {{ $voucher['student']['name'] }}</td><td width="30%"><strong>Carnet:</strong> {{ ($voucher['student']['code'] ?? null) ?: 'No disponible' }}</td></tr>
    <tr><td><strong>Grado / sección:</strong> {{ trim(($voucher['student']['grade'] ?? '').' '.($voucher['student']['section'] ?? '')) ?: 'No disponible' }}</td><td><strong>Año:</strong> {{ ($voucher['student']['year'] ?? null) ?: 'No disponible' }}</td></tr>
</table>
<p class="muted">Datos {{ ($voucher['student']['mode'] ?? '') === 'manual' ? 'capturados manualmente' : 'consultados en la plataforma académica' }}.</p>
<br>
<table width="100%" cellpadding="8">
    <thead><tr><th width="12%">Cant.</th><th width="88%">Concepto / observaciones</th></tr></thead>
    <tbody>
        @foreach ($voucher['details'] as $detail)
            <tr><td width="12%">{{ $detail['quantity'] }}</td><td width="88%"><strong>{{ $detail['product_name'] }}</strong><br>{!! nl2br(e($detail['observation'] ?: 'Sin observaciones adicionales.')) !!}</td></tr>
        @endforeach
    </tbody>
</table>
<br>
@if ($voucher['observation'])
    <h2>Observaciones de la solicitud</h2>
    <p>{!! nl2br(e($voucher['observation'])) !!}</p>
@endif
<p><strong>DTE:</strong> {{ $voucher['number'] }}<br><strong>Estado DTE:</strong> {{ $voucher['state'] }}</p>
<p class="muted">Solicitado por: {{ $voucher['requester'] }}<br>Documento de control de Registro académico. Consulta el comprobante fiscal para el detalle del cobro.</p>
