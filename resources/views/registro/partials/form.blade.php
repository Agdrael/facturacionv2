<form wire:submit="save" class="grid min-h-0 flex-1 gap-4 lg:grid-cols-[19rem_minmax(0,1fr)] xl:grid-cols-[22rem_minmax(0,1fr)]">
    <aside class="flex min-h-0 flex-col gap-4 lg:overflow-y-auto">
        <section data-theme="light" class="sale-panel shrink-0 overflow-hidden" aria-labelledby="registry-student-title">
            <div class="sale-panel-heading flex items-center justify-between gap-3 px-4 py-3">
                <h2 id="registry-student-title" class="text-sm font-semibold">Alumno</h2>
                <flux:button type="button" size="xs" variant="ghost" icon="magnifying-glass" x-on:click="$flux.modal('registry-students').show()">{{ ($student['name'] ?? '') !== '' ? 'Cambiar' : 'Buscar alumno' }}</flux:button>
            </div>
            <div class="space-y-4 p-4">
                @if (($student['mode'] ?? '') === 'catalog')
                    <div class="flex items-start gap-3">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-brand-yellow/15"><flux:icon.academic-cap class="size-5" /></span>
                        <div class="min-w-0"><p class="text-sm font-semibold">{{ $student['name'] }}</p><p class="mt-1 font-mono text-xs text-zinc-500">{{ $student['code'] }}</p></div>
                    </div>
                    <dl class="grid grid-cols-2 gap-4 border-t border-zinc-200 pt-4 text-sm">
                        <div><dt class="sale-label">Grado / sección</dt><dd class="mt-1">{{ trim(($student['grade'] ?? '').' '.($student['section'] ?? '')) ?: 'Sin información' }}</dd></div>
                        <div><dt class="sale-label">Año escolar</dt><dd class="mt-1">{{ $student['year'] ?? 'Sin especificar' }}</dd></div>
                    </dl>
                    <flux:button type="button" size="xs" variant="ghost" icon="pencil-square" wire:click="manualStudent">Completar manualmente</flux:button>
                @else
                    <div class="flex items-start gap-3">
                        <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-brand-yellow/15"><flux:icon.academic-cap class="size-5" /></span>
                        <div><p class="text-sm font-medium">Datos del alumno</p><p class="mt-1 text-xs leading-5 text-zinc-500">Búscalo en la plataforma o completa sus datos manualmente.</p></div>
                    </div>
                    <flux:input label="Nombre completo" size="sm" wire:model="student.name" maxlength="250" placeholder="Nombre del alumno" />
                    <div class="grid grid-cols-2 gap-3">
                        <flux:input label="Carnet" size="sm" wire:model="student.code" maxlength="30" placeholder="Opcional" />
                        <flux:input label="Año escolar" size="sm" type="number" wire:model="student.year" min="1900" max="2200" placeholder="Opcional" />
                        <flux:input label="Grado" size="sm" wire:model="student.grade" maxlength="200" placeholder="Opcional" />
                        <flux:input label="Sección" size="sm" wire:model="student.section" maxlength="100" placeholder="Opcional" />
                    </div>
                    <p class="text-xs text-zinc-500">Solo el nombre es obligatorio para la captura manual.</p>
                @endif
            </div>
        </section>
        <section data-theme="light" class="sale-panel shrink-0 overflow-hidden" aria-labelledby="registry-observation-title">
            <div class="flex items-center gap-2 border-b border-zinc-200 bg-brand-yellow/10 px-4 py-3"><flux:icon.chat-bubble-bottom-center-text class="size-4 shrink-0" /><h2 id="registry-observation-title" class="text-sm font-medium">Observación general <span class="text-xs font-normal text-zinc-500">(opcional)</span></h2></div>
            <div class="p-4"><flux:textarea aria-label="Observaciones de la solicitud" wire:model="observation" rows="3" maxlength="3000" placeholder="Indicaciones generales para esta solicitud…" /><p class="mt-2 text-xs leading-5 text-zinc-500">Visible para Librería y en el vale A4.</p></div>
        </section>
    </aside>

    <section data-theme="light" class="sale-panel flex min-h-[30rem] min-w-0 flex-col overflow-hidden lg:min-h-0" aria-labelledby="registry-products-title">
        <div class="sale-panel-heading flex shrink-0 items-center justify-between gap-3 px-4 py-3">
            <div class="flex items-center gap-2.5"><h2 id="registry-products-title" class="text-sm font-semibold">Documentos y servicios</h2><span data-sale-line-count class="rounded-md px-2 py-0.5 text-[11px] tabular-nums">{{ count($lines) }} líneas</span></div>
        </div>
        <div class="shrink-0 border-b border-zinc-200 p-3">
            <flux:input size="sm" icon="magnifying-glass" wire:model.live.debounce.300ms="productSearch" aria-label="Buscar servicios de Registro" placeholder="Buscar por nombre o código…" maxlength="100" />
            <div class="mt-3 max-h-40 overflow-y-auto rounded-xl border border-zinc-200">
                @forelse ($products as $product)
                    <div wire:key="registry-product-{{ $product['id'] }}" class="flex items-center justify-between gap-3 border-b border-zinc-200 px-3 py-2.5 last:border-0 hover:bg-brand-yellow/5">
                        <div class="flex min-w-0 items-center gap-3">
                            <span class="hidden size-8 shrink-0 items-center justify-center rounded-lg bg-zinc-100 sm:flex"><flux:icon.document-text class="size-4 text-zinc-400" /></span>
                            <div class="min-w-0"><p class="text-sm font-medium">{{ $product['name'] }}</p><p class="mt-1 font-mono text-[10px] text-zinc-500">{{ $product['code'] }}</p>@if ($product['error'])<p class="mt-1 text-xs text-amber-700">{{ $product['error'] }}</p>@endif</div>
                        </div>
                        <div class="flex shrink-0 items-center gap-3"><span class="text-sm font-semibold tabular-nums">${{ $product['price'] }}</span><flux:button type="button" size="xs" icon="plus" wire:click="addProduct({{ $product['id'] }})" :disabled="(bool) $product['error']" aria-label="Agregar {{ $product['name'] }}"><span class="hidden sm:inline">Agregar</span></flux:button></div>
                    </div>
                @empty
                    <p class="px-4 py-6 text-center text-sm text-zinc-500">No hay servicios de Registro con esta búsqueda.</p>
                @endforelse
            </div>
        </div>
        <div class="flex shrink-0 items-center justify-between border-b border-zinc-200 bg-zinc-100 px-4 py-2"><h3 class="sale-label">Detalle de la solicitud</h3><span class="text-[11px] text-zinc-500">Precios estimados por unidad</span></div>
        <div class="min-h-0 flex-1 overflow-auto">
            @forelse ($lines as $index => $line)
                <div wire:key="registry-line-{{ $line['key'] }}" class="border-b border-zinc-200 p-3 last:border-0 sm:px-4">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0"><p class="text-sm font-semibold">{{ $line['name'] }}</p><p class="mt-1 text-xs tabular-nums text-zinc-500">${{ $line['price'] }} por unidad</p></div>
                        <div class="flex shrink-0 items-center gap-2"><flux:input size="sm" class="w-16" type="number" min="1" max="99999" step="1" wire:model="lines.{{ $index }}.quantity" aria-label="Cantidad de {{ $line['name'] }}" /><flux:button type="button" size="xs" variant="ghost" icon="x-mark" wire:click="removeLine({{ $index }})" aria-label="Quitar {{ $line['name'] }}" /></div>
                    </div>
                    <div class="mt-2"><flux:textarea rows="1" wire:model="lines.{{ $index }}.observation" maxlength="3000" aria-label="Observación de {{ $line['name'] }}" placeholder="Observación del documento: período, destinatario…" /></div>
                </div>
            @empty
                <div class="flex min-h-40 flex-col items-center justify-center gap-3 px-6 py-8 text-center lg:h-full">
                    <span class="flex size-12 items-center justify-center rounded-2xl border border-brand-yellow/35 bg-brand-yellow/10"><flux:icon.document-text class="size-6" /></span>
                    <div><p class="text-sm font-semibold">¿Qué documentos necesita el alumno?</p><p class="mt-1 max-w-sm text-xs leading-5 text-zinc-500">Agrégalos desde el catálogo de arriba. Puedes repetir un servicio con observaciones diferentes.</p></div>
                </div>
            @endforelse
        </div>
        <footer class="sale-totals flex shrink-0 flex-wrap items-center justify-between gap-3 px-4 py-4">
            <div><p class="text-xs font-medium">{{ count($lines) }} {{ count($lines) === 1 ? 'documento' : 'documentos' }} en la solicitud</p><p class="mt-1 text-[11px] opacity-65">Librería verificará los precios al cobrar.</p></div>
            <flux:button type="submit" variant="primary" icon-trailing="arrow-right" wire:loading.attr="disabled" wire:target="save">{{ $editingId ? 'Guardar cambios' : 'Enviar a Librería' }}</flux:button>
        </footer>
    </section>
</form>
