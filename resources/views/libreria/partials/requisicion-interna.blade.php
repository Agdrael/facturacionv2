<flux:modal name="requisition-internal" data-theme="light" class="sale-dialog md:max-w-4xl!" aria-labelledby="requisition-internal-title">
    <form x-on:submit.prevent="saveInternal()" class="space-y-5" novalidate>
        <div class="sale-modal-heading">
            <p class="sale-label">Requisición · Uso interno</p>
            <h2 id="requisition-internal-title" class="mt-1 text-xl font-semibold tracking-tight">Datos del producto</h2>
            <p class="mt-2 text-xs leading-5">Indica el departamento que recibe el producto y los empleados responsables.</p>
        </div>

        <div class="flex items-center gap-3 rounded-xl border border-zinc-200 bg-zinc-50 px-4 py-3">
            <div class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-brand-yellow/15 text-brand-ink"><flux:icon.shopping-bag class="size-5" /></div>
            <div class="min-w-0 flex-1"><p class="sale-label">Producto seleccionado</p><p class="mt-1 truncate text-sm font-semibold" x-text="internalProduct()?.name" :title="internalProduct()?.name"></p><p class="mt-1 font-mono text-[11px] text-zinc-500" x-text="internalProduct()?.code"></p></div>
            <span class="shrink-0 rounded-lg border border-zinc-200 bg-white px-2.5 py-1.5 text-xs font-medium tabular-nums" x-text="'Cant. ' + (internalProduct()?.quantity || 0)"></span>
        </div>

        <div x-show="internalError" x-cloak class="flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert"><flux:icon.exclamation-triangle class="mt-0.5 size-4 shrink-0" /><p x-text="internalError"></p></div>

        <div class="grid gap-3 md:grid-cols-3">
            @foreach (['department' => 'Departamento', 'requester' => 'Empleado solicitante', 'authorizer' => 'Empleado que autoriza'] as $kind => $label)
                <section class="min-w-0 space-y-4 rounded-xl border bg-white p-4 transition-colors" :class="internalDraft.{{ $kind }}?.id ? 'border-brand-yellow/60' : 'border-zinc-200'">
                    <div class="flex items-center justify-between gap-2">
                        <span class="flex size-9 items-center justify-center rounded-lg bg-brand-yellow/15 text-brand-ink">
                            @if ($kind === 'department')<flux:icon.building-office class="size-4" />@elseif ($kind === 'requester')<flux:icon.identification class="size-4" />@else<flux:icon.shield-check class="size-4" />@endif
                        </span>
                        <span class="text-[10px] font-semibold tracking-wider text-zinc-400">0{{ $loop->iteration }}</span>
                    </div>
                    <x-catalog-select name="requisition-{{ $kind }}" label="{{ $label }}" :required="true" :remote-url="$saleCatalogs[$kind === 'department' ? 'departmentSearchUrl' : 'employeeSearchUrl']"
                        :placeholder="$kind === 'department' ? 'Seleccionar departamento…' : 'Seleccionar empleado…'"
                        x-model="internalValues.{{ $kind }}" x-effect="syncRemoteSelection(internalDraft.{{ $kind }})" x-on:change="chooseInternal('{{ $kind }}', $event.detail?.record)" />
                    <div class="flex min-h-5 items-center gap-1.5 text-[11px]" :class="internalDraft.{{ $kind }}?.id ? 'text-emerald-700' : 'text-zinc-500'">
                        <flux:icon.check-circle x-show="internalDraft.{{ $kind }}?.id" class="size-3.5 shrink-0" />
                        <span x-text="internalDraft.{{ $kind }}?.id ? 'Código: ' + (internalDraft.{{ $kind }}.code || internalDraft.{{ $kind }}.id) : 'Selección obligatoria'"></span>
                    </div>
                </section>
            @endforeach
        </div>

        <p class="text-xs leading-5 text-zinc-500">Busca por nombre o código dentro de cada selector. Puedes elegir empleados de cualquier departamento.</p>

        <div class="rounded-xl border border-zinc-200 bg-zinc-50 p-4">
            <flux:textarea label="Observación interna del producto (opcional)" x-model="internalDraft.observation" maxlength="1000" rows="2" resize="vertical" placeholder="Agrega una indicación de entrega o uso del producto…" />
        </div>

        <div class="flex flex-wrap items-center justify-between gap-4 border-t border-zinc-200 pt-4">
            <p class="flex items-center gap-2 text-xs text-zinc-500"><flux:icon.shield-check class="size-4 shrink-0" />Estos datos se conservan en la copia interna.</p>
            <div class="flex items-center gap-3"><flux:modal.close><flux:button type="button">Cancelar</flux:button></flux:modal.close><flux:button type="submit" variant="primary" icon="check">Guardar datos</flux:button></div>
        </div>
    </form>
</flux:modal>
