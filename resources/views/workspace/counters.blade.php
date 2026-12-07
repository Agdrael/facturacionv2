@php($scope = $this->panelScope())
<x-workspace-panel :workspace-id="$workspaceId" :panel-id="$panelId" :notice="$notice" :notice-kind="$noticeKind">
    <div class="workspace-module-toolbar"><span class="catalog-icon"><flux:icon.calculator class="size-5" /></span><h2>Contadores DTE</h2><span class="workspace-environment">{{ $environment === '00' ? 'Pruebas · 00' : 'Producción · 01' }}</span><flux:button class="workspace-header-button" size="sm" icon="arrow-path" x-on:click="run('refreshPanel')" x-bind:disabled="busy" aria-label="Actualizar contadores" /></div>
    <p class="mb-4 text-sm text-zinc-500">Solo se permite adelantar el siguiente correlativo. Los DTE emitidos conservan su número.</p>
    @if ($mode === 'list')
        <div class="space-y-4">@foreach ($counters as $counter)<section class="catalog-panel overflow-hidden"><div class="workspace-counter-heading"><h3 class="font-semibold">{{ $counter['label'] }}</h3><span class="workspace-environment">{{ $counter['type'] }}</span></div><div class="p-5"><p class="text-xs text-zinc-500">Siguiente correlativo</p><p class="my-3 break-all font-mono text-2xl tabular-nums">{{ str_pad((string) $counter['next'], 15, '0', STR_PAD_LEFT) }}</p>@can('contaduria.contadores.editar')<flux:button class="w-full" size="sm" variant="primary" icon="pencil-square" x-on:click="requestAction('editCounter', @js($counter['type']))" x-bind:disabled="busy">Modificar contador</flux:button>@endcan</div></section>@endforeach</div>
    @else
        <form class="space-y-5" x-on:submit.prevent="run('save', [], true)" novalidate>
            <fieldset class="min-w-0 space-y-5 border-0 p-0" x-bind:disabled="busy">
            <h3 class="font-semibold">{{ $counterType === '01' ? 'Factura' : 'Crédito fiscal' }}</h3>
            <p class="text-sm text-zinc-500">Si el contador cambia mientras editas, vuelve al listado y abre el formulario para revisar el nuevo valor.</p>
            <flux:input :id="$scope.'-next'" wire:model="form.next" label="Siguiente correlativo" inputmode="numeric" maxlength="15" autocomplete="off" />
            <flux:error name="form.next" /><flux:error name="form.environment" /><flux:error name="form.expected" />
            <flux:checkbox :id="$scope.'-confirmed'" wire:model="form.confirmed" label="Confirmo el cambio del siguiente correlativo de este documento." /><flux:error name="form.confirmed" />
            <div class="flex flex-wrap justify-end gap-3"><flux:button x-on:click="requestAction('backToList')" x-bind:disabled="busy">Cancelar</flux:button><flux:button type="submit" variant="primary" x-bind:disabled="busy">Guardar cambio</flux:button></div>
            </fieldset>
        </form>
    @endif
</x-workspace-panel>
