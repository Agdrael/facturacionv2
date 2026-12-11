<?php

use App\Services\Contaduria\KardexService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public string $search = '';
    public string $from = '';
    public string $to = '';
    public string $warehouse = '';
    public string $property = '';
    public string $movement = '';
    #[Locked] public ?array $selectedMovement = null;
    #[Locked] public string $notice = '';
    #[Locked] public string $lastConsulted = '';

    public function boot(): void { Gate::authorize('contaduria.productos.ver'); }
    public function mount(): void {
        $this->from = now('America/El_Salvador')->startOfYear()->toDateString();
        $this->to = now('America/El_Salvador')->toDateString();
    }
    public function updated(string $property): void {
        if (in_array($property, ['search', 'from', 'to', 'warehouse', 'property', 'movement'], true)) {
            $this->resetPage('kardexPage');
        }
    }
    public function applyFilters(): void { $this->resetPage('kardexPage'); }
    public function allDates(): void { $this->from = ''; $this->to = ''; $this->resetPage('kardexPage'); }
    public function clearFilters(): void {
        $this->reset('search', 'warehouse', 'property', 'movement');
        $this->mount();
        $this->resetPage('kardexPage');
    }
    public function refresh(): void { $this->resetValidation(); }
    public function openMovement(int $id, KardexService $service): void {
        $this->selectedMovement = null;
        try {
            $this->selectedMovement = $service->detail(auth()->user(), $id);
            $this->modal('kardex-detail')->show();
        } catch (ValidationException $error) {
            $this->notice = collect($error->errors())->flatten()->implode(' ');
            $this->modal('kardex-notice')->show();
        }
    }
    public function with(KardexService $service): array {
        $options = ['warehouses' => [], 'movements' => []];
        $records = null;
        $summary = null;
        $queryError = '';
        try {
            $options = $service->options(auth()->user());
            $result = $service->search(auth()->user(), [
                'search' => $this->search, 'from' => $this->from, 'to' => $this->to,
                'warehouse' => $this->warehouse, 'property' => $this->property, 'movement' => $this->movement,
            ], $this->getPage('kardexPage'));
            $records = $result['movements'];
            $summary = $result['summary'];
            $this->lastConsulted = now('America/El_Salvador')->format('d/m/Y H:i:s');
        } catch (ValidationException $error) {
            $queryError = collect($error->errors())->flatten()->implode(' ');
        }

        return compact('options', 'records', 'summary', 'queryError', 'service');
    }
};
?>

<div class="mx-auto max-w-7xl space-y-6">
    <header class="flex flex-wrap items-end justify-between gap-4">
        <div><p class="mb-1.5 text-xs text-zinc-500 dark:text-zinc-400">Contaduría <span class="mx-1.5">/</span> Inventario</p>
            <h1 class="text-2xl font-semibold tracking-tight">Kardex</h1><p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">Consulta entradas, salidas, saldos y costos de los productos.</p></div>
        <flux:button wire:click="refresh" wire:loading.attr="disabled" icon="arrow-path">Actualizar</flux:button>
    </header>

    <section data-theme="light" class="sale-panel overflow-visible">
        <div class="sale-panel-heading flex items-center justify-between gap-3 rounded-t-2xl px-5 py-4"><div class="flex items-center gap-3"><flux:icon.book-open class="size-5 text-brand-yellow" /><h2 class="text-sm font-semibold">Consulta de movimientos</h2></div><span class="rounded-full border border-white/15 px-3 py-1 text-xs">Solo lectura</span></div>
        <form wire:submit="applyFilters" class="grid items-end gap-4 p-5 sm:grid-cols-2 lg:grid-cols-4">
            <div class="sm:col-span-2"><flux:input label="Buscar producto o documento" wire:model="search" icon="magnifying-glass" placeholder="Código, nombre, cuenta contable o documento" maxlength="150" /></div>
            <flux:input label="Desde" wire:model="from" type="date" />
            <flux:input label="Hasta" wire:model="to" type="date" />
            <x-catalog-select name="kardex-warehouse" label="Bodega" wire-model="warehouse" :value="$warehouse" :options="$options['warehouses']" empty-label="Todas las bodegas" />
            <x-catalog-select name="kardex-property" label="Propiedad" wire-model="property" :value="$property" :options="[['value' => 'PROPIO', 'label' => 'Propio'], ['value' => 'CONSIGNADO', 'label' => 'Consignado']]" empty-label="Propio y consignado" />
            <x-catalog-select name="kardex-movement" label="Movimiento" wire-model="movement" :value="$movement" :options="$options['movements']" empty-label="Todos los movimientos" />
            <div class="flex flex-wrap gap-2"><flux:button type="submit" variant="primary" icon="magnifying-glass" wire:loading.attr="disabled">Consultar</flux:button><flux:button type="button" variant="ghost" wire:click="clearFilters">Limpiar</flux:button></div>
        </form>
    </section>

    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        @foreach(['movements' => 'Movimientos', 'products' => 'Productos', 'incoming' => 'Movimientos de entrada', 'outgoing' => 'Movimientos de salida'] as $key => $label)
            <section data-theme="light" class="sale-panel p-5"><p class="text-xs text-zinc-500">{{ $label }}</p><p class="mt-2 text-2xl font-semibold tabular-nums">{{ $summary === null ? '—' : number_format($summary[$key]) }}</p><p class="mt-1 text-[11px] text-zinc-400">En los filtros seleccionados</p></section>
        @endforeach
    </div>

    <section data-theme="light" class="sale-panel overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200 px-5 py-4"><div><h2 class="text-sm font-semibold">Historial de inventario</h2><p class="mt-1 text-xs text-zinc-500">Saldos y costos tal como quedaron registrados en cada movimiento.</p></div><flux:button variant="ghost" size="sm" wire:click="allDates">Todo el historial</flux:button></div>
        <div wire:loading class="w-full border-b border-brand-yellow/30 bg-brand-yellow/10 px-5 py-3 text-sm" role="status">Consultando el kardex…</div>
        <div class="overflow-x-auto" wire:loading.class="opacity-50">
            <table class="w-full min-w-[1280px] text-left text-xs">
                <thead class="bg-[#eeeae0] text-[10px] uppercase tracking-wide text-zinc-600"><tr>
                    <th class="px-4 py-3 font-medium">Fecha / movimiento</th><th class="px-4 py-3 font-medium">Producto</th><th class="px-4 py-3 font-medium">Bodega / propiedad</th><th class="px-4 py-3 font-medium">Documento</th>
                    <th class="px-4 py-3 text-right font-medium">Entrada</th><th class="px-4 py-3 text-right font-medium">Salida</th><th class="px-4 py-3 text-right font-medium">Saldo antes / después</th>
                    <th class="px-4 py-3 text-right font-medium">Costo unitario</th><th class="px-4 py-3 text-right font-medium">Costo del movimiento</th><th class="px-4 py-3 font-medium">Cuentas del producto</th><th class="px-4 py-3"><span class="sr-only">Detalle</span></th>
                </tr></thead><tbody class="divide-y divide-zinc-200">
                @forelse($records ?? [] as $row)
                    <tr wire:key="kardex-{{ $row->kardex_id }}" class="align-top hover:bg-brand-yellow/5">
                        <td class="whitespace-nowrap px-4 py-4"><p class="font-medium">{{ $service->date($row->fecha_mov) }}</p><p class="mt-1 text-zinc-500">{{ $row->movement_label ?: $row->tipo_mov }}</p><p class="mt-1 text-[10px] text-zinc-400">Línea {{ $row->linea_global }} · #{{ $row->kardex_id }}</p></td>
                        <td class="min-w-44 max-w-64 px-4 py-4"><p class="break-words font-semibold leading-5">{{ $row->product_name ?: 'Producto no disponible' }}</p><p class="mt-1 font-mono text-[10px] text-zinc-500">{{ $row->product_code ?: 'ID '.$row->producto_id }}</p></td>
                        <td class="min-w-32 px-4 py-4"><p>{{ $row->warehouse_name ?: 'Bodega '.$row->bodega_id }}</p><span class="mt-2 inline-flex rounded-md bg-zinc-100 px-2 py-1 text-[10px] font-medium">{{ in_array($row->propiedad, ['CONSIGNADO', 'CONSIGNA']) ? 'Consignado' : $row->propiedad }}</span></td>
                        <td class="min-w-40 max-w-56 px-4 py-4"><p class="font-medium">{{ $row->doc_tipo ?: 'Sin documento' }}</p><p class="mt-1 break-all font-mono text-[10px] leading-4 text-zinc-500">{{ $row->doc_numero ?: '—' }}</p></td>
                        <td class="whitespace-nowrap px-4 py-4 text-right font-semibold tabular-nums text-emerald-700">{{ $service->quantity($row->cantidad_entrada) }}</td>
                        <td class="whitespace-nowrap px-4 py-4 text-right font-semibold tabular-nums text-red-700">{{ $service->quantity($row->cantidad_salida) }}</td>
                        <td class="whitespace-nowrap px-4 py-4 text-right tabular-nums"><p class="text-zinc-500">{{ $service->quantity($row->stock_antes) }}</p><p class="mt-1 font-semibold">{{ $service->quantity($row->stock_despues) }}</p></td>
                        <td class="whitespace-nowrap px-4 py-4 text-right tabular-nums">{{ $service->money($row->costo_unit_mov) }}</td>
                        <td class="whitespace-nowrap px-4 py-4 text-right font-semibold tabular-nums">{{ $service->money($row->costo_total_mov) }}</td>
                        <td class="min-w-48 px-4 py-4 text-[10px] leading-5"><p><span class="text-zinc-500">Inventario:</span> <span class="font-mono">{{ $row->c_inv ?: 'Sin asignar' }}</span></p><p><span class="text-zinc-500">Ingreso:</span> <span class="font-mono">{{ $row->c_ing ?: 'Sin asignar' }}</span></p><p><span class="text-zinc-500">Gasto/costo:</span> <span class="font-mono">{{ $row->c_gas ?: 'Sin asignar' }}</span></p></td>
                        <td class="px-4 py-4"><flux:button size="sm" variant="ghost" icon="eye" :wire:click="'openMovement('.$row->kardex_id.')'" wire:loading.attr="disabled">Ver</flux:button></td>
                    </tr>
                @empty
                    <tr><td colspan="11" class="px-6 py-16 text-center"><flux:icon.book-open class="mx-auto size-9 text-zinc-300" /><p class="mt-3 font-medium">{{ $queryError === '' ? 'No hay movimientos con estos filtros' : 'Consulta no disponible' }}</p><p class="mt-1 text-zinc-500">{{ $queryError === '' ? 'Busca otro producto o amplía el período.' : 'Revisa el aviso e intenta nuevamente.' }}</p></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($records !== null)<div class="border-t border-zinc-200 px-5 py-4">{{ $records->links() }}</div>@endif
    </section>
    <p class="text-xs leading-6 text-zinc-500 dark:text-zinc-400">Última consulta: {{ $lastConsulted ?: 'Sin completar' }} · Hora de El Salvador. Las cuentas corresponden a la configuración actual del producto; los saldos y costos son históricos.</p>

    <flux:modal name="kardex-detail" :closable="false" data-theme="light" class="w-full max-w-5xl overflow-hidden rounded-2xl !p-0">
        <div class="sale-panel-heading flex items-start justify-between gap-4 px-6 py-5"><div><p class="text-[10px] font-semibold uppercase tracking-wider text-brand-yellow">Kardex · Solo lectura</p><h2 class="mt-1 text-xl font-semibold">Detalle del movimiento</h2></div><flux:modal.close><flux:button variant="ghost" icon="x-mark" aria-label="Cerrar detalle" class="text-white" /></flux:modal.close></div>
        @if($selectedMovement !== null)
            @php($selected = $selectedMovement)
            <div class="max-h-[75vh] space-y-5 overflow-y-auto p-6">
                <div class="rounded-xl border border-zinc-200 bg-[#f5f3eb] p-4"><p class="font-semibold">{{ $selected['product_name'] ?: 'Producto no disponible' }}</p><p class="mt-1 font-mono text-xs text-zinc-500">{{ $selected['product_code'] ?: 'ID '.$selected['producto_id'] }} · Movimiento #{{ $selected['kardex_id'] }} · Línea {{ $selected['linea_global'] }}</p></div>
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach(['Fecha y hora' => $service->date($selected['fecha_mov']), 'Tipo de movimiento' => $selected['movement_label'] ?: $selected['tipo_mov'], 'Bodega' => $selected['warehouse_name'] ?: $selected['bodega_id'], 'Propiedad' => $selected['propiedad'], 'Tipo de documento' => $selected['doc_tipo'] ?: '—', 'Documento' => $selected['doc_numero'] ?: '—', 'Entrada' => $service->quantity($selected['cantidad_entrada']), 'Salida' => $service->quantity($selected['cantidad_salida']), 'Saldo anterior' => $service->quantity($selected['stock_antes']), 'Saldo posterior' => $service->quantity($selected['stock_despues']), 'Costo unitario del movimiento' => $service->money($selected['costo_unit_mov']), 'Costo total del movimiento' => $service->money($selected['costo_total_mov']), 'Costo promedio anterior' => $service->money($selected['cpp_antes']), 'Costo promedio posterior' => $service->money($selected['cpp_despues']), 'Precio de venta unitario registrado' => $service->money($selected['precio_venta_unit']), 'Precio de venta total registrado' => $service->money($selected['precio_venta_total']), 'Usuario registrado' => $selected['usuario'] ?: '—', 'Registro en el sistema' => $service->date($selected['creado_at'])] as $label => $value)
                        <div class="min-w-0"><p class="text-xs text-zinc-500">{{ $label }}</p><p class="mt-1.5 break-words text-sm font-medium">{{ $value }}</p></div>
                    @endforeach
                </div>
                <div class="border-t border-zinc-200 pt-5"><h3 class="text-sm font-semibold">Cuentas actuales del producto</h3><div class="mt-3 grid gap-3 sm:grid-cols-3">
                    @foreach($selected['accounts'] as $account)<div class="min-w-0 rounded-xl border border-brand-yellow/40 bg-brand-yellow/5 p-4"><p class="text-xs text-zinc-500">{{ $account['label'] }}</p><p class="mt-2 break-all font-mono text-sm font-semibold">{{ $account['code'] ?? 'Sin asignar' }}</p>@if($account['description'] !== '')<p class="mt-2 break-words text-xs leading-5 text-zinc-600">{{ $account['description'] }}</p>@endif</div>@endforeach
                </div></div>
                @if(!empty($selected['motivo']))<div class="rounded-xl border border-zinc-200 p-4"><p class="text-xs font-medium text-zinc-500">Motivo registrado</p><p class="mt-2 whitespace-pre-line break-words text-sm leading-6">{{ $selected['motivo'] }}</p></div>@endif
                <div class="flex justify-end border-t border-zinc-200 pt-4"><flux:modal.close><flux:button variant="primary">Cerrar detalle</flux:button></flux:modal.close></div>
            </div>
        @endif
    </flux:modal>
    <x-catalog-notice name="kardex-notice" title="Revisar el kardex" kind="error">{{ $notice }}</x-catalog-notice>
    @if($queryError !== '')<div wire:key="kardex-error-{{ md5($queryError) }}"><x-catalog-notice name="kardex-query-error" title="Revisar la consulta" kind="error" :automatic="true">{{ $queryError }}</x-catalog-notice></div>@endif
</div>
