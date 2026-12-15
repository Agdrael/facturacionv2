@php
    $summary = $report['summary'];
    $range = $summary['sheet'] !== 'Resumen diario';
    $extraWidths = $range ? [8, 16, 13, 16, 13, 6, 6, 8, 6, 8] : [12, 7, 7, 14, 14, 18, 12, 16];
    $firstMoney = $summary['moneyColumns'][0];
@endphp
<style>h3 {font-size:12pt;} .heading {text-align:center; font-size:10pt;} th {font-weight:bold; border-bottom:1px solid #111;} td {border-bottom:0.25px solid #ddd;} .right {text-align:right;} .total {font-weight:bold; background-color:#eee;} .muted {font-size:7pt; color:#666;}</style>
@if($pdfFirst ?? true)
    <h3 @if($pdfSummaryPageBreak ?? false) pagebreak="true" @endif align="center">{{ $summary['title'] }} · Todas las cajas</h3>
    <p class="heading">{{ $report['issuer']['nombre'] ?? '' }} · NRC {{ $report['issuer']['nrc'] ?? '—' }}</p>
    <p class="heading">Desde {{ \Carbon\CarbonImmutable::parse($report['filters']['from'])->format('d/m/Y') }} hasta {{ \Carbon\CarbonImmutable::parse($report['filters']['to'])->format('d/m/Y') }} · USD</p>
    @if(($report['environment'] ?? '00') !== '01')<p class="heading"><strong>AMBIENTE DE PRUEBAS</strong></p>@endif
@endif
<table width="100%" cellpadding="4"><thead><tr>@foreach($summary['headers'] as $index => $header)<th width="{{ $extraWidths[$index] }}%">{{ $header }}</th>@endforeach</tr></thead><tbody>
    @forelse($report['rows'] as $cells)<tr>@foreach($cells as $index => $cell)<td width="{{ $extraWidths[$index] }}%" @if(in_array($index + 1, $summary['moneyColumns'], true)) class="right" @endif @if($range && $index > 0 && $index < 5) style="font-size:6pt;" @endif>{{ $cell }}</td>@endforeach</tr>@empty<tr><td colspan="{{ count($summary['headers']) }}">No hay documentos para resumir.</td></tr>@endforelse
    @if(($pdfLast ?? true) && isset($summary['totalRow']))
        <tr class="total"><td colspan="{{ $firstMoney - 1 }}" width="{{ array_sum(array_slice($extraWidths, 0, $firstMoney - 1)) }}%">TOTAL GENERAL</td>
            @foreach(array_slice($summary['totalRow'], $firstMoney - 1) as $index => $cell)<td width="{{ $extraWidths[$index + $firstMoney - 1] }}%" class="right" style="font-size:6pt;">{{ $cell }}</td>@endforeach
        </tr>
    @endif
</tbody></table>
@if($pdfLast ?? true)
    <p class="muted">{{ $report['scope'] ?? '' }}<br>Los totales reúnen todas las cajas: emisiones positivas y anulaciones negativas en su propia fecha. Primer y último DTE corresponden únicamente a emisiones del día.<br>Generado {{ $report['generatedAt'] ?? '' }} por {{ $report['generatedBy'] ?? '' }} · Hora de El Salvador.</p>
@endif
