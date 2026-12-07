<?php

use App\Services\Contaduria\WorkspaceModuleRegistry;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public string $workspaceId = '';

    #[Locked]
    public string $leftModule = '';

    #[Locked]
    public ?string $rightModule = null;

    #[Locked]
    public int $leftVersion = 1;

    #[Locked]
    public int $rightVersion = 1;

    #[Locked]
    public array $availableModules = [];

    public function mount(WorkspaceModuleRegistry $registry): void
    {
        $modules = $registry->available(auth()->user());
        abort_if($modules === [], 403);
        $this->workspaceId = 'workspace-'.Str::uuid();
        $this->leftModule = isset($modules['productos']) ? 'productos' : array_key_first($modules);
    }

    public function changeModule(string $panel, string $slug, WorkspaceModuleRegistry $registry): void
    {
        abort_unless(in_array($panel, ['left', 'right'], true), 422);
        $registry->authorize(auth()->user(), $slug);
        $other = $panel === 'left' ? $this->rightModule : $this->leftModule;
        if ($slug === $other) {
            throw ValidationException::withMessages(['module' => 'Selecciona un módulo diferente para cada panel.']);
        }
        if ($panel === 'left' && $slug !== $this->leftModule) {
            $this->leftModule = $slug;
            $this->leftVersion++;
        } elseif ($panel === 'right' && $slug !== $this->rightModule) {
            $this->rightModule = $slug;
            $this->rightVersion++;
        }
    }

    public function closeRight(): void
    {
        $this->rightModule = null;
    }

    #[On('workspace-permission-lost')]
    public function refreshAccess(string $workspaceId, string $panelId): void
    {
        if ($workspaceId !== $this->workspaceId) {
            $this->skipRender();
        }
    }

    public function render(WorkspaceModuleRegistry $registry): \Illuminate\Contracts\View\View
    {
        $modules = $registry->available(auth()->user());
        abort_if($modules === [], 403);

        $this->availableModules = $modules;

        return $this->view(['modules' => $modules, 'registered' => $registry->all()])->title('Área de trabajo · Catálogos');
    }
};
?>

<section class="catalog-workspace catalog-split-workspace" x-data="catalogWorkspace($wire, @js($workspaceId), @js($modules))" :data-stacked="stacked"
    x-on:workspace-panel-state.window="receiveState($event.detail)"
    x-on:workspace-permission-lost.window="receiveState({ ...$event.detail, dirty: false, busy: false })">
    <header class="workspace-heading flex flex-wrap items-center justify-between gap-3" data-theme="light">
        <div><p class="workspace-eyebrow">Contaduría / Catálogos</p><h1 class="text-xl font-semibold tracking-tight">Área de trabajo</h1></div>
        <div class="flex flex-wrap items-center gap-2">
            <flux:button class="workspace-header-button" size="sm" variant="ghost" x-show="$wire.rightModule && !stacked" x-on:click="resetRatio()">50 / 50</flux:button>
            <flux:button size="sm" variant="primary" icon="plus" x-show="!$wire.rightModule" x-on:click="$flux.modal(@js($workspaceId.'-choose')).show()" :disabled="count($modules) < 2">Dividir vista</flux:button>
            <flux:button class="workspace-header-button" size="sm" icon="x-mark" x-show="$wire.rightModule" x-on:click="requestClose()" x-bind:disabled="states.right.busy">Cerrar segundo panel</flux:button>
        </div>
    </header>
    <div class="workspace-grid" :style="gridStyle" x-ref="grid" :data-split="!!$wire.rightModule">
        <section class="workspace-panel" id="{{ $workspaceId }}-left" aria-label="Panel izquierdo" wire:key="{{ $workspaceId }}-left-panel">
            <div class="workspace-panel-toolbar" data-theme="light">
                <span class="workspace-panel-number" aria-hidden="true">01</span>
                <x-catalog-select :name="$workspaceId.'-left-module'" label="Panel izquierdo" :labelHidden="true" size="sm" :options="array_map(fn ($slug, $module) => ['value' => $slug, 'label' => $module['label']], array_keys($modules), array_values($modules))" :value="$leftModule" :required="true" :dynamicOptions="true"
                    x-effect="options = moduleOptions('left'); if (selectorReset >= 0) value = $wire.leftModule; disabled = states.left.busy"
                    x-on:change="requestChange('left', $event.detail.value)" />
                <span class="workspace-draft" x-show="states.left.dirty" x-cloak>Sin guardar</span>
            </div>
            <div class="workspace-panel-body">
                <livewire:dynamic-component :is="$registered[$leftModule]['component']" :workspace-id="$workspaceId" panel-id="left" :module-slug="$leftModule" :key="$workspaceId.'-left-'.$leftVersion.'-'.$leftModule" />
            </div>
        </section>
        @if ($rightModule !== null)
            <div class="workspace-divider" x-show="!stacked" role="separator" aria-orientation="vertical" aria-label="Ancho del panel izquierdo" tabindex="0"
                :aria-valuenow="Number((ratio * 100).toFixed(2))" :aria-valuemin="minimumPercent" :aria-valuemax="Number((100 - minimumPercent).toFixed(2))" aria-controls="{{ $workspaceId }}-left"
                x-on:pointerdown="startDrag($event)" x-on:pointermove="drag($event)" x-on:pointerup="endDrag($event)" x-on:pointercancel="endDrag($event)" x-on:lostpointercapture="endDrag($event)"
                x-on:dblclick="resetRatio()" x-on:keydown.arrow-left.prevent="moveDivider(-0.02)" x-on:keydown.arrow-right.prevent="moveDivider(0.02)" x-on:keydown.home.prevent="setRatio(0)" x-on:keydown.end.prevent="setRatio(1)"><span></span></div>
            <section class="workspace-panel" id="{{ $workspaceId }}-right" aria-label="Panel derecho" wire:key="{{ $workspaceId }}-right-panel">
                <div class="workspace-panel-toolbar" data-theme="light">
                    <span class="workspace-panel-number" aria-hidden="true">02</span>
                    <x-catalog-select :name="$workspaceId.'-right-module'" label="Panel derecho" :labelHidden="true" size="sm" :options="array_map(fn ($slug, $module) => ['value' => $slug, 'label' => $module['label']], array_keys($modules), array_values($modules))" :value="$rightModule" :required="true" :dynamicOptions="true"
                        x-effect="options = moduleOptions('right'); if (selectorReset >= 0) value = $wire.rightModule; disabled = states.right.busy"
                        x-on:change="requestChange('right', $event.detail.value)" />
                    <span class="workspace-draft" x-show="states.right.dirty" x-cloak>Sin guardar</span>
                </div>
                <div class="workspace-panel-body">
                    <livewire:dynamic-component :is="$registered[$rightModule]['component']" :workspace-id="$workspaceId" panel-id="right" :module-slug="$rightModule" :key="$workspaceId.'-right-'.$rightVersion.'-'.$rightModule" />
                </div>
            </section>
        @endif
    </div>
    <flux:modal :name="$workspaceId.'-choose'" data-theme="light" class="w-full max-w-lg">
        <div class="space-y-5"><flux:heading size="lg">Abrir segundo panel</flux:heading><p class="text-sm text-zinc-500">Selecciona un módulo diferente. Ambos paneles conservarán su propio formulario.</p><div class="grid gap-2">
            @foreach ($modules as $slug => $module)
                <flux:button wire:key="choose-{{ $slug }}" x-show="$wire.leftModule !== @js($slug)" x-on:click="requestChange('right', @js($slug))">{{ $module['label'] }}</flux:button>
            @endforeach
        </div></div>
    </flux:modal>
    <x-catalog-notice :name="$workspaceId.'-discard'" title="Hay cambios sin guardar">
        Si continúas, se descartarán los cambios pendientes del módulo que vas a cerrar. El otro panel conservará sus datos.
        <x-slot:actions><div class="flex justify-end gap-3"><flux:button x-on:click="cancelPending()">Seguir trabajando</flux:button><flux:button variant="primary" x-on:click="confirmPending()">Descartar y continuar</flux:button></div></x-slot:actions>
    </x-catalog-notice>
    <x-catalog-notice :name="$workspaceId.'-error'" title="Área de trabajo" kind="error"><span x-text="error"></span></x-catalog-notice>
</section>
