@props(['name', 'label', 'options' => [], 'value' => '', 'required' => false, 'disabled' => false, 'showCode' => false, 'placeholder' => 'Seleccionar…', 'emptyLabel' => 'Sin especificar', 'size' => 'base', 'labelHidden' => false, 'dynamicOptions' => false, 'wireModel' => null, 'scope' => '', 'referenceKey' => null, 'remoteUrl' => null])

@php
    $id = ($scope === '' ? '' : $scope.'-').'catalog-select-'.$name;
    $errorKey = $wireModel ?? $name;
    $value = (string) $value;
    $options = array_map(fn ($option) => ['value' => (string) $option['value'], 'label' => (string) $option['label']], $options);
    if ($value !== '' && !in_array($value, array_column($options, 'value'), true)) {
        array_unshift($options, ['value' => $value, 'label' => $value.' (valor actual)']);
    }
    $selectedLabel = collect($options)->firstWhere('value', $value)['label'] ?? $value;
    if (!$required) { array_unshift($options, ['value' => '', 'label' => $emptyLabel]); }
@endphp

<div {{ $attributes->class(['catalog-select', 'catalog-select--sm' => $size === 'sm']) }} x-data="catalogSelect(@js($options), @js($value), @js($disabled), @js($remoteUrl))" x-modelable="value" x-id="['{{ $id }}']"
    x-init="if (@js($wireModel) !== null) {
        $watch('value', selected => $wire.set(@js($wireModel), selected, false));
        $watch(() => $wire.get(@js($wireModel)), selected => { if (value !== String(selected ?? '')) value = String(selected ?? ''); });
        if (@js($referenceKey) !== null && @js($referenceKey) !== 'districts') {
            const sync = rows => setOptions(@js($required) ? (rows || []) : [{ value: '', label: @js($emptyLabel) }, ...(rows || [])]);
            sync($wire.references[@js($referenceKey)]);
            $watch(() => $wire.references[@js($referenceKey)], sync);
        }
    }"
    x-on:click.outside="if (!$refs.panel?.contains($event.target)) closeMenu()"
    x-on:catalog-select-open.window="if ($event.detail !== $refs.trigger.id) closeMenu()"
    x-on:resize.window="closeMenu()" x-on:scroll.window.capture="if (!$refs.panel?.contains($event.target)) closeMenu()"
    x-on:close.window.capture="closeMenu()" x-on:modal-show.document="closeMenu()">
    <label for="{{ $id }}" :for="$id('{{ $id }}')" @class(['sr-only' => $labelHidden]) data-flux-label>{{ $label }}</label>
    <select name="{{ $name }}" class="catalog-select__native" tabindex="-1" aria-hidden="true" x-model="value" :disabled="disabled" @required($required) x-on:invalid.prevent="if ($el.form.querySelector('input:invalid, select:invalid, textarea:invalid') === $el) openMenu()">
        <option value="" @selected($value === '')>{{ $placeholder }}</option>
        @if ($remoteUrl)
            <template x-if="remoteSelection && !options.some(option => String(option.value) === String(remoteSelection.id))"><option :value="String(remoteSelection.id)" x-text="remoteSelection.name"></option></template>
        @endif
        @if ($dynamicOptions || $remoteUrl)
            <template x-for="option in options" :key="option.value"><option :value="option.value" x-text="option.label"></option></template>
        @else
            @foreach ($options as $option)
                @if ($option['value'] !== '')<option value="{{ $option['value'] }}" @selected($value === $option['value'])>{{ $option['label'] }}</option>@endif
            @endforeach
        @endif
    </select>
    <button id="{{ $id }}" :id="$id('{{ $id }}')" type="button" class="catalog-select__trigger" data-flux-control x-ref="trigger"
        role="combobox" aria-haspopup="listbox" :aria-controls="$id('{{ $id }}') + '-options'" :aria-expanded="open" :disabled="disabled"
        :title="value ? selectedLabel : @js($placeholder)"
        @if ($required) aria-required="true" @endif @if ($errors->has($errorKey)) aria-invalid="true" :aria-describedby="$id('{{ $id }}') + '-error'" @endif
        x-effect="if (disabled) closeMenu()"
        x-on:click="open ? closeMenu() : openMenu()" x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)" x-on:keydown.escape.stop.prevent="closeMenu()">
        <span class="catalog-select__selection" :class="!value && 'catalog-select__placeholder'">
            @if ($showCode)<span class="catalog-select__code" x-show="value" x-text="value"></span>@endif
            <span class="catalog-select__text" x-text="value ? selectedLabel : @js($placeholder)">{{ $selectedLabel ?: $placeholder }}</span>
        </span>
        <span class="catalog-select__chevron" :class="open && 'catalog-select__chevron--open'"><flux:icon.chevron-down class="size-4" /></span>
    </button>
    @if ($errors->has($errorKey))<span :id="$id('{{ $id }}') + '-error'" class="sr-only">{{ $errors->first($errorKey) }}</span>@endif

    @if ($wireModel !== null)<p class="mt-1 text-xs text-amber-700" x-show="value && !options.some(option => String(option.value) === value)" x-cloak>La opción seleccionada ya no está disponible. Selecciona otra antes de guardar.</p>@endif
    <template x-teleport="body">
        <div x-cloak x-show="open" x-ref="panel" class="catalog-select__panel" popover="manual" data-theme="light" :style="panelStyle" x-on:click.stop
            x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)" x-on:keydown.enter.prevent="chooseActive()"
            x-on:keydown.escape.stop.prevent="closeMenu(true)" x-on:keydown.tab="closeMenu(true)">
            <div class="catalog-select__search">
                <flux:icon.magnifying-glass class="size-4 shrink-0" />
                <input type="search" x-ref="search" x-model="query" x-on:input="queryChanged()" placeholder="Buscar por nombre o código…"
                    aria-label="Buscar en {{ $label }}" role="combobox" aria-autocomplete="list" aria-expanded="true" :aria-controls="$id('{{ $id }}') + '-options'"
                    :aria-activedescendant="visibleOptions.length ? $id('{{ $id }}') + '-option-' + active : null" autocomplete="off">
            </div>
            <div :id="$id('{{ $id }}') + '-options'" class="catalog-select__options" role="listbox" aria-label="{{ $label }}" x-ref="list" :aria-busy="remoteLoading">
                <template x-for="(option, index) in visibleOptions" :key="option.value">
                    <div class="catalog-select__option" role="option" :id="$id('{{ $id }}') + '-option-' + index" :data-option-index="index"
                        :aria-selected="value === option.value" :class="{ 'is-active': active === index, 'is-selected': value === option.value }"
                        x-on:mouseenter="active = index" x-on:mousedown.prevent x-on:click="choose(option.value)">
                        <span class="catalog-select__option-content">
                            @if ($showCode)<span class="catalog-select__code" x-show="option.value" x-text="option.value"></span>@endif
                            <span><span x-text="option.label"></span>@if ($remoteUrl)<span class="mt-1 block font-mono text-[11px] text-zinc-500" x-text="'Código: ' + option.code"></span>@endif</span>
                        </span>
                        <flux:icon.check class="size-4 shrink-0" x-show="value === option.value" />
                    </div>
                </template>
                <p class="catalog-select__empty" x-show="remoteLoading" role="status">Buscando opciones…</p>
                <p class="catalog-select__empty" x-show="remoteError" role="alert"><span x-text="remoteError"></span><button type="button" class="mt-2 block w-full font-semibold underline underline-offset-4" x-on:click="searchRemote()" x-on:keydown.enter.stop>Reintentar</button></p>
                <p class="catalog-select__empty" x-show="!remoteLoading && !remoteError && !visibleOptions.length">No se encontraron opciones.</p>
            </div>
            <p class="catalog-select__footer" aria-live="polite" x-text="remoteUrl ? 'Escribe para buscar en todo el catálogo.' : (matches.length > 60 ? 'Mostrando 60 de ' + matches.length + '. Escribe para afinar la búsqueda.' : matches.length + (matches.length === 1 ? ' opción disponible' : ' opciones disponibles'))"></p>
        </div>
    </template>
</div>
