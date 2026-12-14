<x-layouts::app :title="'Reportes · '.($area === 'libreria' ? 'Librería' : 'Contaduría')">
    @php
        $states = [['value' => 'vigentes', 'label' => 'Vigentes'], ['value' => 'anulados', 'label' => 'Anulados'], ['value' => 'todos', 'label' => 'Vigentes y anulados']];
        $formats = [['value' => 'pdf', 'label' => 'PDF'], ['value' => 'csv', 'label' => 'CSV'], ['value' => 'xlsx', 'label' => 'Excel (.xlsx)']];
        $views = [['value' => 'detalle', 'label' => 'Detalle de documentos'], ['value' => 'partidas', 'label' => 'Partidas contables']];
        $registers = [['value' => 'all', 'label' => 'Todas las cajas'], ...array_map(fn ($code) => ['value' => $code, 'label' => $code], ['P001', 'P002', 'P003', 'P004'])];
        $origins = [['value' => 'all', 'label' => 'V1 + V2 (sin copias duplicadas)'], ['value' => 'v1', 'label' => 'Emitidos en V1'], ['value' => 'v2', 'label' => 'Emitidos en V2']];
        $previous = fn ($key, $default) => is_string(old($key)) ? old($key) : $default;
        $canVatBook = $area === 'contaduria' && in_array('ventas', $kinds, true);
    @endphp

    <div class="mx-auto max-w-6xl space-y-6" x-data x-init="@if($errors->any()) $nextTick(() => $flux.modal('report-error').show()) @endif">
        <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ $area === 'libreria' ? 'Librería' : 'Contaduría' }} <span class="mx-1.5">/</span> Reportes</p>
        <header class="sale-panel-heading flex flex-wrap items-center justify-between gap-4 rounded-2xl px-6 py-5">
            <div>
                <p class="text-[10px] font-semibold uppercase tracking-wider text-brand-yellow">Centro de reportes</p>
                <h1 class="mt-1 text-2xl font-semibold tracking-tight">{{ $area === 'libreria' ? 'Reportes de ventas y recibos' : 'Reportes de Contaduría' }}</h1>
                <p class="mt-2 text-sm text-white/70">Elige un reporte para configurar sus filtros y descargarlo.</p>
            </div>
            @if($area === 'libreria')
                <span class="rounded-xl border border-white/15 px-4 py-2 text-sm">Caja <strong class="ml-1 text-brand-yellow">{{ $register }}</strong></span>
            @endif
        </header>

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach($kinds as $kind)
                <flux:modal.trigger :name="'report-'.$kind">
                    <button type="button" data-theme="light" class="sale-panel group flex h-full w-full flex-col p-5 text-left transition-colors hover:border-brand-yellow focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand-yellow" aria-haspopup="dialog">
                        <span class="flex w-full items-start justify-between gap-3">
                            <span class="flex size-11 items-center justify-center rounded-xl bg-brand-yellow/20">
                                @if($kind === 'ventas')<flux:icon.shopping-bag class="size-5" />@else<flux:icon.document-text class="size-5" />@endif
                            </span>
                            <span class="rounded-md bg-zinc-100 px-2 py-1 text-[10px] font-medium text-zinc-500">{{ $area === 'contaduria' ? 'PDF · CSV · Excel' : 'PDF' }}</span>
                        </span>
                        <span class="mt-4 text-base font-semibold">Reporte de {{ $kind }}</span>
                        <span class="mb-5 mt-2 text-sm leading-6 text-zinc-500">{{ $kind === 'ventas' ? 'Facturación, medios de pago y crédito al emitir.' : 'Cobros, abonos a CXC, anticipos y medios de pago.' }}</span>
                        <span class="mt-auto flex w-full items-center justify-between border-t border-zinc-200 pt-3 text-sm font-medium">
                            Configurar reporte <span class="flex size-8 items-center justify-center rounded-lg bg-brand-yellow/20 transition-colors group-hover:bg-brand-yellow"><flux:icon.arrow-right class="size-4" /></span>
                        </span>
                    </button>
                </flux:modal.trigger>
            @endforeach

            @if($canVatBook)
                <flux:modal.trigger name="report-vat-book">
                    <button type="button" data-theme="light" class="sale-panel group flex h-full w-full flex-col p-5 text-left transition-colors hover:border-brand-yellow focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand-yellow" aria-haspopup="dialog">
                        <span class="flex w-full items-start justify-between gap-3">
                            <span class="flex size-11 items-center justify-center rounded-xl bg-brand-yellow/20"><flux:icon.book-open class="size-5" /></span>
                            <span class="rounded-md bg-zinc-100 px-2 py-1 text-[10px] font-medium text-zinc-500">PDF · CSV · Excel</span>
                        </span>
                        <span class="mt-4 text-base font-semibold">Libro de IVA</span>
                        <span class="mb-5 mt-2 text-sm leading-6 text-zinc-500">Consumidor final por día y contribuyentes por documento.</span>
                        <span class="mt-auto flex w-full items-center justify-between border-t border-zinc-200 pt-3 text-sm font-medium">
                            Configurar reporte <span class="flex size-8 items-center justify-center rounded-lg bg-brand-yellow/20 transition-colors group-hover:bg-brand-yellow"><flux:icon.arrow-right class="size-4" /></span>
                        </span>
                    </button>
                </flux:modal.trigger>
            @endif

            @if($canInventory)
                <flux:modal.trigger name="report-inventory">
                    <button type="button" data-theme="light" class="sale-panel group flex h-full w-full flex-col p-5 text-left transition-colors hover:border-brand-yellow focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand-yellow" aria-haspopup="dialog">
                        <span class="flex w-full items-start justify-between gap-3">
                            <span class="flex size-11 items-center justify-center rounded-xl bg-brand-yellow/20"><flux:icon.cube class="size-5" /></span>
                            <span class="rounded-md bg-zinc-100 px-2 py-1 text-[10px] font-medium text-zinc-500">PDF · CSV · Excel</span>
                        </span>
                        <span class="mt-4 text-base font-semibold">Existencias y cuentas contables</span>
                        <span class="mb-5 mt-2 text-sm leading-6 text-zinc-500">Inventario actual, precios y cuentas de los productos.</span>
                        <span class="mt-auto flex w-full items-center justify-between border-t border-zinc-200 pt-3 text-sm font-medium">
                            Configurar reporte <span class="flex size-8 items-center justify-center rounded-lg bg-brand-yellow/20 transition-colors group-hover:bg-brand-yellow"><flux:icon.arrow-right class="size-4" /></span>
                        </span>
                    </button>
                </flux:modal.trigger>
            @endif
        </div>

        @foreach($kinds as $kind)
            <flux:modal :name="'report-'.$kind" :closable="false" data-theme="light" class="w-full max-w-3xl rounded-2xl !p-0" :aria-labelledby="'report-'.$kind.'-title'">
                <div class="sale-panel-heading flex items-start justify-between gap-4 rounded-t-2xl px-6 py-5">
                    <div>
                        <p class="text-[10px] font-semibold uppercase tracking-wider text-brand-yellow">{{ $area === 'libreria' ? 'Librería' : 'Contaduría' }} · Reportes</p>
                        <h2 id="report-{{ $kind }}-title" class="mt-1 text-xl font-semibold">Reporte de {{ $kind }}</h2>
                        <p class="mt-2 text-sm text-white/70">{{ $kind === 'ventas' ? 'Consulta facturas, créditos fiscales y sus cobros.' : 'Consulta recibos, conceptos y sus cobros.' }}</p>
                    </div>
                    <flux:modal.close><flux:button type="button" variant="ghost" icon="x-mark" aria-label="Cerrar configuración del reporte" /></flux:modal.close>
                </div>
                <form method="GET" target="_blank" rel="noopener" action="{{ route($area.'.reportes.download', $kind) }}" class="space-y-5 p-5 sm:p-6">
                    <div>
                        <h3 class="mb-3 text-sm font-semibold">Período y filtros</h3>
                        <div class="grid items-end gap-4 sm:grid-cols-2">
                            <flux:input :id="'report-'.$kind.'-from'" label="Desde" type="date" name="from" :value="$previous('from', $today)" :max="$today" required />
                            <flux:input :id="'report-'.$kind.'-to'" label="Hasta" type="date" name="to" :value="$previous('to', $today)" :max="$today" required />
                            @if($area === 'contaduria')
                                <x-catalog-select :scope="'report-'.$kind" name="origin" label="Origen de emisión" :options="$origins" :value="$previous('origin', 'all')" :required="true" />
                                <x-catalog-select :scope="'report-'.$kind" name="register" label="Caja" :options="$registers" :value="$previous('register', 'all')" :required="true" />
                            @else
                                <input type="hidden" name="origin" value="v2" />
                                <input type="hidden" name="register" value="{{ $register }}" />
                                <div class="rounded-xl border border-zinc-200 bg-zinc-50 px-4 py-3"><p class="sale-label">Caja asignada</p><p class="mt-1 text-sm font-semibold">{{ $register }}</p></div>
                            @endif
                            <x-catalog-select :scope="'report-'.$kind" name="status" label="Estado" :options="$states" :value="$previous('status', 'vigentes')" :required="true" />
                        </div>
                    </div>
                    <div class="border-t border-zinc-200 pt-5">
                        <h3 class="mb-3 text-sm font-semibold">Contenido y descarga</h3>
                        @if($area === 'contaduria')
                            <div class="grid items-end gap-4 sm:grid-cols-2">
                                <x-catalog-select :scope="'report-'.$kind" name="view" label="Contenido" :options="$views" :value="$previous('view', 'detalle')" :required="true" />
                                <x-catalog-select :scope="'report-'.$kind" name="format" label="Formato de descarga" :options="$formats" :value="$previous('format', 'pdf')" :required="true" />
                            </div>
                        @else
                            <p class="text-sm text-zinc-500">PDF · detalle de documentos listo para imprimir.</p>
                            <input type="hidden" name="format" value="pdf" />
                        @endif
                    </div>
                    <details class="rounded-xl border border-zinc-200 bg-zinc-50 p-4 text-xs leading-6 text-zinc-500">
                        <summary class="cursor-pointer text-sm font-medium text-brand-ink">Cómo se calculan las cifras</summary>
                        <div class="mt-3 space-y-2">
                            <p>{{ $area === 'contaduria' ? 'Se incluyen los documentos del origen seleccionado. Las copias integradas se excluyen y V2 prevalece cuando representa la misma operación.' : 'Se incluyen únicamente documentos emitidos en Facturación V2.' }}</p>
                            <p>El efectivo se presenta neto de cambio. Los cobros de CXC no se suman como nuevas ventas. El crédito pendiente corresponde a la emisión, no al saldo actual de CXC.</p>
                            <p>Los anulados se muestran aparte y no representan devoluciones. Los datos incompletos se identifican para revisión; no se estiman.</p>
                            @if($area === 'contaduria')
                                <p>Las partidas se acumulan por día y cuenta, excepto CXC, bancos y auxiliares V1. Mantienen cargos y abonos separados y las columnas CUENTA, CONCEPTO1, CONCEPTO2, CONTRA, CARGO y ABONO. Solo se generan para documentos vigentes y se bloquean ante datos incompletos o diferencias. El costo procede del kardex histórico. Los documentos V1 sin datos verificables bloquean las partidas.</p>
                            @endif
                        </div>
                    </details>
                    <div class="flex flex-wrap justify-end gap-3 border-t border-zinc-200 pt-4">
                        <flux:modal.close><flux:button type="button">Cancelar</flux:button></flux:modal.close>
                        <flux:button type="submit" variant="primary" icon="arrow-down-tray">Generar reporte</flux:button>
                    </div>
                </form>
            </flux:modal>
        @endforeach

        @if($canInventory)
            @php($properties = [['value' => 'propio', 'label' => 'Inventario propio'], ['value' => 'consignado', 'label' => 'Inventario consignado']])
            <flux:modal name="report-inventory" :closable="false" data-theme="light" class="w-full max-w-2xl rounded-2xl !p-0" aria-labelledby="report-inventory-title">
                <div class="sale-panel-heading flex items-start justify-between gap-4 rounded-t-2xl px-6 py-5">
                    <div>
                        <p class="text-[10px] font-semibold uppercase tracking-wider text-brand-yellow">Contaduría · Inventario</p>
                        <h2 id="report-inventory-title" class="mt-1 text-xl font-semibold">Existencias y cuentas contables</h2>
                        <p class="mt-2 text-sm text-white/70">Inventario actual · Bodega 1</p>
                    </div>
                    <flux:modal.close><flux:button type="button" variant="ghost" icon="x-mark" aria-label="Cerrar configuración de inventario" /></flux:modal.close>
                </div>
                <form method="GET" target="_blank" rel="noopener" action="{{ route('contaduria.reportes.inventario') }}" class="space-y-5 p-5 sm:p-6">
                    <p class="text-sm leading-6 text-zinc-500">Productos con existencia positiva, sus cuentas de inventario, ingreso y gasto/costo, y precios del catálogo.</p>
                    <div class="grid items-end gap-4 sm:grid-cols-2">
                        <x-catalog-select scope="inventory" name="property" label="Propiedad" :options="$properties" :value="$previous('property', 'propio')" :required="true" />
                        <x-catalog-select scope="inventory" name="format" label="Formato de descarga" :options="$formats" :value="$previous('format', 'pdf')" :required="true" />
                    </div>
                    <details class="rounded-xl border border-zinc-200 bg-zinc-50 p-4 text-xs leading-6 text-zinc-500">
                        <summary class="cursor-pointer text-sm font-medium text-brand-ink">Qué incluye este reporte</summary>
                        <p class="mt-3">Se consulta el saldo actual de inv, sin filtros de fecha, caja u origen de emisión. Los precios de venta se muestran sin IVA. El inventario propio y el consignado se descargan por separado.</p>
                    </details>
                    <div class="flex flex-wrap justify-end gap-3 border-t border-zinc-200 pt-4">
                        <flux:modal.close><flux:button type="button">Cancelar</flux:button></flux:modal.close>
                        <flux:button type="submit" variant="primary" icon="arrow-down-tray">Generar inventario</flux:button>
                    </div>
                </form>
            </flux:modal>
        @endif

        @if($canVatBook)
            @php($vatTypes = [['value' => '01', 'label' => 'DTE 01 · Consumidor final'], ['value' => '03', 'label' => 'DTE 03 · Contribuyentes CCF']])
            <flux:modal name="report-vat-book" :closable="false" data-theme="light" class="w-full max-w-2xl rounded-2xl !p-0">
                <div class="sale-panel-heading flex items-start justify-between gap-4 rounded-t-2xl px-6 py-5">
                    <div><p class="text-[10px] font-semibold uppercase tracking-wider text-brand-yellow">Contaduría · Reportes</p><h2 class="mt-1 text-xl font-semibold">Libro de IVA</h2><p class="mt-2 text-sm text-white/70">Documentos fiscales de V1 y V2, sin duplicados.</p></div>
                    <flux:modal.close><flux:button type="button" variant="ghost" icon="x-mark" aria-label="Cerrar configuración del Libro de IVA" /></flux:modal.close>
                </div>
                <form method="GET" target="_blank" rel="noopener" action="{{ route('contaduria.reportes.libro-iva') }}" class="space-y-5 p-5 sm:p-6">
                    <x-catalog-select scope="vat-book" name="document_type" label="Tipo de documento" :options="$vatTypes" :value="$previous('document_type', '03')" :required="true" />
                    <div class="grid items-end gap-4 sm:grid-cols-2">
                        <flux:input id="vat-book-from" label="Desde" type="date" name="from" :value="$previous('from', substr($today, 0, 7).'-01')" :max="$today" required />
                        <flux:input id="vat-book-to" label="Hasta" type="date" name="to" :value="$previous('to', $today)" :max="$today" required />
                    </div>
                    <x-catalog-select scope="vat-book" name="format" label="Formato de descarga" :options="$formats" :value="$previous('format', 'pdf')" :required="true" />
                    <div class="space-y-2 rounded-xl border border-zinc-200 bg-zinc-50 p-4 text-xs leading-6 text-zinc-500">
                        <p><strong class="text-brand-ink">Consumidor final:</strong> resumen por día y punto de venta, con primer y último DTE y sus códigos de generación.</p>
                        <p><strong class="text-brand-ink">Contribuyentes:</strong> detalle por documento y cuadro final de operaciones de ventas 01 y 03.</p>
                        <p>Se utilizan los comprobantes electrónicos confirmados por Hacienda. Los anulados se identifican sin sumar; pendientes y rechazados se excluyen. Esta etapa no incluye notas de crédito, débito ni exportaciones.</p>
                        @if(config('services.factec.environment', '00') !== '01')<p class="font-semibold text-amber-700">Ambiente de pruebas: este libro no utiliza documentos de producción.</p>@endif
                    </div>
                    <div class="flex flex-wrap justify-end gap-3 border-t border-zinc-200 pt-4">
                        <flux:modal.close><flux:button type="button">Cancelar</flux:button></flux:modal.close>
                        <flux:button type="submit" variant="primary" icon="arrow-down-tray">Generar libro</flux:button>
                    </div>
                </form>
            </flux:modal>
        @endif

        <x-catalog-notice name="report-error" title="Revisar el reporte" kind="error">{{ implode(' ', $errors->all()) }}</x-catalog-notice>
    </div>
</x-layouts::app>
