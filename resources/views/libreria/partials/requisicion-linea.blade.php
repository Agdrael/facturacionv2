<div class="mt-2 max-w-md rounded-xl border px-3 py-2.5 text-xs" :class="internalComplete(item) ? 'border-zinc-200 bg-zinc-50' : 'border-amber-200 bg-amber-50'">
    <div class="flex items-center justify-between gap-3">
        <span class="flex items-center gap-1.5 text-[10px] font-semibold tracking-wide text-zinc-500"><flux:icon.identification class="size-3.5" />DATOS INTERNOS</span>
        <button type="button" class="shrink-0 rounded-md px-2 py-1 text-[11px] font-semibold transition-colors hover:bg-brand-yellow/20 focus-visible:outline-2 focus-visible:outline-brand-yellow" x-on:click="editInternal(item)" :aria-label="'Editar datos internos de ' + item.name" x-text="internalComplete(item) ? 'Editar' : 'Completar'"></button>
    </div>
    <dl x-show="internalComplete(item)" class="mt-2 grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1 text-[11px] leading-4">
        <dt class="text-zinc-500">Departamento</dt><dd class="truncate font-medium" x-text="item.internal?.department?.name" :title="item.internal?.department?.name"></dd>
        <dt class="text-zinc-500">Solicita</dt><dd class="truncate" x-text="item.internal?.requester?.name" :title="item.internal?.requester?.name"></dd>
        <dt class="text-zinc-500">Autoriza</dt><dd class="truncate" x-text="item.internal?.authorizer?.name" :title="item.internal?.authorizer?.name"></dd>
    </dl>
    <p x-show="!internalComplete(item)" class="mt-1 text-[11px] leading-5 text-amber-800">Faltan departamento y empleados responsables.</p>
    <p x-show="item.internal?.observation" class="mt-2 border-t border-zinc-200 pt-2 text-[11px] whitespace-pre-line text-zinc-500" x-text="item.internal?.observation"></p>
</div>
