<?php

namespace App\Http\Controllers\Contaduria;

use App\Http\Controllers\Controller;
use App\Http\Requests\Contaduria\StorePackageRequest;
use App\Http\Resources\Contaduria\PackageProductResource;
use App\Models\User;
use App\Services\Contaduria\PackageService;
use App\Services\Libreria\SaleProductCatalogService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PackageController extends Controller
{
    public function index(Request $request, PackageService $packages): View
    {
        $input = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $search = trim($input['q'] ?? '');

        return view('contaduria.paquetes', ['records' => $packages->records($search, (int) ($input['page'] ?? 1))->withQueryString(), 'search' => $search]);
    }

    public function create(Request $request, SaleProductCatalogService $catalog): View
    {
        $old = collect((array) $request->old('items', []))->take(200)->filter(fn ($item): bool => is_array($item));
        $ids = $old->map(fn (array $item): int => (int) ($item['productId'] ?? 0))->all();
        $products = $catalog->query()->whereIn('id_producto', $ids)->get()->keyBy('id_producto');
        $items = $old->map(function (array $item) use ($products, $request): array {
            $id = (int) ($item['productId'] ?? 0);
            $product = $products->get($id);
            $data = $product === null ? ['productId' => $id, 'code' => '', 'name' => 'Producto no disponible', 'netPrice' => '0', 'canSelect' => false] : PackageProductResource::make($product)->resolve($request);

            return [...$data, 'quantity' => is_scalar($item['quantity'] ?? null) ? (string) $item['quantity'] : ''];
        })->values()->all();

        return view('contaduria.paquete-formulario', ['options' => ['productSearchUrl' => route('contaduria.paquetes.productos'), 'items' => $items]]);
    }

    public function products(Request $request, PackageService $packages): AnonymousResourceCollection
    {
        $input = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1']]);

        return PackageProductResource::collection($packages->products(trim($input['q'] ?? ''), (int) ($input['page'] ?? 1))->setPageName('page'));
    }

    public function store(StorePackageRequest $request, PackageService $packages): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $packages->create($request->packageData(), $user);

        return to_route('contaduria.paquetes.index')->with('status', 'Paquete creado correctamente. Ya está disponible para seleccionarlo en ventas.');
    }
}
