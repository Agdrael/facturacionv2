@php
    $emitter = $doc['emisor'] ?? [];
    $receiver = $doc['receptor'] ?? [];
    $id = $doc['identificacion'];
    $summary = $doc['resumen'];
    $extension = $doc['extension'] ?? [];
    $observation = (string) ($summary['observaciones'] ?? '');
    $longObservation = mb_strlen($observation) > 500;
@endphp

@fragment('identity')
<table width="100%" cellpadding="4" style="border:0.5px solid #d4d4d0;" nobr="true">
    <tr bgcolor="#f2f2ef"><td colspan="2"><b>IDENTIFICACIÓN DEL DOCUMENTO</b></td></tr>
    <tr>
        <td width="52%"><span style="color:#666666;">Código de generación</span><br><b>{{ $record['uuid'] }}</b></td>
        <td width="48%"><span style="color:#666666;">Número de control</span><br><b>{{ $record['number'] }}</b></td>
    </tr>
    <tr>
        <td width="52%"><span style="color:#666666;">Sello de recepción</span><br>{{ $record['seal'] }}</td>
        <td width="48%"><span style="color:#666666;">Fecha y hora de emisión</span><br>{{ $record['date'] }} &nbsp; {{ $record['time'] }}</td>
    </tr>
</table>
<table width="100%" cellpadding="4">
    <tr>
        <td width="37%"><span style="color:#666666;">Modelo de facturación</span><br>{{ (int) ($id['tipoModelo'] ?? 0) === 1 ? 'Previo' : ((int) ($id['tipoModelo'] ?? 0) === 2 ? 'Diferido' : ($id['tipoModelo'] ?? '—')) }}</td>
        <td width="37%"><span style="color:#666666;">Transmisión</span><br>{{ (int) ($id['tipoOperacion'] ?? 0) === 1 ? 'Normal' : ((int) ($id['tipoOperacion'] ?? 0) === 2 ? 'Por contingencia' : ($id['tipoOperacion'] ?? '—')) }}</td>
        <td width="26%"><span style="color:#666666;">Condición de la operación</span><br><b>{{ $printer->operation($doc) }}</b></td>
    </tr>
</table>
<br>
<table width="100%" cellpadding="5" nobr="true"><tr>
    <td width="49%" style="border:0.5px solid #d4d4d0;">
        <table width="100%" cellpadding="4"><tr><td bgcolor="#f2f2ef"><b>EMISOR</b></td></tr></table>
        <b>Razón social:</b> {{ $emitter['nombre'] ?? '—' }}<br>
        <b>Establecimiento:</b> {{ $emitter['nombreComercial'] ?? '—' }}<br>
        <b>NIT:</b> {{ $emitter['nit'] ?? '—' }}<br>
        <b>NRC:</b> {{ $emitter['nrc'] ?? '—' }}<br>
        <b>Actividad económica:</b> {{ $emitter['descActividad'] ?? '—' }}<br>
        <b>Dirección:</b> {{ $printer->address($emitter, $catalogs) }}<br>
        <b>Teléfono:</b> {{ $emitter['telefono'] ?? '—' }}<br>
        <b>Correo:</b> {{ $emitter['correo'] ?? '—' }}
    </td>
    <td width="2%"></td>
    <td width="49%" style="border:0.5px solid #d4d4d0;">
        <table width="100%" cellpadding="4"><tr><td bgcolor="#f2f2ef"><b>RECEPTOR</b></td></tr></table>
        <b>Nombre:</b> {{ $receiver['nombre'] ?? '—' }}<br>
        <b>Tipo de documento:</b> {{ $catalogs['documents'][$receiver['tipoDocumento'] ?? ''] ?? ($receiver['tipoDocumento'] ?? (isset($receiver['nit']) ? 'NIT' : '—')) }}<br>
        <b>Número de documento:</b> {{ $receiver['numDocumento'] ?? $receiver['nit'] ?? '—' }}<br>
        <b>NRC:</b> {{ $receiver['nrc'] ?? '—' }}<br>
        <b>Actividad económica:</b> {{ $receiver['descActividad'] ?? '—' }}<br>
        <b>Dirección:</b> {{ $printer->address($receiver, $catalogs) }}<br>
        <b>Teléfono:</b> {{ $receiver['telefono'] ?? '—' }}<br>
        <b>Correo:</b> {{ $receiver['correo'] ?? '—' }}
    </td>
</tr></table>
@endfragment

@fragment('items')
<table width="100%" cellpadding="3" style="border:0.5px solid #d4d4d0;">
    <thead><tr bgcolor="#292929" color="#ffffff" style="font-size:6.6pt;">
        <th width="4%" align="center"><b>N.º</b></th><th width="10%"><b>Código</b></th><th width="28%"><b>Descripción del producto o servicio</b></th>
        <th width="5%" align="center"><b>Cant.</b></th><th width="8%" align="center"><b>U.<br>medida</b></th><th width="10%" align="right"><b>Precio unitario</b></th>
        <th width="9%" align="right"><b>Descuento</b></th><th width="8%" align="right"><b>Ventas no sujetas</b></th><th width="9%" align="right"><b>Ventas exentas</b></th><th width="9%" align="right"><b>Ventas gravadas</b></th>
    </tr></thead>
    <tbody>@foreach($doc['cuerpoDocumento'] as $line)
        <tr nobr="true" bgcolor="{{ $loop->even ? '#f7f7f5' : '#ffffff' }}">
            <td width="4%" align="center">{{ $line['numItem'] ?? $loop->iteration }}</td><td width="10%">{{ $line['codigo'] ?? '—' }}</td><td width="28%">{!! nl2br(e($line['descripcion'])) !!}</td>
            <td width="5%" align="center">{{ $printer->quantity($line['cantidad']) }}</td><td width="8%" align="center">{{ $catalogs['units'][(string) ($line['uniMedida'] ?? '')] ?? ($line['uniMedida'] ?? '—') }}</td>
            <td width="10%" align="right">{{ $printer->amount($line['precioUni'] ?? null, 5) }}</td><td width="9%" align="right">{{ $printer->amount($line['montoDescu'] ?? null) }}</td>
            <td width="8%" align="right">{{ $printer->amount($line['ventaNoSuj'] ?? null) }}</td><td width="9%" align="right">{{ $printer->amount($line['ventaExenta'] ?? null) }}</td><td width="9%" align="right">{{ $printer->amount($line['ventaGravada'] ?? null) }}</td>
        </tr>
    @endforeach</tbody>
</table>
@endfragment

@fragment('summary')
<table width="100%" cellpadding="5" nobr="true">
    <tr>
        <td width="54%"><b>IMPORTE EN LETRAS</b><br><br>{{ $summary['totalLetras'] ?? '—' }}<br><br><b>Observaciones</b><br>@if($longObservation)Continúan al final del documento.@elseif($observation !== ''){!! nl2br(e($observation)) !!}@else Sin observaciones.@endif
            @if((int) ($summary['condicionOperacion'] ?? 0) === 2 && !empty($summary['pagos']))
                <br><br><b>Condiciones de crédito registradas:</b>
                @foreach($summary['pagos'] as $payment)<br>{{ $payment['periodo'] ?? '—' }} período(s) · Plazo {{ $payment['plazo'] ?? '—' }} · {{ $printer->amount($payment['montoPago'] ?? null) }}@endforeach
            @endif
        </td>
        <td width="2%"></td>
        <td width="44%" style="border:0.5px solid #d4d4d0;">
            <table width="100%" cellpadding="3">
                <tr bgcolor="#f2f2ef"><td colspan="2"><b>RESUMEN DE IMPORTES</b></td></tr>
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
@endfragment

@fragment('responsibles')
<table width="100%" cellpadding="5" nobr="true"><tr>
    <td width="49%" style="border:0.5px solid #d4d4d0;"><b>Responsable por parte del emisor</b><br>{{ $extension['nombEntrega'] ?? $emitter['nombre'] ?? '—' }}<br><b>N.º de documento:</b> {{ $extension['docuEntrega'] ?? $emitter['nit'] ?? '—' }}</td>
    <td width="2%"></td>
    <td width="49%" style="border:0.5px solid #d4d4d0;"><b>Responsable por parte del receptor</b><br>{{ $extension['nombRecibe'] ?? $receiver['nombre'] ?? '—' }}<br><b>N.º de documento:</b> {{ $extension['docuRecibe'] ?? $receiver['numDocumento'] ?? $receiver['nit'] ?? '—' }}</td>
</tr></table>
@endfragment

@fragment('observations')
<h3>Observaciones del documento</h3><p>{!! nl2br(e($observation)) !!}</p>
@endfragment
