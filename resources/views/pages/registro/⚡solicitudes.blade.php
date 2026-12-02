<?php

use App\Services\Libreria\RegistrationRequestService;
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
    public array $student = ['mode' => 'manual', 'id' => null, 'name' => '', 'code' => null, 'year' => null, 'grade' => null, 'section' => null];
    public array $lines = [];
    public string $observation = '';
    public string $studentSearch = '';
    public int $lookupYear = 2026;
    public string $productSearch = '';
    public string $historySearch = '';
    public string $status = '';
    public string $cancelReason = '';
    public string $notice = '';
    public string $noticeKind = 'info';

    public function boot(): void { Gate::authorize('registro.solicitudes.ver'); }
    public function mount(): void { $this->requestKey = (string) Str::uuid(); $this->lookupYear = now('America/El_Salvador')->year; }
    public function updatedHistorySearch(): void { $this->resetPage(); }
    public function updatedStatus(): void { $this->resetPage(); }

    public function selectStudent(string $id, RegistrationRequestService $requests): void
    {
        $this->authorizeCompose();
        $this->validate(['lookupYear' => 'required|integer|between:1900,2200', 'studentSearch' => 'string|max:100']);
        $students = $requests->students($id, $this->lookupYear);
        abort_unless(count($students) === 1, 404);
        $this->student = $students[0];
        $this->studentSearch = '';
        $this->dispatch('registry-student-selected');
    }

    public function manualStudent(): void { $this->authorizeCompose(); $this->student['mode'] = 'manual'; $this->studentSearch = ''; }

    public function addProduct(int $id, RegistrationRequestService $requests): void
    {
        $this->authorizeCompose();
        $product = collect($requests->products((string) $id))->firstWhere('id', $id);
        if ($product === null) {
            $product = collect($requests->products($this->productSearch))->firstWhere('id', $id);
        }
        abort_if($product === null, 404);
        if ($product['error']) { $this->showNotice($product['error'], 'error'); return; }
        $this->lines[] = ['key' => (string) Str::uuid(), 'productId' => $id, 'name' => $product['name'], 'price' => $product['price'], 'quantity' => 1, 'observation' => ''];
        $this->productSearch = '';
    }

    public function removeLine(int $index): void { $this->authorizeCompose(); unset($this->lines[$index]); $this->lines = array_values($this->lines); }

    public function save(RegistrationRequestService $requests): void
    {
        try {
            $id = $requests->save(auth()->user(), ['requestKey' => $this->requestKey, 'version' => $this->version, 'student' => $this->student, 'observation' => $this->observation,
                'lines' => array_map(fn (array $line): array => array_intersect_key($line, array_flip(['productId', 'quantity', 'observation'])), $this->lines)], $this->editingId);
            $this->newRequest();
            $this->showNotice('Solicitud REG-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT).' guardada. Librería ya puede consultarla.');
        } catch (ValidationException $error) { $this->showErrors($error); }
    }

    public function edit(int $id, RegistrationRequestService $requests): void
    {
        Gate::authorize('registro.solicitudes.editar');
        $row = $requests->find(auth()->user(), $id);
        abort_unless((int) $row->user_id === (int) auth()->id() || auth()->user()->hasRole('admin'), 404);
        if ($row->estado !== 'PENDIENTE') { $this->showNotice('La solicitud ya fue cobrada o cancelada.', 'error'); return; }
        $this->editingId = $id; $this->version = (int) $row->version; $this->requestKey = $row->request_key;
        $this->student = json_decode($row->student_data, true);
        $this->observation = (string) $row->observation;
        $this->lines = array_map(fn ($line): array => ['key' => (string) Str::uuid(), 'productId' => (int) $line->producto_id, 'name' => $line->product_name,
            'price' => $requests->gross((string) $line->net_price, $line->tax_type), 'quantity' => $line->quantity, 'observation' => $line->observation], $requests->details($id));
        $this->resetValidation();
        $this->dispatch('registry-editing');
    }

    public function viewRequest(int $id, RegistrationRequestService $requests): void
    {
        $requests->find(auth()->user(), $id); $this->viewingId = $id; $this->dispatch('registry-detail');
    }

    public function askCancel(int $id, RegistrationRequestService $requests): void
    {
        Gate::authorize('registro.solicitudes.cancelar');
        $row = $requests->find(auth()->user(), $id);
        abort_unless((int) $row->user_id === (int) auth()->id() || auth()->user()->hasRole('admin'), 404);
        $this->cancelId = $id; $this->cancelVersion = (int) $row->version; $this->cancelReason = ''; $this->dispatch('registry-cancel');
    }

    public function cancel(RegistrationRequestService $requests): void
    {
        if ($this->cancelId === null) { return; }
        try {
            $requests->cancel(auth()->user(), $this->cancelId, $this->cancelVersion, $this->cancelReason);
            if ($this->editingId === $this->cancelId) { $this->newRequest(); }
            $this->cancelId = null; $this->dispatch('registry-cancelled'); $this->showNotice('Solicitud cancelada. Se conservó su historial.');
        } catch (ValidationException $error) { $this->showErrors($error); }
    }

    public function newRequest(): void
    {
        $this->reset(['editingId', 'version', 'lines', 'student', 'productSearch', 'studentSearch', 'observation']);
        $this->requestKey = (string) Str::uuid(); $this->resetValidation();
    }

    private function authorizeCompose(): void
    {
        Gate::authorize($this->editingId === null ? 'registro.solicitudes.crear' : 'registro.solicitudes.editar');
    }
    private function showNotice(string $message, string $kind = 'success'): void { $this->notice = $message; $this->noticeKind = $kind; $this->dispatch('registry-notice'); }
    private function showErrors(ValidationException $error): void
    {
        foreach ($error->errors() as $key => $messages) { $this->addError($key, $messages[0]); }
        $this->showNotice(collect($error->errors())->flatten()->implode(' '), 'error');
    }

    public function render(RegistrationRequestService $requests): \Illuminate\Contracts\View\View
    {
        $canCompose = auth()->user()->can('registro.solicitudes.crear') || auth()->user()->can('registro.solicitudes.editar');
        return $this->view(['requests' => $requests->history(auth()->user(), mb_substr($this->historySearch, 0, 100), $this->status, $this->getPage()),
            'products' => $canCompose ? $requests->products(mb_substr($this->productSearch, 0, 100)) : [],
            'students' => $canCompose && trim($this->studentSearch) !== '' && $this->lookupYear >= 1900 && $this->lookupYear <= 2200 ? $requests->students(mb_substr($this->studentSearch, 0, 100), $this->lookupYear) : [],
            'selected' => $this->viewingId === null ? null : $requests->find(auth()->user(), $this->viewingId),
            'selectedLines' => $this->viewingId === null ? [] : $requests->details($this->viewingId),
        ])->title('Solicitudes de Registro');
    }
}; ?>


<section x-data
    x-on:registry-notice.window="$flux.modal('registry-notice').show()"
    x-on:registry-detail.window="$flux.modal('registry-detail').show()"
    x-on:registry-cancel.window="$flux.modal('registry-cancel').show()"
    x-on:registry-cancelled.window="$flux.modal('registry-cancel').close()"
    x-on:registry-student-selected.window="$flux.modal('registry-students').close()"
    x-on:registry-editing.window="$flux.modal('registry-history').close(); $flux.modal('registry-detail').close()">
    <div class="sales-workspace">
        <header class="flex shrink-0 flex-wrap items-center justify-between gap-3">
            <div>
                <p class="mb-1.5 text-xs text-zinc-500 dark:text-zinc-400">Registro académico <span class="mx-1.5">/</span> Solicitudes</p>
                <div class="flex flex-wrap items-center gap-3"><h1 class="text-2xl font-semibold tracking-tight">{{ $editingId ? 'Editar solicitud' : 'Nueva solicitud' }}</h1>@if ($editingId)<span class="rounded-md border border-brand-yellow/25 bg-brand-yellow/10 px-2 py-1 font-mono text-xs">REG-{{ str_pad((string) $editingId, 6, '0', STR_PAD_LEFT) }}</span>@endif</div>
            </div>
            <div class="flex items-center gap-2">
                <flux:button size="sm" variant="ghost" icon="clock" wire:click="$refresh" x-on:click="$flux.modal('registry-history').show()">Historial</flux:button>
                @can('registro.solicitudes.crear')
                    <flux:button size="sm" icon="plus" wire:click="newRequest">Nueva solicitud</flux:button>
                @endcan
            </div>
        </header>
        @canany(['registro.solicitudes.crear', 'registro.solicitudes.editar'])
            @include('registro.partials.form')
        @else
            <div data-theme="light" class="sale-panel p-8 text-center"><p class="text-sm">Consulta las solicitudes y descarga los vales disponibles para tu cuenta.</p><flux:button class="mt-4" size="sm" wire:click="$refresh" x-on:click="$flux.modal('registry-history').show()">Consultar historial</flux:button></div>
        @endcanany
    </div>
    @include('registro.partials.modals')
</section>
