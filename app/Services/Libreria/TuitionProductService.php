<?php

namespace App\Services\Libreria;

use App\Enum\OrigenVenta;
use App\Models\Contaduria\Cuenta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** @phpstan-type AcademicProduct array{id: int, code: string, name: string, origin: string, incomeAccount: string, priceType: string, taxType: string, unit: string} */
class TuitionProductService
{
    /** @var array<string, list<int>> */
    private const CONFIGURED_GRADE_IDS = [
        'PARV4' => [49, 71], 'PARV5' => [50, 72], 'PARV6' => [51, 73],
        'G1' => [2, 74], 'G2' => [3, 75], 'G3' => [4, 76], 'G4' => [5, 77], 'G5' => [6, 78],
        'G6' => [7, 79], 'G7' => [59, 80], 'G8' => [60, 81], 'G9' => [61, 82],
        'B1' => [22, 68], 'B2' => [23, 69], 'B3' => [24, 70],
    ];

    /** @return list<int> */
    public static function configuredGradeIds(string $code): array
    {
        return self::CONFIGURED_GRADE_IDS[$code] ?? [];
    }

    public static function normalize(string $value): string
    {
        return Str::lower(Str::ascii(Str::squish($value)));
    }

    /** @return array<string, array{product: ?AcademicProduct, error: ?string}> */
    public function forStudent(string $gradeCode, string $specialty, string $funding): array
    {
        $specialties = match (self::normalize($specialty)) {
            'comunicaciones', 'bachillerato general' => ['comunicaciones', 'bachillerato general'],
            'informatica', 'sistemas informaticos', 'desarrollo de software' => ['informatica', 'sistemas informaticos', 'desarrollo de software'],
            default => [self::normalize($specialty)],
        };
        $rows = DB::table('libreria.servicios_academicos as servicio')
            ->leftJoin('public.productos as producto', 'producto.id_producto', '=', 'servicio.producto_id')
            ->whereIn('servicio.grado_id', self::configuredGradeIds($gradeCode))->whereIn('servicio.especialidad', $specialties)
            ->where('servicio.financiamiento', $funding)
            ->get(['servicio.concepto', 'producto.id_producto', 'producto.codigo', 'producto.descrip', 'producto.grupo',
                'producto.tipo_prod', 'producto.tipo_prec', 'producto.iva2', 'producto.c_ing', 'producto.unidad']);
        $result = [];
        $admissionCode = config('libreria.academic_services.solicitud_nuevo_ingreso.product_code');
        if (filled($admissionCode)) {
            $rows = $rows->reject(fn ($row): bool => $row->concepto === 'servicio_14')->values();
            $admissionProducts = DB::table('public.productos')->where('codigo', $admissionCode)
                ->get(['id_producto', 'codigo', 'descrip', 'grupo', 'tipo_prod', 'tipo_prec', 'iva2', 'c_ing', 'unidad']);
            if ($admissionProducts->isEmpty()) {
                $result['servicio_14'] = ['product' => null, 'error' => 'No existe el producto configurado para solicitud de nuevo ingreso ('.$admissionCode.').'];
            }
            foreach ($admissionProducts as $product) {
                $product->concepto = 'servicio_14';
                $rows->push($product);
            }
        }
        $accounts = Cuenta::query()->whereIn('cuenta', $rows->pluck('c_ing')->filter()->all())->get(['cuenta'])
            ->map(fn (Cuenta $account): string => (string) $account->getAttribute('cuenta'))->all();
        foreach ($rows->groupBy('concepto') as $concept => $matches) {
            if ($matches->unique('id_producto')->count() !== 1) {
                $result[(string) $concept] = ['product' => null, 'error' => 'Existen productos distintos configurados para el mismo grado académico, especialidad y responsable. Revisa sus asignaciones antes de facturar.'];

                continue;
            }
            $row = $matches->first();
            $admission = $concept === 'servicio_14';
            $error = match (true) {
                $row->id_producto === null => 'El producto configurado ya no está disponible.',
                (! $admission && $row->grupo !== OrigenVenta::COLEGIATURA->value) || $row->tipo_prod !== 'S' => $admission
                    ? 'La solicitud de nuevo ingreso debe estar configurada como servicio.' : 'El producto configurado debe ser un servicio de colegiatura.',
                $row->tipo_prec !== 'F' || ! in_array($row->iva2, $admission ? ['A', 'E'] : ['E'], true) => $admission
                    ? 'La solicitud de nuevo ingreso debe tener precio fijo y un impuesto válido.' : 'El producto configurado debe ser exento y de precio fijo.',
                trim((string) $row->c_ing) === '' || ! in_array((string) $row->c_ing, $accounts, true) => 'El producto no tiene una cuenta de ingreso válida.',
                default => null,
            };
            $result[(string) $row->concepto] = [
                'error' => $error,
                'product' => $error === null ? [
                    'id' => (int) $row->id_producto, 'code' => (string) $row->codigo, 'name' => (string) $row->descrip,
                    'origin' => (string) ($row->grupo ?: OrigenVenta::COLEGIATURA->value), 'incomeAccount' => (string) $row->c_ing,
                    'priceType' => (string) $row->tipo_prec, 'taxType' => (string) $row->iva2, 'unit' => (string) $row->unidad,
                ] : null,
            ];
        }

        return $result;
    }
}
