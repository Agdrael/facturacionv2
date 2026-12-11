<?php

namespace App\Services\Contaduria;

use App\Models\User;
use App\Services\Libreria\StudentSearchService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

class KardexService
{
    public function __construct(private StudentSearchService $textSearch) {}

    /** @param array<string, mixed> $filters
     * @return array{movements: LengthAwarePaginator<int, stdClass>, summary: array<string, int>} */
    public function search(User $user, array $filters, int $page = 1): array
    {
        Gate::forUser($user)->authorize('contaduria.productos.ver');
        $data = Validator::make($filters, [
            'search' => ['nullable', 'string', 'max:150'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...(! empty($filters['from']) ? ['after_or_equal:from'] : [])],
            'warehouse' => ['nullable', 'integer', 'min:1'],
            'property' => ['nullable', Rule::in(['PROPIO', 'CONSIGNADO'])],
            'movement' => ['nullable', 'string', 'max:64'],
        ], ['after_or_equal' => 'La fecha final debe ser igual o posterior a la inicial.',
            'date_format' => 'Revisa las fechas del período.', ...CatalogForm::messages()],
            ['search' => 'búsqueda', 'from' => 'fecha inicial', 'to' => 'fecha final', 'warehouse' => 'bodega', 'property' => 'propiedad', 'movement' => 'movimiento'])->validate();

        try {
            $query = $this->query();
            foreach (['from' => '>=', 'to' => '<'] as $field => $operator) {
                if (! empty($data[$field])) {
                    $date = CarbonImmutable::parse($data[$field], 'America/El_Salvador')->startOfDay();
                    if ($field === 'to') {
                        $date = $date->addDay();
                    }
                    if (DB::connection()->getDriverName() === 'sqlite') {
                        $query->whereRaw('datetime(k.fecha_mov) '.$operator.' datetime(?)', [$date->toIso8601String()]);
                    } else {
                        $query->where('k.fecha_mov', $operator, $date->toIso8601String());
                    }
                }
            }
            if (! empty($data['warehouse'])) {
                $query->where('k.bodega_id', $data['warehouse']);
            }
            if (! empty($data['property'])) {
                $query->whereIn(DB::raw('CAST(k.propiedad AS TEXT)'), $data['property'] === 'CONSIGNADO' ? ['CONSIGNADO', 'CONSIGNA'] : ['PROPIO']);
            }
            if (! empty($data['movement'])) {
                $query->where('k.tipo_mov', $data['movement']);
            }
            foreach (preg_split('/\s+/u', trim($data['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $query->where(function (Builder $words) use ($word): void {
                    foreach (['p.codigo', 'p.descrip', 'p.c_inv', 'p.c_ing', 'p.c_gas', 'k.doc_numero'] as $column) {
                        $words->orWhere(fn (Builder $part) => $this->textSearch->whereTextContains($part, $column, $word));
                    }
                });
            }
            $counts = (clone $query)->selectRaw('COUNT(*) AS movements, COUNT(DISTINCT k.producto_id) AS products,
                COALESCE(SUM(CASE WHEN k.cantidad_entrada > 0 THEN 1 ELSE 0 END), 0) AS incoming,
                COALESCE(SUM(CASE WHEN k.cantidad_salida > 0 THEN 1 ELSE 0 END), 0) AS outgoing')->first();
            $total = (int) $counts->movements;
            $page = max(1, $page);
            $direction = trim($data['search'] ?? '') === '' ? 'desc' : 'asc';
            $rows = $this->select($query)->orderBy('k.fecha_mov', $direction)->orderBy('k.linea_global', $direction)->orderBy('k.kardex_id', $direction)
                ->offset(($page - 1) * 25)->limit(25)->get();

            return ['movements' => new LengthAwarePaginator($rows, $total, 25, $page, ['pageName' => 'kardexPage', 'path' => LengthAwarePaginator::resolveCurrentPath()]),
                'summary' => ['movements' => $total, 'products' => (int) $counts->products, 'incoming' => (int) $counts->incoming, 'outgoing' => (int) $counts->outgoing]];
        } catch (QueryException $error) {
            report($error);
            throw ValidationException::withMessages(['source' => 'No se pudo consultar el kardex. Intenta nuevamente.']);
        }
    }

    /** @return array<string, list<array{value: string, label: string}>> */
    public function options(User $user): array
    {
        Gate::forUser($user)->authorize('contaduria.productos.ver');
        try {
            return [
                'warehouses' => array_values(DB::table('inv.inv_bodegas')->orderBy('nombre')->get(['bodega_id', 'codigo', 'nombre', 'activo'])
                    ->map(fn ($row): array => ['value' => (string) $row->bodega_id, 'label' => $row->codigo.' · '.$row->nombre.($row->activo ? '' : ' (inactiva)')])->all()),
                'movements' => array_values(DB::table('inv.inv_cat_tipo_mov')->orderBy('descripcion')->get(['tipo_mov', 'descripcion'])
                    ->map(fn ($row): array => ['value' => (string) $row->tipo_mov, 'label' => $row->descripcion.' · '.$row->tipo_mov])->all()),
            ];
        } catch (QueryException $error) {
            report($error);
            throw ValidationException::withMessages(['source' => 'No se pudieron consultar los filtros de inventario.']);
        }
    }

    /** @return array<string, mixed> */
    public function detail(User $user, int $id): array
    {
        Gate::forUser($user)->authorize('contaduria.productos.ver');
        try {
            $row = $this->select($this->query())->where('k.kardex_id', $id)->first();
            abort_if($row === null, 404);
            $codes = array_filter([$row->c_inv, $row->c_ing, $row->c_gas]);
            $descriptions = $codes === [] ? collect() : DB::table('public.catalogo_contabilidad')->whereIn('cuenta', $codes)->get(['cuenta', 'descripcion'])->groupBy('cuenta');
            $accounts = [];
            foreach (['c_inv' => 'Inventario', 'c_ing' => 'Ingreso', 'c_gas' => 'Gasto/costo'] as $field => $label) {
                $code = trim((string) $row->{$field});
                $accounts[] = ['label' => $label, 'code' => $code === '' ? null : $code,
                    'description' => $descriptions->get($code, collect())->pluck('descripcion')->filter()->unique()->implode(' / ')];
            }

            return [...(array) $row, 'accounts' => $accounts];
        } catch (QueryException $error) {
            report($error);
            throw ValidationException::withMessages(['source' => 'No se pudo consultar el detalle del movimiento.']);
        }
    }

    private function query(): Builder
    {
        return DB::table('inv.inv_kardex as k')->leftJoin('public.productos as p', 'p.id_producto', '=', 'k.producto_id')
            ->leftJoin('inv.inv_bodegas as b', 'b.bodega_id', '=', 'k.bodega_id')
            ->leftJoin('inv.inv_cat_tipo_mov as m', 'm.tipo_mov', '=', 'k.tipo_mov');
    }

    private function select(Builder $query): Builder
    {
        return $query->select('k.*', 'p.codigo as product_code', 'p.descrip as product_name', 'p.c_inv', 'p.c_ing', 'p.c_gas',
            'b.nombre as warehouse_name', 'b.codigo as warehouse_code', 'm.descripcion as movement_label');
    }

    public function quantity(mixed $value): string
    {
        return is_numeric($value) ? (string) BigDecimal::of((string) $value)->strippedOfTrailingZeros() : '—';
    }

    public function money(mixed $value): string
    {
        return is_numeric($value) ? '$'.BigDecimal::of((string) $value)->toScale(6, RoundingMode::HalfUp) : '—';
    }

    public function date(?string $value): string
    {
        return $value === null ? '—' : CarbonImmutable::parse($value)->setTimezone('America/El_Salvador')->format('d/m/Y H:i:s');
    }
}
