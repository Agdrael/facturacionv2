<?php

use App\Http\Resources\Contaduria\PackageProductResource;
use App\Livewire\Concerns\InteractsWithWorkspace;
use App\Services\Contaduria\PackageForm;
use App\Services\Contaduria\PackageService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Validator;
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

    public string $productSearch = '';

    #[Locked]
    public bool $choosingProducts = false;

    #[Locked]
    public array $selected = [];

    public function mount(string $workspaceId, string $panelId, string $moduleSlug): void
    {
        abort_unless($moduleSlug === 'paquetes', 403);
        $this->mountPanel($workspaceId, $panelId, $moduleSlug);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedProductSearch(): void
    {
        $this->resetPage('productsPage');
    }

    public function newRecord(): bool
    {
        $this->authorizePanel('crear');
        $this->mode = 'form';
        $this->form = ['code' => '', 'name' => '', 'items' => []];
        $this->selected = [];
        $this->resetValidation();

        return true;
    }

    public function backToList(): bool
    {
        $this->authorizePanel();
        $this->mode = 'list';
        $this->form = [];
        $this->selected = [];
        $this->choosingProducts = false;
        $this->resetValidation();

        return true;
    }

    public function openProducts(): void
    {
        $this->authorizePanel('crear');
        $this->choosingProducts = true;
        $this->productSearch = '';
        $this->resetPage('productsPage');
        $this->dispatch('workspace-products', workspaceId: $this->workspaceId, panelId: $this->panelId);
    }

    public function addProduct(int $id, PackageService $packages): bool
    {
        $this->authorizePanel('crear');
        abort_unless($this->mode === 'form', 422);
        $product = $packages->selectedProducts([$id])->first();
        abort_if($product === null, 404);
        $data = PackageProductResource::make($product)->resolve();
        if (! $data['canSelect']) {
            $this->panelNotice($data['configurationError'] ?? 'Revisa la configuración del producto.', 'error');

            return false;
        }
        if (in_array($id, array_column($this->form['items'], 'productId'), true)) {
            $this->panelNotice('Este producto ya está incluido. Puedes ajustar su cantidad.');

            return false;
        }
        if (count($this->form['items']) >= 200) {
            $this->panelNotice('El paquete admite hasta 200 productos.', 'error');

            return false;
        }
        $this->form['items'][] = ['productId' => $id, 'quantity' => '1'];
        $this->selected[$id] = $data;

        return true;
    }

    public function removeProduct(int $index): void
    {
        $this->authorizePanel('crear');
        unset($this->form['items'][$index]);
        $this->form['items'] = array_values($this->form['items']);
    }

    public function refreshPanel(PackageService $packages): void
    {
        $this->authorizePanel();
        if ($this->mode === 'form') {
            $ids = array_map('intval', array_column($this->form['items'] ?? [], 'productId'));
            $this->selected = $packages->selectedProducts($ids)->mapWithKeys(fn ($product): array => [(int) $product->getKey() => PackageProductResource::make($product)->resolve()])->all();
        }
    }

    public function refreshRelated(string $catalog, PackageService $packages): void
    {
        $this->authorizePanel();
        if (in_array($catalog, ['productos', 'cuentas'], true)) {
            $this->refreshPanel($packages);
        }
    }

    public function save(PackageService $packages): bool
    {
        $this->authorizePanel('crear');
        $this->resetValidation();
        $data = $this->form;
        foreach (['code', 'name'] as $key) {
            if (is_string($data[$key] ?? null)) {
                $data[$key] = trim($data[$key]);
            }
        }
        try {
            $validated = Validator::make($data, PackageForm::rules(), PackageForm::messages(), PackageForm::attributes())->validate();
            $packages->create($validated, auth()->user());
            $this->backToList();
            $this->panelChanged('create');
            $this->panelNotice('Paquete creado correctamente.');

            return true;
        } catch (ValidationException $error) {
            return $this->panelErrors($error);
        }
    }

    public function render(PackageService $packages): \Illuminate\Contracts\View\View
    {
        if ($this->denied) {
            return view('workspace.denied');
        }
        $this->authorizePanel();
        $total = BigDecimal::of(0);
        foreach ($this->form['items'] ?? [] as $item) {
            if (! preg_match('/^\d{1,6}(\.\d{1,2})?$/D', (string) ($item['quantity'] ?? '')) || ! ($this->selected[$item['productId'] ?? 0]['canSelect'] ?? false)) {
                $total = null;
                break;
            }
            $total = $total->plus(BigDecimal::of($this->selected[$item['productId']]['netPrice'])->multipliedBy($item['quantity']));
        }

        return $this->view([
            'records' => $this->mode === 'list' ? $packages->records(mb_substr($this->search, 0, 100), $this->getPage()) : null,
            'products' => $this->choosingProducts ? $packages->products(mb_substr($this->productSearch, 0, 100), $this->getPage('productsPage')) : null,
            'total' => $total === null ? null : (string) $total->toScale(6, RoundingMode::HalfUp),
        ]);
    }
};
?>
@include('workspace.packages')
