<x-layouts::app title="Revisar impresión de DTE">
    <div class="mx-auto max-w-xl space-y-6 py-10">
        <flux:heading size="xl">No se puede imprimir este documento</flux:heading>
        <p class="text-sm text-zinc-500">Revisa el aviso y vuelve a consultar el historial.</p>
        <flux:button :href="route('libreria.dtes.index')" variant="primary" icon="arrow-left">Volver al historial</flux:button>
        <x-catalog-notice name="dte-print-error" title="Revisar el DTE" kind="error" :automatic="true">{{ $message }}</x-catalog-notice>
    </div>
</x-layouts::app>
