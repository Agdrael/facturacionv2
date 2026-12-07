@props(['workspaceId', 'panelId', 'notice' => '', 'noticeKind' => 'info'])
@php($scope = $workspaceId.'-'.$panelId)
<div class="workspace-module catalog-form" data-theme="light" x-data="workspacePanel($wire, @js($workspaceId), @js($panelId))"
    x-on:workspace-catalog-changed.window="relatedChange($event.detail)" x-on:workspace-notice.window="showNotice($event.detail)">
    {{ $slot }}
    <x-catalog-notice :name="$scope.'-notice'" title="Información del catálogo" :kind="$noticeKind">{{ $notice }}</x-catalog-notice>
    <x-catalog-notice :name="$scope.'-leave'" title="Hay cambios sin guardar">
        Si continúas, se descartarán los cambios de este formulario.
        <x-slot:actions><div class="flex justify-end gap-3"><flux:modal.close><flux:button x-on:click="pending = null">Seguir editando</flux:button></flux:modal.close><flux:button variant="primary" x-on:click="confirmAction()">Descartar y continuar</flux:button></div></x-slot:actions>
    </x-catalog-notice>
</div>
