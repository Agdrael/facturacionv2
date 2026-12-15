@php
    $money = fn ($value) => $value === null ? '—' : '$'.\App\Services\Libreria\ReceiptMoney::decimal($value);
    $sales = $report['kind'] === 'ventas';
    $accounting = $report['area'] === 'contaduria';
    $pdfFirst ??= true;
    $pdfLast ??= true;
    $pdfDocumentCount ??= count($report['rows']);
@endphp
<style>h1 {font-size:16pt;} h2 {font-size:10pt;} th {font-weight:bold; background-color:#eeeae0;} td,th {border-bottom:1px solid #ddd;} .muted {color:#666;} .right {text-align:right;}</style>
@if($pdfFirst)
<h1>Colegio Santa Cecilia</h1><h2>{{ $report['title'] }} · {{ $report['filters']['from'] }} al {{ $report['filters']['to'] }}</h2>
<p class="muted">Caja: {{ $report['filters']['register'] === 'all' ? 'Todas' : $report['filters']['register'] }} · Origen: {{ ($report['filters']['origin'] === 'all' ? 'V1 + V2' : strtoupper($report['filters']['origin'])) }} · Estado: {{ $report['filters']['status'] }}<br>Generado: {{ $report['generatedAt'] }} · {{ $report['generatedBy'] }} · Hora de El Salvador · USD</p>
@endif
@if (isset($report['journal']))
    <table width="100%" cellpadding="5"><thead><tr><th width="14%">CUENTA</th><th width="25%">CONCEPTO1</th><th width="37%">CONCEPTO2</th><th width="6%">CONTRA</th><th width="9%">CARGO</th><th width="9%">ABONO</th></tr></thead><tbody>
        @forelse($report['journal']['rows'] as $entry)<tr @if(str_contains($entry[2], 'ANULACIÓN DE OTRO MES')) bgcolor="#DDF2FC" @endif><td width="14%">{{ $entry[0] }}</td><td width="25%">{{ $entry[1] }}</td><td width="37%">{{ $entry[2] }}</td><td width="6%">{{ $entry[3] }}</td><td width="9%" class="right">{{ $entry[4] }}</td><td width="9%" class="right">{{ $entry[5] }}</td></tr>@empty<tr><td colspan="6">No hay movimientos para generar partidas.</td></tr>@endforelse
        @if($pdfLast)<tr><td colspan="4"><strong>Totales</strong></td><td width="9%" class="right"><strong>{{ $money($report['journalTotal']) }}</strong></td><td width="9%" class="right"><strong>{{ $money($report['journalTotal']) }}</strong></td></tr>@endif
    </tbody></table>
    @if($sales && $pdfLast)<p class="muted">Costo según el kardex de salida. Cuentas de inventario según configuración del producto.</p>@endif
@else
<table width="100%" cellpadding="4"><thead>
@if ($sales && $accounting)
    <tr><th width="8%">Fecha</th><th width="6%">Origen / caja</th><th width="24%">Documento / generación</th><th width="17%">Cliente</th><th width="8%">Estado</th><th width="6%">Exentas</th><th width="6%">Gravadas</th><th width="6%">IVA</th><th width="7%">Total</th><th width="6%">Cobrado</th><th width="6%">Crédito</th></tr>
@else
    <tr><th width="9%">Fecha / origen</th><th width="23%">{{ $sales ? 'DTE / cliente' : 'Recibo / destinatario' }}</th><th width="26%">Conceptos / observación</th><th width="22%">Medios de pago / crédito</th><th width="10%">Estado</th><th width="10%">Total</th></tr>
@endif
</thead><tbody>
@forelse ($report['rows'] as $row)
    @if ($sales && $accounting)
        <tr @if($row['previousMonth'] ?? false) bgcolor="#DDF2FC" @endif><td width="8%">{{ $row['date'] }}</td><td width="6%">{{ $row['source'] }}<br>{{ $row['register'] }}</td><td width="24%">{{ $row['number'] }}<br><span class="muted">{{ $row['uuid'] }}</span></td><td width="17%">{{ $row['client'] }}</td><td width="8%">{{ $row['state'] }}</td><td width="6%" class="right">{{ $money($row['exempt']) }}</td><td width="6%" class="right">{{ $money($row['taxed']) }}</td><td width="6%" class="right">{{ $money($row['vat']) }}</td><td width="7%" class="right">{{ $money($row['total']) }}</td><td width="6%" class="right">{{ $money($row['collected']) }}</td><td width="6%" class="right">{{ $money($row['credit']) }}</td></tr>
    @else
        <tr @if($row['previousMonth'] ?? false) bgcolor="#DDF2FC" @endif><td width="9%">{{ $row['date'] }}<br>{{ $row['source'] }} · {{ $row['register'] }}</td><td width="23%"><strong>{{ $row['number'] }}</strong><br>{{ $row['client'] }}@if($row['student'])<br>Alumno: {{ $row['student'] }}@endif</td><td width="26%">{!! nl2br(e($row['description'])) !!}<br><span class="muted">{!! nl2br(e($row['observation'])) !!}</span></td><td width="22%">{{ $export->methods($row['payments']) }}@if($row['credit'])<br>Crédito al emitir: {{ $money($row['credit']) }}@endif</td><td width="10%">{{ $row['state'] }}</td><td width="10%" class="right">{{ $money($row['total']) }}</td></tr>
    @endif
    @if ($row['paymentIssue'] || $row['fiscalIssue'] || ($row['identityIssue'] ?? null) || ($row['accountingIssue'] ?? null))<tr><td colspan="{{ $sales && $accounting ? 11 : 6 }}" class="muted">{{ $row['number'] }} · Revisar: {{ $row['paymentIssue'] }} {{ $row['fiscalIssue'] }} {{ $row['identityIssue'] ?? '' }} {{ $row['accountingIssue'] ?? '' }}</td></tr>@endif
@empty
    <tr><td colspan="{{ $sales && $accounting ? 11 : 6 }}">No hay documentos para los filtros seleccionados.</td></tr>
@endforelse
</tbody></table>
@endif
@if($pdfLast)
<h2>Totales verificados</h2>
<p>{{ $pdfDocumentCount }} {{ $accounting ? 'movimientos' : 'documentos' }} mostrados · {{ $report['summary']['unverified'] }} con importes o identidad por conciliar.<br>{{ $accounting ? 'Total neto de movimientos' : 'Total vigente' }}: <strong>{{ $money($report['summary']['total']) }}</strong> · Cobrado neto: <strong>{{ $money($report['summary']['collected']) }}</strong>@if($sales) · Crédito pendiente al emitir: {{ $money($report['summary']['credit']) }}@endif</p>
<table width="55%" cellpadding="4"><thead><tr><th>Medio de pago</th><th class="right">Cobrado</th></tr></thead><tbody>@foreach($report['summary']['methods'] as $code => $amount)<tr><td>{{ $report['methodLabels'][$code] ?? 'Medio '.$code }}</td><td class="right">{{ $money($amount) }}</td></tr>@endforeach</tbody></table>
<p class="muted">@if($accounting)La emisión conserva sus importes y la anulación los resta en su propia fecha. Celeste: anulación de una emisión de otro mes. Los movimientos no representan devoluciones de dinero.@else Los totales vigentes excluyen anulados y documentos con importes o identidad por conciliar.@endif Los importes desconocidos se muestran como «—».@if($sales)<br>Crédito al emitir no representa el saldo actual de CXC. Las ventas gravadas conservan la base del DTE: Factura con IVA incluido y crédito fiscal sin IVA incluido.@endif</p>
@if($report['summary']['annulled'])<p>Anulados: {{ $report['summary']['annulled'] }} · Importe original conocido: {{ $money($report['summary']['annulledAmount']) }}. No implica devolución de dinero.</p>@endif
@endif
