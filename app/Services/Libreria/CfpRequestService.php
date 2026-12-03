<?php

namespace App\Services\Libreria;

use App\Models\Contaduria\Producto;
use App\Models\Libreria\Cliente;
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

class CfpRequestService
{
    private const VALIDATION_MESSAGES = [
        'required' => 'El campo :attribute es obligatorio.',
        'array' => 'El campo :attribute debe contener una selección válida.',
        'string' => 'El campo :attribute debe ser texto.',
        'numeric' => 'El campo :attribute debe ser un número.',
        'integer' => 'El campo :attribute debe ser un número entero.',
        'email' => 'Escribe un correo electrónico válido.',
        'min' => 'El campo :attribute debe tener como mínimo :min.',
        'max' => 'El campo :attribute supera el límite permitido (:max).',
        'between' => 'El campo :attribute debe estar entre :min y :max.',
        'decimal' => 'El campo :attribute admite hasta dos decimales.',
        'exists' => 'La opción seleccionada en :attribute ya no está disponible. Vuelve a seleccionarla.',
        'in' => 'Selecciona una opción válida para :attribute.',
        'uuid' => 'La referencia de la solicitud no es válida. Actualiza la página e intenta de nuevo.',
        'person.name.required' => 'Escribe el nombre de la persona.',
        'lines.required' => 'Agrega al menos un producto o curso de CFP.',
        'lines.min' => 'Agrega al menos un producto o curso de CFP.',
        'reason.required' => 'Escribe el motivo de cancelación.',
    ];

    private const VALIDATION_ATTRIBUTES = [
        'requestKey' => 'referencia de la solicitud', 'version' => 'versión de la solicitud',
        'person' => 'datos de la persona', 'person.id' => 'cliente', 'person.name' => 'nombre de la persona',
        'person.documentType' => 'tipo de documento', 'person.document' => 'número de documento',
        'person.email' => 'correo electrónico', 'person.phone' => 'teléfono', 'person.address' => 'dirección',
        'person.department' => 'departamento', 'person.district' => 'distrito', 'person.municipality' => 'municipio',
        'person.nrc' => 'NRC', 'person.activity' => 'actividad económica', 'discount' => 'descuento general',
        'lines' => 'conceptos', 'lines.*' => 'concepto', 'lines.*.productId' => 'producto',
        'lines.*.quantity' => 'cantidad del concepto', 'lines.*.price' => 'precio del concepto',
        'lines.*.observation' => 'observación del concepto', 'observation' => 'observación general',
        'reason' => 'motivo de cancelación',
    ];

    public function __construct(private SaleProductCatalogService $catalog, private StudentSearchService $studentSearch, private SaleCalculationService $calculator) {}

    /** @return list<array<string, mixed>> */
    public function products(string $search = ''): array
    {
        $query = $this->catalog->query()->whereRaw("LOWER(TRIM(COALESCE(productos.grupo, ''))) = 'cfp'");
        $this->catalog->search($query->getQuery(), trim($search), ['codigo', 'descrip']);

        return array_values($query->orderBy('descrip')->limit(30)->get()->map(fn (Producto $p): array => $this->productData($p))->all());
    }

    /** @return array<string, mixed> */
    private function productData(Producto $p): array
    {
        $price = is_numeric($p->getAttribute('p_venta')) ? (string) $p->getAttribute('p_venta') : '0';

        return ['id' => (int) $p->getKey(), 'code' => $p->getAttribute('codigo'), 'name' => $p->getAttribute('descrip'),
            'netPrice' => $price, 'price' => $this->gross($price, (string) $p->getAttribute('iva2')),
            'allowsDiscount' => (bool) $p->getAttribute('descuento'), 'error' => SaleProductCatalogService::configurationError($p)];
    }

    public function gross(string $price, string $tax): string
    {
        return (string) BigDecimal::of($price)->multipliedBy($tax === 'A' ? '1.13' : '1')->toScale(2, RoundingMode::HalfUp);
    }

    /** @return list<array<string, mixed>> */
    public function clients(string $search): array
    {
        if (trim($search) === '') {
            return [];
        }
        $query = Cliente::query();
        $query->where(function ($q) use ($search): void {
            $this->studentSearch->whereTextContains($q->getQuery(), 'nombre', $search);
            $q->orWhere('dui', 'like', '%'.trim($search).'%')->orWhere('nit', 'like', '%'.trim($search).'%');
        });

        return array_values($query->orderBy('nombre')->orderBy('id')->limit(15)->get()->map(fn (Cliente $c): array => $this->clientData($c))->all());
    }

    /** @return array<string, mixed> */
    public function clientData(Cliente $c): array
    {
        $data = ['id' => $c->id, 'name' => $c->nombre, 'documentType' => $c->nit ? '36' : ($c->dui ? '13' : null),
            'document' => $c->nit ?: $c->dui, 'email' => $c->email, 'phone' => $c->telefono_1,
            'address' => $c->direccion, 'department' => $c->departamento, 'district' => $c->distrito,
            'municipality' => $c->municipio, 'nrc' => $c->registro_fiscal, 'activity' => $c->actividad_economica];
        foreach ($data as $key => $value) {
            if ($key !== 'id' && $value !== null) {
                $data[$key] = (string) $value;
            }
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function product(int $id): array
    {
        $product = $this->catalog->query()->where('id_producto', $id)->firstOrFail();
        $this->require($this->eligible($product), 'El producto no pertenece a CFP.');

        return $this->productData($product);
    }

    /** @param list<array<string, mixed>> $lines
     * @return array{subtotal: string, discount: string, total: string}
     */
    public function totals(array $lines, string $discount): array
    {
        $calculated = [];
        foreach ($lines as $line) {
            $base = BigDecimal::of((string) $line['price'])->multipliedBy((string) $line['quantity']);
            $reduction = $line['allowsDiscount'] ? $base->multipliedBy($discount)->dividedBy(100, 8, RoundingMode::HalfUp) : BigDecimal::of(0);
            $calculated[] = ['amount' => (string) $base, 'globalDiscount' => (string) $reduction, 'itemDiscount' => '0', 'taxable' => ($line['tax'] ?? 'A') === 'A'];
        }
        $totals = $this->calculator->summarize($calculated, '01');
        $reduction = BigDecimal::of($totals['exemptDiscount'])->plus($totals['taxedDiscount']);

        return ['subtotal' => (string) BigDecimal::of($totals['exempt'])->plus($totals['taxed']), 'discount' => (string) $reduction,
            'total' => $totals['total']];
    }

    private function query(): Builder
    {
        return DB::table('libreria.cfp_solicitudes as r')->leftJoin('libreria.venta_dtes as d', 'd.id', '=', 'r.venta_dte_id')
            ->leftJoin('libreria.venta_invalidaciones as i', 'i.venta_dte_id', '=', 'r.venta_dte_id')
            ->select(['r.*', 'd.numero_control', 'd.transmision_estado', 'i.aplicada_at as invalidated_at']);
    }

    /** @return LengthAwarePaginator<int, stdClass> */
    public function history(User $user, string $search = '', string $status = '', int $page = 1, bool $billing = false): LengthAwarePaginator
    {
        Gate::forUser($user)->authorize($billing ? 'libreria.solicitudes_cfp.ver' : 'cfp.solicitudes.ver');
        $query = $this->query();
        if (! $billing && ! $user->can('cfp.solicitudes.ver_todas')) {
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
            $folio = preg_match('/^CFP-([0-9]+)$/i', trim($search), $matches) === 1 ? (ltrim($matches[1], '0') ?: '0') : null;
            $query->where(function (Builder $q) use ($term, $folio, $search): void {
                $this->studentSearch->whereTextContains($q, 'r.person_name', $search);
                $q->orWhere('r.person_document', 'like', $term)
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
        Gate::forUser($user)->authorize($billing ? 'libreria.solicitudes_cfp.ver' : 'cfp.solicitudes.ver');
        $row = $this->query()->where('r.id', $id)->first();
        abort_if($row === null, 404);
        abort_unless($billing || $user->can('cfp.solicitudes.ver_todas') || (int) $row->user_id === (int) $user->id, 404);

        return $row;
    }

    /** @return list<stdClass> */
    public function details(int $id): array
    {
        return array_values(DB::table('libreria.cfp_solicitud_detalles')->where('solicitud_id', $id)->orderBy('id')->get()->all());
    }

    /** @param array<string, mixed> $input */
    public function save(User $user, array $input, ?int $id = null): int
    {
        Gate::forUser($user)->authorize($id === null ? 'cfp.solicitudes.crear' : 'cfp.solicitudes.editar');
        $data = Validator::make($input, [
            'requestKey' => ['required', 'uuid'], 'version' => [$id === null ? 'nullable' : 'required', 'integer', 'min:1'],
            'person' => ['required', 'array:id,name,documentType,document,email,phone,address,department,district,municipality,nrc,activity'],
            'person.id' => ['nullable', 'integer', 'exists:'.DB::getDefaultConnection().'.libreria.clientes,id'],
            'person.name' => ['required', 'string', 'max:250'],
            'person.documentType' => ['nullable', Rule::in(['13', '36', '02', '03', '37'])],
            'person.document' => ['nullable', 'string', 'max:20'],
            'person.email' => ['nullable', 'email:rfc', 'max:100'],
            'person.phone' => ['nullable', 'string', 'max:30'],
            'person.address' => ['nullable', 'string', 'max:200'],
            'person.department' => ['nullable', 'string', 'max:2'], 'person.district' => ['nullable', 'string', 'max:10'],
            'person.municipality' => ['nullable', 'string', 'max:2'], 'person.nrc' => ['nullable', 'string', 'max:8'],
            'person.activity' => ['nullable', 'string', 'max:6'],
            'discount' => ['required', 'numeric', 'between:0,100', 'decimal:0,2'],
            'lines' => ['required', 'array', 'min:1', 'max:100'], 'lines.*' => ['array:productId,quantity,price,observation'],
            'lines.*.productId' => ['required', 'integer', 'min:1'], 'lines.*.quantity' => ['required', 'integer', 'between:1,99999'],
            'lines.*.price' => ['required', 'numeric', 'min:0', 'max:99999.99', 'decimal:0,2'],
            'lines.*.observation' => ['nullable', 'string', 'max:3000'],
            'observation' => ['nullable', 'string', 'max:3000'],
        ], self::VALIDATION_MESSAGES, self::VALIDATION_ATTRIBUTES)->validate();
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($user, $data, $id, $hash): int {
            if ($id === null && DB::getDriverName() === 'pgsql') {
                DB::select("SELECT pg_advisory_xact_lock(hashtext('cfp.crear'), hashtext(?))", [$data['requestKey']]);
            }
            $previous = $id === null ? DB::table('libreria.cfp_solicitudes')->where('request_key', $data['requestKey'])->first()
                : DB::table('libreria.cfp_solicitudes')->where('id', $id)->lockForUpdate()->first();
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
            $person = $data['person'];
            $person['name'] = trim($person['name']);
            $this->require($person['name'] !== '', 'Escribe el nombre de la persona.');
            $person['source'] = empty($person['id']) ? 'manual' : 'catalog';
            $products = $this->catalog->query()->whereIn('id_producto', array_column($data['lines'], 'productId'))->get()->keyBy('id_producto');
            $lines = [];
            foreach ($data['lines'] as $line) {
                $product = $products->get((int) $line['productId']);
                $this->require($product !== null && $this->eligible($product), 'Uno de los productos ya no pertenece a CFP. Vuelve a seleccionarlo.');
                $this->require(SaleProductCatalogService::configurationError($product) === null, 'Revisa la configuración del producto '.$product->getAttribute('codigo').'.');
                $lines[] = ['producto_id' => $product->getKey(), 'product_name' => $product->getAttribute('descrip'), 'product_code' => $product->getAttribute('codigo'),
                    'quantity' => $line['quantity'], 'observation' => trim($line['observation'] ?? ''), 'net_price' => (string) BigDecimal::of((string) $line['price'])->dividedBy($product->getAttribute('iva2') === 'A' ? '1.13' : '1', 8, RoundingMode::HalfUp),
                    'gross_price' => $line['price'], 'tax_type' => $product->getAttribute('iva2'), 'income_account' => $product->getAttribute('c_ing'), 'allows_discount' => (bool) $product->getAttribute('descuento')];
            }
            $totals = $this->totals(array_map(fn ($line): array => ['price' => $line['gross_price'], 'quantity' => $line['quantity'], 'allowsDiscount' => $line['allows_discount'], 'tax' => $line['tax_type']], $lines), (string) $data['discount']);
            $this->require(BigDecimal::of($totals['total'])->isGreaterThan(0) && BigDecimal::of($totals['total'])->isLessThanOrEqualTo('99999999.99'), 'El total debe ser mayor que cero y no superar 99999999.99.');
            $observation = trim($data['observation'] ?? '');
            $values = ['person_data' => json_encode($person, JSON_THROW_ON_ERROR), 'person_name' => $person['name'], 'person_document' => $person['document'] ?? null,
                'discount' => $data['discount'], 'totals' => json_encode($totals, JSON_THROW_ON_ERROR),
                'observation' => $observation === '' ? null : $observation, 'updated_at' => now()];
            $before = $previous === null ? null : ['person' => json_decode($previous->person_data, true), 'lines' => $this->details((int) $previous->id), 'discount' => $previous->discount, 'observation' => $previous->observation];
            if ($id === null) {
                $id = DB::table('libreria.cfp_solicitudes')->insertGetId($values + ['request_key' => $data['requestKey'], 'creation_hash' => $hash,
                    'user_id' => $user->id, 'requester_name' => $user->name, 'estado' => 'PENDIENTE', 'version' => 1, 'created_at' => now()]);
            } else {
                DB::table('libreria.cfp_solicitudes')->where('id', $id)->update($values + ['version' => (int) $previous->version + 1]);
                DB::table('libreria.cfp_solicitud_detalles')->where('solicitud_id', $id)->delete();
            }
            foreach ($lines as $line) {
                DB::table('libreria.cfp_solicitud_detalles')->insert(['solicitud_id' => $id] + $line);
            }
            $this->event($id, $user, $before === null ? 'CREADA' : 'EDITADA', ['before' => $before, 'person' => $person, 'lines' => $lines, 'observation' => $values['observation']]);

            return $id;
        });
    }

    private function assertConfiguration(Producto $product, stdClass $detail): void
    {
        $this->require(SaleProductCatalogService::configurationError($product) === null
            && (string) $product->getAttribute('iva2') === $detail->tax_type
            && (string) $product->getAttribute('c_ing') === $detail->income_account
            && (bool) $product->getAttribute('descuento') === (bool) $detail->allows_discount,
            'Cambió la configuración del producto '.$detail->product_name.'. CFP debe revisar y guardar la solicitud.');
    }

    /** @param list<array<string, mixed>> $lines
     * @return array<int, string>
     */
    public function inventoryPrices(array $lines): array
    {
        $amounts = [];
        $quantities = [];
        foreach ($lines as $line) {
            $id = $line['productId'];
            $amounts[$id] = ($amounts[$id] ?? BigDecimal::of(0))->plus(BigDecimal::of($line['netPrice'])->multipliedBy($line['quantity']));
            $quantities[$id] = ($quantities[$id] ?? BigDecimal::of(0))->plus($line['quantity']);
        }
        $prices = [];
        foreach ($amounts as $id => $amount) {
            $prices[$id] = (string) $amount->dividedBy($quantities[$id], 8, RoundingMode::HalfUp);
        }

        return $prices;
    }

    private function eligible(Producto $product): bool
    {
        return in_array(mb_strtolower(trim((string) $product->getAttribute('grupo'))), ['cfp'], true);
    }

    private function authorizeEdit(User $user, stdClass $row): void
    {
        abort_unless((int) $row->user_id === (int) $user->id || $user->hasRole('admin'), 404);
        $this->require($row->estado === 'PENDIENTE' && $row->venta_dte_id === null, 'La solicitud ya fue cobrada o cancelada y no puede modificarse.');
    }

    public function cancel(User $user, int $id, int $version, string $reason): void
    {
        Gate::forUser($user)->authorize('cfp.solicitudes.cancelar');
        Validator::make(['reason' => trim($reason)], ['reason' => ['required', 'string', 'max:1000']], self::VALIDATION_MESSAGES, self::VALIDATION_ATTRIBUTES)->validate();
        DB::transaction(function () use ($user, $id, $version, $reason): void {
            $row = DB::table('libreria.cfp_solicitudes')->where('id', $id)->lockForUpdate()->first();
            abort_if($row === null, 404);
            $this->authorizeEdit($user, $row);
            $this->require((int) $row->version === $version, 'La solicitud cambió. Vuelve a cargarla.');
            DB::table('libreria.cfp_solicitudes')->where('id', $id)->update(['estado' => 'CANCELADA', 'cancel_reason' => trim($reason), 'version' => $version + 1, 'updated_at' => now()]);
            $this->event($id, $user, 'CANCELADA', ['reason' => trim($reason)]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function prepareSale(array $data, ?User $user, bool $lock = false): array
    {
        $this->require(empty($data['cfpRequestId']) || empty($data['registrationRequestId']), 'No combines solicitudes de CFP y Registro.');
        if (empty($data['cfpRequestId'])) {
            $this->require(empty($data['cfpRequestVersion']), 'Falta identificar la solicitud de CFP.');
            foreach ($data['items'] as $item) {
                $this->require(empty($item['cfpRequestLineId']), 'Falta identificar la solicitud de CFP.');
            }

            return $data;
        }
        abort_if($user === null, 403);
        $this->authorizeBilling($user);
        $query = DB::table('libreria.cfp_solicitudes')->where('id', $data['cfpRequestId']);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_if($row === null, 404);
        $this->require($row->estado === 'PENDIENTE' && $row->venta_dte_id === null, 'La solicitud ya fue cobrada o cancelada. Consulta su estado.');
        $this->require((int) $row->version === (int) ($data['cfpRequestVersion'] ?? 0), 'CFP modificó la solicitud. Vuelve a cargarla antes de cobrar.');
        $data['document']['discount'] = (string) $row->discount;
        $details = collect($this->details((int) $row->id))->keyBy('id');
        $this->require(count($data['items']) === $details->count(), 'Debes cobrar todos los conceptos de la solicitud, sin agregar ni retirar productos.');
        $productsQuery = $this->catalog->query()->whereIn('id_producto', $details->pluck('producto_id')->all());
        if ($lock) {
            $productsQuery->orderBy('id_producto')->lockForUpdate();
        }
        $products = $productsQuery->get()->keyBy('id_producto');
        $seen = [];
        foreach ($data['items'] as &$item) {
            $id = (int) ($item['cfpRequestLineId'] ?? 0);
            $detail = $details->get($id);
            $this->require($detail !== null && ! isset($seen[$id]) && empty($item['tuition']), 'Los detalles no coinciden con la solicitud. Vuelve a cargarla.');
            $seen[$id] = true;
            $this->require((int) $detail->producto_id === (int) $item['productId'] && BigDecimal::of((string) $item['quantity'])->isEqualTo($detail->quantity), 'No modifiques los productos ni las cantidades solicitadas por CFP.');
            $product = $products->get((int) $detail->producto_id);
            $this->require($product !== null && $this->eligible($product), 'Un producto ya no está disponible para CFP. Solicita su corrección.');
            $this->assertConfiguration($product, $detail);
            $item['_cfpNetPrice'] = (string) $detail->net_price;
            $item['netPrice'] = (string) $detail->net_price;
            $item['discount'] = 0;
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
        $this->require(empty($data['cfpRequestId']) || empty($data['registrationRequestId']), 'No combines solicitudes de CFP y Registro.');
        if (empty($data['cfpRequestId'])) {
            return;
        }
        $id = (int) $data['cfpRequestId'];
        $row = DB::table('libreria.cfp_solicitudes')->where('id', $id)->firstOrFail();
        $billed = [];
        $billedLines = [];
        foreach ($calculation['lines'] as $line) {
            $billed[$line['cfpRequestLineId']] = $line['name'];
            $billedLines[$line['cfpRequestLineId']] = $line;
        }
        $details = $this->details($id);
        foreach ($details as $detail) {
            $detail->product_name = $billed[$detail->id] ?? $detail->product_name;
        }
        $totals = json_decode($row->totals, true, 512, JSON_THROW_ON_ERROR);
        $totals['roundingAdjustment'] = (string) BigDecimal::of($calculation['total'])->minus($totals['total'])->toScale(2, RoundingMode::HalfUp);
        $totals['total'] = $calculation['total'];
        $snapshot = ['person' => json_decode($row->person_data, true, 512, JSON_THROW_ON_ERROR), 'receiver' => $data['client'],
            'discount' => $row->discount, 'totals' => $totals, 'details' => $details,
            'billed_lines' => $billedLines, 'observation' => $row->observation];
        DB::table('libreria.cfp_solicitudes')->where('id', $id)->update(['estado' => 'FACTURADA', 'venta_dte_id' => $journalId,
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
            $this->require($product !== null && $this->eligible($product), 'Un producto ya no está disponible. Solicita la corrección a CFP.');
            $this->require(SaleProductCatalogService::configurationError($product) === null, 'Revisa la configuración del producto '.$detail->product_name.'.');
            $this->assertConfiguration($product, $detail);
            $items[] = ['lineId' => (int) $detail->id, 'productId' => (int) $detail->producto_id, 'code' => $product->getAttribute('codigo'),
                'name' => $product->getAttribute('descrip'), 'quantity' => (int) $detail->quantity, 'observation' => $detail->observation,
                'netPrice' => (string) $detail->net_price, 'price' => (string) $detail->gross_price, 'tax' => $product->getAttribute('iva2'), 'allowsDiscount' => (bool) $product->getAttribute('descuento')];
            $items[array_key_last($items)] += ['productType' => $product->getAttribute('tipo_prod'), 'priceType' => $product->getAttribute('tipo_prec'),
                'unit' => $product->getAttribute('unidad'), 'stock' => $product->getAttribute('sale_stock')];
        }

        return ['id' => $id, 'version' => (int) $row->version, 'person' => json_decode($row->person_data, true), 'discount' => (string) $row->discount, 'totals' => json_decode($row->totals, true), 'requester' => $row->requester_name, 'observation' => $row->observation, 'items' => $items];
    }

    /** @param array<string, mixed> $data */
    private function event(int $id, User $user, string $action, array $data): void
    {
        DB::table('libreria.cfp_solicitud_eventos')->insert(['solicitud_id' => $id, 'user_id' => $user->id, 'actor_name' => $user->name,
            'employee_code' => app()->bound('session') && app('session')->isStarted() ? session('codigo_empleado') : null,
            'action' => $action, 'data' => json_encode($data, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    public function authorizeBilling(User $user): void
    {
        Gate::forUser($user)->authorize('libreria.solicitudes_cfp.ver');
        Gate::forUser($user)->authorize('libreria.solicitudes_cfp.facturar');
        Gate::forUser($user)->authorize('libreria.ventas.crear');
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['cfpRequest' => $message]);
        }
    }
}
