<flux:modal name="cfp-clients" data-theme="light" class="sale-dialog">
    <div class="space-y-5">
        <div class="sale-modal-heading"><p class="sale-label">Seleccionar</p><h2 class="mt-1 text-xl font-semibold">Cliente existente</h2><p class="mt-1 text-xs">La búsqueda es opcional. También puedes escribir los datos de la persona en el formulario.</p></div>
        <flux:input label="Buscar cliente" size="sm" icon="magnifying-glass" wire:model.live.debounce.400ms="clientSearch" placeholder="Nombre o documento" maxlength="100" />
        <div class="max-h-[45dvh] overflow-auto rounded-xl border border-zinc-200">
            <table class="sale-workspace-table w-full text-left text-xs"><thead><tr><th>Cliente</th><th>Documento</th><th></th></tr></thead><tbody class="divide-y divide-zinc-200">
                @forelse ($clients as $client)
                    <tr wire:key="cfp-client-{{ $client['id'] }}"><td><p class="text-sm font-medium">{{ $client['name'] }}</p><p class="mt-1 text-zinc-500">{{ $client['email'] }}</p></td><td>{{ $client['document'] ?: 'Sin documento' }}</td><td class="text-right"><flux:button size="xs" wire:click="selectClient({{ $client['id'] }})" wire:loading.attr="disabled">Seleccionar</flux:button></td></tr>
                @empty
                    <tr><td colspan="3" class="py-10! text-center text-sm text-zinc-500">{{ trim($clientSearch) === '' ? 'Escribe un nombre o documento para buscar.' : 'No se encontraron clientes. Puedes capturar los datos manualmente.' }}</td></tr>
                @endforelse
            </tbody></table>
        </div>
    </div>
</flux:modal>

<flux:modal name="cfp-confirm" data-theme="light" class="w-full max-w-lg">
    <div class="space-y-5">
        <flux:heading size="lg">Confirmar solicitud CFP</flux:heading>
        <p class="text-sm text-zinc-500">Librería recibirá esta solicitud con los precios y el descuento indicados.</p>
        <dl class="space-y-3 rounded-xl border border-zinc-200 p-4 text-sm"><div class="flex justify-between gap-4"><dt>Persona</dt><dd class="text-right font-medium">{{ $person['name'] ?? '' }}</dd></div><div class="flex justify-between gap-4"><dt>Conceptos</dt><dd>{{ count($lines) }}</dd></div><div class="flex justify-between gap-4"><dt>Total a cobrar</dt><dd class="text-lg font-semibold">{{ $totals === null ? 'Revisa los importes' : '$'.$totals['total'] }}</dd></div></dl>
        <div class="flex justify-end gap-3"><flux:modal.close><flux:button>Revisar</flux:button></flux:modal.close><flux:button variant="primary" wire:click="save" wire:loading.attr="disabled" wire:target="save">Confirmar y guardar</flux:button></div>
    </div>
</flux:modal>

<flux:modal name="cfp-history" data-theme="light" variant="flyout" class="w-full md:w-[52rem]">
    <div class="space-y-5" wire:poll.visible.30s>
        <div class="sale-modal-heading"><p class="sale-label">CFP</p><h2 class="mt-1 text-xl font-semibold">{{ auth()->user()->can('cfp.solicitudes.ver_todas') ? 'Historial de solicitudes' : 'Mis solicitudes' }}</h2><p class="mt-1 text-xs">Consulta el estado, modifica solicitudes pendientes y descarga sus vales.</p></div>
        <div class="grid items-end gap-3 sm:grid-cols-[minmax(0,1fr)_9rem_auto]">
            <flux:input label="Buscar en historial" size="sm" icon="magnifying-glass" wire:model.live.debounce.400ms="historySearch" placeholder="Folio, persona, documento o DTE" maxlength="100" />
            <flux:select label="Estado" size="sm" wire:model.live="status"><option value="">Todos</option><option value="PENDIENTE">Pendiente</option><option value="FACTURADA">Facturada</option><option value="CANCELADA">Cancelada</option><option value="ANULADA">Anulada</option></flux:select>
            <flux:button size="sm" icon="arrow-path" wire:click="$refresh" aria-label="Actualizar historial" />
        </div>
        <div class="overflow-auto rounded-xl border border-zinc-200">
            <table class="sale-workspace-table w-full text-left text-xs"><thead><tr><th>Solicitud</th><th>Persona</th><th>Estado</th><th></th></tr></thead><tbody class="divide-y divide-zinc-200">
                @forelse ($requests as $row)
                    <tr wire:key="cfp-history-{{ $row->id }}">
                        <td><p class="font-mono text-[11px]">CFP-{{ str_pad((string) $row->id, 6, '0', STR_PAD_LEFT) }}</p><p class="mt-1 text-[10px] text-zinc-500">{{ \Carbon\CarbonImmutable::parse($row->created_at)->setTimezone('America/El_Salvador')->format('d/m/Y H:i') }}</p></td>
                        <td><p class="text-sm font-medium">{{ $row->person_name }}</p><p class="mt-1 font-mono text-[11px] text-zinc-500">{{ $row->person_document ?: 'Sin documento' }}</p></td>
                        <td><span @class(['catalog-pill', 'text-red-700!' => $row->invalidated_at || $row->estado === 'CANCELADA'])>{{ $row->invalidated_at ? 'ANULADA' : $row->estado }}</span></td>
                        <td><flux:button size="xs" variant="ghost" wire:click="viewRequest({{ $row->id }})">Ver</flux:button></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="py-12! text-center text-sm text-zinc-500">No hay solicitudes con estos filtros.</td></tr>
                @endforelse
            </tbody></table>
        </div>
        <div>{{ $requests->links() }}</div>
        <p class="text-xs text-zinc-500">Actualización automática cada 30 segundos mientras el historial esté visible.</p>
    </div>
</flux:modal>

<x-catalog-notice name="cfp-notice" title="Solicitud de CFP" :kind="$noticeKind">{{ $notice }}</x-catalog-notice>

<flux:modal name="cfp-detail" data-theme="light" class="sale-dialog">
    @if ($selected)
        <div class="space-y-5">
            <div class="sale-modal-heading"><p class="sale-label">Detalle de solicitud</p><h2 class="mt-1 text-xl font-semibold">CFP-{{ str_pad((string) $selected->id, 6, '0', STR_PAD_LEFT) }}</h2><p class="mt-1 text-xs">Solicitado por {{ $selected->requester_name }} · {{ $selected->invalidated_at ? 'ANULADA' : $selected->estado }}</p></div>
            <div class="rounded-xl border border-zinc-200 p-4"><p class="text-sm font-semibold">{{ $selected->person_name }}</p><p class="mt-1 text-xs text-zinc-500">{{ $selected->person_document ?: 'Sin documento' }}</p><p class="mt-3 text-sm">Total solicitado: <strong>${{ json_decode($selected->totals, true)['total'] }}</strong> &middot; Descuento: {{ $selected->discount }}%</p></div>
            <div class="overflow-hidden rounded-xl border border-zinc-200"><table class="sale-workspace-table w-full text-left text-xs"><thead><tr><th>Cant.</th><th>Documento / observación</th></tr></thead><tbody class="divide-y divide-zinc-200">
                @foreach ($selectedLines as $line)
                    <tr><td class="align-top tabular-nums">{{ $line->quantity }}</td><td><p class="text-sm font-medium">{{ $line->product_name }}</p><p class="mt-1 text-xs text-zinc-500">${{ $line->gross_price }} por unidad</p>@if ($line->observation)<p class="mt-1 whitespace-pre-line break-words text-zinc-500">{{ $line->observation }}</p>@endif</td></tr>
                @endforeach
            </tbody></table></div>
            @if ($selected->observation)<div class="rounded-xl border border-brand-yellow/40 bg-brand-yellow/10 p-4"><p class="text-sm font-semibold">Observaciones de la solicitud</p><p class="mt-2 whitespace-pre-line break-words text-sm">{{ $selected->observation }}</p></div>@endif
            @if ($selected->numero_control)<div class="rounded-xl border border-zinc-200 p-4"><p class="sale-label">DTE generado</p><p class="mt-2 break-all font-mono text-xs">{{ $selected->numero_control }}</p><p class="mt-2 text-xs text-zinc-500">{{ $selected->invalidated_at ? 'ANULADO' : ($selected->transmision_estado ?: 'Pendiente de transmisión') }}</p></div>@endif
            @if ($selected->cancel_reason)<p class="text-sm">Motivo de cancelación: {{ $selected->cancel_reason }}</p>@endif
            <div class="flex flex-wrap justify-end gap-3 border-t border-zinc-200 pt-4">
                <flux:modal.close><flux:button size="sm">Volver</flux:button></flux:modal.close>
                @if ($selected->estado === 'PENDIENTE' && ((int) $selected->user_id === (int) auth()->id() || auth()->user()->hasRole('admin')))
                    @can('cfp.solicitudes.cancelar')<flux:button size="sm" variant="ghost" wire:click="askCancel({{ $selected->id }})">Cancelar solicitud</flux:button>@endcan
                    @can('cfp.solicitudes.editar')<flux:button size="sm" variant="primary" icon="pencil-square" wire:click="edit({{ $selected->id }})">Editar solicitud</flux:button>@endcan
                @endif
                @if ($selected->venta_dte_id)
                    @can('cfp.solicitudes.descargar')
                        <flux:button size="sm" variant="primary" icon="document-arrow-down" :href="route('cfp.solicitudes.vale', $selected->id)" target="_blank">Vale A4</flux:button>
                    @endcan
                @endif
            </div>
        </div>
    @endif
</flux:modal>

<flux:modal name="cfp-cancel" data-theme="light" class="w-full max-w-lg"><form wire:submit="cancel" class="space-y-5"><flux:heading size="lg">Cancelar solicitud</flux:heading><p class="text-sm text-zinc-500">Solo se cancelará si todavía no ha sido cobrada.</p><flux:textarea label="Motivo" wire:model="cancelReason" rows="3" maxlength="1000" required /><div class="flex justify-end gap-3"><flux:modal.close><flux:button type="button">Volver</flux:button></flux:modal.close><flux:button type="submit" variant="danger" wire:loading.attr="disabled">Cancelar solicitud</flux:button></div></form></flux:modal>
