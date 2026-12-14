@php
    $summary = $report['summary'];
    $extraWidths = $summary['sheet'] === 'Resumen diario' ? [12, 7, 7, 14, 14, 18, 12, 16] : [7, 13, 13, 10, 10, 13, 13, 10, 11];
@endphp
<style>h3 {font-size:10pt;} .heading {text-align:center; font-size:10pt;} th {font-weight:bold; border-bottom:1px solid #111;} td {border-bottom:0.25px solid #ddd;} .right {text-align:right;}</style>
@if($pdfFirst ?? true)
    <h3 @if($pdfSummaryPageBreak ?? false) pagebreak="true" @endif align="center">{{ $summary['title'] }} · Todas las cajas</h3>
    <p class="heading">Desde {{ \Carbon\CarbonImmutable::parse($report['filters']['from'])->format('d/m/Y') }} hasta {{ \Carbon\CarbonImmutable::parse($report['filters']['to'])->format('d/m/Y') }} · USD</p>
@endif
<table width="100%" cellpadding="4"><thead><tr>@foreach($summary['headers'] as $index => $header)<th width="{{ $extraWidths[$index] }}%">{{ $header }}</th>@endforeach</tr></thead><tbody>
    @forelse($report['rows'] as $cells)<tr>@foreach($cells as $index => $cell)<td width="{{ $extraWidths[$index] }}%" @if(in_array($index + 1, $summary['moneyColumns'], true)) class="right" @endif>{{ $cell }}</td>@endforeach</tr>@empty<tr><td colspan="{{ count($summary['headers']) }}">No hay documentos para resumir.</td></tr>@endforelse
</tbody></table>
