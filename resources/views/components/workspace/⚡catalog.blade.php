<?php

use App\Livewire\Concerns\InteractsWithWorkspace;
use App\Services\Contaduria\CatalogForm;
use App\Services\Contaduria\CatalogRegistry;
use App\Services\Contaduria\CatalogService;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Isolate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

new #[Isolate] class extends Component
{
    use InteractsWithWorkspace, WithoutUrlPagination, WithPagination;

    public string $search = '';

    #[Locked]
    public ?string $recordId = null;

    #[Locked]
    public ?string $deleteId = null;

    #[Locked]
    public string $deleteName = '';

    #[Locked]
    public array $references = [];

    public function mount(string $workspaceId, string $panelId, string $moduleSlug, CatalogRegistry $catalogs): void
    {
        $catalogs->get($moduleSlug);
        $this->mountPanel($workspaceId, $panelId, $moduleSlug);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function newRecord(CatalogRegistry $catalogs, CatalogForm $forms, CatalogService $service): bool
    {
        $this->authorizePanel('crear');
        $this->recordId = null;
        $this->form = $forms->values($catalogs->get($this->moduleSlug));
        $this->references = $service->options($catalogs->get($this->moduleSlug));
        $this->mode = 'form';
        $this->resetValidation();

        return true;
    }

    public function editRecord(string $id, CatalogRegistry $catalogs, CatalogForm $forms, CatalogService $service): bool
    {
        $this->authorizePanel('editar');
        $definition = $catalogs->get($this->moduleSlug);
        $this->form = $forms->values($definition, $service->find($definition, $id));
        $this->recordId = $id;
        $this->references = $service->options($definition);
        $this->mode = 'form';
        $this->resetValidation();

        return true;
    }

    public function backToList(): bool
    {
        $this->authorizePanel();
        $this->form = [];
        $this->references = [];
        $this->recordId = null;
        $this->mode = 'list';
        $this->resetValidation();

        return true;
    }

    public function save(CatalogRegistry $catalogs, CatalogForm $forms, CatalogService $service): bool
    {
        $this->authorizePanel($this->recordId === null ? 'crear' : 'editar');
        $definition = $catalogs->get($this->moduleSlug);
        $this->resetValidation();
        try {
            $record = $this->recordId === null ? null : $service->find($definition, $this->recordId);
            $data = $forms->validate($definition, $this->form, $record);
            try {
                if ($this->recordId === null) {
                    $service->create($definition, $data);
                } else {
                    $service->update($definition, $this->recordId, $data);
                }
            } catch (QueryException $error) {
                CatalogForm::databaseError($error);
            }
            $this->backToList();
            $this->panelChanged('save');
            $this->panelNotice('Registro guardado correctamente.');

            return true;
        } catch (ValidationException $error) {
            return $this->panelErrors($error);
        }
    }

    public function askDelete(string $id, CatalogRegistry $catalogs, CatalogService $service): void
    {
        $this->authorizePanel('eliminar');
        $definition = $catalogs->get($this->moduleSlug);
        $record = $service->find($definition, $id);
        $this->deleteId = $id;
        $this->deleteName = (string) $record->getAttribute($definition->labelColumn);
        $this->dispatch('workspace-delete', workspaceId: $this->workspaceId, panelId: $this->panelId);
    }

    public function deleteRecord(CatalogRegistry $catalogs, CatalogService $service): bool
    {
        $this->authorizePanel('eliminar');
        abort_if($this->deleteId === null, 422);
        try {
            try {
                $service->delete($catalogs->get($this->moduleSlug), $this->deleteId);
            } catch (QueryException $error) {
                CatalogForm::databaseError($error);
            }
            $this->deleteId = null;
            $this->panelChanged('delete');
            $this->panelNotice('Registro eliminado correctamente.');

            return true;
        } catch (ValidationException $error) {
            return $this->panelErrors($error);
        }
    }

    public function refreshPanel(CatalogRegistry $catalogs, CatalogService $service): void
    {
        $this->authorizePanel();
        if ($this->mode === 'form') {
            $this->references = $service->options($catalogs->get($this->moduleSlug));
        }
    }

    public function refreshRelated(string $catalog, CatalogRegistry $catalogs, CatalogService $service): void
    {
        $this->authorizePanel();
        $sources = match ($catalog) {
            'cuentas' => ['accounts'], 'proveedores' => ['supplierAccounts'], default => []
        };
        if ($this->mode === 'form' && $sources !== []) {
            $this->references = array_replace($this->references, $service->options($catalogs->get($this->moduleSlug), $sources));
        }
    }

    public function render(CatalogRegistry $catalogs, CatalogService $service): \Illuminate\Contracts\View\View
    {
        if ($this->denied) {
            return view('workspace.denied');
        }
        $this->authorizePanel();
        $definition = $catalogs->get($this->moduleSlug);
        $location = [];
        $locationFields = [];
        foreach ($definition->fields as $column => $field) {
            if (in_array($field['lookup'] ?? '', ['departments', 'districts', 'municipalities'], true)) {
                $location[$field['lookup']] = $this->form[$column] ?? '';
                $locationFields[$field['lookup']] = 'form.'.$column;
            }
        }

        return $this->view(['catalog' => $definition, 'location' => $location, 'locationFields' => $locationFields,
            'records' => $this->mode === 'list' ? $service->records($definition, mb_substr($this->search, 0, 100), $this->getPage()) : null]);
    }
};
?>

@include('workspace.catalog')
