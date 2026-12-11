@php
    $totalField = $documents->totalField($doc);
    $labels = ['subTotalVentas' => 'Suma total de operaciones', 'totalCompra' => 'Total de compras', 'totalSujetoRetencion' => 'Total sujeto a retención',
        'totalDescu' => 'Descuento total', 'descu' => 'Descuento', 'subTotal' => 'Sub-total', 'totalIva' => 'IVA incluido',
        'ivaPerci1' => 'IVA percibido', 'ivaRete1' => 'IVA retenido', 'totalIVAretenido' => 'Total IVA retenido',
        'reteRenta' => 'Retención de renta', 'totalNoGravado' => 'Otros montos no afectos', 'saldoFavor' => 'Saldo a favor'];
@endphp
<table width="100%" cellpadding="3" nobr="true">
    @if(isset($summary['condicionOperacion']))<tr><td colspan="2" align="right"><b>Condición de la operación: {{ $printer->operation($doc) }}</b></td></tr>@endif
    <tr><td width="56%" style="border:0.6px solid #333;">
        @if(!empty($summary['totalLetras']) || !empty($summary['totalIVAretenidoLetras']))<b>Valor en letras:</b><br>{{ $summary['totalLetras'] ?? $summary['totalIVAretenidoLetras'] }}<br><br>@endif
        @if($observation !== '')<b>Observaciones:</b><br>@if($longObservation)Continúan al final del documento.@else{!! nl2br(e($observation)) !!}@endif @endif
    </td><td width="44%" style="border:0.6px solid #333;"><table width="100%" cellpadding="2">
        @foreach($labels as $field => $label)
            @if($field !== $totalField && isset($summary[$field]))<tr><td width="75%">{{ $label }}</td><td width="25%" align="right">{{ $printer->amount($summary[$field]) }}</td></tr>@endif
        @endforeach
        @foreach($summary['tributos'] ?? [] as $tax)<tr><td width="75%">{{ $tax['descripcion'] ?? ('Tributo '.($tax['codigo'] ?? '')) }}</td><td width="25%" align="right">{{ $printer->amount($tax['valor'] ?? null) }}</td></tr>@endforeach
        @if($totalField !== null)<tr bgcolor="#eeeeea"><td width="75%"><b>{{ \App\Services\Libreria\DteHistoryDocumentService::TOTAL_FIELDS[$totalField] }}</b></td><td width="25%" align="right"><b>{{ $printer->amount($documents->total($doc)) }}</b></td></tr>@endif
    </table></td></tr>
</table>
