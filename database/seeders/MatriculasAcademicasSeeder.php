<?php

namespace Database\Seeders;

use App\Models\Contaduria\Cuenta;
use App\Models\Contaduria\Producto;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MatriculasAcademicasSeeder extends ServiciosAcademicosSeeder
{
    protected const string CONCEPT = 'matricula';

    protected const string PREFIX = 'MAT';

    public function run(): void
    {
        DB::transaction(function (): void {
            $catalog = ProductosColegiaturaSeeder::catalog();
            $accounts = Cuenta::query()->whereIn('cuenta', array_column($catalog, 1))->pluck('cuenta')->map(fn ($account): string => (string) $account)->all();
            $missing = array_diff(array_column($catalog, 1), $accounts);
            if ($missing !== []) {
                throw new RuntimeException('No se configuraron matrículas. Faltan cuentas contables: '.implode(', ', $missing).'.');
            }
            foreach ($catalog as $code => [$label, $account]) {
                $code = str_replace('COL-', 'MAT-', $code);
                $matches = Producto::query()->where('codigo', $code)->lockForUpdate()->get();
                if ($matches->count() > 1) {
                    throw new RuntimeException('El código '.$code.' está duplicado; no se configuraron matrículas.');
                }
                $product = $matches->first();
                if ($product !== null) {
                    if ($product->getAttribute('grupo') !== 'COLEGIATURA' || $product->getAttribute('tipo_prod') !== 'S'
                        || $product->getAttribute('tipo_prec') !== 'F' || $product->getAttribute('iva2') !== 'E'
                        || (string) $product->getAttribute('c_ing') !== $account) {
                        throw new RuntimeException('Revisa el producto '.$code.': debe ser un servicio exento, de precio fijo y cuenta '.$account.'.');
                    }

                    continue;
                }
                Producto::query()->create(['codigo' => $code, 'descrip' => 'Matrícula '.$label, 'abreviado' => $label,
                    'grupo' => 'COLEGIATURA', 'tipo_prod' => 'S', 'tipo_prec' => 'F', 'unidad' => '99',
                    'p_venta' => 0, 'iva2' => 'E', 'c_ing' => $account]);
            }
            parent::run();
        });
    }
}
