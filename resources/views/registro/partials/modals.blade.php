<flux:modal name="registry-students" data-theme="light" class="sale-dialog">
    <div class="space-y-5">
        <div class="sale-modal-heading"><p class="sale-label">Seleccionar</p><h2 class="mt-1 text-xl font-semibold">Alumno</h2><p class="mt-1 text-xs">Busca por carnet o nombre. No necesita tener cuotas pendientes.</p></div>
        <div class="grid items-end gap-3 sm:grid-cols-[minmax(0,1fr)_8rem]"><flux:input label="Buscar alumno" size="sm" icon="magnifying-glass" wire:model.live.debounce.400ms="studentSearch" placeholder="Carnet o nombre" maxlength="100" /><flux:input label="Año escolar" size="sm" type="number" min="1900" max="2200" wire:model.live.debounce.400ms="lookupYear" /></div>
        <div class="max-h-[45dvh] overflow-auto rounded-xl border border-zinc-200">
            <table class="sale-workspace-table w-full text-left text-xs"><thead class="sticky top-0"><tr><th>Alumno</th><th class="hidden sm:table-cell">Grado / sección</th><th></th></tr></thead><tbody class="divide-y divide-zinc-200">
                @forelse ($students as $person)
                    <tr wire:key="registry-student-{{ $person['id'] }}"><td><p class="text-sm font-medium">{{ $person['name'] }}</p><p class="mt-1 font-mono text-[11px] text-zinc-500">{{ $person['code'] }}</p></td><td class="hidden text-zinc-500 sm:table-cell">{{ trim(($person['grade'] ?? '').' '.($person['section'] ?? '')) ?: 'Sin matrícula para este año' }}</td><td class="text-right"><flux:button type="button" size="xs" wire:click="selectStudent('{{ $person['id'] }}')" wire:loading.attr="disabled" wire:target="selectStudent" aria-label="Seleccionar {{ $person['name'] }}">Seleccionar</flux:button></td></tr>
                @empty
                    <tr><td colspan="3" class="py-10! text-center text-sm text-zinc-500">{{ trim($studentSearch) === '' ? 'Escribe el nombre o carnet del alumno para buscar.' : 'No se encontraron alumnos. Puedes completar sus datos manualmente.' }}</td></tr>
                @endforelse
            </tbody></table>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3"><p class="text-xs text-zinc-500">Se consultan los datos del año escolar seleccionado.</p><flux:button type="button" size="sm" wire:click="manualStudent" x-on:click="$flux.modal('registry-students').close()">Captura manual</flux:button></div>
    </div>
</flux:modal>

<flux:modal name="registry-history" data-theme="light" variant="flyout" class="w-full md:w-[52rem]">
    <div class="space-y-5" wire:poll.visible.30s>
        <div class="sale-modal-heading"><p class="sale-label">Registro académico</p><h2 class="mt-1 text-xl font-semibold">{{ auth()->user()->can('registro.solicitudes.ver_todas') ? 'Historial de solicitudes' : 'Mis solicitudes' }}</h2><p class="mt-1 text-xs">Consulta el estado, modifica solicitudes pendientes y descarga sus vales.</p></div>
        <div class="grid items-end gap-3 sm:grid-cols-[minmax(0,1fr)_9rem_auto]">
            <flux:input label="Buscar en historial" size="sm" icon="magnifying-glass" wire:model.live.debounce.400ms="historySearch" placeholder="Folio, alumno, carnet o DTE" maxlength="100" />
            <flux:select label="Estado" size="sm" wire:model.live="status"><option value="">Todos</option><option value="PENDIENTE">Pendiente</option><option value="FACTURADA">Facturada</option><option value="CANCELADA">Cancelada</option><option value="ANULADA">Anulada</option></flux:select>
            <flux:button size="sm" icon="arrow-path" wire:click="$refresh" aria-label="Actualizar historial" />
        </div>
        <div class="overflow-auto rounded-xl border border-zinc-200">
            <table class="sale-workspace-table w-full text-left text-xs"><thead><tr><th>Solicitud</th><th>Alumno</th><th>Estado</th><th></th></tr></thead><tbody class="divide-y divide-zinc-200">
                @forelse ($requests as $row)
                    <tr wire:key="registry-history-{{ $row->id }}">
                        <td><p class="font-mono text-[11px]">REG-{{ str_pad((string) $row->id, 6, '0', STR_PAD_LEFT) }}</p><p class="mt-1 text-[10px] text-zinc-500">{{ \Carbon\CarbonImmutable::parse($row->created_at)->setTimezone('America/El_Salvador')->format('d/m/Y H:i') }}</p></td>
                        <td><p class="text-sm font-medium">{{ $row->student_name }}</p><p class="mt-1 font-mono text-[11px] text-zinc-500">{{ $row->student_code ?: 'Captura manual' }}</p></td>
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

<x-catalog-notice name="registry-notice" title="Solicitud de Registro" :kind="$noticeKind">{{ $notice }}</x-catalog-notice>

<flux:modal name="registry-detail" data-theme="light" class="sale-dialog">
    @if ($selected)
        <div class="space-y-5">
            <div class="sale-modal-heading"><p class="sale-label">Detalle de solicitud</p><h2 class="mt-1 text-xl font-semibold">REG-{{ str_pad((string) $selected->id, 6, '0', STR_PAD_LEFT) }}</h2><p class="mt-1 text-xs">Solicitado por {{ $selected->requester_name }} · {{ $selected->invalidated_at ? 'ANULADA' : $selected->estado }}</p></div>
            @php($selectedStudent = json_decode($selected->student_data, true))
            <div class="flex items-start gap-3 rounded-xl border border-zinc-200 bg-zinc-50 p-4"><span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-brand-yellow/15"><flux:icon.academic-cap class="size-5" /></span><div><p class="text-sm font-semibold">{{ $selected->student_name }}</p><p class="mt-1 font-mono text-xs text-zinc-500">{{ $selected->student_code ?: 'Sin carnet' }}</p><p class="mt-2 text-xs text-zinc-500">{{ implode(' · ', array_filter([$selectedStudent['grade'] ?? null, $selectedStudent['section'] ?? null, $selectedStudent['year'] ?? null])) }}</p></div></div>
            <div class="overflow-hidden rounded-xl border border-zinc-200"><table class="sale-workspace-table w-full text-left text-xs"><thead><tr><th>Cant.</th><th>Documento / observación</th></tr></thead><tbody class="divide-y divide-zinc-200">
                @foreach ($selectedLines as $line)
                    <tr><td class="align-top tabular-nums">{{ $line->quantity }}</td><td><p class="text-sm font-medium">{{ $line->product_name }}</p>@if ($line->observation)<p class="mt-1 whitespace-pre-line break-words text-zinc-500">{{ $line->observation }}</p>@endif</td></tr>
                @endforeach
            </tbody></table></div>
            @if ($selected->observation)<div class="rounded-xl border border-brand-yellow/40 bg-brand-yellow/10 p-4"><p class="text-sm font-semibold">Observaciones de la solicitud</p><p class="mt-2 whitespace-pre-line break-words text-sm">{{ $selected->observation }}</p></div>@endif
            @if ($selected->numero_control)<div class="rounded-xl border border-zinc-200 p-4"><p class="sale-label">DTE generado</p><p class="mt-2 break-all font-mono text-xs">{{ $selected->numero_control }}</p><p class="mt-2 text-xs text-zinc-500">{{ $selected->invalidated_at ? 'ANULADO' : ($selected->transmision_estado ?: 'Pendiente de transmisión') }}</p></div>@endif
            @if ($selected->cancel_reason)<p class="text-sm">Motivo de cancelación: {{ $selected->cancel_reason }}</p>@endif
            <div class="flex flex-wrap justify-end gap-3 border-t border-zinc-200 pt-4">
                <flux:modal.close><flux:button size="sm">Volver</flux:button></flux:modal.close>
                @if ($selected->estado === 'PENDIENTE' && ((int) $selected->user_id === (int) auth()->id() || auth()->user()->hasRole('admin')))
                    @can('registro.solicitudes.cancelar')<flux:button size="sm" variant="ghost" wire:click="askCancel({{ $selected->id }})">Cancelar solicitud</flux:button>@endcan
                    @can('registro.solicitudes.editar')<flux:button size="sm" variant="primary" icon="pencil-square" wire:click="edit({{ $selected->id }})">Editar solicitud</flux:button>@endcan
                @endif
                @if ($selected->venta_dte_id)
                    @can('registro.solicitudes.descargar')
                        <flux:button size="sm" variant="primary" icon="document-arrow-down" :href="route('registro.solicitudes.vale', $selected->id)" target="_blank">Vale A4</flux:button>
                    @endcan
                @endif
            </div>
        </div>
    @endif
</flux:modal>

<flux:modal name="registry-cancel" data-theme="light" class="w-full max-w-lg"><form wire:submit="cancel" class="space-y-5"><flux:heading size="lg">Cancelar solicitud</flux:heading><p class="text-sm text-zinc-500">Solo se cancelará si todavía no ha sido cobrada.</p><flux:textarea label="Motivo" wire:model="cancelReason" rows="3" maxlength="1000" required /><div class="flex justify-end gap-3"><flux:modal.close><flux:button type="button">Volver</flux:button></flux:modal.close><flux:button type="submit" variant="danger" wire:loading.attr="disabled">Cancelar solicitud</flux:button></div></form></flux:modal>
