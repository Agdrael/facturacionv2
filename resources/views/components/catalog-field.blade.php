@props(['catalog', 'column', 'field', 'value' => null, 'options' => [], 'wireModel' => null, 'scope' => '', 'productTaxType' => ''])
@php
    $binding = new \Illuminate\View\ComponentAttributeBag(array_filter(['id' => $scope === '' ? null : $scope.'-'.$column, 'wire:model' => $wireModel], fn ($value) => $value !== null));
@endphp
@php
    if ($value instanceof \BackedEnum) { $value = $value->value; }
    if (is_bool($value)) { $value = $value ? '1' : '0'; }
    $value = $value === null ? '' : trim((string) $value);
    $choices = $field['choices'] ?? [];
    if ($field['type'] === 'boolean') { $choices = ['1' => 'Sí', '0' => 'No']; }
    $lookup = isset($field['lookup']) ? ($options[$field['lookup']] ?? []) : null;
    $required = $field['required'] ?? false;
    $label = $field['label'].($required ? ' *' : '');
    $choiceOptions = collect($choices)->map(fn ($name, $key) => ['value' => (string) $key, 'label' => $name])->values()->all();
@endphp
<div @class(['catalog-field--wide' => in_array($column, ['nombre', 'nombre_proveedor', 'nombre_recibo', 'descrip', 'descripcion', 'direccion'], true) || ($catalog->slug === 'productos' && $column === 'p_venta')])>
    @if ($catalog->slug === 'productos' && $column === 'p_venta')
        <div class="workspace-price-fields grid gap-4 md:grid-cols-2">
            <flux:input :attributes="$binding" :name="$column" :label="$label" :value="$value" x-model="netPrice" x-on:input="fromNet($event.target.value)" type="number" min="0" max="99999.999999" step="0.000001" />
            <flux:input data-product-gross :id="$scope === '' ? 'product-price-with-tax' : $scope.'-price-with-tax'" label="Precio de venta con IVA" x-model="grossPrice" x-on:input="fromGross($event.target.value)" x-effect="$el.setCustomValidity(grossError)" x-bind:disabled="!hasTaxType" type="number" min="0" x-bind:max="taxType === 'A' ? '112999.999999' : '99999.999999'" step="0.000001" />
        </div>
        <div class="mt-3"><flux:modal.trigger :name="$scope === '' ? 'product-price-help' : $scope.'-price-help'"><flux:button type="button" size="sm" icon="information-circle">Información de precios e IVA</flux:button></flux:modal.trigger></div>
    @elseif ($catalog->slug === 'productos' && $column === 'iva2')
        <x-catalog-select :wire-model="$wireModel" :scope="$scope" :reference-key="$field['lookup'] ?? null" :name="$column" :label="$label" :value="in_array($productTaxType, ['A', 'E'], true) ? $productTaxType : ''" :options="$choiceOptions" x-model="taxType" x-on:change="changeTaxType()" />
    @elseif (isset($field['suggestions']))
        <x-catalog-select :wire-model="$wireModel" :scope="$scope" :reference-key="$field['lookup'] ?? null" :name="$column" :label="$label" :value="$value" :options="$lookup" :required="$required" :show-code="true" placeholder="Seleccionar cuenta contable…" />
    @elseif (($field['lookup'] ?? '') === 'departments')
        <x-catalog-select :wire-model="$wireModel" :scope="$scope" :reference-key="$field['lookup'] ?? null" :name="$column" :label="$label" :value="$value" :options="$lookup" :required="$required" :show-code="true" x-model="department" x-on:change="changeDepartment()" placeholder="Seleccionar departamento…" />
    @elseif (($field['lookup'] ?? '') === 'districts')
        <x-catalog-select :wire-model="$wireModel" :scope="$scope" :reference-key="$field['lookup'] ?? null" :name="$column" :label="$label" :value="$value" :options="$lookup" :required="$required" x-model="district" x-on:change="changeDistrict()" x-effect="setOptions(availableDistricts, !department)" placeholder="Seleccionar distrito…" />
    @elseif (($field['lookup'] ?? '') === 'municipalities')
        <flux:input :id="$scope === '' ? null : $scope.'-'.$column" :label="$label" x-bind:value="municipalityLabel" readonly placeholder="Se asigna al seleccionar el distrito" />
        <input type="hidden" name="{{ $column }}" x-model="municipality" value="{{ $value }}">
    @elseif ($lookup !== null)
        <x-catalog-select :wire-model="$wireModel" :scope="$scope" :reference-key="$field['lookup'] ?? null" :name="$column" :label="$label" :value="$value" :options="$lookup" :required="$required" :show-code="in_array($field['lookup'] ?? '', ['economicActivities', 'supplierAccounts'], true)" />
    @elseif ($field['type'] === 'select' || $field['type'] === 'boolean')
        <x-catalog-select :wire-model="$wireModel" :scope="$scope" :reference-key="$field['lookup'] ?? null" :name="$column" :label="$label" :value="$value" :options="$choiceOptions" :required="$required" />
    @elseif ($field['type'] === 'integer' || $field['type'] === 'decimal')
        <flux:input :attributes="$binding" :name="$column" :label="$label" :value="$value" type="number" min="0" :step="$field['type'] === 'integer' ? '1' : '0.000001'" :required="$required" />
    @elseif (in_array($column, ['descrip', 'descripcion', 'direccion'], true))
        <flux:textarea :attributes="$binding" :name="$column" :label="$label" rows="2" resize="vertical" :maxlength="$field['max'] ?? 255" :required="$required">{{ $value }}</flux:textarea>
    @else
        <flux:input :attributes="$binding" :name="$column" :label="$label" :value="$value" :type="$field['type'] === 'email' ? 'email' : 'text'" :maxlength="$field['max'] ?? 255" :required="$required" :list="isset($field['suggestions']) ? 'catalog-accounts' : null" />
    @endif
    @error($wireModel ?? $column)<p class="mt-1 text-xs text-red-700" role="alert">{{ $message }}</p>@enderror
</div>
