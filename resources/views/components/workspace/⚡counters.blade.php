<?php

use App\Livewire\Concerns\InteractsWithWorkspace;
use App\Services\Contaduria\DteCounterForm;
use App\Services\Dte\DteCounterService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Isolate;
use Livewire\Attributes\Locked;
use Livewire\Component;

new #[Isolate] class extends Component
{
    use InteractsWithWorkspace;

    #[Locked]
    public ?string $counterType = null;

    public function mount(string $workspaceId, string $panelId, string $moduleSlug): void
    {
        abort_unless($moduleSlug === 'contadores', 403);
        $this->mountPanel($workspaceId, $panelId, $moduleSlug);
    }

    public function editCounter(string $type, DteCounterService $counters): bool
    {
        $this->authorizePanel('editar');
        abort_unless(in_array($type, ['01', '03'], true), 422);
        $this->counterType = $type;
        $current = $counters->current($type);
        $this->form = ['environment' => config('services.factec.environment'), 'expected' => $current, 'next' => (string) $current, 'confirmed' => false];
        $this->mode = 'form';
        $this->resetValidation();

        return true;
    }

    public function backToList(): bool
    {
        $this->authorizePanel();
        $this->mode = 'list';
        $this->form = [];
        $this->counterType = null;
        $this->resetValidation();

        return true;
    }

    public function refreshPanel(): void
    {
        $this->authorizePanel();
    }

    public function refreshRelated(string $catalog): void
    {
        $this->authorizePanel();
    }

    public function save(DteCounterService $counters): bool
    {
        $this->authorizePanel('editar');
        abort_unless($this->mode === 'form' && $this->counterType !== null, 422);
        $this->resetValidation();
        try {
            $data = Validator::make(DteCounterForm::normalize($this->form), DteCounterForm::rules(), DteCounterForm::messages())->validate();
            DteCounterForm::apply($counters, auth()->user(), $this->counterType, $data);
            $this->backToList();
            $this->panelChanged('update');
            $this->panelNotice('Contador actualizado. El siguiente correlativo será '.str_pad((string) $data['next'], 15, '0', STR_PAD_LEFT).'.');

            return true;
        } catch (ValidationException $error) {
            return $this->panelErrors($error);
        }
    }

    public function render(DteCounterService $counters): \Illuminate\Contracts\View\View
    {
        if ($this->denied) {
            return view('workspace.denied');
        }
        $this->authorizePanel();

        return $this->view(['counters' => $counters->all(), 'environment' => config('services.factec.environment')]);
    }
};
?>
@include('workspace.counters')

