@php
    $ccf = $report['filters']['document_type'] === '03';
    $money = fn ($amount) => $amount === null ? 'No incluido' : number_format($amount / 100, 2, '.', ',');
    $date = fn ($value) => \Carbon\CarbonImmutable::parse($value)->format('d/m/Y');
    $widths = $ccf ? [3, 6, 3, 19, 7, 18, 6, 6, 7, 5, 6, 6, 8] : [3, 6, 3, 18, 6, 15, 13, 6, 6, 7, 6, 5, 6];
    $headers = $ccf
        ? ['#', 'Fecha', 'Doc', 'Código de Generación / Control', 'NRC', 'Cliente', 'Sub-Total No Sujeto', 'Sub-Total Exento', 'Sub-Total Gravado', 'IVA', 'Retención', 'Percepción', 'Total']
        : ['#', 'Fecha', 'Doc', 'Número / Código de Generación', 'NRC / Carné Exen.', 'Cliente', 'Concepto', 'Interno No Sujeto', 'Interno Exento', 'Interno Gravado', 'IVA incluido', 'Export.', 'Total'];
@endphp
<style>
    h1 { font-size: 15pt; text-align: center; } .heading { text-align: center; font-size: 10pt; }
    .muted { color: #666; font-size: 7pt; } .right { text-align: right; } .total { font-weight: bold; background-color: #efefef; }
    th { font-weight: bold; border-bottom: 1px solid #111; } td { border-bottom: 0.25px solid #ddd; }
    .operations td, .operations th { border: 0.5px solid #444; } .operations th { background-color: #eee; }
</style>
<h1>{{ $report['title'] }}</h1>
<p class="heading"><strong>{{ $report['issuer']['nombre'] ?? 'Sin documentos en el período' }}</strong><br>NIT: {{ $report['issuer']['nit'] ?? '—' }} · NRC: {{ $report['issuer']['nrc'] ?? '—' }}<br><strong>Desde: {{ $date($report['filters']['from']) }} &nbsp; Hasta: {{ $date($report['filters']['to']) }}</strong><br>(Valores expresados en Dólares de Estados Unidos de América)</p>
@if($report['environment'] !== '01')<p class="heading"><strong>AMBIENTE DE PRUEBAS · SIN VALIDEZ PARA PRESENTACIÓN FISCAL</strong></p>@endif
<table width="100%" cellpadding="3"><thead><tr>
    @foreach($headers as $i => $header)<th width="{{ $widths[$i] }}%">{{ $header }}</th>@endforeach
</tr></thead><tbody>
@forelse($report['rows'] as $index => $row)
    <tr>
        <td width="3%">{{ $index + 1 }}</td><td width="6%">{{ $date($row['date']) }}</td><td width="3%">{{ $row['type'] }}</td>
        @if($ccf)
            <td width="19%">{{ $row['uuid'] }}<br><span class="muted">{{ $row['number'] }}</span></td>
            <td width="7%">{{ $row['nrc'] }}</td><td width="18%">{{ $row['client'] }}@if($row['thirdParty'])<br><span class="muted">Por cuenta de terceros</span>@endif</td>
            @foreach(['nonSubject' => 6, 'exempt' => 6, 'taxed' => 7, 'vat' => 5, 'retention' => 6, 'perception' => 6, 'total' => 8] as $field => $width)<td width="{{ $width }}%" class="right">{{ $money($row[$field]) }}</td>@endforeach
        @else
            <td width="18%"><span style="font-size:6pt;">{{ $row['number'] }}<br>{{ $row['uuid'] }}</span></td>
            <td width="6%">{{ $row['nrc'] }}</td><td width="15%">{{ $row['client'] }}@if($row['annulled'])<br><strong>ANULADO</strong>@endif</td><td width="13%">{{ $row['concept'] }}</td>
            @foreach(['nonSubject' => 6, 'exempt' => 6, 'taxed' => 7, 'vat' => 6] as $field => $width)<td width="{{ $width }}%" class="right">{{ $money($row[$field]) }}</td>@endforeach
            <td width="5%" class="right">0.00</td><td width="6%" class="right">{{ $money($row['total']) }}</td>
        @endif
    </tr>
@empty
    <tr><td colspan="13">No hay documentos del tipo seleccionado para este período.</td></tr>
@endforelse
    <tr class="total">
        @if($ccf)
            <td colspan="6" width="56%">TOTALES</td>
            @foreach(['nonSubject' => 6, 'exempt' => 6, 'taxed' => 7, 'vat' => 5, 'retention' => 6, 'perception' => 6, 'total' => 8] as $field => $width)<td width="{{ $width }}%" class="right">{{ $money($report['totals'][$field]) }}</td>@endforeach
        @else
            <td colspan="7" width="64%">TOTALES</td>
            @foreach(['nonSubject' => 6, 'exempt' => 6, 'taxed' => 7, 'vat' => 6] as $field => $width)<td width="{{ $width }}%" class="right">{{ $money($report['totals'][$field]) }}</td>@endforeach
            <td width="5%" class="right">0.00</td><td width="6%" class="right">{{ $money($report['totals']['total']) }}</td>
        @endif
    </tr>
</tbody></table>
<p class="muted">{{ $report['count'] }} documentos · {{ $report['annulled'] }} anulados sin sumar · Pendientes excluidos: {{ $report['excluded']['PENDIENTE'] }} · Rechazados excluidos: {{ $report['excluded']['RECHAZADO'] }}.<br>Los importes se toman del DTE: en 01 las ventas gravadas incluyen IVA; en 03 representan la base sin IVA. Total corresponde al total a pagar del documento.</p>
@if($ccf)
    <h3 pagebreak="true" align="center">RESUMEN DE OPERACIONES DE VENTA · DTE 01 Y 03 DEL PERÍODO</h3>
    <p class="heading">{{ $report['issuer']['nombre'] ?? '' }} · NRC {{ $report['issuer']['nrc'] ?? '—' }}<br>Desde {{ $date($report['filters']['from']) }} hasta {{ $date($report['filters']['to']) }} · USD</p>
    <table nobr="true" class="operations" width="100%" cellpadding="4"><thead>
        <tr><th rowspan="2" width="44%">RESUMEN DE OPERACIONES DE VENTA</th><th colspan="2" width="22%" align="center">PROPIAS</th><th colspan="2" width="22%" align="center">A CTA DE TERCEROS</th><th rowspan="2" width="12%" align="center">IVA RETENIDO</th></tr>
        <tr><th width="11%" align="center">Valor Neto</th><th width="11%" align="center">Débito Fis.</th><th width="11%" align="center">Valor Neto</th><th width="11%" align="center">Débito Fis.</th></tr>
    </thead><tbody>
        @foreach($report['operations'] as $operation)
            <tr @if(str_starts_with($operation['label'], 'TOTAL')) class="total" @endif><td width="44%">{{ $operation['label'] }}</td>@foreach($operation['values'] as $index => $value)<td width="{{ $index === 4 ? 12 : 11 }}%" class="right">{{ $money($value) }}</td>@endforeach</tr>
        @endforeach
    </tbody></table>
@endif
@foreach($report['summaries'] ?? [] as $summary)
    @php($extraWidths = $summary['sheet'] === 'Resumen diario' ? [12, 7, 7, 14, 14, 18, 12, 16] : [7, 13, 13, 10, 10, 13, 13, 10, 11])
    <h3 pagebreak="true" align="center">{{ $summary['title'] }} · Todas las cajas</h3>
    <p class="heading">Desde {{ $date($report['filters']['from']) }} hasta {{ $date($report['filters']['to']) }} · USD</p>
    <table width="100%" cellpadding="4"><thead><tr>@foreach($summary['headers'] as $index => $header)<th width="{{ $extraWidths[$index] }}%">{{ $header }}</th>@endforeach</tr></thead><tbody>
        @forelse($summary['rows'] as $cells)<tr>@foreach($cells as $index => $cell)<td width="{{ $extraWidths[$index] }}%" @if(in_array($index + 1, $summary['moneyColumns'], true)) class="right" @endif>{{ $cell }}</td>@endforeach</tr>@empty<tr><td colspan="{{ count($summary['headers']) }}">No hay documentos para resumir.</td></tr>@endforelse
    </tbody></table>
@endforeach
<p class="muted">{{ $report['scope'] }}@if($ccf) Las filas «No incluido» no representan importes cero.@endif<br>Fuente: comprobantes electrónicos de V1 y V2, con verificación de identidad y confirmación de Hacienda. Generado {{ $report['generatedAt'] }} por {{ $report['generatedBy'] }} · Hora de El Salvador.</p>
