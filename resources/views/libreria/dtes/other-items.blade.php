@php
    $columns = $detailTable['columns'];
    $weights = array_map(fn ($field) => match($field) { 'descripcion' => 32, 'numItem', 'cantidad' => 5, 'codigo' => 12, 'numeroDocumento', 'numDocumento' => 24, default => 11 }, array_keys($columns));
    $totalWidth = max(1, array_sum($weights));
@endphp
<table width="100%" cellpadding="3" style="border:0.5px solid #555;"><thead><tr bgcolor="#292929" color="#ffffff">
    @foreach($columns as $field => $label)<th width="{{ 100 * $weights[$loop->index] / $totalWidth }}%"><b>{{ $label }}</b></th>@endforeach
</tr></thead><tbody>
    @foreach($detailTable['rows'] as $line)<tr nobr="true">
        @foreach($columns as $field => $label)<td width="{{ 100 * $weights[$loop->index] / $totalWidth }}%">{!! nl2br(e($printer->detailValue($field, $line[$field] ?? null, $catalogs))) !!}</td>@endforeach
    </tr>@endforeach
</tbody></table>
