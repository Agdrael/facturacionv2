<div class="space-y-3 border-t border-zinc-200 pt-4">
    <p x-show="requisitionDetailLoading" class="text-xs text-zinc-500" role="status">Cargando datos internos…</p>
    <p class="text-sm font-semibold" x-text="requisitionDetail?.folio"></p>
    <template x-for="line in requisitionDetail?.lines || []" :key="line.id">
        <div class="rounded-xl border border-zinc-200 bg-zinc-50 p-3 text-xs leading-5">
            <p class="font-semibold" x-text="line.quantity + ' × ' + line.product_name"></p>
            <p x-text="'Departamento: ' + line.department_name"></p>
            <p x-text="'Solicita: ' + line.requester_name + ' · ' + (line.requester_code || line.requester_id)"></p>
            <p x-text="'Autoriza: ' + line.authorizer_name + ' · ' + (line.authorizer_code || line.authorizer_id)"></p>
            <p x-show="line.observation" class="mt-2 whitespace-pre-line text-zinc-500" x-text="line.observation"></p>
        </div>
    </template>
    <p x-show="requisitionDetail?.observation" class="whitespace-pre-line text-sm" x-text="requisitionDetail?.observation"></p>
</div>
