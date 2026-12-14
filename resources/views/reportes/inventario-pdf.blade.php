@php
    $table = $export->table($report);
    $pdfFirst ??= true;
    $pdfLast ??= true;
    $pdfTotalRows ??= count($table['rows']);
@endphp
<style>h1 {font-size:16pt;} h2 {font-size:11pt;} th {font-weight:bold; background-color:#eeeae0;} td,th {border-bottom:1px solid #ddd;} .muted {color:#666;}</style>
@if($pdfFirst)
<h1>Colegio Santa Cecilia</h1>
<h2>{{ $report['title'] }}</h2>
<p class="muted">Bodega 1 (punto de venta) · Generado: {{ $report['generatedAt'] }} · {{ $report['generatedBy'] }} · Hora de El Salvador<br>Existencias actuales de inv. Precios de costo y venta del catálogo, en USD. El precio de venta no incluye IVA.</p>
@endif
<table width="100%" cellpadding="4"><thead><tr>
    <th width="12%">Código</th><th width="30%">Nombre</th><th width="8%" align="right">Existencia</th>
    <th width="10%">C_INV</th><th width="10%">C_ING</th><th width="10%">C_COS</th>
    <th width="10%" align="right">Precio costo</th><th width="10%" align="right">Precio venta</th>
</tr></thead><tbody>
@forelse($table['rows'] as $row)
    <tr nobr="true"><td width="12%">{{ $row[0] }}</td><td width="30%">{{ $row[1] }}</td><td width="8%" align="right">{{ $row[2] }}</td>
        <td width="10%">{{ $row[3] ?? '—' }}</td><td width="10%">{{ $row[4] ?? '—' }}</td><td width="10%">{{ $row[5] ?? '—' }}</td>
        <td width="10%" align="right">{{ $row[6] ?? '—' }}</td><td width="10%" align="right">{{ $row[7] ?? '—' }}</td></tr>
@empty
    <tr><td colspan="8">No hay productos con existencia positiva para esta propiedad.</td></tr>
@endforelse
</tbody></table>
@if($pdfLast)<p>Productos: <b>{{ $pdfTotalRows }}</b> · Existencia total: <b>{{ $report['inventory']['quantity'] }}</b></p>@endif
