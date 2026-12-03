<form wire:submit="askSave" class="grid min-h-0 flex-1 gap-4 lg:grid-cols-[20rem_minmax(0,1fr)]">
    <aside class="flex min-h-0 flex-col gap-4 lg:overflow-y-auto">
        <section data-theme="light" class="sale-panel shrink-0 overflow-hidden">
            <div class="sale-panel-heading flex items-center justify-between gap-3 px-4 py-3">
                <h2 class="text-sm font-semibold">Datos de la persona</h2>
                <flux:button type="button" size="xs" variant="ghost" icon="magnifying-glass" x-on:click="$flux.modal('cfp-clients').show()">Buscar cliente</flux:button>
            </div>
            <div class="space-y-4 p-4">
                <flux:input label="Nombre completo" size="sm" wire:model="person.name" maxlength="250" placeholder="¿A nombre de quién se solicita?" />
                @if ($person['id'] ?? null)
                    <div class="flex items-center justify-between gap-2 rounded-lg bg-brand-yellow/10 p-2 text-xs"><span>Datos tomados del catálogo de clientes</span><flux:button type="button" size="xs" variant="ghost" wire:click="manualPerson">Desvincular</flux:button></div>
                @endif
                <details class="group">
                    <summary class="cursor-pointer text-xs font-medium text-zinc-500">Documento y contacto (opcionales)</summary>
                    <div class="mt-3 space-y-3">
                        <x-catalog-select name="cfp-identity" label="Tipo de documento" size="sm" wire:key="cfp-identity-{{ $person['id'] ?? 'manual' }}-{{ $person['documentType'] ?? '' }}" :options="[['value' => '13', 'label' => 'DUI'], ['value' => '36', 'label' => 'NIT'], ['value' => '03', 'label' => 'Pasaporte'], ['value' => '02', 'label' => 'Carnet de residente'], ['value' => '37', 'label' => 'Otro']]" :value="$person['documentType'] ?? ''" x-on:change="$wire.set('person.documentType', $event.detail.value)" />
                        <flux:input label="Número de documento" size="sm" wire:model="person.document" maxlength="20" />
                        <flux:input label="Correo" size="sm" type="email" wire:model="person.email" maxlength="100" />
                        <flux:input label="Teléfono" size="sm" wire:model="person.phone" maxlength="30" />
                        <flux:input label="Dirección" size="sm" wire:model="person.address" maxlength="200" />
                        <div class="grid grid-cols-2 gap-3">
                            <flux:input label="NRC" size="sm" wire:model="person.nrc" maxlength="8" />
                            <flux:input label="Código de actividad" size="sm" wire:model="person.activity" maxlength="6" />
                        </div>
                        <p class="text-xs leading-5 text-zinc-500">Librería completará y verificará los datos fiscales antes de emitir.</p>
                    </div>
                </details>
                <p class="text-xs leading-5 text-zinc-500">Puedes escribir los datos directamente o tomarlos de un cliente existente.</p>
            </div>
        </section>
        <section data-theme="light" class="sale-panel shrink-0 overflow-hidden">
            <div class="flex items-center gap-2 border-b border-zinc-200 bg-brand-yellow/10 px-4 py-3"><flux:icon.chat-bubble-bottom-center-text class="size-4" /><h2 class="text-sm font-medium">Observación general</h2></div>
            <div class="p-4"><flux:textarea wire:model="observation" aria-label="Observación general" rows="3" maxlength="3000" placeholder="Indicaciones para Librería y para el vale…" /></div>
        </section>
    </aside>
    <section data-theme="light" class="sale-panel flex min-h-[30rem] min-w-0 flex-col overflow-hidden lg:min-h-0">
        <div class="sale-panel-heading flex shrink-0 items-center gap-3 px-4 py-3"><h2 class="text-sm font-semibold">Productos y cursos CFP</h2><span class="rounded-md bg-white/10 px-2 py-0.5 text-[11px]">{{ count($lines) }} líneas</span></div>
        <div class="shrink-0 border-b border-zinc-200 p-3">
            <flux:input size="sm" icon="magnifying-glass" wire:model.live.debounce.300ms="productSearch" aria-label="Buscar productos CFP" placeholder="Buscar por nombre o código…" maxlength="100" />
            <div class="mt-3 max-h-36 overflow-y-auto rounded-xl border border-zinc-200">
                @forelse ($products as $product)
                    <div wire:key="cfp-product-{{ $product['id'] }}" class="flex items-center justify-between gap-3 border-b border-zinc-200 px-3 py-2.5 last:border-0 hover:bg-brand-yellow/5">
                        <div class="min-w-0"><p class="text-sm font-medium">{{ $product['name'] }}</p><p class="mt-1 font-mono text-[10px] text-zinc-500">{{ $product['code'] }}</p>@if ($product['error'])<p class="mt-1 text-xs text-amber-700">{{ $product['error'] }}</p>@endif</div>
                        <div class="flex shrink-0 items-center gap-3"><span class="text-sm font-semibold tabular-nums">${{ $product['price'] }}</span><flux:button type="button" size="xs" icon="plus" wire:click="addProduct({{ $product['id'] }})" wire:loading.attr="disabled" :disabled="(bool) $product['error']" aria-label="Agregar {{ $product['name'] }}">Agregar</flux:button></div>
                    </div>
                @empty
                    <p class="px-4 py-6 text-center text-sm text-zinc-500">No hay productos del grupo CFP con esta búsqueda.</p>
                @endforelse
            </div>
        </div>
        <div class="min-h-0 flex-1 overflow-auto">
            @forelse ($lines as $index => $line)
                <div wire:key="cfp-line-{{ $line['key'] }}" class="space-y-3 border-b border-zinc-200 p-4 last:border-0">
                    <div class="flex items-start justify-between gap-3"><div><p class="text-sm font-semibold">{{ $line['name'] }}</p><p class="mt-1 text-[11px] text-zinc-500">{{ ($line['allowsDiscount'] ?? false) ? 'Admite descuento general' : 'Sin descuento' }}</p></div><flux:button type="button" size="xs" variant="ghost" icon="x-mark" wire:click="removeLine({{ $index }})" aria-label="Quitar {{ $line['name'] }}" /></div>
                    <div class="grid grid-cols-[6rem_minmax(0,1fr)] items-end gap-3 sm:grid-cols-[6rem_9rem_minmax(0,1fr)]">
                        <flux:input label="Cantidad" size="sm" type="number" min="1" max="99999" step="1" wire:model.live.debounce.400ms="lines.{{ $index }}.quantity" />
                        <flux:input label="Precio con IVA" size="sm" type="number" min="0" max="99999.99" step="0.01" wire:model.live.debounce.400ms="lines.{{ $index }}.price" />
                        <p class="hidden pb-2 text-right text-xs text-zinc-500 sm:block">Por unidad</p>
                    </div>
                    <flux:textarea rows="1" wire:model="lines.{{ $index }}.observation" maxlength="3000" aria-label="Observación de {{ $line['name'] }}" placeholder="Curso, período o indicaciones específicas…" />
                </div>
            @empty
                <div class="flex min-h-44 flex-col items-center justify-center gap-3 px-6 py-8 text-center lg:h-full"><span class="flex size-12 items-center justify-center rounded-2xl border border-brand-yellow/35 bg-brand-yellow/10"><flux:icon.document-text class="size-6" /></span><div><p class="text-sm font-semibold">Prepara los conceptos para cobrar</p><p class="mt-1 max-w-sm text-xs leading-5 text-zinc-500">Selecciona productos del catálogo y define su precio. Una solicitud corresponde a una persona.</p></div></div>
            @endforelse
        </div>
        <div class="flex shrink-0 flex-wrap items-end justify-between gap-3 border-t border-zinc-200 p-3">
            <div class="w-40"><flux:input label="Descuento general (%)" size="sm" type="number" min="0" max="100" step="0.01" wire:model.live.debounce.400ms="discount" /></div>
            <p class="max-w-xs text-xs leading-5 text-zinc-500">Se aplica únicamente a los productos que admiten descuento.</p>
        </div>
        <footer class="sale-totals flex shrink-0 flex-wrap items-center justify-between gap-4 px-4 py-4">
            <div class="flex gap-5 text-sm"><div><p class="sale-label">Subtotal</p><p class="mt-1 tabular-nums">{{ $totals === null ? 'Revisa importes' : '$'.$totals['subtotal'] }}</p></div><div><p class="sale-label">Descuento</p><p class="mt-1 tabular-nums">{{ $totals === null ? '—' : '− $'.$totals['discount'] }}</p></div><div><p class="sale-label">Total</p><p class="mt-1 text-lg font-semibold tabular-nums">{{ $totals === null ? '—' : '$'.$totals['total'] }}</p></div></div>
            <flux:button type="submit" variant="primary" icon-trailing="arrow-right" wire:loading.attr="disabled">{{ $editingId ? 'Guardar cambios' : 'Enviar a Librería' }}</flux:button>
        </footer>
    </section>
</form>
