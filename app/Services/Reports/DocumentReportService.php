<?php

namespace App\Services\Reports;

use App\Http\Middleware\ResolvePuntoVentaById;
use App\Models\User;
use App\Services\Libreria\CashMovementCalculator;
use Brick\Math\Exception\MathException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use JsonException;
use stdClass;

class DocumentReportService
{
    public function __construct(private CashMovementCalculator $money, private ResolvePuntoVentaById $points, private LegacyDocumentReportService $legacy, private ReportIdentityService $identities, private ReportAnnulmentService $annulments) {}

    /** @param array<string, mixed> $filters
     * @return array<string, mixed> */
    public function build(User $user, string $area, string $kind, array $filters): array
    {
        abort_unless(in_array($area, ['libreria', 'contaduria'], true) && in_array($kind, ['ventas', 'recibos'], true), 404);
        Gate::forUser($user)->authorize($area.'.reportes.'.$kind);
        $filters['origin'] ??= $area === 'contaduria' ? 'all' : 'v2';
        $this->require(in_array($filters['origin'], $area === 'contaduria' ? ['all', 'v1', 'v2'] : ['v2'], true), 'Selecciona un origen permitido para este reporte.');
        $from = CarbonImmutable::parse($filters['from'], 'America/El_Salvador');
        $to = CarbonImmutable::parse($filters['to'], 'America/El_Salvador');
        $this->require($from <= $to && $from->diffInDays($to) < config('reports.max_days'), 'Selecciona un período de hasta '.config('reports.max_days').' días.');
        $assigned = $this->points->resolve(request());
        $register = $filters['register'] ?? ($area === 'libreria' ? $assigned : 'all');
        abort_if($area === 'libreria' && $register !== $assigned, 403, 'Solo puedes consultar los reportes de tu caja asignada.');
        $filters['register'] = $register;
        $filters['annulment_movements'] = $area === 'contaduria';
        $rows = $filters['origin'] === 'v1' ? [] : ($kind === 'ventas' ? $this->sales($filters) : $this->receipts($filters));
        if ($filters['origin'] !== 'v2') {
            $legacy = $this->legacy->read($kind, $filters);
            foreach ($legacy as &$row) {
                if ($kind === 'ventas') {
                    $this->fiscal($row, $row['document']);
                }
            }
            unset($row);
            $rows = $kind === 'ventas' ? $this->identities->sales($rows, $legacy) : [...$rows, ...$legacy];
        }
        $this->require(count($rows) <= config('reports.max_documents'), 'Hay demasiados documentos. Reduce el período o selecciona una caja.');
        if ($area === 'contaduria') {
            $rows = $this->annulments->movements($rows, $filters, ['total', 'collected', 'credit', 'exempt', 'taxed', 'vat']);
            if ($filters['status'] === 'anulados') {
                $rows = array_values(array_filter($rows, fn (array $row): bool => $row['annulled']));
            }
        } else {
            $rows = array_values(array_filter($rows, fn (array $row): bool => $filters['status'] === 'todos' || $row['annulled'] === ($filters['status'] === 'anulados')));
            usort($rows, fn (array $a, array $b): int => [$a['date'], $a['register'], $a['source'], $a['id']] <=> [$b['date'], $b['register'], $b['source'], $b['id']]);
        }
        $summary = ['total' => 0, 'collected' => 0, 'credit' => 0, 'annulled' => 0, 'annulledAmount' => 0, 'unverified' => 0, 'methods' => [], 'origins' => []];
        foreach ($rows as $row) {
            if ($row['annulled'] && ($area !== 'contaduria' || ($row['reversal'] ?? false))) {
                $summary['annulled']++;
                $summary['annulledAmount'] += abs($row['total'] ?? 0);
            }
            if ($row['annulled'] && $area !== 'contaduria') {
                continue;
            }
            if ($row['paymentIssue'] !== null || ! empty($row['identityIssue'])) {
                $summary['unverified']++;
            } else {
                foreach (['total', 'collected', 'credit'] as $field) {
                    $summary[$field] += $row[$field];
                }
                foreach ($row['payments'] as $method => $amount) {
                    $summary['methods'][$method] = ($summary['methods'][$method] ?? 0) + $amount;
                }
                $summary['origins'][$row['source']] = ($summary['origins'][$row['source']] ?? 0) + $row['total'];
            }
        }
        ksort($summary['methods']);

        return ['kind' => $kind, 'area' => $area, 'filters' => $filters, 'rows' => $rows, 'summary' => $summary,
            'generatedAt' => now('America/El_Salvador')->format('d/m/Y H:i:s'), 'generatedBy' => $user->name,
            'title' => 'Reporte de '.$kind, 'methodLabels' => CashMovementCalculator::METHOD_LABELS];
    }

    /** @return Collection<int, stdClass> */
    private function records(Builder $query): Collection
    {
        $rows = $query->limit(config('reports.max_documents') + 1)->get();
        $this->require($rows->count() <= config('reports.max_documents'), 'Hay demasiados documentos. Reduce el período o selecciona una caja.');

        return $rows;
    }

    /** @param array<string, mixed> $filters
     * @return list<array<string, mixed>> */
    private function sales(array $filters): array
    {
        $query = DB::table('libreria.ventas as v')->join('libreria.venta_dtes as d', 'd.venta_id', '=', 'v.id')
            ->leftJoin('public.users as u', 'u.id', '=', 'd.user_id')->leftJoin('libreria.venta_invalidaciones as i', 'i.venta_dte_id', '=', 'd.id')
            ->select(['v.*', 'd.id as journal_id', 'd.documento', 'd.cliente', 'd.pagos as payment_data', 'd.transmision_estado', 'd.inventario_doc_id', 'u.name as operator', 'i.aplicada_at', 'i.confirmada_at']);
        $query->where('v.fecha', '<=', $filters['to'])->where(function ($query) use ($filters): void {
            $query->where('v.fecha', '>=', $filters['from']);
            if ($filters['annulment_movements']) {
                $query->orWhere('v.estado', 'ANULADO')->orWhereNotNull('i.aplicada_at')->orWhereNotNull('i.confirmada_at');
            }
        });
        if ($filters['register'] !== 'all') {
            $query->where('v.caja', $filters['register']);
        }
        $sales = $this->records($query->orderBy('v.id'));
        $details = $this->related('libreria.venta_detalles', 'venta_id', $this->ids($sales));
        $result = [];
        foreach ($sales as $sale) {
            $document = $this->json($sale->documento);
            $client = $this->json($sale->cliente);
            $row = $this->row('V2', $sale->id, $sale->fecha, $sale->caja, $sale->numero_control, $sale->uuidv4,
                $client['name'] ?? '', $sale->operator ?? 'Usuario eliminado', $sale->estado === 'ANULADO' || $sale->aplicada_at !== null || $sale->confirmada_at !== null,
                $sale->transmision_estado ?: 'PENDIENTE', $sale->total);
            $row['type'] = $sale->tipo_documento;
            $row['annulmentDate'] = $this->annulments->date($sale->confirmada_at ?? $sale->aplicada_at);
            $row['operation'] = (string) $sale->operacion;
            $row['student'] = $details->get($sale->id, collect())->pluck('carnet_estudiante')->filter()->unique()->implode(', ');
            $row['description'] = $details->get($sale->id, collect())->pluck('nombre')->implode('; ');
            $row['observation'] = $document['resumen']['observaciones'] ?? '';
            $row['lines'] = $details->get($sale->id, collect())->all();
            $row['inventoryId'] = $sale->inventario_doc_id;
            $row['references'] = array_values(array_unique(array_filter(array_column($this->json($sale->payment_data)['received'] ?? [], 'reference'))));
            $row['document'] = $document;
            $this->fiscal($row, $document);
            $this->payments($row, function () use ($sale): array {
                $payments = $this->json($sale->payment_data);
                $this->require(isset($payments['received']) && is_array($payments['received']), 'El documento no conserva sus medios de pago.');

                return $this->money->native($payments['received'], (string) ($payments['change'] ?? '0'), (string) $sale->total, (string) $sale->operacion);
            });
            $result[] = $row;
        }

        return $result;
    }

    /** @param array<string, mixed> $filters
     * @return list<array<string, mixed>> */
    private function receipts(array $filters): array
    {
        $query = DB::table('libreria.receipts')->where(function ($query) use ($filters): void {
            $query->where('created_at', '>=', CarbonImmutable::parse($filters['from'], 'America/El_Salvador')->startOfDay());
            if ($filters['annulment_movements']) {
                $query->orWhere('status', 'ANULADO');
            }
        })
            ->where('created_at', '<', CarbonImmutable::parse($filters['to'], 'America/El_Salvador')->addDay()->startOfDay());
        if ($filters['register'] !== 'all') {
            $query->where('register', $filters['register']);
        }
        $receipts = $this->records($query->orderBy('id'));
        $details = $this->related('libreria.receipt_lines', 'receipt_id', $this->ids($receipts));
        $payments = $this->related('libreria.receipt_payments', 'receipt_id', $this->ids($receipts));
        $result = [];
        foreach ($receipts as $receipt) {
            $row = $this->row('V2', $receipt->id, CarbonImmutable::parse($receipt->created_at)->setTimezone('America/El_Salvador')->toDateString(),
                $receipt->register, 'R-'.str_pad((string) $receipt->id, 8, '0', STR_PAD_LEFT), $receipt->uuid, $receipt->recipient_name,
                $receipt->operator_name, $receipt->status === 'ANULADO', $receipt->status, $receipt->total);
            $lines = $details->get($receipt->id, collect());
            $row['annulmentDate'] = $this->annulments->date($receipt->annulled_at);
            $row['lines'] = $lines->all();
            $row['description'] = $lines->pluck('description')->implode('; ');
            $row['references'] = $payments->get($receipt->id, collect())->pluck('reference')->filter()->unique()->values()->all();
            $row['observation'] = $receipt->observation ?? '';
            $row['student'] = $lines->map(fn (stdClass $line): mixed => $this->json($line->data)['student']['id'] ?? null)->filter()->unique()->implode(', ');
            $this->payments($row, fn (): array => $this->money->native($payments->get($receipt->id, collect())->map(fn (stdClass $p): array => ['method' => (string) $p->method, 'amount' => (string) $p->amount])->all(), (string) $receipt->change, (string) $receipt->total));
            $result[] = $row;
        }

        return $result;
    }

    /** @param list<int|string> $ids
     * @return Collection<array-key, Collection<int, stdClass>> */
    private function related(string $table, string $key, array $ids): Collection
    {
        $groups = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table($table)->whereIn($key, $chunk)->orderBy('id')->get() as $row) {
                $groups[$row->{$key}][] = $row;
            }
        }

        return collect($groups)->map(fn (array $rows): Collection => collect($rows));
    }

    /** @param Collection<int, stdClass> $rows
     * @return list<int> */
    private function ids(Collection $rows, string $column = 'id'): array
    {
        return array_values($rows->map(fn (stdClass $row): int => (int) $row->{$column})->all());
    }

    /** @return array<string, mixed> */
    private function row(string $source, int $id, string $date, string $register, string $number, string $uuid, string $client, string $operator, bool $annulled, string $state, mixed $total): array
    {
        return compact('source', 'id', 'date', 'register', 'number', 'uuid', 'client', 'operator', 'annulled') + [
            'state' => $annulled ? 'ANULADO' : $state, 'total' => is_numeric($total) ? $this->money->cents($total) : null,
            'identityIssue' => null, 'accountingIssue' => null, 'references' => [],
            'type' => '', 'student' => '', 'description' => '', 'observation' => '', 'payments' => [], 'collected' => null,
            'credit' => null, 'exempt' => null, 'taxed' => null, 'vat' => null, 'paymentIssue' => null, 'fiscalIssue' => null,
        ];
    }

    /** @param array<string, mixed> $row */
    private function payments(array &$row, \Closure $calculate): void
    {
        try {
            $money = $calculate();
            $this->require($this->money->cents($money['paid']) + $this->money->cents($money['receivable']) === $this->money->cents($money['total']), 'Los pagos y el crédito no concuerdan con el total.');
            $row['total'] = $this->money->cents($money['total']);
            $row['collected'] = $this->money->cents($money['paid']);
            $row['credit'] = $this->money->cents($money['receivable']);
            $row['payments'] = array_map($this->money->cents(...), $money['payments']);
        } catch (ValidationException $error) {
            $row['paymentIssue'] = implode(' ', array_merge(...array_values($error->errors())));
        } catch (MathException|\TypeError $error) {
            $row['paymentIssue'] = 'Los importes guardados no tienen un formato válido.';
        }
    }

    /** @param array<string, mixed> $row
     * @param array<string, mixed> $document */
    private function fiscal(array &$row, array $document): void
    {
        $summary = $document['resumen'] ?? [];
        if (! is_array($summary) || ! isset($summary['totalExenta'], $summary['totalGravada']) || ($document['_conflict'] ?? false)) {
            $row['fiscalIssue'] = 'No se conserva un detalle fiscal único y verificable.';

            return;
        }
        try {
            $identity = $document['identificacion'] ?? [];
            $this->require(! isset($identity['tipoDte']) || $identity['tipoDte'] === $row['type'], 'El tipo del contenido fiscal no coincide con el documento.');
            $this->require(! isset($identity['codigoGeneracion']) || $this->identity($identity['codigoGeneracion']) === $this->identity($row['uuid']), 'El código de generación del contenido fiscal no coincide.');
            $this->require(! isset($identity['numeroControl']) || $this->identity($identity['numeroControl']) === $this->identity($row['number']), 'El número de control del contenido fiscal no coincide.');
            $this->require(! isset($summary['montoTotalOperacion']) || $this->money->cents($summary['montoTotalOperacion']) === $row['total'], 'El importe fiscal no coincide con el documento.');
            $row['exempt'] = $this->money->cents($summary['totalExenta']) - $this->money->cents($summary['descuExenta'] ?? 0);
            $row['taxed'] = $this->money->cents($summary['totalGravada']) - $this->money->cents($summary['descuGravada'] ?? 0);
            $vat = 0;
            foreach ($summary['tributos'] ?? [] as $tax) {
                if (is_array($tax) && ($tax['codigo'] ?? null) === '20') {
                    $vat += $this->money->cents($tax['valor']);
                }
            }
            $row['vat'] = array_key_exists('totalIva', $summary) ? $this->money->cents($summary['totalIva']) : $vat;
            $tax = $row['type'] === '03' ? $row['vat'] : 0;
            $this->require($row['total'] === $row['exempt'] + $row['taxed'] + $tax, 'Los totales fiscales no coinciden con el documento.');
        } catch (ValidationException|MathException $error) {
            $row['exempt'] = $row['taxed'] = $row['vat'] = null;
            $row['fiscalIssue'] = 'Los totales fiscales guardados requieren revisión.';
        }
    }

    /** @return array<string, mixed> */
    private function json(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        try {
            $data = json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);

            return is_array($data) ? $data : [];
        } catch (JsonException) {
            return [];
        }
    }

    private function identity(?string $value): string
    {
        return strtolower(trim((string) $value));
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['report' => $message]);
        }
    }
}
