<?php

use App\Services\Libreria\DteHistoryService;
use App\Http\Middleware\ResolvePuntoVentaById;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    public string $search = '';
    public string $from = '';
    public string $to = '';
    public string $status = '';
    public string $type = '';
    public string $environment = '00';
    public string $register = 'all';
    #[Locked] public string $lastConsulted = '';

    public function boot(): void { Gate::authorize('libreria.dtes.ver'); }
    public function mount(): void {
        $this->from = now('America/El_Salvador')->startOfMonth()->toDateString();
        $this->to = now('America/El_Salvador')->toDateString();
        $this->environment = (string) config('services.factec.environment', '00');
    }
    public function updated(string $property): void {
        if (in_array($property, ['search', 'from', 'to', 'status', 'type', 'environment', 'register'], true)) {
            $this->resetPage('dtesPage');
        }
    }
    public function applyFilters(): void { $this->resetPage('dtesPage'); }
    public function allDates(): void { $this->from = ''; $this->to = ''; $this->resetPage('dtesPage'); }
    public function refresh(DteHistoryService $history): void { $history->refresh(auth()->user()); }

    public function with(DteHistoryService $history, ResolvePuntoVentaById $points): array {
        $documents = null;
        $queryError = '';
        try {
            $documents = $history->search(auth()->user(), [
                'search' => $this->search, 'from' => $this->from, 'to' => $this->to, 'status' => $this->status,
                'environment' => $this->environment, 'register' => $this->register, 'type' => $this->type,
            ], $this->getPage('dtesPage'));
            $this->lastConsulted = now('America/El_Salvador')->format('d/m/Y H:i:s');
        } catch (ValidationException $error) {
            $queryError = collect($error->errors())->flatten()->implode(' ');
        }

        return ['documents' => $documents, 'queryError' => $queryError,
            'global' => $history->globalAccess(auth()->user()), 'assignedRegister' => $points->resolve(request())];
    }
};
?>

<div class="mx-auto max-w-7xl space-y-6" x-data="dteHistory">
    <header class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="mb-1.5 text-xs text-zinc-500 dark:text-zinc-400">Librería <span class="mx-1.5">/</span> Consulta fiscal</p>
            <h1 class="text-2xl font-semibold tracking-tight">Historial de DTE</h1>
            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">Documentos tributarios registrados, con las respuestas guardadas de Hacienda.</p>
        </div>
        <flux:button wire:click="refresh" wire:loading.attr="disabled" icon="arrow-path">Actualizar</flux:button>
    </header>

    <section data-theme="light" class="sale-panel overflow-visible">
        <div class="sale-panel-heading flex flex-wrap items-center justify-between gap-3 rounded-t-2xl px-5 py-4">
            <div><p class="sale-label">Almacén compartido</p><h2 class="mt-1 text-sm font-semibold">{{ $global ? 'Consulta de todas las cajas' : 'Documentos de la caja '.$assignedRegister }}</h2></div>
            <span class="rounded-lg border border-white/15 px-3 py-1.5 text-xs">PDF A4 <span class="mx-1 text-white/30">/</span> Todos los tipos</span>
        </div>
        <form wire:submit="applyFilters" class="grid items-end gap-4 p-5 sm:grid-cols-2 lg:grid-cols-4">
            <div class="sm:col-span-2"><flux:input label="Buscar documento o cliente" wire:model="search" icon="magnifying-glass" placeholder="Número de DTE, UUID o cliente; Enter para buscar" maxlength="150" /></div>
            <flux:input label="Desde" type="date" wire:model="from" />
            <flux:input label="Hasta" type="date" wire:model="to" />
            <x-catalog-select name="dte-type" label="Tipo de documento" wire-model="type" :value="$type" empty-label="Todos los tipos" :options="array_map(fn ($key, $value) => ['value' => $key, 'label' => $key.' · '.$value], array_keys(\App\Services\Libreria\DteHistoryDocumentService::TYPES), array_values(\App\Services\Libreria\DteHistoryDocumentService::TYPES))" />
            <x-catalog-select name="dte-environment" label="Ambiente" wire-model="environment" :value="$environment" :required="true" :options="[['value' => '01', 'label' => 'Producción · 01'], ['value' => '00', 'label' => 'Pruebas · 00']]" />
            <x-catalog-select name="dte-status" label="Estado" wire-model="status" :value="$status" empty-label="Todos los estados" :options="array_map(fn ($key, $value) => ['value' => $key, 'label' => $value], array_keys(\App\Services\Libreria\DteHistoryService::STATES), array_values(\App\Services\Libreria\DteHistoryService::STATES))" />
            @if($global)
                <x-catalog-select name="dte-register" label="Caja" wire-model="register" :value="$register" :required="true" :options="[['value' => 'all', 'label' => 'Todas las cajas'], ...array_map(fn ($code) => ['value' => $code, 'label' => $code], ['P001', 'P002', 'P003', 'P004'])]" />
            @else
                <div><p class="sale-label">Caja asignada por IP</p><p class="mt-3 text-sm font-semibold">{{ $assignedRegister }}</p></div>
            @endif
            <div class="flex flex-wrap gap-2"><flux:button type="submit" variant="primary" icon="magnifying-glass">Consultar</flux:button><flux:button type="button" variant="ghost" wire:click="allDates">Todo el historial</flux:button></div>
        </form>
    </section>

    <section data-theme="light" class="sale-panel overflow-hidden" wire:loading.class="opacity-60" aria-label="Documentos tributarios electrónicos">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-200 px-5 py-4">
            <div><h2 class="text-sm font-semibold">Documentos fiscales</h2><p class="mt-1 text-xs text-zinc-500">La impresión está disponible para documentos aceptados y anulados verificables.</p></div>
            @if($documents)<span class="rounded-md bg-zinc-100 px-3 py-1.5 text-xs tabular-nums">{{ number_format($documents->total()) }} documentos</span>@endif
        </div>
        @if($documents)
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-zinc-100 text-[11px] uppercase tracking-wide text-zinc-500"><tr>
                        <th class="px-5 py-3">Documento / UUID</th><th class="px-4 py-3">Fecha de emisión</th><th class="px-4 py-3">Cliente</th><th class="px-4 py-3">Caja</th><th class="px-4 py-3 text-right">Total</th><th class="px-4 py-3">Estado</th><th class="px-5 py-3 text-right">Acciones</th>
                    </tr></thead>
                    <tbody class="divide-y divide-zinc-200">
                        @forelse($documents as $document)
                            <tr wire:key="dte-{{ $document['id'] }}" class="hover:bg-brand-yellow/5">
                                <td class="min-w-64 px-5 py-4"><p class="break-all font-mono text-[11px] font-semibold">{{ $document['number'] ?: 'Sin número verificable' }}</p><p class="mt-1 break-all font-mono text-[10px] text-zinc-500">{{ $document['uuid'] ?: 'UUID no disponible' }}</p><p class="mt-1.5 text-[10px] text-zinc-500">{{ $document['typeLabel'] }}@if($document['environment'] === '00') · PRUEBAS @endif</p></td>
                                <td class="whitespace-nowrap px-4 py-4 text-xs">{{ $document['date'] ?: 'Sin fecha' }}<p class="mt-1 text-zinc-500">{{ $document['time'] }}</p></td>
                                <td class="min-w-44 max-w-72 px-4 py-4 text-xs leading-5">{{ $document['client'] ?: 'Sin receptor verificable' }}</td>
                                <td class="px-4 py-4 font-mono text-xs">{{ $document['register'] ?: '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-4 text-right text-sm font-semibold tabular-nums">{{ $document['total'] === null ? '—' : '$'.number_format((float) $document['total'], 2) }}</td>
                                <td class="px-4 py-4"><span @class(['inline-flex rounded-md px-2 py-1 text-[10px] font-medium', 'bg-emerald-50 text-emerald-700' => $document['state'] === 'ACEPTADO', 'bg-red-50 text-red-700' => in_array($document['state'], ['ANULADO','RECHAZADO']), 'bg-amber-50 text-amber-800' => in_array($document['state'], ['PENDIENTE','REVISION'])]) title="{{ $document['issue'] }}">{{ $document['stateLabel'] }}</span></td>
                                <td class="px-5 py-4 text-right">
                                    <div class="flex min-w-56 flex-col items-end gap-2">
                                        <div class="flex items-center justify-end gap-2 whitespace-nowrap">
                                            @if($document['canPrint'])
                                                <flux:button size="sm" variant="primary" icon="printer" class="w-24" :href="$document['printUrl']" target="_blank" rel="noopener" aria-label="Imprimir copia fiscal A4">Copia A4</flux:button>
                                            @endif
                                            <flux:button size="sm" icon="code-bracket" class="w-20" aria-label="Ver JSON del documento" x-bind:disabled="jsonLoading" x-on:click="openJson(@js($document['jsonUrl']), @js($document['number']))">JSON</flux:button>
                                            <div class="w-8 shrink-0">
                                                @if($document['canInvalidate'])
                                                    <flux:dropdown position="bottom" align="end">
                                                        <flux:button size="sm" icon="ellipsis-horizontal" class="w-8" aria-label="Más acciones del DTE" x-bind:disabled="invalidating || invalidationLoading" />
                                                        <flux:menu data-theme="light">
                                                            @if($document['state'] === 'ANULADO')
                                                                <flux:menu.item icon="document-text" x-on:click="openInvalidation(@js(['canInvalidate' => true, 'invalidationUrl' => $document['invalidationUrl']]))">Consultar anulación</flux:menu.item>
                                                            @else
                                                                <flux:menu.item icon="no-symbol" variant="danger" x-on:click="openInvalidation(@js(['canInvalidate' => true, 'invalidationUrl' => $document['invalidationUrl']]))">Anular DTE</flux:menu.item>
                                                            @endif
                                                        </flux:menu>
                                                    </flux:dropdown>
                                                @endif
                                            </div>
                                        </div>
                                        @if(! $document['canPrint'])<span class="pr-10 text-[11px] text-zinc-400">{{ auth()->user()->can('libreria.dtes.imprimir') ? 'Copia no disponible' : 'Sin permiso de impresión' }}</span>@endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-6 py-16 text-center"><flux:icon.document-magnifying-glass class="mx-auto size-9 text-zinc-300" /><p class="mt-3 text-sm font-medium">No hay documentos con estos filtros</p><p class="mt-1 text-xs text-zinc-500">Revisa las fechas, el ambiente o la búsqueda.</p></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="border-t border-zinc-200 px-5 py-4">{{ $documents->links() }}</div>
        @else
            <div class="px-5 py-12 text-center text-sm text-zinc-500">Consulta no disponible. Revisa el aviso e intenta nuevamente.</div>
        @endif
    </section>
    <p class="text-xs leading-6 text-zinc-500 dark:text-zinc-400">Última consulta: {{ $lastConsulted ?: 'Sin completar' }} · Hora de El Salvador. Se muestra una fila por registro y su estado guardado. El contenido fiscal y las posibles copias se verifican al imprimir.</p>
    @if($queryError)
        <div wire:key="dte-query-error-{{ md5($queryError.microtime()) }}"><x-catalog-notice name="dte-history-error" title="Revisar la consulta" kind="error" :automatic="true">{{ $queryError }}</x-catalog-notice></div>
    @endif
    @include('libreria.partials.venta-invalidacion')
    <flux:modal name="dte-history-json" data-theme="light" class="w-full md:max-w-4xl!">
        <div class="space-y-5">
            <div class="sale-modal-heading"><p class="sale-label">Documento fiscal · Solo lectura</p><h2 class="mt-1 text-xl font-semibold">JSON del DTE</h2><p class="mt-2 break-all font-mono text-xs" x-text="jsonNumber"></p></div>
            <pre class="max-h-[65vh] overflow-auto rounded-xl border border-zinc-200 bg-zinc-50 p-4 text-xs leading-6" tabindex="0"><code x-text="jsonContent"></code></pre>
            <div class="flex justify-end"><flux:modal.close><flux:button>Cerrar</flux:button></flux:modal.close></div>
        </div>
    </flux:modal>
    <x-catalog-notice name="dte-history-notice" title="Información del DTE"><p class="whitespace-pre-line" x-text="generationNotice"></p></x-catalog-notice>
</div>
