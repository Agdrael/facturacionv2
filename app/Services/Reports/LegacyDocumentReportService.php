<?php

namespace App\Services\Reports;

use App\Services\Libreria\CashMovementCalculator;
use App\Services\Libreria\ReceiptMoney;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;
use stdClass;
use Throwable;

class LegacyDocumentReportService
{
    public function __construct(private CashMovementCalculator $money, private ReportAnnulmentService $annulments) {}

    /** @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function read(string $kind, array $filters): array
    {
        try {
            $db = DB::connection(config('receipts.legacy_connection'));

            return $kind === 'ventas' ? $this->sales($db, $filters) : $this->receipts($db, $filters);
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['report' => 'No se pudo consultar V1. El reporte conjunto no puede presentarse como completo. Reintenta o selecciona únicamente V2.']);
        }
    }

    /** @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    private function sales(Connection $db, array $filters): array
    {
        $query = $db->table('public.ventas')->where('total', '>=', 0)->where('fecha_sistema', '<=', $filters['to'])->where(function ($query) use ($filters): void {
            $query->where('fecha_sistema', '>=', $filters['from']);
            if ($filters['annulment_movements'] ?? false) {
                $query->orWhere('anulado', true);
            }
        })
            ->where(fn ($q) => $q->whereNull('operacion')->orWhere('operacion', '!=', '05'));
        if ($filters['register'] !== 'all') {
            $query->whereRaw('UPPER(TRIM(numero_control)) LIKE ?', ['%'.$filters['register'].'-%']);
        }
        $sales = $this->records($query->orderBy('id_venta')->limit(config('reports.max_documents') + 1)->get());
        if ($sales->isEmpty()) {
            return [];
        }
        $ids = array_values($sales->map(fn ($sale): int => (int) $sale->id_venta)->all());
        $details = $this->related($db, 'public.productos_vendidos', 'id_ventas', $ids);
        $methods = $this->related($db, 'public.metodos_pago_venta', 'id_venta', $ids);
        $clients = $this->related($db, 'public.clientes', 'id', array_values($sales->pluck('id_cliente')->filter()->unique()->map(fn ($id): int => (int) $id)->all()));
        $products = [];
        $productIds = $details->flatten(1)->pluck('id_producto')->filter()->unique()->all();
        foreach (array_chunk($productIds, 500) as $chunk) {
            foreach ($db->table('public.productos')->whereIn('id_producto', $chunk)->get(['id_producto', 'codigo', 'c_ing', 'c_inv']) as $product) {
                $products[$product->id_producto] = $product;
            }
        }
        $fiscal = $this->fiscalDocuments(array_values($sales->pluck('numero_factura')->all()), array_values($sales->filter(fn ($sale): bool => ReportIdentityService::normalize($sale->numero_factura) === '')->pluck('numero_control')->all()));
        $inventory = $this->inventory($db, [...array_values($sales->pluck('numero_factura')->all()), ...array_column(array_column($fiscal, 'identificacion'), 'codigoGeneracion')]);
        $rows = [];
        $negativeDates = [];
        foreach (array_chunk($sales->pluck('numero_control')->all(), 500) as $chunk) {
            foreach ($db->table('public.ventas')->whereIn('numero_control', $chunk)->where('total', '<', 0)->where('anulado', true)->get() as $negative) {
                $date = $this->annulments->date($negative->fecha_venta ?? $negative->fecha_sistema);
                if ($date !== null) {
                    $negativeDates[$negative->numero_control][abs(ReceiptMoney::cents($negative->total))][$date] = true;
                }
            }
        }
        foreach ($sales as $sale) {
            $number = trim((string) $sale->numero_control);
            preg_match('/^DTE-(01|03)-[A-Z0-9]{4}(P00[1-4])-\d+$/D', strtoupper($number), $identity);
            $uuid = trim((string) $sale->numero_factura);
            $document = $fiscal[$uuid !== '' ? ReportIdentityService::normalize($uuid) : 'number:'.ReportIdentityService::normalize($number)] ?? [];
            if ($uuid === '' && ! ($document['_conflict'] ?? false)) {
                $uuid = trim((string) ($document['identificacion']['codigoGeneracion'] ?? ''));
            }
            $row = $this->base($sale->id_venta, (string) $sale->fecha_sistema, $identity[2] ?? '', $number, $uuid, $document['receptor']['nombre'] ?? ($clients->get($sale->id_cliente)?->first()->nombre ?? 'Cliente V1 #'.$sale->id_cliente), (bool) $sale->anulado || ($document['_invalidated'] ?? false), $sale->total);
            $row['operator'] = 'Operador V1 #'.($sale->id_usuario ?? '');
            $row['annulmentDate'] = $document['_annulmentDate'] ?? null;
            if ($row['annulmentDate'] === null && $row['annulled']) {
                $dates = array_keys($negativeDates[$sale->numero_control][ReceiptMoney::cents($sale->total)] ?? []);
                $row['annulmentDate'] = count($dates) === 1 ? $dates[0] : null;
            }
            $row['state'] = $row['annulled'] ? 'ANULADO' : (empty($sale->sello_recepcion) ? 'Sin confirmar' : 'Aceptado');
            $row['type'] = $identity[1] ?? '';
            $row['operation'] = (string) $sale->operacion;
            $row['document'] = $document;
            $row['student'] = (string) ($sale->n_carnet ?? '');
            $row['observation'] = $document['resumen']['observaciones'] ?? '';
            $row['description'] = $details->get($sale->id_venta, collect())->pluck('nombre_producto')->implode('; ');
            $row['references'] = $methods->get($sale->id_venta, collect())->map(fn ($p) => trim((string) ($p->n_autorizacion ?? '')))->filter()->unique()->values()->all();
            if ($row['register'] === '') {
                $row['identityIssue'] = 'V1 no identifica una caja o un tipo de DTE válido en su número de control.';
            }
            $this->payments($row, fn (): array => $this->money->legacySale($sale, $methods->get($sale->id_venta, collect())));
            try {
                $this->lines($row, $details->get($sale->id_venta, collect()), $products);
                $this->costs($row, $inventory);
            } catch (MathException|\TypeError) {
                $row['accountingIssue'] = 'El detalle fiscal o de inventario V1 contiene datos no verificables.';
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    private function receipts(Connection $db, array $filters): array
    {
        if (! $db->getSchemaBuilder()->hasTable('public.libreria_recibo_documentos')) {
            throw ValidationException::withMessages(['report' => 'V1 no tiene disponible el vínculo de recibos integrados. No es seguro exportar sin comprobar las copias V2.']);
        }
        $query = $db->table('public.recibos as r')->where('r.fecha_sistema', '<=', $filters['to'])->where(function ($query) use ($filters): void {
            $query->where('r.fecha_sistema', '>=', $filters['from']);
            if ($filters['annulment_movements'] ?? false) {
                $query->orWhere('r.anulado', true);
            }
        })
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('public.libreria_recibo_documentos as link')->whereColumn('link.legacy_receipt_id', 'r.id'));
        if ($filters['register'] !== 'all') {
            $query->where('r.numero_caja', $filters['register']);
        }
        $receipts = $this->records($query->orderBy('r.id')->limit(config('reports.max_documents') + 1)->get());
        $confirmations = collect();
        if (DB::getSchemaBuilder()->hasTable('libreria.legacy_cash_movements')) {
            $ids = $receipts->pluck('id')->all();
            foreach (array_chunk($ids, 500) as $chunk) {
                $confirmations = $confirmations->concat(DB::table('libreria.legacy_cash_movements')->where('kind', 'recibo')->whereIn('legacy_id', $chunk)->get());
            }
            $confirmations = $confirmations->keyBy('legacy_id');
        }
        $rows = [];
        $annulments = [];
        if ($db->getSchemaBuilder()->hasTable('public.recibos_anulados')) {
            foreach (array_chunk($receipts->pluck('id')->all(), 500) as $chunk) {
                foreach ($db->table('public.recibos_anulados')->whereIn('id_recibo', $chunk)->get() as $event) {
                    $date = $this->annulments->date($event->fecha ?? null);
                    if ($date !== null) {
                        $annulments[$event->id_recibo][$date] = true;
                    }
                }
            }
        }
        foreach ($receipts as $receipt) {
            $row = $this->base($receipt->id, $receipt->fecha_sistema, (string) $receipt->numero_caja, 'V1-R-'.$receipt->id, (string) ($receipt->uuid_asignado ?? ''), (string) $receipt->nombre_cliente, (bool) $receipt->anulado, $receipt->precio);
            $row['student'] = (string) ($receipt->numero_carnet ?? '');
            $dates = array_keys($annulments[$receipt->id] ?? []);
            $row['annulmentDate'] = count($dates) === 1 ? $dates[0] : null;
            $row['description'] = (string) ($receipt->codigo_recibo ?? '');
            $row['observation'] = (string) ($receipt->observacion ?? '');
            $confirmation = $confirmations->get($receipt->id);
            if ($confirmation !== null && ($confirmation->register !== $receipt->numero_caja || $confirmation->confirmed_at === null)) {
                $confirmation = null;
            }
            $this->payments($row, fn (): array => $this->money->legacyReceipt($receipt, $confirmation));
            $row['lines'] = [(object) ['description' => $row['description'], 'amount' => $row['total'] === null ? '0' : ReceiptMoney::decimal($row['total']),
                'data' => json_encode(['cash_account' => trim((string) $receipt->cuenta_cargo), 'account' => trim((string) $receipt->cuenta_abono)], JSON_THROW_ON_ERROR)]];
            if (! in_array($row['register'], ['P001', 'P002', 'P003', 'P004'], true)) {
                $row['identityIssue'] = 'El recibo V1 no identifica una caja válida.';
            }
            if (in_array(trim((string) $receipt->cuenta_cargo), ['', '00'], true) || in_array(trim((string) $receipt->cuenta_abono), ['', '00'], true)) {
                $row['accountingIssue'] = 'El recibo V1 no conserva cuentas contables válidas.';
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @param array<string, mixed> $row
     * @param  Collection<int, stdClass>  $details
     * @param  array<int, stdClass>  $products
     */
    private function lines(array &$row, Collection $details, array $products): void
    {
        $remaining = $details->keyBy('id')->all();
        $body = $row['document']['cuerpoDocumento'] ?? [];
        if (! is_array($body) || count($body) !== count($remaining) || $body === []) {
            $row['accountingIssue'] = 'V1 no conserva una correspondencia completa entre el DTE y sus detalles.';

            return;
        }
        foreach ($body as $fiscal) {
            $candidates = [];
            foreach ($remaining as $id => $line) {
                $product = $products[$line->id_producto ?? 0] ?? null;
                $code = trim((string) ($line->codigo_producto ?? $product->codigo ?? ''));
                $sameProduct = $code !== '' && $code === trim((string) ($fiscal['codigo'] ?? ''));
                $academicService = $code === '' && empty($line->id_producto) && (int) ($fiscal['tipoItem'] ?? 0) === 2
                    && trim((string) $line->nombre_producto) !== ''
                    && ReportIdentityService::normalize($line->nombre_producto) === ReportIdentityService::normalize($fiscal['descripcion'] ?? '');
                if (($sameProduct || $academicService) && is_numeric($line->cantidad_vendida) && is_numeric($fiscal['cantidad'] ?? null)
                    && BigDecimal::of((string) $line->cantidad_vendida)->isEqualTo((string) $fiscal['cantidad'])) {
                    $candidates[$id] = $line;
                }
            }
            if (count($candidates) > 1) {
                $fiscalAmount = BigDecimal::of((string) ($fiscal['ventaGravada'] ?? 0))->plus((string) ($fiscal['ventaExenta'] ?? 0))->plus((string) ($fiscal['ventaNoSuj'] ?? 0));
                if ($row['type'] === '03' && (float) ($fiscal['ventaGravada'] ?? 0) > 0) {
                    $fiscalAmount = $fiscalAmount->plus(BigDecimal::of((string) $fiscal['ventaGravada'])->multipliedBy('0.13'));
                }
                $amountMatches = array_filter($candidates, fn ($line): bool => is_numeric($line->precio_individual)
                    && BigDecimal::of((string) $line->precio_individual)->toScale(2, RoundingMode::HalfUp)->isEqualTo($fiscalAmount->toScale(2, RoundingMode::HalfUp)));
                if ($amountMatches !== []) {
                    $candidates = $amountMatches;
                }
            }
            $signatures = array_unique(array_map(fn ($line): string => json_encode([$line->id_producto, trim((string) $line->cuenta_cargo), $this->incomeAccount($line, $products), (string) $line->precio_individual], JSON_THROW_ON_ERROR), $candidates));
            if ($candidates === [] || count($signatures) !== 1) {
                $row['accountingIssue'] = 'La asociación entre productos y cuentas del DTE V1 falta o es ambigua.';

                return;
            }
            $id = array_key_first($candidates);
            $line = $candidates[$id];
            unset($remaining[$id]);
            $productId = (int) $line->id_producto;
            $fiscalAmount = BigDecimal::of((string) ($fiscal['ventaGravada'] ?? 0))->plus((string) ($fiscal['ventaExenta'] ?? 0))->plus((string) ($fiscal['ventaNoSuj'] ?? 0));
            if ($row['type'] === '03') {
                $fiscalAmount = $fiscalAmount->plus(BigDecimal::of((string) ($fiscal['ventaGravada'] ?? 0))->multipliedBy('0.13'));
            }
            if (! is_numeric($line->precio_individual) || ! BigDecimal::of((string) $line->precio_individual)->toScale(2, RoundingMode::HalfUp)->isEqualTo($fiscalAmount->toScale(2, RoundingMode::HalfUp))) {
                $row['accountingIssue'] = 'Un importe del detalle V1 no coincide con su contenido fiscal.';

                return;
            }
            if (BigDecimal::of((string) $line->precio_individual)->isNegative()) {
                $row['accountingIssue'] = 'Un detalle V1 no conserva su importe facturado.';

                return;
            }
            $row['lines'][] = (object) ['producto_id' => $productId, 'nombre' => (string) $line->nombre_producto,
                'cantidad' => (string) $line->cantidad_vendida, 'valor_final' => (string) $line->precio_individual,
                'cuenta_cargo' => trim((string) $line->cuenta_cargo), 'cuenta_abono' => $this->incomeAccount($line, $products)];
            if (in_array(trim((string) $line->cuenta_cargo), ['', '00'], true) || in_array($this->incomeAccount($line, $products), ['', '00'], true)) {
                $row['accountingIssue'] = 'El detalle V1 no conserva una cuenta de cargo o ingreso verificable.';
            }
            $row['inventoryAccounts'][$productId] = trim((string) ($products[$productId]->c_inv ?? ''));
        }
        try {
            $sum = BigDecimal::zero();
            foreach ($row['lines'] as $line) {
                $sum = $sum->plus($line->valor_final);
            }
            if ($row['total'] === null || ReceiptMoney::cents((string) $sum) !== $row['total']) {
                $row['accountingIssue'] = 'Los importes históricos de los detalles V1 no coinciden con el total facturado.';
            }
        } catch (MathException|ValidationException) {
            $row['accountingIssue'] = 'Los importes de los detalles V1 requieren revisión.';
        }
    }

    /** @param array<int, stdClass> $products */
    private function incomeAccount(stdClass $line, array $products): string
    {
        $stored = trim((string) ($line->cuenta_abono ?? ''));

        return $stored !== '' ? $stored : trim((string) ($products[$line->id_producto ?? 0]->c_ing ?? ''));
    }

    /** @param array<string, mixed> $row
     * @param  array<string, mixed>  $inventory
     */
    private function costs(array &$row, array $inventory): void
    {
        $documents = $inventory['documents'][$row['type'].':'.ReportIdentityService::normalize($row['uuid'])] ?? [];
        $goods = [];
        $quantities = [];
        foreach ($row['document']['cuerpoDocumento'] ?? [] as $index => $line) {
            if ((int) ($line['tipoItem'] ?? 0) === 1 && isset($row['lines'][$index])) {
                $productId = $row['lines'][$index]->producto_id;
                $goods[] = $productId;
                $quantities[$productId] = ($quantities[$productId] ?? BigDecimal::zero())->plus($row['lines'][$index]->cantidad);
            }
        }
        if ($goods === []) {
            return;
        }
        if (count($documents) !== 1) {
            $row['accountingIssue'] = 'V1 no identifica un documento histórico único de salida de inventario.';

            return;
        }
        $row['inventoryId'] = (int) $documents[0]->doc_id;
        foreach (array_unique($goods) as $productId) {
            $movements = $inventory['costs'][$row['inventoryId'].':'.$productId] ?? [];
            if ($movements === []) {
                $row['accountingIssue'] = 'Falta el costo histórico de un producto V1 en el kardex.';
            }
            $quantity = BigDecimal::zero();
            $hasOwnCost = false;
            foreach ($movements as $movement) {
                if (! in_array($movement->propiedad, ['PROPIO', 'CONSIGNA', 'CONSIGNADO'], true) || ($movement->propiedad === 'PROPIO' && (! is_numeric($movement->costo_total_mov) || BigDecimal::of((string) $movement->costo_total_mov)->isNegative()))) {
                    $row['accountingIssue'] = 'El costo histórico V1 del kardex requiere revisión.';
                }
            }
            foreach ($movements as $movement) {
                if ($movement->propiedad === 'PROPIO' && is_numeric($movement->costo_total_mov) && BigDecimal::of((string) $movement->costo_total_mov)->isPositive()) {
                    $hasOwnCost = true;
                }
                if (! is_numeric($movement->cantidad_salida ?? null) || BigDecimal::of((string) $movement->cantidad_salida)->isNegative()) {
                    $row['accountingIssue'] = 'El kardex V1 no conserva cantidades de salida verificables.';
                } else {
                    $quantity = $quantity->plus((string) $movement->cantidad_salida);
                }
            }
            if (! $quantity->isEqualTo($quantities[$productId])) {
                $row['accountingIssue'] = 'Las cantidades del kardex V1 no corresponden a los productos facturados.';
            }
            if (empty($row['inventoryAccounts'][$productId]) && $hasOwnCost) {
                $row['accountingIssue'] = 'Falta la cuenta contable de salida de inventario V1.';
            }
            $row['inventoryCosts'][$productId] = $movements;
        }
    }

    /** @param list<mixed> $uuids
     * @return array<string, mixed>
     */
    private function inventory(Connection $db, array $uuids): array
    {
        $result = ['documents' => [], 'costs' => []];
        if (! $db->getSchemaBuilder()->hasTable('inv.inv_documentos') || ! $db->getSchemaBuilder()->hasTable('inv.inv_kardex')) {
            return $result;
        }
        $ids = [];
        foreach (array_chunk($this->keys($uuids), 500) as $chunk) {
            foreach ($db->table('inv.inv_documentos')->whereIn(DB::raw('LOWER(TRIM(CAST(doc_numero AS VARCHAR)))'), $chunk)->where('tipo_mov', 'VENTA')->whereIn('doc_tipo', ['DTE-01', 'DTE-03'])->get(['doc_id', 'doc_numero', 'doc_tipo']) as $document) {
                $result['documents'][substr($document->doc_tipo, -2).':'.ReportIdentityService::normalize($document->doc_numero)][] = $document;
                $ids[] = $document->doc_id;
            }
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($db->table('inv.inv_kardex')->whereIn('doc_id', $chunk)->where('tipo_mov', 'VENTA')->get(['doc_id', 'producto_id', 'propiedad', 'costo_total_mov', 'cantidad_salida']) as $cost) {
                $result['costs'][$cost->doc_id.':'.$cost->producto_id][] = $cost;
            }
        }

        return $result;
    }

    /** @param list<mixed> $uuids
     * @param  list<mixed>  $numbers
     * @return array<string, array<string, mixed>>
     */
    private function fiscalDocuments(array $uuids, array $numbers): array
    {
        $result = [];
        try {
            $db = DB::connection('dtesantacecilia');
            foreach (array_chunk($this->keys($uuids), 500) as $chunk) {
                foreach ($db->table('public.dte_json')->whereIn(DB::raw('LOWER(TRIM(CAST(dte_id AS VARCHAR)))'), $chunk)->get() as $row) {
                    $this->rememberFiscal($result, ReportIdentityService::normalize($row->dte_id), $row);
                }
            }
            foreach (array_chunk($this->keys($numbers), 50) as $chunk) {
                $query = $db->table('public.dte_json')->where(function ($query) use ($chunk): void {
                    foreach ($chunk as $number) {
                        $query->orWhereRaw('LOWER(CAST(resultado AS TEXT)) LIKE ?', ['%'.$number.'%']);
                    }
                });
                foreach ($query->get() as $row) {
                    $document = $this->json($row->resultado);
                    $number = ReportIdentityService::normalize($document['identificacion']['numeroControl'] ?? '');
                    if (in_array($number, $chunk, true)) {
                        $this->rememberFiscal($result, 'number:'.$number, $row);
                    }
                }
            }
        } catch (Throwable $error) {
            report($error);
        }

        return $result;
    }

    /** @param array<string, array<string, mixed>> $result */
    private function rememberFiscal(array &$result, string $key, stdClass $row): void
    {
        $document = $this->json($row->resultado);
        $previous = $result[$key] ?? null;
        $invalidated = (bool) $row->invalidado || ($previous['_invalidated'] ?? false);
        $conflict = $previous['_conflict'] ?? false;
        if ($previous !== null) {
            unset($previous['_invalidated'], $previous['_conflict'], $previous['_annulmentDate']);
        }
        if ($previous !== null && $previous != $document) {
            $conflict = true;
        }
        if ($conflict) {
            $document['_conflict'] = true;
        }
        $document['_invalidated'] = $invalidated;
        $document['_annulmentDate'] = $this->annulments->fiscalDate($row) ?? ($result[$key]['_annulmentDate'] ?? null);
        $result[$key] = $document;
    }

    /** @param array<string, mixed> $row */
    private function payments(array &$row, \Closure $calculate): void
    {
        try {
            $money = $calculate();
            $row['total'] = ReceiptMoney::cents($money['total']);
            $row['collected'] = ReceiptMoney::cents($money['paid']);
            $row['credit'] = ReceiptMoney::cents($money['receivable']);
            $row['payments'] = array_map(ReceiptMoney::cents(...), $money['payments']);
        } catch (ValidationException $error) {
            $row['paymentIssue'] = collect($error->errors())->flatten()->implode(' ');
        } catch (MathException|\TypeError) {
            $row['paymentIssue'] = 'Los importes V1 no tienen un formato verificable.';
        }
    }

    /** @return array<string, mixed> */
    private function base(int $id, string $date, string $register, string $number, string $uuid, string $client, bool $annulled, mixed $total): array
    {
        return ['source' => 'V1', 'id' => $id, 'date' => $date, 'register' => $register, 'number' => $number, 'uuid' => $uuid,
            'client' => $client, 'annulled' => $annulled, 'operator' => 'No registrado en V1', 'state' => $annulled ? 'ANULADO' : 'EMITIDO',
            'total' => is_numeric($total) ? $this->money->cents($total) : null, 'type' => '', 'operation' => '1',
            'student' => '', 'description' => '', 'observation' => '', 'payments' => [], 'collected' => null, 'credit' => null,
            'exempt' => null, 'taxed' => null, 'vat' => null, 'paymentIssue' => null, 'fiscalIssue' => null,
            'identityIssue' => null, 'accountingIssue' => null, 'inventoryId' => null, 'inventoryAccounts' => [], 'inventoryCosts' => [], 'lines' => [], 'document' => [], 'references' => []];
    }

    /** @param list<int|string> $ids
     * @return Collection<array-key, Collection<int, stdClass>>
     */
    private function related(Connection $db, string $table, string $key, array $ids): Collection
    {
        $groups = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            foreach ($db->table($table)->whereIn($key, $chunk)->get() as $row) {
                $groups[$row->{$key}][] = $row;
            }
        }

        return collect($groups)->map(fn (array $rows): Collection => collect($rows));
    }

    /** @param Collection<int, stdClass> $rows
     * @return Collection<int, stdClass>
     */
    private function records(Collection $rows): Collection
    {
        if ($rows->count() > config('reports.max_documents')) {
            throw ValidationException::withMessages(['report' => 'Hay demasiados documentos V1. Reduce el período o selecciona una caja.']);
        }

        return $rows;
    }

    /** @param list<mixed> $values
     * @return list<string>
     */
    private function keys(array $values): array
    {
        return array_values(array_unique(array_filter(array_map(ReportIdentityService::normalize(...), $values), fn ($value): bool => $value !== '')));
    }

    /** @return array<string, mixed> */
    private function json(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        try {
            $decoded = json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($decoded)) {
                return [];
            }
            foreach (['identificacion', 'emisor', 'receptor', 'resumen', 'cuerpoDocumento'] as $section) {
                if (isset($decoded[$section]) && ! is_array($decoded[$section])) {
                    return [];
                }
            }
            foreach ($decoded['cuerpoDocumento'] ?? [] as $line) {
                if (! is_array($line)) {
                    return [];
                }
            }

            return $decoded;
        } catch (JsonException) {
            return [];
        }
    }
}
