<flux:modal name="sale-history" data-theme="light" variant="flyout" class="w-full md:w-[52rem]" aria-labelledby="sale-history-title">
    <div class="flex flex-col gap-5">
        <div class="sale-modal-heading"><p class="sale-label">Librería</p><h2 id="sale-history-title" class="mt-1 text-xl font-semibold tracking-tight">{{ ($requisitionMode ?? false) ? 'Historial de requisiciones' : 'Historial de ventas' }}</h2><p class="mt-1 text-xs" x-text="historyRegister ? `Últimos 50 DTE de la caja ${historyRegister}.` : 'Últimos 50 DTE generados.'"></p></div>
        <p x-show="historyLoading" role="status" class="text-sm">Cargando historial…</p><div x-show="historyError" x-cloak role="alert"><p x-text="historyError"></p><flux:button size="sm" x-on:click="loadHistory()">Reintentar</flux:button></div>
        <flux:input icon="magnifying-glass" x-model="historySearch" placeholder="Buscar por número, cliente o estado…" aria-label="Buscar en el historial" />
        <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-brand-paper/10">
            <table class="sale-history-table w-full text-left text-xs">
                <thead class="bg-zinc-100 text-zinc-500 dark:bg-brand-ink/50 dark:text-zinc-400"><tr><th class="p-3 font-medium">Venta</th><th class="p-3 font-medium">Cliente</th><th class="p-3 text-right font-medium">Total</th><th class="p-3 font-medium">Estado</th><th class="p-3"><span class="sr-only">Acciones</span></th></tr></thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-brand-paper/10">
                    <template x-for="sale in filteredHistory" :key="sale.id">
                        <tr>
                            <td class="p-3"><p class="font-mono text-[11px]" x-text="sale.id"></p><p x-show="sale.folio" class="mt-1 font-semibold" x-text="sale.folio"></p><p class="mt-1 text-[10px] text-zinc-500 dark:text-zinc-400" x-text="`${sale.date} · ${sale.time}`"></p></td>
                            <td class="p-3"><p class="font-medium" x-text="sale.client"></p><p class="mt-2 text-[10px] text-zinc-500" x-text="`${sale.operator} · ${sale.register || ''}`"></p></td>
                            <td class="p-3 text-right font-medium tabular-nums" x-text="money(sale.total)"></td>
                            <td class="p-3"><span class="inline-flex items-center rounded-md px-2 py-1 text-[10px] font-medium whitespace-nowrap" :class="sale.status === 'Anulada' ? 'bg-red-500/10 text-red-600 dark:text-red-400' : 'bg-brand-yellow/10 text-brand-ink dark:text-brand-yellow'" x-text="sale.status"></span></td>
                            <td class="sale-history-actions-cell p-3"><div class="sale-history-actions">
                                <flux:button size="sm" class="w-14" x-on:click="openHistoryDetail(sale)">Ver</flux:button>
                                <div class="w-20"><flux:button as="a" size="sm" class="w-full" icon="printer" x-show="sale.canPrint" x-bind:href="sale.ticketUrl" target="_blank" rel="noopener">Copia</flux:button></div>
                                <div class="w-8">
                                    <flux:dropdown position="bottom" align="end" x-show="sale.canInvalidate">
                                        <flux:button size="sm" class="w-8" icon="ellipsis-horizontal" aria-label="Más acciones de la venta" />
                                        <flux:menu data-theme="light">
                                            <flux:menu.item icon="document-text" x-show="sale.invalidationState" x-on:click="openInvalidation(sale)" x-bind:disabled="generating || invalidating || invalidationLoading">Consultar invalidación</flux:menu.item>
                                            <flux:menu.item icon="no-symbol" variant="danger" x-show="!sale.invalidationState" x-on:click="openInvalidation(sale)" x-bind:disabled="generating || invalidating || invalidationLoading">Anular venta</flux:menu.item>
                                        </flux:menu>
                                    </flux:dropdown>
                                </div>
                            </div></td>
                        </tr>
                    </template>
                </tbody>
            </table>
            <p x-show="!filteredHistory.length" class="p-8 text-center text-xs text-zinc-500 dark:text-zinc-400">No hay ventas que coincidan con tu búsqueda.</p>
        </div>
    </div>
</flux:modal>

<flux:modal name="sale-history-detail" data-theme="light" class="w-full md:max-w-xl!" aria-labelledby="sale-history-detail-title">
    <div class="space-y-5" x-show="historySelection">
            <div class="sale-modal-heading"><p class="sale-label">Librería</p><h2 id="sale-history-detail-title" class="mt-1 text-xl font-semibold">{{ ($requisitionMode ?? false) ? 'Detalle de la requisición' : 'Detalle de la venta' }}</h2><p class="mt-2 break-all font-mono text-xs" x-text="historySelection?.id"></p></div>
            <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-5 gap-y-3 text-sm"><dt class="text-zinc-500">Cliente</dt><dd class="break-words" x-text="historySelection?.client"></dd><dt class="text-zinc-500">Hecho por</dt><dd x-text="historySelection?.operator"></dd><dt class="text-zinc-500">Caja</dt><dd x-text="historySelection?.register"></dd><dt class="text-zinc-500">Fecha</dt><dd x-text="historySelection ? `${historySelection.date} · ${historySelection.time}` : ''"></dd><dt class="text-zinc-500">Estado</dt><dd x-text="historySelection?.status"></dd><dt class="text-zinc-500">Total</dt><dd class="text-lg font-semibold tabular-nums" x-text="money(historySelection?.total)"></dd></dl>
            @if ($requisitionMode ?? false)@include('libreria.partials.requisicion-detalle')@endif
            <div x-show="historySelection?.canPrint || historySelection?.canManage || historySelection?.canInvalidate" class="mt-5 space-y-4 border-t border-zinc-200 pt-4 dark:border-brand-paper/10">
                <div x-show="historySelection?.canPrint || historySelection?.canDownload" class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                    <flux:button as="a" size="sm" variant="primary" icon="printer" x-show="historySelection?.canPrint" x-bind:href="historySelection?.ticketUrl" target="_blank" rel="noopener" class="w-full sm:w-auto">Copia</flux:button>
                    <flux:button as="a" size="sm" icon="arrow-down-tray" x-show="historySelection?.canDownload" x-bind:href="historySelection?.downloadUrl" class="w-full sm:w-auto">Descargar JSON</flux:button>
                </div>
                <div x-show="(historySelection?.canTransmit && !historySelection?.pending && !historySelection?.invalidationState) || (historySelection?.canRetry && historySelection?.pending)" class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                    <flux:button size="sm" x-show="historySelection?.canTransmit && !historySelection?.pending && !historySelection?.invalidationState" x-on:click="transmitDte(historySelection.transmitUrl)" x-bind:disabled="generating" class="w-full sm:w-auto"><span x-text="historySelection?.transmissionState === 'PENDIENTE' ? 'Reintentar envío' : 'Consultar estado'"></span></flux:button>
                    <flux:button size="sm" x-show="historySelection?.canRetry && historySelection?.pending" x-on:click="retryDte(historySelection.retryUrl)" x-bind:disabled="generating" class="w-full sm:w-auto">Reintentar guardado</flux:button>
                </div>
                <div x-show="historySelection?.canInvalidate" class="border-t border-zinc-200 pt-4 dark:border-brand-paper/10"><flux:button size="sm" icon="no-symbol" x-on:click="openInvalidation(historySelection)" x-bind:disabled="generating || invalidating || invalidationLoading" class="w-full sm:w-auto"><span x-text="historySelection?.invalidationState ? 'Consultar invalidación' : 'Anular'"></span></flux:button></div>
            </div>
            <div class="flex justify-end border-t border-zinc-200 pt-4"><flux:modal.close><flux:button>Volver al historial</flux:button></flux:modal.close></div>
    </div>
</flux:modal>

@include('libreria.partials.venta-invalidacion')
