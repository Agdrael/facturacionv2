<x-workspace-panel :workspace-id="$workspaceId" :panel-id="$panelId" :notice="$notice" :notice-kind="$noticeKind">
    <div class="workspace-module-toolbar"><span class="catalog-icon"><flux:icon :name="$catalog->icon" class="size-5" /></span><h2>{{ $catalog->title }}</h2><flux:button class="workspace-header-button" size="sm" variant="ghost" icon="arrow-path" x-on:click="run('refreshPanel')" x-bind:disabled="busy" aria-label="Actualizar catálogo" />
        @if ($mode === 'list') @can('contaduria.'.$moduleSlug.'.crear')<flux:button size="sm" variant="primary" icon="plus" x-on:click="requestAction('newRecord')" x-bind:disabled="busy">Nuevo</flux:button>@endcan
        @else <flux:button class="workspace-header-button" size="sm" icon="arrow-left" x-on:click="requestAction('backToList')" x-bind:disabled="busy">Volver</flux:button> @endif
    </div>
    @if ($mode === 'list')
        <div class="workspace-list-search"><div class="min-w-0 flex-1"><flux:input :id="$this->panelScope().'-search'" icon="magnifying-glass" label="Buscar registros" wire:model.live.debounce.350ms="search" maxlength="100" placeholder="Nombre, código o documento…" /></div><span class="catalog-pill">{{ number_format($records->total()) }} registros</span></div>
        <div class="workspace-table-scroll rounded-xl border border-zinc-200"><table @class(['catalog-table w-full text-left text-sm', 'workspace-products-table' => $moduleSlug === 'productos'])><thead class="bg-brand-ink text-brand-paper"><tr>@foreach ($catalog->columns as $column => $label)<th @class(['text-right' => $column === 'p_venta'])>{{ $label }}</th>@endforeach<th class="text-right">Acciones</th></tr></thead><tbody>
            @forelse ($records as $record)
                <tr wire:key="{{ $this->panelScope() }}-record-{{ $record->getKey() }}">
                    @foreach ($catalog->columns as $column => $label)
                        @php
                            $value = $record->getAttribute($column);
                            if ($value instanceof \BackedEnum) { $value = $value->value; }
                        @endphp
                        <td @class(['text-right whitespace-nowrap tabular-nums' => $column === 'p_venta', 'workspace-product-name' => $column === 'descrip'])>
                            @if ($value === null || $value === '')<span class="text-zinc-400">—</span>
                            @elseif (in_array($column, ['cuenta', 'codigo', 'c_ing', 'c_inv', 'c_gas'], true))<span class="catalog-code">{{ $value }}</span>
                            @elseif ($column === 'p_venta')<span class="font-semibold" title="{{ $value }}">${{ number_format((float) $value, 2) }}</span>
                            @elseif (is_bool($value))<span class="catalog-pill">{{ $value ? 'Sí' : 'No' }}</span>
                            @elseif (isset($catalog->fields[$column]['choices']))<span class="catalog-pill">{{ $catalog->fields[$column]['choices'][$value] ?? $value }}</span>
                            @else<span @class(['font-medium' => $column === $catalog->labelColumn])>{{ $value }}</span>@endif
                        </td>
                    @endforeach
                    <td><div class="flex justify-end gap-2">
                    @can('contaduria.'.$moduleSlug.'.editar')<flux:button class="catalog-action catalog-action--edit" size="sm" icon="pencil-square" x-on:click="requestAction('editRecord', @js((string) $record->getKey()))" x-bind:disabled="busy">Editar</flux:button>@endcan
                    @can('contaduria.'.$moduleSlug.'.eliminar')<flux:button class="catalog-action catalog-action--delete" size="sm" variant="ghost" icon="trash" x-on:click="run('askDelete', [@js((string) $record->getKey())])" x-bind:disabled="busy" :aria-label="'Eliminar '.($record->getAttribute($catalog->labelColumn) ?? 'registro')" />@endcan
                </div></td></tr>
            @empty <tr><td colspan="{{ count($catalog->columns) + 1 }}" class="p-8 text-center text-zinc-500">No hay registros con esta búsqueda.</td></tr> @endforelse
        </tbody></table></div><div class="workspace-pagination">{{ $records->links() }}</div>
    @else
        <form class="workspace-form" wire:key="{{ $this->panelScope() }}-form-{{ $recordId ?? 'new' }}" x-data="catalogLocation(@js($references['districts'] ?? []), @js($location))"
            x-init="if (@js($locationFields) !== []) { const fields = @js($locationFields); if (fields.departments) $watch('department', value => $wire.set(fields.departments, value, false)); if (fields.districts) $watch('district', value => $wire.set(fields.districts, value, false)); if (fields.municipalities) $watch('municipality', value => $wire.set(fields.municipalities, value, false)); }"
            x-on:submit.prevent="if ($el.querySelector('[data-product-gross]')?.validity.customError) $el.querySelector('[data-product-gross]').reportValidity(); else run('save', [], true)" novalidate>
            <p class="text-xs text-zinc-500">{{ $recordId === null ? 'Nuevo registro' : 'Editar registro' }} · {{ $catalog->description }}</p>
            <div class="space-y-4" x-data="productPricing(@js($form['p_venta'] ?? ''), @js($form['iva2'] ?? ''))"
                x-init="if (@js($moduleSlug) === 'productos') { $watch('netPrice', value => $wire.set('form.p_venta', value, false)); $watch('taxType', value => $wire.set('form.iva2', value, false)); }">
            @foreach (collect($catalog->fields)->groupBy(fn ($field) => $field['group'] ?? 'Información general', preserveKeys: true) as $group => $fields)
                <fieldset class="catalog-panel catalog-section" x-bind:disabled="busy" id="{{ $this->panelScope() }}-section-{{ $loop->index }}"><legend class="sr-only">{{ $group }}</legend><div class="catalog-section__heading"><span class="workspace-section-number">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span><h3 class="text-sm font-semibold">{{ $group }}</h3></div><div class="catalog-section__fields">
                    @foreach ($fields as $column => $field)
                        <x-catalog-field :catalog="$catalog" :column="$column" :field="$field" :value="$form[$column] ?? ''" :options="$references" :wire-model="'form.'.$column" :scope="$this->panelScope()" :product-tax-type="$form['iva2'] ?? ''" />
                    @endforeach
                </div></fieldset>
            @endforeach
            </div>
            @if ($moduleSlug === 'productos')<x-catalog-notice :name="$this->panelScope().'-price-help'" title="Precios e IVA">El precio sin IVA se guarda en el catálogo. El precio con IVA se calcula según su clasificación; puedes escribir cualquiera de los dos.</x-catalog-notice>@endif
            <div class="catalog-savebar workspace-savebar"><span class="text-xs text-zinc-500">{{ $recordId === null ? 'Nuevo registro' : 'Editando información' }}</span><div class="ms-auto flex gap-2"><flux:button type="button" x-on:click="requestAction('backToList')" x-bind:disabled="busy">Cancelar</flux:button><flux:button type="submit" variant="primary" icon="check" x-bind:disabled="busy">Guardar</flux:button></div></div>
        </form>
    @endif
    <div x-on:workspace-delete.window="if ($event.detail.workspaceId === workspaceId && $event.detail.panelId === panelId) $flux.modal(scope + '-delete').show()">
        <x-catalog-notice :name="$this->panelScope().'-delete'" title="Eliminar registro" kind="error">¿Deseas eliminar {{ $deleteName }}? Esta acción no se puede deshacer.
            <x-slot:actions><div class="flex gap-3"><flux:modal.close><flux:button>Cancelar</flux:button></flux:modal.close><flux:button variant="danger" x-bind:disabled="busy" x-on:click="await run('deleteRecord'); $flux.modal(scope + '-delete').close()">Eliminar</flux:button></div></x-slot:actions>
        </x-catalog-notice>
    </div>
</x-workspace-panel>
