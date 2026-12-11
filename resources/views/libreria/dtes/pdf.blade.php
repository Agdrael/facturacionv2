@php
    $emitter = $doc['emisor'] ?? [];
    $generic = $generic ?? !in_array($record['type'], ['01', '03'], true);
    $documents = $documents ?? app(\App\Services\Libreria\DteHistoryDocumentService::class);
    $receiver = $documents->recipient($doc);
    $id = $doc['identificacion'];
    $summary = $doc['resumen'] ?? (array_is_list($doc['cuerpoDocumento']) ? [] : $doc['cuerpoDocumento']);
    $extension = $doc['extension'] ?? [];
    $observation = (string) ($summary['observaciones'] ?? '');
    $longObservation = mb_strlen($observation) > 500;
@endphp

@fragment('identity')
<table width="100%" cellpadding="2"><tr>
    <td width="52%" valign="top"><b>Modelo de facturación:</b> {{ (int) ($id['tipoModelo'] ?? 0) === 1 ? 'Modelo facturación previo' : ((int) ($id['tipoModelo'] ?? 0) === 2 ? 'Modelo facturación diferido' : ($id['tipoModelo'] ?? '—')) }}<br>
        <b>Tipo de transmisión:</b> {{ (int) ($id['tipoOperacion'] ?? 0) === 1 ? 'Transmisión normal' : ((int) ($id['tipoOperacion'] ?? 0) === 2 ? 'Transmisión por contingencia' : ($id['tipoOperacion'] ?? '—')) }}<br>
        @if(!$generic || isset($summary['condicionOperacion']))<b>Condición de la operación:</b> {{ $printer->operation($doc) }}@endif</td>
    <td width="48%" valign="top"><b>Código de generación:</b> {{ $record['uuid'] }}<br><b>Número de control:</b> {{ $record['number'] }}<br><b>Sello de recepción:</b> {{ $record['seal'] }}<br><b>Fecha y hora de generación:</b> {{ $record['date'] }} {{ $record['time'] }}</td>
</tr></table>
<br>
<table width="100%" cellpadding="3" cellspacing="0" nobr="true">
    <tr>
        <td width="48%" align="center" bgcolor="#eeeeea" style="border:0.6px solid #333;"><b>Emisor</b></td>
        <td width="4%"></td>
        <td width="48%" align="center" bgcolor="#eeeeea" style="border:0.6px solid #333;"><b>Receptor</b></td>
    </tr>
    <tr>
    <td width="48%" valign="top" style="border:0.6px solid #333;">
        <b>Razón social:</b> {{ $emitter['nombre'] ?? '—' }}<br>
        <b>Establecimiento:</b> {{ $emitter['nombreComercial'] ?? '—' }}<br>
        <b>NIT:</b> {{ $emitter['nit'] ?? '—' }}<br>
        @if(!$generic || isset($emitter['nrc']))<b>NRC:</b> {{ $emitter['nrc'] ?? '—' }}<br>@endif
        @if(!$generic || isset($emitter['descActividad']))<b>Actividad económica:</b> {{ $emitter['descActividad'] ?? '—' }}<br>@endif
        @if(!$generic || isset($emitter['direccion']))<b>Dirección:</b> {{ $printer->address($emitter, $catalogs) }}<br>@endif
        @if(!$generic || isset($emitter['telefono']))<b>Teléfono:</b> {{ $emitter['telefono'] ?? '—' }}<br>@endif
        @if(!$generic || isset($emitter['correo']))<b>Correo:</b> {{ $emitter['correo'] ?? '—' }}@endif
    </td>
    <td width="4%"></td>
    <td width="48%" valign="top" style="border:0.6px solid #333;">
        <b>Nombre:</b> {{ $receiver['nombre'] ?? '—' }}<br>
        <b>Tipo de documento:</b> {{ $catalogs['documents'][$receiver['tipoDocumento'] ?? ''] ?? ($receiver['tipoDocumento'] ?? (isset($receiver['nit']) ? 'NIT' : '—')) }}<br>
        <b>Número de documento:</b> {{ $receiver['numDocumento'] ?? $receiver['nit'] ?? '—' }}<br>
        @if(!$generic || isset($receiver['nrc']))<b>NRC:</b> {{ $receiver['nrc'] ?? '—' }}<br>@endif
        @if(!$generic || isset($receiver['descActividad']))<b>Actividad económica:</b> {{ $receiver['descActividad'] ?? '—' }}<br>@endif
        @if(!$generic || isset($receiver['direccion']))<b>Dirección:</b> {{ $printer->address($receiver, $catalogs) }}<br>@endif
        @if(!$generic || isset($receiver['telefono']))<b>Teléfono:</b> {{ $receiver['telefono'] ?? '—' }}<br>@endif
        @if(!$generic || isset($receiver['correo']))<b>Correo:</b> {{ $receiver['correo'] ?? '—' }}@endif
    </td>
</tr></table>
@endfragment

@fragment('items')
@if($generic)
    @include('libreria.dtes.other-items')
@else
<table width="100%" cellpadding="3" style="border:0.5px solid #555;">
    <thead><tr bgcolor="#292929" color="#ffffff">
        <th width="4%" align="center"><b>N.º</b></th><th width="12%"><b>Código de producto</b></th><th width="26%"><b>Descripción</b></th>
        <th width="5%" align="center"><b>Cant.</b></th><th width="8%" align="center"><b>U.<br>medida</b></th><th width="10%" align="right"><b>Precio unitario</b></th>
        <th width="9%" align="right"><b>Descuento</b></th><th width="8%" align="right"><b>Ventas no sujetas</b></th><th width="9%" align="right"><b>Ventas exentas</b></th><th width="9%" align="right"><b>Ventas gravadas</b></th>
    </tr></thead>
    <tbody>@foreach($doc['cuerpoDocumento'] as $line)
        <tr nobr="true">
            <td width="4%" align="center">{{ $line['numItem'] ?? $loop->iteration }}</td><td width="12%">{{ $line['codigo'] ?? '—' }}</td><td width="26%">{!! nl2br(e($line['descripcion'])) !!}</td>
            <td width="5%" align="center">{{ $printer->quantity($line['cantidad']) }}</td><td width="8%" align="center">{{ $catalogs['units'][(string) ($line['uniMedida'] ?? '')] ?? ($line['uniMedida'] ?? '—') }}</td>
            <td width="10%" align="right">{{ $printer->amount($line['precioUni'] ?? null, 5) }}</td>
            <td width="9%" align="right">@php($discount = $discounts['lines'][$loop->index])<b>{{ $printer->amount($discount['total']) }}</b>@if($discount['general'] !== null && (float) $discount['general'] > 0)<br><span style="font-size:5.5pt;">Línea {{ $printer->amount($discount['individual']) }}<br>General {{ $printer->amount($discount['general']) }}</span>@endif</td>
            <td width="8%" align="right">{{ $printer->amount($line['ventaNoSuj'] ?? null) }}</td><td width="9%" align="right">{{ $printer->amount($line['ventaExenta'] ?? null) }}</td><td width="9%" align="right">{{ $printer->amount($line['ventaGravada'] ?? null) }}</td>
        </tr>
    @endforeach</tbody>
</table>
@if($discounts['hasGeneral'])<p style="font-size:6pt;">El descuento por producto incluye su parte del descuento general, ya considerada en el total a pagar.@if((float) $discounts['unallocated'] > 0) No se conserva un desglose verificable por producto para {{ $printer->amount($discounts['unallocated']) }} del descuento general.@endif</p>@endif
@endif
@endfragment

@fragment('summary')
@if($generic)
    @include('libreria.dtes.other-summary')
@else
<table width="100%" cellpadding="3" nobr="true">
    <tr><td colspan="2" align="right"><b>Condición de la operación: {{ $printer->operation($doc) }}</b></td></tr>
    <tr>
        <td width="56%" style="border:0.6px solid #333;"><b>Valor en letras:</b><br>{{ $summary['totalLetras'] ?? '—' }}<br><br><b>Observaciones:</b><br>@if($longObservation)Continúan al final del documento.@else{!! nl2br(e($observation)) !!}@endif
            @if((int) ($summary['condicionOperacion'] ?? 0) === 2 && !empty($summary['pagos']))
                <br><br><b>Condiciones de crédito registradas:</b>
                @foreach($summary['pagos'] as $payment)<br>{{ $payment['periodo'] ?? '—' }} período(s) · Plazo {{ $payment['plazo'] ?? '—' }} · {{ $printer->amount($payment['montoPago'] ?? null) }}@endforeach
            @endif
        </td>
        <td width="44%" style="border:0.6px solid #333;">
            <table width="100%" cellpadding="2">
                @foreach([
                    'Suma total de operaciones' => $summary['subTotalVentas'] ?? null,
                    'Descuento total' => $summary['totalDescu'] ?? null,
                    'Sub-total' => $summary['subTotal'] ?? null,
                ] as $label => $amount)<tr><td width="75%">{{ $label }}</td><td width="25%" align="right">{{ $printer->amount($amount) }}</td></tr>@endforeach
                @if($record['type'] === '03')
                    @foreach($summary['tributos'] ?? [] as $tax)
                        <tr><td width="75%">{{ $tax['descripcion'] ?? ('Tributo '.$tax['codigo']) }}</td><td width="25%" align="right">{{ $printer->amount($tax['valor'] ?? null) }}</td></tr>
                    @endforeach
                @elseif(array_key_exists('totalIva', $summary))
                    <tr><td width="75%">IVA incluido</td><td width="25%" align="right">{{ $printer->amount($summary['totalIva']) }}</td></tr>
                @endif
                @foreach([
                    'IVA percibido' => $summary['ivaPerci1'] ?? null,
                    'IVA retenido' => $summary['ivaRete1'] ?? null,
                    'Retención de renta' => $summary['reteRenta'] ?? null,
                    'Monto total de la operación' => $summary['montoTotalOperacion'] ?? null,
                    'Otros montos no afectos' => $summary['totalNoGravado'] ?? null,
                ] as $label => $amount)@if($amount !== null)<tr><td width="75%">{{ $label }}</td><td width="25%" align="right">{{ $printer->amount($amount) }}</td></tr>@endif @endforeach
                <tr bgcolor="#eeeeea"><td width="75%"><b>Total a pagar</b></td><td width="25%" align="right"><b>{{ $printer->amount($summary['totalPagar'] ?? $summary['montoTotalOperacion'] ?? null) }}</b></td></tr>
                @if(isset($summary['saldoFavor']))<tr><td width="75%">Saldo a favor</td><td width="25%" align="right">{{ $printer->amount($summary['saldoFavor']) }}</td></tr>@endif
            </table>
        </td>
    </tr>
</table>
@endif
@endfragment

@fragment('responsibles')
@if(!$generic || !empty($extension))
<table width="100%" cellpadding="2" cellspacing="0" nobr="true"><tr>
    <td width="50%" valign="top" style="border:0.6px solid #333;"><b>Responsable por parte del emisor:</b><br>{{ $extension['nombEntrega'] ?? $emitter['nombre'] ?? '—' }}<br><b>N.º de documento:</b> {{ $extension['docuEntrega'] ?? $emitter['nit'] ?? '—' }}</td>
    <td width="50%" valign="top" style="border:0.6px solid #333;"><b>Responsable por parte del receptor:</b><br>{{ $extension['nombRecibe'] ?? $receiver['nombre'] ?? '—' }}<br><b>N.º de documento:</b> {{ $extension['docuRecibe'] ?? $receiver['numDocumento'] ?? $receiver['nit'] ?? '—' }}</td>
</tr></table>
@endif
@endfragment

@fragment('observations')
<h3>Observaciones del documento</h3><p>{!! nl2br(e($observation)) !!}</p>
@endfragment
