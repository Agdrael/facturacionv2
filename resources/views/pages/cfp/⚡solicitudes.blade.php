<?php

use App\Services\Libreria\CfpRequestService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    #[Locked] public ?int $editingId = null;
    #[Locked] public ?int $viewingId = null;
    #[Locked] public ?int $cancelId = null;
    #[Locked] public int $version = 1;
    #[Locked] public int $cancelVersion = 1;
    #[Locked] public string $requestKey = '';
    public array $person = ['id' => null, 'name' => '', 'documentType' => null, 'document' => null, 'email' => null, 'phone' => null, 'address' => null, 'department' => null, 'district' => null, 'municipality' => null, 'nrc' => null, 'activity' => null];
    public array $lines = [];
    public string $discount = '0';
    public string $observation = '';
    public string $clientSearch = '';
    public string $productSearch = '';
    public string $historySearch = '';
    public string $status = '';
    public string $cancelReason = '';
    public string $notice = '';
    public string $noticeKind = 'info';

    public function boot(): void { Gate::authorize('cfp.solicitudes.ver'); }
    public function mount(): void { $this->requestKey = (string) Str::uuid(); }
    public function updatedHistorySearch(): void { $this->resetPage(); }
    public function updatedStatus(): void { $this->resetPage(); }

    public function selectClient(int $id, CfpRequestService $requests): void
    {
        $this->authorizeCompose();
        $this->person = $requests->clientData(\App\Models\Libreria\Cliente::query()->findOrFail($id));
        $this->dispatch('cfp-client-selected');
    }

    public function manualPerson(): void
    {
        $this->authorizeCompose();
        $this->person['id'] = null;
    }

    public function addProduct(int $id, CfpRequestService $requests): void
    {
        $this->authorizeCompose();
        $product = $requests->product($id);
        if ($product['error']) { $this->showNotice($product['error'], 'error'); return; }
        $this->lines[] = ['key' => (string) Str::uuid(), 'productId' => $id, 'name' => $product['name'], 'price' => $product['price'], 'quantity' => 1, 'observation' => '', 'allowsDiscount' => $product['allowsDiscount']];
        $this->productSearch = '';
    }

    public function removeLine(int $index): void { $this->authorizeCompose(); unset($this->lines[$index]); $this->lines = array_values($this->lines); }

    public function save(CfpRequestService $requests): void
    {
        try {
            $id = $requests->save(auth()->user(), ['requestKey' => $this->requestKey, 'version' => $this->version, 'person' => $this->person, 'discount' => $this->discount, 'observation' => $this->observation,
                'lines' => array_map(fn (array $line): array => array_intersect_key($line, array_flip(['productId', 'quantity', 'price', 'observation'])), $this->lines)], $this->editingId);
            $this->newRequest();
            $this->dispatch('cfp-saved');
            $this->showNotice('Solicitud CFP-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT).' guardada. Librería ya puede consultarla.');
        } catch (ValidationException $error) { $this->showErrors($error); }
    }

    public function edit(int $id, CfpRequestService $requests): void
    {
        Gate::authorize('cfp.solicitudes.editar');
        $row = $requests->find(auth()->user(), $id);
        abort_unless((int) $row->user_id === (int) auth()->id() || auth()->user()->hasRole('admin'), 404);
        if ($row->estado !== 'PENDIENTE') { $this->showNotice('La solicitud ya fue cobrada o cancelada.', 'error'); return; }
        $this->editingId = $id; $this->version = (int) $row->version; $this->requestKey = $row->request_key;
        $this->person = array_intersect_key(json_decode($row->person_data, true), $this->person);
        $this->discount = (string) $row->discount;
        $this->observation = (string) $row->observation;
        $this->lines = array_map(fn ($line): array => ['key' => (string) Str::uuid(), 'productId' => (int) $line->producto_id, 'name' => $line->product_name,
            'price' => (string) $line->gross_price, 'allowsDiscount' => (bool) $line->allows_discount, 'quantity' => $line->quantity, 'observation' => $line->observation], $requests->details($id));
        $this->resetValidation();
        $this->dispatch('cfp-editing');
    }

    public function viewRequest(int $id, CfpRequestService $requests): void
    {
        $requests->find(auth()->user(), $id); $this->viewingId = $id; $this->dispatch('cfp-detail');
    }

    public function askCancel(int $id, CfpRequestService $requests): void
    {
        Gate::authorize('cfp.solicitudes.cancelar');
        $row = $requests->find(auth()->user(), $id);
        abort_unless((int) $row->user_id === (int) auth()->id() || auth()->user()->hasRole('admin'), 404);
        $this->cancelId = $id; $this->cancelVersion = (int) $row->version; $this->cancelReason = ''; $this->dispatch('cfp-cancel');
    }

    public function cancel(CfpRequestService $requests): void
    {
        if ($this->cancelId === null) { return; }
        try {
            $requests->cancel(auth()->user(), $this->cancelId, $this->cancelVersion, $this->cancelReason);
            if ($this->editingId === $this->cancelId) { $this->newRequest(); }
            $this->cancelId = null; $this->dispatch('cfp-cancelled'); $this->showNotice('Solicitud cancelada. Se conservó su historial.');
        } catch (ValidationException $error) { $this->showErrors($error); }
    }

    public function newRequest(): void
    {
        $this->reset(['editingId', 'version', 'lines', 'person', 'productSearch', 'clientSearch', 'observation', 'discount']);
        $this->requestKey = (string) Str::uuid(); $this->resetValidation();
    }

    private function authorizeCompose(): void
    {
        Gate::authorize($this->editingId === null ? 'cfp.solicitudes.crear' : 'cfp.solicitudes.editar');
    }
    private function showNotice(string $message, string $kind = 'success'): void { $this->notice = $message; $this->noticeKind = $kind; $this->dispatch('cfp-notice'); }
    private function showErrors(ValidationException $error): void
    {
        foreach ($error->errors() as $key => $messages) { $this->addError($key, $messages[0]); }
        $this->showNotice(collect($error->errors())->flatten()->implode(' '), 'error');
    }

    public function askSave(): void
    {
        $this->authorizeCompose();
        $this->dispatch('cfp-confirm');
    }

    /** @return array<string, string>|null */
    private function previewTotals(CfpRequestService $requests): ?array
    {
        $data = ['discount' => $this->discount, 'lines' => $this->lines];
        if (\Illuminate\Support\Facades\Validator::make($data, [
            'discount' => 'required|numeric|between:0,100|decimal:0,2',
            'lines' => 'array|max:100',
            'lines.*.productId' => 'required|integer|min:1',
            'lines.*.price' => 'required|numeric|between:0,99999.99|decimal:0,2',
            'lines.*.quantity' => 'required|integer|between:1,99999',
        ])->fails()) { return null; }
        $ids = array_column($this->lines, 'productId');
        $products = \App\Models\Contaduria\Producto::query()->whereIn('id_producto', $ids)->get()->keyBy('id_producto');
        $lines = array_map(fn (array $line): array => [...$line, 'allowsDiscount' => (bool) $products->get($line['productId'])?->getAttribute('descuento'), 'tax' => $products->get($line['productId'])?->getAttribute('iva2')], $this->lines);
        return $requests->totals($lines, $this->discount);
    }

    public function render(CfpRequestService $requests): \Illuminate\Contracts\View\View
    {
        $canCompose = auth()->user()->can('cfp.solicitudes.crear') || auth()->user()->can('cfp.solicitudes.editar');
        return $this->view(['requests' => $requests->history(auth()->user(), mb_substr($this->historySearch, 0, 100), $this->status, $this->getPage()),
            'products' => $canCompose ? $requests->products(mb_substr($this->productSearch, 0, 100)) : [],
            'clients' => $canCompose ? $requests->clients(mb_substr($this->clientSearch, 0, 100)) : [],
            'totals' => $this->previewTotals($requests),
            'selected' => $this->viewingId === null ? null : $requests->find(auth()->user(), $this->viewingId),
            'selectedLines' => $this->viewingId === null ? [] : $requests->details($this->viewingId),
        ])->title('Solicitudes de CFP');
    }
}; ?>


<section x-data
    x-on:cfp-notice.window="$flux.modal('cfp-notice').show()"
    x-on:cfp-detail.window="$flux.modal('cfp-detail').show()"
    x-on:cfp-cancel.window="$flux.modal('cfp-cancel').show()"
    x-on:cfp-cancelled.window="$flux.modal('cfp-cancel').close()"
    x-on:cfp-client-selected.window="$flux.modal('cfp-clients').close()"
    x-on:cfp-confirm.window="$flux.modal('cfp-confirm').show()"
    x-on:cfp-saved.window="$flux.modal('cfp-confirm').close()"
    x-on:cfp-editing.window="$flux.modal('cfp-history').close(); $flux.modal('cfp-detail').close()">
    <div class="sales-workspace">
        <header class="flex shrink-0 flex-wrap items-center justify-between gap-3">
            <div>
                <p class="mb-1.5 text-xs text-zinc-500 dark:text-zinc-400">CFP <span class="mx-1.5">/</span> Solicitudes</p>
                <div class="flex flex-wrap items-center gap-3"><h1 class="text-2xl font-semibold tracking-tight">{{ $editingId ? 'Editar solicitud' : 'Nueva solicitud' }}</h1>@if ($editingId)<span class="rounded-md border border-brand-yellow/25 bg-brand-yellow/10 px-2 py-1 font-mono text-xs">CFP-{{ str_pad((string) $editingId, 6, '0', STR_PAD_LEFT) }}</span>@endif</div>
            </div>
            <div class="flex items-center gap-2">
                <flux:button size="sm" variant="ghost" icon="clock" wire:click="$refresh" x-on:click="$flux.modal('cfp-history').show()">Historial</flux:button>
                @can('cfp.solicitudes.crear')
                    <flux:button size="sm" icon="plus" wire:click="newRequest">Nueva solicitud</flux:button>
                @endcan
            </div>
        </header>
        @canany(['cfp.solicitudes.crear', 'cfp.solicitudes.editar'])
            @include('cfp.partials.form')
        @else
            <div data-theme="light" class="sale-panel p-8 text-center"><p class="text-sm">Consulta las solicitudes y descarga los vales disponibles para tu cuenta.</p><flux:button class="mt-4" size="sm" wire:click="$refresh" x-on:click="$flux.modal('cfp-history').show()">Consultar historial</flux:button></div>
        @endcanany
    </div>
    @include('cfp.partials.modals')
</section>
