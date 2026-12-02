<?php

namespace App\Services\Libreria;

use App\Models\Contaduria\Producto;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;

class RegistrationRequestService
{
    public function __construct(private SaleProductCatalogService $catalog, private AcademicEnrollmentService $academic, private StudentSearchService $studentSearch) {}

    /** @return list<array<string, mixed>> */
    public function products(string $search = ''): array
    {
        $query = $this->catalog->query()->whereRaw("LOWER(TRIM(COALESCE(productos.grupo, ''))) IN ('registro_academico', 'registro')");
        $this->catalog->search($query->getQuery(), trim($search), ['codigo', 'descrip']);

        return array_values($query->orderBy('descrip')->limit(30)->get()->map(fn (Producto $p): array => $this->productData($p))->all());
    }

    /** @return array<string, mixed> */
    private function productData(Producto $p): array
    {
        $price = is_numeric($p->getAttribute('p_venta')) ? (string) $p->getAttribute('p_venta') : '0';

        return ['id' => (int) $p->getKey(), 'code' => $p->getAttribute('codigo'), 'name' => $p->getAttribute('descrip'),
            'netPrice' => $price, 'price' => $this->gross($price, (string) $p->getAttribute('iva2')),
            'error' => SaleProductCatalogService::configurationError($p)];
    }

    public function gross(string $price, string $tax): string
    {
        return (string) BigDecimal::of($price)->multipliedBy($tax === 'A' ? '1.13' : '1')->toScale(2, RoundingMode::HalfUp);
    }

    /** @return list<array<string, mixed>> */
    public function students(string $search, int $year): array
    {
        if (trim($search) === '') {
            return [];
        }
        $query = DB::connection('plataforma')->table('public.students as s')
            ->leftJoinSub($this->academic->query($year - 1), 'a', 'a.student_id', '=', 's.student_id');
        $this->studentSearch->apply($query, $search, 's');

        return array_values($query->orderBy('s.last_name')->orderBy('s.student_id')->limit(15)
            ->get(['s.student_id', 's.first_name', 's.middle_name', 's.last_name', 'a.grade_name', 'a.section'])
            ->map(fn (stdClass $s): array => ['mode' => 'catalog', 'id' => (string) $s->student_id, 'code' => (string) $s->student_id,
                'name' => trim(implode(' ', array_filter([$s->first_name, $s->middle_name, $s->last_name]))),
                'year' => $year, 'grade' => $s->grade_name, 'section' => $s->section])->all());
    }

    private function query(): Builder
    {
        return DB::table('libreria.registro_solicitudes as r')->leftJoin('libreria.venta_dtes as d', 'd.id', '=', 'r.venta_dte_id')
            ->leftJoin('libreria.venta_invalidaciones as i', 'i.venta_dte_id', '=', 'r.venta_dte_id')
            ->select(['r.*', 'd.numero_control', 'd.transmision_estado', 'i.aplicada_at as invalidated_at']);
    }

    /** @return LengthAwarePaginator<int, stdClass> */
    public function history(User $user, string $search = '', string $status = '', int $page = 1, bool $billing = false): LengthAwarePaginator
    {
        Gate::forUser($user)->authorize($billing ? 'libreria.solicitudes_registro.ver' : 'registro.solicitudes.ver');
        $query = $this->query();
        if (! $billing && ! $user->can('registro.solicitudes.ver_todas')) {
            $query->where('r.user_id', $user->id);
        }
        if ($billing) {
            $query->where('r.estado', 'PENDIENTE')->whereNull('r.venta_dte_id');
        } elseif ($status === 'ANULADA') {
            $query->whereNotNull('i.aplicada_at');
        } elseif (in_array($status, ['PENDIENTE', 'FACTURADA', 'CANCELADA'], true)) {
            $query->where('r.estado', $status)->whereNull('i.aplicada_at');
        }
        if (trim($search) !== '') {
            $term = '%'.mb_strtolower(trim($search)).'%';
            $folio = preg_match('/^REG-([0-9]+)$/i', trim($search), $matches) === 1 ? (ltrim($matches[1], '0') ?: '0') : null;
            $query->where(function (Builder $q) use ($term, $folio, $search): void {
                $this->studentSearch->whereTextContains($q, 'r.student_name', $search);
                $q->orWhere('r.student_code', 'like', $term)
                    ->orWhereRaw('CAST(r.id AS VARCHAR) LIKE ?', [$term])->orWhereRaw('LOWER(d.numero_control) LIKE ?', [$term]);
                if ($folio !== null) {
                    $q->orWhereRaw('CAST(r.id AS VARCHAR) = ?', [$folio]);
                }
            });
        }

        return $query->orderByDesc('r.id')->paginate(12, ['*'], 'page', max(1, $page));
    }

    public function find(User $user, int $id, bool $billing = false): stdClass
    {
        Gate::forUser($user)->authorize($billing ? 'libreria.solicitudes_registro.ver' : 'registro.solicitudes.ver');
        $row = $this->query()->where('r.id', $id)->first();
        abort_if($row === null, 404);
        abort_unless($billing || $user->can('registro.solicitudes.ver_todas') || (int) $row->user_id === (int) $user->id, 404);

        return $row;
    }

    /** @return list<stdClass> */
    public function details(int $id): array
    {
        return array_values(DB::table('libreria.registro_solicitud_detalles')->where('solicitud_id', $id)->orderBy('id')->get()->all());
    }

    /** @param array<string, mixed> $input */
    public function save(User $user, array $input, ?int $id = null): int
    {
        Gate::forUser($user)->authorize($id === null ? 'registro.solicitudes.crear' : 'registro.solicitudes.editar');
        $data = Validator::make($input, [
            'requestKey' => ['required', 'uuid'], 'version' => [$id === null ? 'nullable' : 'required', 'integer', 'min:1'],
            'student' => ['required', 'array:mode,id,name,code,year,grade,section'],
            'student.mode' => ['required', Rule::in(['catalog', 'manual'])],
            'student.id' => ['nullable', 'string', 'regex:/^[0-9]{1,20}$/', 'required_if:student.mode,catalog'],
            'student.name' => ['required_if:student.mode,manual', 'nullable', 'string', 'max:250'],
            'student.code' => ['nullable', 'string', 'max:30'], 'student.year' => ['required_if:student.mode,catalog', 'nullable', 'integer', 'between:1900,2200'],
            'student.grade' => ['nullable', 'string', 'max:200'], 'student.section' => ['nullable', 'string', 'max:100'],
            'lines' => ['required', 'array', 'min:1', 'max:100'], 'lines.*' => ['array:productId,quantity,observation'],
            'lines.*.productId' => ['required', 'integer', 'min:1'], 'lines.*.quantity' => ['required', 'integer', 'between:1,99999'],
            'lines.*.observation' => ['nullable', 'string', 'max:3000'],
            'observation' => ['nullable', 'string', 'max:3000'],
        ])->validate();
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($user, $data, $id, $hash): int {
            if ($id === null && DB::getDriverName() === 'pgsql') {
                DB::select("SELECT pg_advisory_xact_lock(hashtext('registro.crear'), hashtext(?))", [$data['requestKey']]);
            }
            $previous = $id === null ? DB::table('libreria.registro_solicitudes')->where('request_key', $data['requestKey'])->first()
                : DB::table('libreria.registro_solicitudes')->where('id', $id)->lockForUpdate()->first();
            if ($id === null && $previous !== null) {
                abort_unless((int) $previous->user_id === (int) $user->id, 404);
                $this->require(hash_equals($previous->creation_hash, $hash), 'La solicitud ya se registró con otros datos. Consulta su historial.');

                return (int) $previous->id;
            }
            if ($id !== null) {
                abort_if($previous === null, 404);
                $this->authorizeEdit($user, $previous);
                $this->require((int) $previous->version === (int) $data['version'], 'La solicitud cambió. Vuelve a cargarla.');
            }
            $student = $data['student'];
            if ($student['mode'] === 'catalog') {
                $matches = $this->students((string) $student['id'], (int) $student['year']);
                $this->require(count($matches) === 1, 'El alumno ya no está disponible. Búscalo nuevamente o utiliza captura manual.');
                $student = $matches[0];
            } else {
                $student['name'] = trim($student['name']);
                $this->require($student['name'] !== '', 'Escribe el nombre del alumno.');
            }
            $products = $this->catalog->query()->whereIn('id_producto', array_column($data['lines'], 'productId'))->get()->keyBy('id_producto');
            $lines = [];
            foreach ($data['lines'] as $line) {
                $product = $products->get((int) $line['productId']);
                $this->require($product !== null && $this->eligible($product), 'Uno de los productos ya no pertenece a Registro. Vuelve a seleccionarlo.');
                $this->require(SaleProductCatalogService::configurationError($product) === null, 'Revisa la configuración del producto '.$product->getAttribute('codigo').'.');
                $lines[] = ['producto_id' => $product->getKey(), 'product_name' => $product->getAttribute('descrip'), 'product_code' => $product->getAttribute('codigo'),
                    'quantity' => $line['quantity'], 'observation' => trim($line['observation'] ?? ''), 'net_price' => $product->getAttribute('p_venta'), 'tax_type' => $product->getAttribute('iva2')];
            }
            $observation = trim($data['observation'] ?? '');
            $values = ['student_data' => json_encode($student, JSON_THROW_ON_ERROR), 'student_name' => $student['name'], 'student_code' => $student['code'] ?? null,
                'observation' => $observation === '' ? null : $observation, 'updated_at' => now()];
            $before = $previous === null ? null : ['student' => json_decode($previous->student_data, true), 'lines' => $this->details((int) $previous->id), 'observation' => $previous->observation];
            if ($id === null) {
                $id = DB::table('libreria.registro_solicitudes')->insertGetId($values + ['request_key' => $data['requestKey'], 'creation_hash' => $hash,
                    'user_id' => $user->id, 'requester_name' => $user->name, 'estado' => 'PENDIENTE', 'version' => 1, 'created_at' => now()]);
            } else {
                DB::table('libreria.registro_solicitudes')->where('id', $id)->update($values + ['version' => (int) $previous->version + 1]);
                DB::table('libreria.registro_solicitud_detalles')->where('solicitud_id', $id)->delete();
            }
            foreach ($lines as $line) {
                DB::table('libreria.registro_solicitud_detalles')->insert(['solicitud_id' => $id] + $line);
            }
            $this->event($id, $user, $before === null ? 'CREADA' : 'EDITADA', ['before' => $before, 'student' => $student, 'lines' => $lines, 'observation' => $values['observation']]);

            return $id;
        });
    }

    private function eligible(Producto $product): bool
    {
        return in_array(mb_strtolower(trim((string) $product->getAttribute('grupo'))), ['registro_academico', 'registro'], true);
    }

    private function authorizeEdit(User $user, stdClass $row): void
    {
        abort_unless((int) $row->user_id === (int) $user->id || $user->hasRole('admin'), 404);
        $this->require($row->estado === 'PENDIENTE' && $row->venta_dte_id === null, 'La solicitud ya fue cobrada o cancelada y no puede modificarse.');
    }

    public function cancel(User $user, int $id, int $version, string $reason): void
    {
        Gate::forUser($user)->authorize('registro.solicitudes.cancelar');
        Validator::make(['reason' => trim($reason)], ['reason' => ['required', 'string', 'max:1000']])->validate();
        DB::transaction(function () use ($user, $id, $version, $reason): void {
            $row = DB::table('libreria.registro_solicitudes')->where('id', $id)->lockForUpdate()->first();
            abort_if($row === null, 404);
            $this->authorizeEdit($user, $row);
            $this->require((int) $row->version === $version, 'La solicitud cambió. Vuelve a cargarla.');
            DB::table('libreria.registro_solicitudes')->where('id', $id)->update(['estado' => 'CANCELADA', 'cancel_reason' => trim($reason), 'version' => $version + 1, 'updated_at' => now()]);
            $this->event($id, $user, 'CANCELADA', ['reason' => trim($reason)]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function prepareSale(array $data, ?User $user, bool $lock = false): array
    {
        if (empty($data['registrationRequestId'])) {
            $this->require(empty($data['registrationRequestVersion']), 'Falta identificar la solicitud de Registro.');
            foreach ($data['items'] as $item) {
                $this->require(empty($item['registrationRequestLineId']), 'Falta identificar la solicitud de Registro.');
            }

            return $data;
        }
        abort_if($user === null, 403);
        $this->authorizeBilling($user);
        $query = DB::table('libreria.registro_solicitudes')->where('id', $data['registrationRequestId']);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_if($row === null, 404);
        $this->require($row->estado === 'PENDIENTE' && $row->venta_dte_id === null, 'La solicitud ya fue cobrada o cancelada. Consulta su estado.');
        $this->require((int) $row->version === (int) ($data['registrationRequestVersion'] ?? 0), 'Registro modificó la solicitud. Vuelve a cargarla antes de cobrar.');
        $details = collect($this->details((int) $row->id))->keyBy('id');
        $this->require(count($data['items']) === $details->count(), 'Debes cobrar todos los conceptos de la solicitud, sin agregar ni retirar productos.');
        $products = $this->catalog->query()->whereIn('id_producto', $details->pluck('producto_id')->all())->get()->keyBy('id_producto');
        $seen = [];
        foreach ($data['items'] as &$item) {
            $id = (int) ($item['registrationRequestLineId'] ?? 0);
            $detail = $details->get($id);
            $this->require($detail !== null && ! isset($seen[$id]) && empty($item['tuition']), 'Los detalles no coinciden con la solicitud. Vuelve a cargarla.');
            $seen[$id] = true;
            $this->require((int) $detail->producto_id === (int) $item['productId'] && BigDecimal::of((string) $item['quantity'])->isEqualTo($detail->quantity), 'No modifiques los productos ni las cantidades solicitadas por Registro.');
            $product = $products->get((int) $detail->producto_id);
            $this->require($product !== null && $this->eligible($product), 'Un producto ya no está disponible para Registro. Solicita su corrección.');
            $item['netPrice'] = (string) $product->getAttribute('p_venta');
        }
        unset($item);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $calculation
     */
    public function complete(array $data, int $journalId, User $user, array $calculation): void
    {
        if (empty($data['registrationRequestId'])) {
            return;
        }
        $id = (int) $data['registrationRequestId'];
        $row = DB::table('libreria.registro_solicitudes')->where('id', $id)->firstOrFail();
        $billed = [];
        foreach ($calculation['lines'] as $line) {
            $billed[$line['registrationRequestLineId']] = $line['name'];
        }
        $details = $this->details($id);
        foreach ($details as $detail) {
            $detail->product_name = $billed[$detail->id] ?? $detail->product_name;
        }
        $snapshot = ['student' => json_decode($row->student_data, true, 512, JSON_THROW_ON_ERROR), 'details' => $details, 'billed_lines' => $calculation['lines'], 'observation' => $row->observation];
        DB::table('libreria.registro_solicitudes')->where('id', $id)->update(['estado' => 'FACTURADA', 'venta_dte_id' => $journalId,
            'version' => (int) $row->version + 1, 'invoiced_at' => now(), 'invoiced_data' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        $this->event($id, $user, 'FACTURADA', ['journal_id' => $journalId]);
    }

    /** @return array<string, mixed> */
    public function billingDetail(User $user, int $id): array
    {
        $this->authorizeBilling($user);
        $row = $this->find($user, $id, true);
        $this->require($row->estado === 'PENDIENTE', 'La solicitud ya no está pendiente.');
        $details = $this->details($id);
        $products = $this->catalog->query()->whereIn('id_producto', array_column($details, 'producto_id'))->get()->keyBy('id_producto');
        $this->catalog->attachStock($products);
        $items = [];
        foreach ($details as $detail) {
            $product = $products->get($detail->producto_id);
            $this->require($product !== null && $this->eligible($product), 'Un producto ya no está disponible. Solicita la corrección a Registro.');
            $this->require(SaleProductCatalogService::configurationError($product) === null, 'Revisa la configuración del producto '.$detail->product_name.'.');
            $items[] = ['lineId' => (int) $detail->id, 'productId' => (int) $detail->producto_id, 'code' => $product->getAttribute('codigo'),
                'name' => $product->getAttribute('descrip'), 'quantity' => (int) $detail->quantity, 'observation' => $detail->observation,
                'netPrice' => (string) $product->getAttribute('p_venta'), 'tax' => $product->getAttribute('iva2'), 'allowsDiscount' => (bool) $product->getAttribute('descuento')];
            $items[array_key_last($items)] += ['productType' => $product->getAttribute('tipo_prod'), 'priceType' => $product->getAttribute('tipo_prec'),
                'unit' => $product->getAttribute('unidad'), 'stock' => $product->getAttribute('sale_stock')];
        }

        return ['id' => $id, 'version' => (int) $row->version, 'student' => json_decode($row->student_data, true), 'requester' => $row->requester_name, 'observation' => $row->observation, 'items' => $items];
    }

    /** @param array<string, mixed> $data */
    private function event(int $id, User $user, string $action, array $data): void
    {
        DB::table('libreria.registro_solicitud_eventos')->insert(['solicitud_id' => $id, 'user_id' => $user->id, 'actor_name' => $user->name,
            'employee_code' => app()->bound('session') && app('session')->isStarted() ? session('codigo_empleado') : null,
            'action' => $action, 'data' => json_encode($data, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    public function authorizeBilling(User $user): void
    {
        Gate::forUser($user)->authorize('libreria.solicitudes_registro.ver');
        Gate::forUser($user)->authorize('libreria.solicitudes_registro.facturar');
        Gate::forUser($user)->authorize('libreria.ventas.crear');
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['registrationRequest' => $message]);
        }
    }
}
