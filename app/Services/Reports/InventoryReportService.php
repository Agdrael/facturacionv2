<?php

namespace App\Services\Reports;

use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class InventoryReportService
{
    /** @return array<string, mixed> */
    public function build(User $user, string $property): array
    {
        Gate::forUser($user)->authorize('contaduria.productos.ver');
        abort_unless(in_array($property, ['propio', 'consignado'], true), 422);

        $stock = DB::table('inv.inv_existencias')->select('producto_id')
            ->selectRaw('SUM(stock_actual) AS existencia')
            ->where('bodega_id', 1)->where('propiedad', strtoupper($property))
            ->groupBy('producto_id')->havingRaw('SUM(stock_actual) > 0');
        $products = DB::table('public.productos as p')->joinSub($stock, 'e', 'e.producto_id', '=', 'p.id_producto')
            ->orderBy('p.descrip')->orderBy('p.codigo')->orderBy('p.id_producto')
            ->get(['p.codigo', 'p.descrip as nombre', 'e.existencia', 'p.c_inv', 'p.c_ing', 'p.c_gas as c_cos',
                'p.p_costo as precio_costo', 'p.p_venta as precio_venta']);
        $rows = [];
        $quantity = BigDecimal::of(0);
        foreach ($products as $product) {
            $quantity = $quantity->plus((string) $product->existencia);
            $rows[] = [$product->codigo, $product->nombre, $this->decimal($product->existencia, 4),
                $product->c_inv, $product->c_ing, $product->c_cos,
                $this->decimal($product->precio_costo, 6), $this->decimal($product->precio_venta, 6)];
        }

        return ['kind' => 'inventario', 'title' => 'Inventario '.($property === 'propio' ? 'propio' : 'consignado').' y cuentas contables',
            'generatedAt' => now('America/El_Salvador')->format('Y-m-d H:i:s'), 'generatedBy' => $user->name,
            'inventory' => ['property' => $property, 'warehouse' => 1, 'quantity' => $this->decimal($quantity, 4),
                'table' => ['headers' => ['codigo', 'nombre', 'existencia', 'c_inv', 'c_ing', 'c_cos', 'precio_costo', 'precio_venta'],
                    'rows' => $rows, 'moneyColumns' => [7, 8]]]];
    }

    /** @param int<0, max> $scale */
    private function decimal(mixed $value, int $scale): ?string
    {
        return $value === null ? null : (string) BigDecimal::of((string) $value)->toScale($scale, RoundingMode::HalfUp);
    }
}
