<x-layouts::app :title="'Reportes · '.($area === 'libreria' ? 'Librería' : 'Contaduría')">
    @php
        $states = [['value' => 'vigentes', 'label' => 'Vigentes'], ['value' => 'anulados', 'label' => 'Anulados'], ['value' => 'todos', 'label' => 'Vigentes y anulados']];
        $formats = [['value' => 'pdf', 'label' => 'PDF'], ['value' => 'csv', 'label' => 'CSV'], ['value' => 'xlsx', 'label' => 'Excel (.xlsx)']];
        $views = [['value' => 'detalle', 'label' => 'Detalle de documentos'], ['value' => 'partidas', 'label' => 'Partidas contables']];
        $registers = [['value' => 'all', 'label' => 'Todas las cajas'], ...array_map(fn ($code) => ['value' => $code, 'label' => $code], ['P001', 'P002', 'P003', 'P004'])];
        $previous = fn ($key, $default) => is_string(old($key)) ? old($key) : $default;
    @endphp
    <div class="mx-auto max-w-6xl space-y-6" x-data x-init="@if($errors->any()) $nextTick(() => $flux.modal('report-error').show()) @endif">
        <header><p class="mb-1.5 text-xs text-zinc-500 dark:text-zinc-400">{{ $area === 'libreria' ? 'Librería' : 'Contaduría' }} <span class="mx-1.5">/</span> Reportes</p><h1 class="text-2xl font-semibold tracking-tight">{{ $area === 'libreria' ? 'Reportes de ventas y recibos' : 'Reportes de Contaduría' }}</h1><p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ $area === 'libreria' ? 'Consulta los documentos y cobros de tu caja.' : 'Consulta documentos y existencias, y elige el formato de descarga.' }}</p></header>
        @if($kinds !== [])
        <form method="GET" target="_blank" rel="noopener" action="{{ route($area.'.reportes.download', $kinds[0]) }}" class="space-y-5">
            @if($area === 'contaduria')
                @php($origins = [['value' => 'all', 'label' => 'V1 + V2 (sin copias duplicadas)'], ['value' => 'v1', 'label' => 'Emitidos en V1'], ['value' => 'v2', 'label' => 'Emitidos en V2']])
            @else
                <input type="hidden" name="origin" value="v2" />
            @endif
            <section data-theme="light" class="sale-panel overflow-visible">
                <div class="sale-panel-heading rounded-t-2xl px-5 py-4"><h2 class="text-sm font-semibold">Período y filtros</h2></div>
                <div class="grid items-end gap-4 p-5 sm:grid-cols-2 lg:grid-cols-3">
                    <flux:input label="Desde" type="date" name="from" :value="$previous('from', $today)" :max="$today" required />
                    <flux:input label="Hasta" type="date" name="to" :value="$previous('to', $today)" :max="$today" required />
                    @if($area === 'contaduria')
                        <x-catalog-select name="origin" label="Origen de emisión" :options="$origins" :value="$previous('origin', 'all')" :required="true" />
                        <x-catalog-select name="register" label="Caja" :options="$registers" :value="$previous('register', 'all')" :required="true" />
                    @else
                        <div><p class="sale-label">Caja asignada</p><p class="mt-3 text-lg font-semibold">{{ $register }}</p><input type="hidden" name="register" value="{{ $register }}" /></div>
                    @endif
                    <x-catalog-select name="status" label="Estado" :options="$states" :value="$previous('status', 'vigentes')" :required="true" />
                    @if($area === 'contaduria')
                        <x-catalog-select name="format" label="Formato de descarga" :options="$formats" :value="$previous('format', 'pdf')" :required="true" />
                        <x-catalog-select name="view" label="Contenido" :options="$views" :value="$previous('view', 'detalle')" :required="true" />
                    @else
                        <div><p class="sale-label">Formato</p><p class="mt-3 text-sm font-medium">PDF · listo para imprimir</p><input type="hidden" name="format" value="pdf" /></div>
                    @endif
                </div>
            </section>
            <div class="grid gap-5 md:grid-cols-2">
                @foreach($kinds as $kind)
                    <section data-theme="light" class="sale-panel flex flex-col p-6">
                        <div class="flex items-center gap-3"><span class="flex size-11 items-center justify-center rounded-xl bg-brand-yellow/15">@if($kind === 'ventas')<flux:icon.shopping-bag class="size-5" />@else<flux:icon.document-text class="size-5" />@endif</span><div><p class="sale-label">{{ $kind === 'ventas' ? 'Facturación' : 'Cobros' }}</p><h2 class="mt-1 text-lg font-semibold">Reporte de {{ $kind }}</h2></div></div>
                        <p class="mb-5 mt-4 text-sm leading-6 text-zinc-500">{{ $kind === 'ventas' ? 'Facturas y créditos fiscales, cliente, estado del DTE, medios de pago y crédito pendiente al emitir.' : 'Recibos por destinatario, conceptos, observaciones, alumno y medios de pago, incluidos abonos a CXC y anticipos.' }}</p>
                        <div class="mt-auto flex items-center justify-between gap-3 border-t border-zinc-200 pt-4"><p class="text-xs text-zinc-500">Incluye desglose de cobros</p><flux:button type="submit" variant="primary" icon="arrow-down-tray" :formaction="route($area.'.reportes.download', $kind)">Generar reporte</flux:button></div>
                    </section>
                @endforeach
            </div>
        </form>
        <div class="rounded-xl border border-brand-yellow/30 bg-brand-yellow/5 p-4 text-xs leading-6 text-zinc-500 dark:text-zinc-400"><p>{{ $area === 'contaduria' ? 'Se incluyen los documentos del origen seleccionado. Las copias integradas se excluyen y V2 prevalece cuando representa la misma operación.' : 'Se incluyen únicamente documentos emitidos en Facturación V2.' }}</p><p>El efectivo se presenta neto de cambio. Los cobros de CXC no se suman como nuevas ventas. El crédito pendiente corresponde a la emisión, no al saldo actual de CXC.</p><p>Los anulados se muestran aparte y no representan devoluciones. Los datos incompletos se identifican para revisión; no se estiman.</p></div>
        @if($area === 'contaduria')<p class="text-xs leading-6 text-zinc-500 dark:text-zinc-400">Las partidas se acumulan por día y cuenta, excepto CXC, bancos y auxiliares V1. Mantienen los cargos y abonos separados. Conservan las columnas CUENTA, CONCEPTO1, CONCEPTO2, CONTRA, CARGO y ABONO. Se generan para documentos vigentes y se bloquean ante datos incompletos o diferencias. El costo procede del kardex histórico. Los documentos V1 sin datos verificables se identifican para revisión y bloquean las partidas.</p>@endif
        @endif
        @if($canInventory)
            @php($properties = [['value' => 'propio', 'label' => 'Inventario propio'], ['value' => 'consignado', 'label' => 'Inventario consignado']])
            <section data-theme="light" class="sale-panel overflow-visible">
                <div class="sale-panel-heading flex items-center gap-3 rounded-t-2xl px-5 py-4"><flux:icon.cube class="size-5" /><div><h2 class="text-sm font-semibold">Existencias y cuentas contables</h2><p class="mt-1 text-xs opacity-75">Inventario actual · Bodega 1</p></div></div>
                <form method="GET" target="_blank" rel="noopener" action="{{ route('contaduria.reportes.inventario') }}" class="space-y-5 p-5">
                    <p class="text-sm leading-6 text-zinc-500">Productos con existencia positiva, sus cuentas de inventario, ingreso y gasto/costo, y precios del catálogo. Elige la propiedad para descargarla por separado.</p>
                    <div class="grid items-end gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <x-catalog-select scope="inventory" name="property" label="Propiedad" :options="$properties" :value="$previous('property', 'propio')" :required="true" />
                        <x-catalog-select scope="inventory" name="format" label="Formato de descarga" :options="$formats" :value="$previous('format', 'pdf')" :required="true" />
                        <flux:button type="submit" variant="primary" icon="arrow-down-tray">Generar inventario</flux:button>
                    </div>
                    <p class="border-t border-zinc-200 pt-4 text-xs leading-5 text-zinc-500">Se consulta el saldo actual de inv, sin filtros de fecha, caja u origen de emisión. Los precios de venta se muestran sin IVA.</p>
                </form>
            </section>
        @endif
        <x-catalog-notice name="report-error" title="Revisar el reporte" kind="error">{{ implode(' ', $errors->all()) }}</x-catalog-notice>
    </div>
</x-layouts::app>
