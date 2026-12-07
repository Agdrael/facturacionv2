@php($scope = $this->panelScope())
<x-workspace-panel :workspace-id="$workspaceId" :panel-id="$panelId" :notice="$notice" :notice-kind="$noticeKind">
    <div class="workspace-module-toolbar">
        <span class="catalog-icon"><flux:icon.cube class="size-5" /></span><h2>{{ $mode === 'list' ? 'Paquetes' : 'Nuevo paquete' }}</h2>
        <div class="flex gap-2">
            <flux:button class="workspace-header-button" size="sm" icon="arrow-path" x-on:click="run('refreshPanel')" x-bind:disabled="busy" aria-label="Actualizar paquetes" />
            @if ($mode === 'list')
                @can('contaduria.paquetes.crear')<flux:button size="sm" variant="primary" icon="plus" x-on:click="requestAction('newRecord')" x-bind:disabled="busy">Nuevo</flux:button>@endcan
            @else
                <flux:button class="workspace-header-button" size="sm" icon="arrow-left" x-on:click="requestAction('backToList')" x-bind:disabled="busy">Volver</flux:button>
            @endif
        </div>
    </div>
    @if ($mode === 'list')
        <div class="workspace-list-search"><div class="min-w-0 flex-1"><flux:input :id="$scope.'-search'" wire:model.live.debounce.350ms="search" icon="magnifying-glass" label="Buscar paquetes" placeholder="Código o nombre…" /></div><span class="catalog-pill">{{ number_format($records->total()) }} registros</span></div>
        <div class="workspace-table-scroll rounded-xl border border-zinc-200">
            <table class="workspace-table catalog-table"><thead><tr><th>Código</th><th>Paquete</th><th>Productos</th><th class="text-right">Precio sin IVA</th></tr></thead>
                <tbody>@forelse ($records as $record)<tr wire:key="{{ $scope }}-package-{{ $record->id_paquete }}"><td><span class="catalog-code">{{ $record->codigo_paquete }}</span></td><td class="font-medium">{{ $record->nombre_paquete }}</td><td><span class="catalog-pill">{{ $record->components_count }}</span></td><td class="text-right font-semibold whitespace-nowrap tabular-nums">${{ number_format((float) $record->p_venta, 2) }}</td></tr>@empty<tr><td colspan="4" class="text-center text-zinc-500">No hay paquetes con esta búsqueda.</td></tr>@endforelse</tbody>
            </table>
        </div>
        <div class="workspace-pagination">{{ $records->links() }}</div>
    @else
        <form class="space-y-5" x-on:submit.prevent="run('save', [], true)" novalidate>
            <fieldset class="min-w-0 space-y-5 border-0 p-0" x-bind:disabled="busy">
            <div class="workspace-form-fields">
                <div><flux:input :id="$scope.'-code'" wire:model="form.code" label="Código" maxlength="100" /><flux:error name="form.code" /></div>
                <div><flux:input :id="$scope.'-name'" wire:model="form.name" label="Nombre del paquete" maxlength="255" /><flux:error name="form.name" /></div>
            </div>
            <div class="flex items-center justify-between gap-3"><h3 class="font-semibold">Productos incluidos</h3><flux:button size="sm" icon="plus" x-on:click="run('openProducts')" x-bind:disabled="busy">Agregar</flux:button></div>
            <flux:error name="form.items" />
            <div class="space-y-3">
                @forelse ($form['items'] as $index => $item)
                    @php($product = $selected[$item['productId']] ?? null)
                    <div wire:key="{{ $scope }}-item-{{ $item['productId'] }}" class="rounded-xl border border-zinc-200 p-3">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0"><p class="text-sm font-semibold">{{ $product['name'] ?? 'Producto no disponible' }}</p><p class="text-xs text-zinc-500">{{ $product['code'] ?? $item['productId'] }}</p></div>
                            <flux:button size="sm" variant="ghost" icon="x-mark" aria-label="Quitar producto" x-on:click="run('removeProduct', [{{ $index }}])" x-bind:disabled="busy" />
                        </div>
                        @if (! $product || ! $product['canSelect'])<p class="my-2 text-sm text-red-700">{{ $product['configurationError'] ?? 'El producto ya no está disponible. Retíralo antes de guardar.' }}</p>@endif
                        <div class="mt-3 flex flex-wrap items-end gap-4">
                            <div class="w-32"><flux:input :id="$scope.'-quantity-'.$index" wire:model.live.debounce.350ms="form.items.{{ $index }}.quantity" label="Cantidad" inputmode="decimal" /></div>
                            <p class="pb-2 text-sm text-zinc-500">Precio sin IVA: {{ $product ? '$'.number_format((float) $product['netPrice'], 2) : 'No disponible' }}</p>
                        </div>
                        <flux:error :name="'form.items.'.$index.'.quantity'" /><flux:error :name="'form.items.'.$index.'.productId'" />
                    </div>
                @empty
                    <p class="rounded-xl border border-dashed border-zinc-300 p-6 text-center text-sm text-zinc-500">Agrega los productos que componen el paquete.</p>
                @endforelse
            </div>
            <div class="workspace-package-total flex flex-wrap items-center justify-between gap-4 rounded-xl p-4"><div><p class="text-xs">Precio estimado sin IVA</p><p class="text-xl font-semibold">{{ $total === null ? 'Revisa las cantidades' : '$'.number_format((float) $total, 2) }}</p></div><flux:button type="submit" variant="primary" x-bind:disabled="busy" icon="check">Crear paquete</flux:button></div>
            </fieldset>
        </form>
        <flux:modal :name="$scope.'-products'" class="w-full md:max-w-2xl!" data-theme="light"
            x-on:workspace-products.window="if ($event.detail.workspaceId === workspaceId && $event.detail.panelId === panelId) $flux.modal(@js($scope.'-products')).show()">
            <div class="space-y-4"><flux:heading size="lg">Productos para el paquete</flux:heading>
                <flux:input :id="$scope.'-product-search'" wire:model.live.debounce.350ms="productSearch" icon="magnifying-glass" placeholder="Buscar producto..." />
                <div class="max-h-[50dvh] space-y-2 overflow-y-auto">
                    @foreach ($products ?? [] as $product)
                        @php($data = \App\Http\Resources\Contaduria\PackageProductResource::make($product)->resolve())
                        <div wire:key="{{ $scope }}-choice-{{ $data['productId'] }}" class="flex items-center justify-between gap-3 rounded-lg border border-zinc-200 p-3">
                            <div><p class="text-sm font-medium">{{ $data['name'] }}</p><p class="text-xs text-zinc-500">{{ $data['code'] }} · ${{ number_format((float) $data['netPrice'], 2) }} sin IVA</p>@if (! $data['canSelect'])<p class="text-xs text-red-700">{{ $data['configurationError'] }}</p>@endif</div>
                            <flux:button size="sm" :disabled="! $data['canSelect']" x-bind:disabled="busy || @js(! $data['canSelect'])" x-on:click="run('addProduct', [{{ $data['productId'] }}])">Agregar</flux:button>
                        </div>
                    @endforeach
                </div>
                @if ($products){{ $products->links() }}@endif
                <div class="flex justify-end"><flux:modal.close><flux:button>Volver al paquete</flux:button></flux:modal.close></div>
            </div>
        </flux:modal>
    @endif
</x-workspace-panel>
