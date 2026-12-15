<x-layouts::app :title="'Reportes · '.($area === 'libreria' ? 'Librería' : 'Contaduría')">
    @php
        $states = [['value' => 'vigentes', 'label' => $area === 'contaduria' ? 'Movimientos (incluye anulaciones)' : 'Vigentes'], ['value' => 'anulados', 'label' => 'Anulados'], ['value' => 'todos', 'label' => 'Vigentes y anulados']];
        $formats = [['value' => 'pdf', 'label' => 'PDF'], ['value' => 'csv', 'label' => 'CSV'], ['value' => 'xlsx', 'label' => 'Excel (.xlsx)']];
        $views = [['value' => 'detalle', 'label' => 'Detalle de documentos'], ['value' => 'partidas', 'label' => 'Partidas contables']];
        $registers = [['value' => 'all', 'label' => 'Todas las cajas'], ...array_map(fn ($code) => ['value' => $code, 'label' => $code], ['P001', 'P002', 'P003', 'P004'])];
        $origins = [['value' => 'all', 'label' => 'V1 + V2 (sin copias duplicadas)'], ['value' => 'v1', 'label' => 'Emitidos en V1'], ['value' => 'v2', 'label' => 'Emitidos en V2']];
        $previous = fn ($key, $default) => is_string(old($key)) ? old($key) : $default;
        $canVatBook = $area === 'contaduria' && in_array('ventas', $kinds, true);
    @endphp

    <div class="mx-auto max-w-6xl space-y-6" x-data="vatBookReview(@js(['reviewUrl' => route('contaduria.reportes.libro-iva.revisar'), 'downloadUrl' => route('contaduria.reportes.libro-iva'), 'startUrl' => route('contaduria.reportes.libro-iva.preparar'), 'csrfToken' => csrf_token(), 'diagnosticUrl' => route('contaduria.reportes.libro-iva.diagnostico'), 'documentUrl' => route('contaduria.reportes.libro-iva.documento', ['id' => '__id__']), 'documentType' => $previous('document_type', '03')]))" x-init="@if($errors->any()) $nextTick(() => $flux.modal('report-error').show()) @endif">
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
                        <span class="mb-5 mt-2 text-sm leading-6 text-zinc-500">Consumidor final y contribuyentes, con sus opciones de resumen.</span>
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
                            <p>En Contaduría, la emisión mantiene su importe y la anulación agrega su movimiento negativo con fecha propia. Si corresponde a otro mes, se resalta en celeste en PDF y Excel. No representa una devolución de dinero. Los datos incompletos requieren revisión.</p>
                            @if($area === 'contaduria')
                                <p>Las partidas se acumulan por día y cuenta, excepto CXC, bancos, auxiliares V1 y documentos anulados, que conservan su referencia. Mantienen cargos y abonos separados y las seis columnas habituales. Las anulaciones revierten los importes originales; los datos incompletos bloquean las partidas. El costo procede del kardex histórico.</p>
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
                <form method="GET" target="_blank" rel="noopener" action="{{ route('contaduria.reportes.libro-iva') }}" data-vat-book-form x-on:submit.prevent="generate($el)" class="space-y-5 p-5 sm:p-6" :aria-busy="busy">
                    <x-catalog-select scope="vat-book" name="document_type" label="Tipo de documento" :options="$vatTypes" :value="$previous('document_type', '03')" :required="true" x-model="documentType" />
                    <div class="grid items-end gap-4 sm:grid-cols-2">
                        <flux:input id="vat-book-from" label="Desde" type="date" name="from" :value="$previous('from', substr($today, 0, 7).'-01')" :max="$today" required />
                        <flux:input id="vat-book-to" label="Hasta" type="date" name="to" :value="$previous('to', $today)" :max="$today" required />
                    </div>
                    <x-catalog-select scope="vat-book" name="format" label="Formato de descarga" :options="$formats" :value="$previous('format', 'pdf')" :required="true" />
                    <fieldset x-cloak x-show="documentType === '01'" class="space-y-3 rounded-xl border border-zinc-200 p-4">
                        <legend class="px-1 text-sm font-semibold">Resúmenes en archivos separados (opcionales)</legend>
                        <flux:checkbox name="include_daily_summary" value="1" label="Resumen por día" :checked="in_array(old('include_daily_summary'), [true, 1, '1'], true)" x-bind:disabled="documentType !== '01' || busy" />
                        <flux:checkbox name="include_dte_range" value="1" label="Primer y último DTE del día" :checked="in_array(old('include_dte_range'), [true, 1, '1'], true)" x-bind:disabled="documentType !== '01' || busy" />
                        <p class="text-xs leading-5 text-zinc-500">Si seleccionas resúmenes, recibirás un ZIP con el detalle y cada resumen en su propio archivo, en el formato elegido. Cada día reúne todas las cajas; el primero y el último se determinan por la hora de emisión.</p>
                    </fieldset>
                    <div class="space-y-2 rounded-xl border border-zinc-200 bg-zinc-50 p-4 text-xs leading-6 text-zinc-500">
                        <p><strong class="text-brand-ink">Consumidor final:</strong> detalle por DTE, con cliente y conceptos. Los resúmenes seleccionados se generan como documentos independientes.</p>
                        <p><strong class="text-brand-ink">Contribuyentes:</strong> detalle por documento y cuadro final de operaciones de ventas 01 y 03.</p>
                        <p>Se utilizan los comprobantes electrónicos confirmados por Hacienda. La emisión conserva su importe y la anulación agrega un movimiento negativo en su fecha: juntos si son del mismo mes; celeste si corresponde a otro mes. Pendientes y rechazados se excluyen. Esta etapa no incluye notas de crédito, débito ni exportaciones.</p>
                        @if(config('services.factec.environment', '00') !== '01')<p class="font-semibold text-amber-700">Ambiente de pruebas: este libro no utiliza documentos de producción.</p>@endif
                    </div>
                    <div class="flex flex-wrap justify-end gap-3 border-t border-zinc-200 pt-4">
                        <flux:modal.close><flux:button type="button">Cancelar</flux:button></flux:modal.close>
                        <flux:button type="button" icon="magnifying-glass" x-on:click="review($el.closest('form'))" x-bind:disabled="busy">Revisar documentos</flux:button>
                        <flux:button type="submit" variant="primary" icon="arrow-down-tray" x-bind:disabled="busy"><span x-text="busy ? 'Comprobando…' : 'Generar libro'">Generar libro</span></flux:button>
                    </div>
                    <p x-cloak x-show="busy" role="status" class="text-sm text-zinc-500">El reporte se prepara en segundo plano. Puedes usar otros módulos; conserva esta página abierta para recibir la descarga.</p>
                    <p x-cloak x-show="error" x-text="error" role="alert" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700"></p>
                    <p x-cloak x-show="notice" x-text="notice" role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-700"></p>
                </form>
            </flux:modal>

            <flux:modal name="vat-book-review" :closable="false" data-theme="light" class="w-full max-w-5xl rounded-2xl !p-0">
                <div class="sale-panel-heading flex items-start justify-between gap-4 rounded-t-2xl px-6 py-5">
                    <div><p class="text-[10px] font-semibold uppercase tracking-wider text-brand-yellow">Libro de IVA · Revisión</p><h2 class="mt-1 text-xl font-semibold">Revisar documentos</h2><p class="mt-2 text-sm text-white/70">Consulta el motivo y la información guardada de cada DTE.</p></div>
                    <flux:modal.close><flux:button type="button" variant="ghost" icon="x-mark" aria-label="Cerrar revisión" /></flux:modal.close>
                </div>
                <div class="space-y-5 p-5 sm:p-6" :aria-busy="busy">
                    <div class="flex flex-wrap items-center justify-between gap-3 text-sm">
                        <div><p class="font-medium" x-text="reviewData ? reviewData.filters.from + ' al ' + reviewData.filters.to : ''"></p><p class="mt-1 text-xs text-zinc-500" x-text="reviewData ? 'Última comprobación: ' + reviewData.checkedAt + ' · ' + reviewData.checked + ' documentos revisados' : ''"></p></div>
                        <span class="rounded-lg border px-3 py-2 text-xs font-semibold" :class="reviewData?.ready ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-800'" x-text="reviewData?.ready ? 'Sin incidencias' : (reviewData?.issues.length || 0) + ' documentos por revisar'"></span>
                    </div>
                    <p x-show="!reviewData?.ready" class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-900">El libro permanece bloqueado hasta resolver estas incidencias. La revisión solo consulta los datos guardados; no modifica documentos ni los retransmite.</p>
                    <p x-show="reviewData?.ready" class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm leading-6 text-emerald-800">No hay incidencias en el período. Puedes generar el libro; se comprobará nuevamente antes de descargarlo.</p>
                    <p x-show="error" x-text="error" role="alert" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700"></p>
                    <p x-show="notice" x-text="notice" role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-700"></p>
                    <div x-show="reviewData?.issues.length" class="space-y-4">
                        <flux:input type="search" label="Buscar entre las incidencias" placeholder="Número de DTE, UUID, cliente o motivo…" x-model="search" x-on:input="page = 1" icon="magnifying-glass" />
                        <template x-for="issue in visibleIssues" :key="issue.key">
                            <section class="min-w-0 overflow-hidden rounded-xl border border-zinc-200">
                                <div class="flex flex-wrap items-start justify-between gap-3 bg-zinc-50 p-4">
                                    <div class="min-w-0 flex-1"><h3 class="break-words text-sm font-semibold" x-text="issue.number || 'Registro #' + issue.id"></h3><p class="mt-1 break-words text-xs text-zinc-500" x-text="issue.client + ' · ' + issue.date"></p><p class="mt-1 break-all font-mono text-[11px] text-zinc-500" x-text="issue.uuid"></p></div>
                                    <div class="flex flex-wrap gap-2">
                                        <flux:button type="button" size="sm" icon="document-text" x-on:click="openDocument(issue)" x-bind:disabled="busy || documentBusy">Ver DTE</flux:button>
                                        <flux:button type="button" size="sm" x-on:click="expanded = expanded === issue.key ? null : issue.key"><span x-text="expanded === issue.key ? 'Ocultar detalle' : 'Ver comprobaciones'"></span></flux:button>
                                    </div>
                                </div>
                                <ul class="list-disc space-y-1 px-8 py-4 text-sm leading-6 text-red-700"><template x-for="(message, index) in (expanded === issue.key ? issue.messages : issue.messages.slice(0, 3))" :key="index"><li class="break-words" x-text="message"></li></template></ul>
                                <template x-if="expanded === issue.key">
                                    <div class="space-y-4 border-t border-zinc-200 p-4">
                                        <template x-for="copy in issue.copies" :key="copy.id">
                                            <div class="min-w-0"><h4 class="mb-2 text-xs font-semibold" x-text="'Registro #' + copy.id + ' · ' + copy.state + (copy.invalidated ? ' · Marcado como anulado' : '')"></h4>
                                                <div class="overflow-x-auto"><table class="w-full min-w-[620px] table-fixed text-left text-xs"><thead class="bg-zinc-50"><tr><th class="w-[24%] p-3">Comprobación</th><th class="w-[8%] p-3">Estado</th><th class="w-[28%] p-3">Esperado</th><th class="w-[40%] p-3">Dato guardado / Qué revisar</th></tr></thead><tbody>
                                                    <template x-for="check in copy.checks" :key="check.label"><tr class="border-t border-zinc-200 align-top"><td class="break-words p-3 font-medium" x-text="check.label"></td><td class="p-3 font-semibold" :class="check.ok ? 'text-emerald-700' : 'text-red-700'" x-text="check.ok ? 'Bien' : 'Revisar'"></td><td class="break-all p-3" x-text="check.expected || 'Sin dato'"></td><td class="break-all p-3"><p x-text="check.actual || 'Sin dato'"></p><p class="mt-2 break-normal text-zinc-500" x-show="!check.ok" x-text="check.hint"></p></td></tr></template>
                                                </tbody></table></div>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </section>
                        </template>
                        <p x-show="!matchingIssues.length" class="py-6 text-center text-sm text-zinc-500">No hay incidencias con esa búsqueda.</p>
                        <div class="flex items-center justify-between gap-3"><p class="text-xs text-zinc-500" x-text="matchingIssues.length + ' resultados · Página ' + page + ' de ' + pages"></p><div class="flex gap-2"><flux:button type="button" size="sm" x-on:click="page--" x-bind:disabled="page <= 1">Anterior</flux:button><flux:button type="button" size="sm" x-on:click="page++" x-bind:disabled="page >= pages">Siguiente</flux:button></div></div>
                    </div>
                    <div class="flex flex-wrap justify-end gap-3 border-t border-zinc-200 pt-4">
                        <flux:button type="button" x-on:click="$flux.modal('vat-book-review').close(); $flux.modal('report-vat-book').show()" x-bind:disabled="busy">Cambiar filtros</flux:button>
                        <flux:button href="#" x-bind:href="diagnosticUrl" icon="arrow-down-tray" x-on:click="if (busy) $event.preventDefault()" x-bind:aria-disabled="busy">Descargar diagnóstico</flux:button>
                        <flux:button type="button" icon="arrow-path" x-on:click="review()" x-bind:disabled="busy"><span x-text="busy ? 'Comprobando…' : 'Volver a comprobar'"></span></flux:button>
                        <flux:button type="button" variant="primary" icon="arrow-down-tray" x-show="reviewData?.ready" x-on:click="generateReviewed()" x-bind:disabled="busy">Generar libro</flux:button>
                    </div>
                </div>
            </flux:modal>

            <flux:modal name="vat-book-document" :closable="false" data-theme="light" class="w-full max-w-5xl rounded-2xl !p-0">
                <div class="sale-panel-heading rounded-t-2xl px-6 py-5"><p class="text-[10px] font-semibold uppercase tracking-wider text-brand-yellow">Libro de IVA · Consulta</p><h2 class="mt-1 break-words text-lg font-semibold" x-text="documentLabel"></h2><p class="mt-2 text-sm text-white/70">Documento fiscal guardado · Solo lectura</p></div>
                <div class="space-y-4 p-5 sm:p-6">
                    <p x-show="documentBusy" role="status" class="text-sm text-zinc-500">Consultando el documento…</p>
                    <p x-show="documentError" x-text="documentError" role="alert" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700"></p>
                    <template x-if="documentData">
                        <div class="space-y-4">
                            <div class="grid gap-3 rounded-xl border border-zinc-200 bg-zinc-50 p-4 text-sm sm:grid-cols-3"><div><p class="sale-label">Cliente</p><p class="mt-1 break-words" x-text="documentData.client || 'Sin dato'"></p></div><div><p class="sale-label">Fecha</p><p class="mt-1" x-text="documentData.date"></p></div><div><p class="sale-label">Estado local</p><p class="mt-1" x-text="documentData.state"></p></div></div>
                            <div class="overflow-x-auto rounded-xl border border-zinc-200"><table class="w-full min-w-[520px] text-left text-xs"><thead class="bg-zinc-50"><tr><th class="p-3">Descripción</th><th class="p-3">Cantidad</th><th class="p-3">No sujeto</th><th class="p-3">Exento</th><th class="p-3">Gravado</th></tr></thead><tbody><template x-for="(line, index) in (documentData.document.cuerpoDocumento || [])" :key="index"><tr class="border-t border-zinc-200"><td class="p-3" x-text="line.descripcion"></td><td class="p-3" x-text="line.cantidad"></td><td class="p-3" x-text="line.ventaNoSuj ?? 'Sin dato'"></td><td class="p-3" x-text="line.ventaExenta ?? 'Sin dato'"></td><td class="p-3" x-text="line.ventaGravada ?? 'Sin dato'"></td></tr></template></tbody></table></div>
                            <p class="text-sm font-semibold">Total a pagar guardado: <span x-text="documentData.document.resumen?.totalPagar ?? 'Sin dato'"></span> USD</p>
                            <details class="rounded-xl border border-zinc-200 p-4"><summary class="cursor-pointer text-sm font-medium">Ver documento fiscal completo (JSON)</summary><pre x-text="documentText" class="mt-3 max-h-[45vh] overflow-auto whitespace-pre-wrap break-words rounded-lg bg-zinc-50 p-4 font-mono text-xs leading-6"></pre></details>
                        </div>
                    </template>
                    <div class="flex justify-end border-t border-zinc-200 pt-4"><flux:button type="button" variant="primary" icon="arrow-left" x-on:click="backToReview()" x-bind:disabled="documentBusy">Volver a la revisión</flux:button></div>
                </div>
            </flux:modal>
        @endif

        <x-catalog-notice name="report-error" title="Revisar el reporte" kind="error">
            {{ implode(' ', $errors->all()) }}
            @if($canVatBook && $errors->has('vat_book_review'))
                <x-slot:actions>
                    <flux:modal.close><flux:button type="button">Cerrar</flux:button></flux:modal.close>
                    <flux:button type="button" variant="primary" x-on:click="$flux.modal('report-error').close(); $flux.modal('report-vat-book').show(); review(document.querySelector('[data-vat-book-form]'))" x-bind:disabled="busy">Revisar documentos</flux:button>
                </x-slot:actions>
            @endif
        </x-catalog-notice>
    </div>
</x-layouts::app>
