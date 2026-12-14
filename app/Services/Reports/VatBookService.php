<?php

namespace App\Services\Reports;

use App\Models\User;
use App\Services\Libreria\DteHistoryDocumentService;
use App\Services\Libreria\ReceiptMoney;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

class VatBookService
{
    private const AMOUNTS = ['nonSubject', 'exempt', 'taxed', 'vat', 'retention', 'perception', 'total'];

    public const SCOPE = 'Solo DTE 01 y 03. No incluye notas de crédito, notas de débito ni exportaciones. No es un archivo de carga de anexos F-07.';

    public function __construct(private DteHistoryDocumentService $documents, private VatBookDiagnosticService $diagnostics) {}

    /** @param array<string, mixed> $filters
     * @return array<string, mixed> */
    public function build(User $user, array $filters): array
    {
        $analysis = $this->analyze($user, $filters);
        if ($analysis['issues'] !== []) {
            throw ValidationException::withMessages(['vat_book_review' => 'Hay '.count($analysis['issues']).' documentos por revisar. '.$analysis['issues'][0]['messages'][0].' Abre «Revisar documentos» en el Libro de IVA.']);
        }
        $rows = $analysis['rows'];
        $excluded = $analysis['excluded'];
        $issuer = $analysis['issuer'];
        usort($rows, fn (array $a, array $b): int => [$a['date'], $a['number'], $a['uuid']] <=> [$b['date'], $b['number'], $b['uuid']]);
        $operations = $this->operations($rows);
        $selected = array_values(array_filter($rows, fn (array $row): bool => $row['type'] === $filters['document_type']));
        $totals = array_fill_keys(self::AMOUNTS, 0);
        foreach ($selected as $row) {
            foreach (self::AMOUNTS as $field) {
                $totals[$field] += $row[$field];
            }
        }
        $summaries = [];
        if ($filters['document_type'] === '01') {
            usort($selected, fn (array $a, array $b): int => [$a['date'], $a['time'], $a['number'], $a['uuid']] <=> [$b['date'], $b['time'], $b['number'], $b['uuid']]);
            $daily = $this->daily($selected);
            $dailyTotals = array_column($daily, null, 'date');
            $withDailyTotals = [];
            foreach ($selected as $index => $row) {
                if (($selected[$index + 1]['date'] ?? null) !== $row['date']) {
                    $row['dayTotal'] = array_intersect_key($dailyTotals[$row['date']], array_flip(self::AMOUNTS));
                }
                $withDailyTotals[] = $row;
            }
            $selected = $withDailyTotals;
            if (in_array($filters['include_daily_summary'] ?? false, [true, 1, '1'], true)) {
                $summaries[] = ['title' => 'Resumen por día', 'sheet' => 'Resumen diario', 'rows' => array_map(fn (array $row): array => [CarbonImmutable::parse($row['date'])->format('d/m/Y'),
                    (string) $row['documents'], (string) $row['annulledCount'], ReceiptMoney::decimal($row['nonSubject']), ReceiptMoney::decimal($row['exempt']),
                    ReceiptMoney::decimal($row['taxed']), ReceiptMoney::decimal($row['vat']), ReceiptMoney::decimal($row['total'])], $daily),
                    'headers' => ['Fecha', 'DTE', 'Anulados', 'No sujeto', 'Exento', 'Gravado (IVA incluido)', 'IVA incluido', 'Total'], 'moneyColumns' => range(4, 8)];
            }
            if (in_array($filters['include_dte_range'] ?? false, [true, 1, '1'], true)) {
                $summaries[] = ['title' => 'Primer y último DTE del día', 'sheet' => 'Primer y último DTE', 'rows' => array_map(fn (array $row): array => [CarbonImmutable::parse($row['date'])->format('d/m/Y'),
                    $row['first'], $row['firstUuid'], $row['last'], $row['lastUuid'], ReceiptMoney::decimal($row['nonSubject']), ReceiptMoney::decimal($row['exempt']),
                    ReceiptMoney::decimal($row['taxed']), ReceiptMoney::decimal($row['vat']), ReceiptMoney::decimal($row['total'])], $daily),
                    'headers' => ['Fecha', 'Primer DTE', 'Primer UUID', 'Último DTE', 'Último UUID', 'No sujeto', 'Exento', 'Gravado (IVA incluido)', 'IVA incluido', 'Total'], 'moneyColumns' => range(6, 10)];
            }
        }

        return ['title' => $filters['document_type'] === '03' ? 'Libro de Ventas al Contribuyente' : 'Libro de Ventas al Consumidor Final',
            'filters' => $filters, 'issuer' => $issuer, 'environment' => config('services.factec.environment', '00'),
            'generatedAt' => now('America/El_Salvador')->format('d/m/Y H:i:s'), 'generatedBy' => $user->name,
            'rows' => $selected, 'totals' => $totals, 'operations' => $operations, 'excluded' => $excluded, 'summaries' => $summaries,
            'count' => count($selected), 'annulled' => count(array_filter($selected, fn (array $row): bool => $row['annulled'])),
            'table' => $this->table($selected, $filters['document_type']), 'scope' => self::SCOPE];
    }

    /** @param array<string, mixed> $filters
     * @return array<string, mixed> */
    public function review(User $user, array $filters): array
    {
        $analysis = $this->analyze($user, $filters);

        return ['version' => 1, 'filters' => $filters, 'ready' => $analysis['issues'] === [], 'issues' => $analysis['issues'],
            'excluded' => $analysis['excluded'], 'checked' => $analysis['checked'], 'checkedAt' => now('America/El_Salvador')->format('d/m/Y H:i:s'),
            'checkedBy' => $user->name, 'scope' => self::SCOPE, 'environment' => config('services.factec.environment', '00')];
    }

    /** @param array<string, mixed> $filters
     * @return array<string, mixed> */
    public function document(User $user, array $filters, int $id): array
    {
        $this->authorizeFilters($user, $filters);
        try {
            $raw = DB::connection('dtesantacecilia')->table('public.dte_json')->where('id', $id)->first();
        } catch (Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['report' => 'No se pudo consultar el documento fiscal. Reintenta.']);
        }
        abort_if($raw === null, 404);
        $row = $this->documents->fromRow($raw);
        abort_unless($row['environment'] === config('services.factec.environment', '00')
            && in_array($row['type'], $filters['document_type'] === '03' ? ['01', '03'] : ['01'], true)
            && $row['date'] >= $filters['from'] && $row['date'] <= $filters['to'], 404);

        return [...$this->diagnostics->issue($row, []), 'document' => $row['document']];
    }

    /** @param array<string, mixed> $filters */
    private function authorizeFilters(User $user, array $filters): void
    {
        Gate::forUser($user)->authorize('contaduria.reportes.ventas');
        $this->require(in_array($filters['document_type'] ?? '', ['01', '03'], true), 'Selecciona DTE 01 o DTE 03.');
        $from = CarbonImmutable::parse($filters['from'], 'America/El_Salvador');
        $to = CarbonImmutable::parse($filters['to'], 'America/El_Salvador');
        $this->require($from <= $to && $from->diffInDays($to) < config('reports.max_days'), 'Selecciona un período de hasta '.config('reports.max_days').' días.');
    }

    /** @param array<string, mixed> $filters
     * @return array<string, mixed> */
    private function analyze(User $user, array $filters): array
    {
        $this->authorizeFilters($user, $filters);
        $issues = [];
        $documents = $this->read($filters, $issues);
        $checked = count($documents) + count($issues);
        $rows = [];
        $excluded = ['PENDIENTE' => 0, 'RECHAZADO' => 0];
        $issuer = null;
        foreach ($documents as $document) {
            if (isset($excluded[$document['state']])) {
                $excluded[$document['state']]++;

                continue;
            }
            try {
                $this->require(in_array($document['state'], ['ACEPTADO', 'ANULADO'], true), 'El DTE '.$document['number'].' requiere revisar su identidad o confirmación de Hacienda antes de generar el libro.');
                $current = $document['fiscal']['emisor'];
                $this->require(! empty($current['nit']) && ! empty($current['nrc']), 'El DTE '.$document['number'].' no conserva el NIT y NRC del emisor.');
                $this->require($issuer === null || $issuer['nit'] === $current['nit'], 'Hay DTE de emisores diferentes. NIT esperado: '.($issuer['nit'] ?? '').'; recibido: '.$current['nit'].'. No es posible mezclarlos en el mismo libro.');
                $row = $this->row($document);
                $issuer ??= $current;
                $rows[] = $row;
            } catch (ValidationException $error) {
                $issues[] = $this->diagnostics->issue($document, array_values(array_merge(...array_values($error->errors()))));
            }
        }

        return compact('rows', 'issues', 'excluded', 'issuer', 'checked');
    }

    /** @param array<string, mixed> $filters
     * @param list<array<string, mixed>> $issues
     * @return list<array<string, mixed>> */
    private function read(array $filters, array &$issues): array
    {
        try {
            $db = DB::connection('dtesantacecilia');
            $query = $db->table('public.dte_json')->where(function ($query) use ($db, $filters): void {
                foreach (['resultado' => 'identificacion', 'respuesta2' => 'body.identificacion'] as $column => $path) {
                    $date = $this->jsonText($db, $column, $path.'.fecEmi');
                    $query->orWhereRaw($date.' BETWEEN ? AND ?', [$filters['from'], $filters['to']]);
                }
            });
            $records = $query->orderBy('id')->limit(config('reports.max_documents') + 1)->get();
            $this->require($records->count() <= config('reports.max_documents'), 'Hay demasiados registros fiscales. Reduce el período del libro.');
            $groups = [];
            foreach ($records as $record) {
                $row = $this->documents->fromRow($record);
                $types = $filters['document_type'] === '03' ? ['01', '03'] : ['01'];
                if ($row['environment'] !== config('services.factec.environment', '00') || ! in_array($row['type'], $types, true)
                    || $row['date'] < $filters['from'] || $row['date'] > $filters['to']) {
                    continue;
                }
                if ($row['uuid'] === '') {
                    $issues[] = $this->diagnostics->issue($row, ['El registro fiscal #'.$row['id'].' no identifica su código de generación.']);

                    continue;
                }
                $groups[$row['uuid']][$row['id']] = $row;
            }
            // Verify every stored copy, including copies whose date differs from the requested period.
            foreach (array_chunk(array_keys($groups), 250) as $uuids) {
                $copies = $db->table('public.dte_json')->where(function ($query) use ($db, $uuids): void {
                    $query->whereIn(DB::raw('UPPER(TRIM(dte_id))'), $uuids);
                    foreach (['resultado' => 'identificacion', 'respuesta2' => 'body.identificacion'] as $column => $path) {
                        $query->orWhereIn(DB::raw('UPPER(TRIM('.$this->jsonText($db, $column, $path.'.codigoGeneracion').'))'), $uuids);
                    }
                })->orderBy('id')->limit(config('reports.max_documents') + 1)->get();
                $this->require($copies->count() <= config('reports.max_documents'), 'Hay demasiadas copias fiscales para verificar el libro. Reduce el período.');
                foreach ($copies as $copy) {
                    $row = $this->documents->fromRow($copy);
                    $key = isset($groups[$row['uuid']]) ? $row['uuid'] : $row['record_uuid'];
                    if (isset($groups[$key]) && $row['environment'] === config('services.factec.environment', '00')) {
                        $groups[$key][$row['id']] = $row;
                    }
                }
            }
            $result = [];
            $controls = [];
            foreach ($groups as $uuid => $copies) {
                $first = reset($copies);
                $confirmed = null;
                $messages = [];
                foreach ($copies as $copy) {
                    if ($copy['uuid'] !== $uuid || $copy['record_uuid'] !== $uuid || $this->canonical($first['fiscal']) !== $this->canonical($copy['fiscal'])) {
                        $messages[] = 'Hay copias contradictorias del DTE '.$uuid.' (registros #'.$first['id'].' y #'.$copy['id'].').';
                        $messages = [...$messages, ...$this->diagnostics->differences($first['fiscal'], $copy['fiscal'])];
                    }
                    if (in_array($copy['state'], ['ACEPTADO', 'ANULADO'], true)) {
                        $confirmed = ($confirmed !== null && $confirmed['state'] === 'ANULADO') ? $confirmed : $copy;
                    }
                    if ($copy['response_uuid'] !== '' && $copy['response_uuid'] !== $uuid) {
                        $messages[] = 'La confirmación de Hacienda del registro #'.$copy['id'].' no corresponde al DTE '.$uuid.'.';
                    }
                }
                if ($messages !== []) {
                    $issues[] = $this->diagnostics->issue($first, $messages, array_values($copies));

                    continue;
                }
                $row = $confirmed ?? $first;
                if ($confirmed !== null && array_filter($copies, fn (array $copy): bool => $copy['invalidated'])) {
                    $row['state'] = 'ANULADO';
                }
                $controls[$row['number']][] = $uuid;
                $result[] = $row;
            }
            foreach ($result as $index => $row) {
                if (count(array_unique($controls[$row['number']])) > 1) {
                    $issues[] = $this->diagnostics->issue($row, ['El número de control '.$row['number'].' tiene más de un código de generación: '.implode(', ', $controls[$row['number']]).'.']);
                    unset($result[$index]);
                }
            }

            return array_values($result);
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['report' => 'No se pudo consultar el almacén fiscal de DTE. No se generará un libro incompleto.']);
        }
    }

    /** @param literal-string $column
     * @param literal-string $path
     * @return literal-string */
    private function jsonText(Connection $db, string $column, string $path): string
    {
        $paths = match ($path) {
            'identificacion.fecEmi' => ['{identificacion,fecEmi}', '$.identificacion.fecEmi'],
            'body.identificacion.fecEmi' => ['{body,identificacion,fecEmi}', '$.body.identificacion.fecEmi'],
            'identificacion.codigoGeneracion' => ['{identificacion,codigoGeneracion}', '$.identificacion.codigoGeneracion'],
            'body.identificacion.codigoGeneracion' => ['{body,identificacion,codigoGeneracion}', '$.body.identificacion.codigoGeneracion'],
            default => throw new \LogicException('Ruta fiscal no permitida.'),
        };

        return $db->getDriverName() === 'pgsql'
            ? '('.$column."::jsonb #>> '".$paths[0]."')"
            : 'json_extract(CASE WHEN json_valid('.$column.') THEN '.$column." ELSE '{}' END, '".$paths[1]."')";
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return is_int($value) || is_float($value) ? (string) $value : $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->canonical(...), $value);
    }

    /** @param array<string, mixed> $document
     * @return array<string, mixed> */
    private function row(array $document): array
    {
        $fiscal = $document['fiscal'];
        $summary = $fiscal['resumen'];
        $amounts = [];
        foreach (['nonSubject' => 'totalNoSuj', 'exempt' => 'totalExenta', 'taxed' => 'totalGravada', 'total' => 'totalPagar'] as $field => $key) {
            $this->require(is_numeric($summary[$key] ?? null), 'El DTE '.$document['number'].' no conserva el importe '.$key.'.');
            $amounts[$field] = ReceiptMoney::cents($summary[$key]);
        }
        foreach (['nonSubject' => 'descuNoSuj', 'exempt' => 'descuExenta', 'taxed' => 'descuGravada'] as $field => $key) {
            $amounts[$field] -= ReceiptMoney::cents($summary[$key] ?? 0);
        }
        $vat = 0;
        foreach ($summary['tributos'] ?? [] as $tax) {
            $this->require(($tax['codigo'] ?? '') === '20' || ReceiptMoney::cents($tax['valor'] ?? 0) === 0, 'El DTE '.$document['number'].' contiene tributos adicionales que requieren revisión para este formato.');
            if (($tax['codigo'] ?? '') === '20') {
                $vat += ReceiptMoney::cents($tax['valor']);
            }
        }
        if ($document['type'] === '01') {
            $this->require(is_numeric($summary['totalIva'] ?? null), 'El DTE '.$document['number'].' no conserva el IVA incluido.');
            $vat = ReceiptMoney::cents($summary['totalIva']);
        }
        $amounts['vat'] = $vat;
        $amounts['retention'] = ReceiptMoney::cents($summary['ivaRete1'] ?? 0);
        $amounts['perception'] = ReceiptMoney::cents($summary['ivaPerci1'] ?? 0);
        $gross = $amounts['nonSubject'] + $amounts['exempt'] + $amounts['taxed'] + ($document['type'] === '03' ? $vat : 0);
        $this->require($gross === ReceiptMoney::cents($summary['montoTotalOperacion'] ?? null)
            && $amounts['total'] === $gross + $amounts['perception'] - $amounts['retention'] - ReceiptMoney::cents($summary['reteRenta'] ?? 0) + ReceiptMoney::cents($summary['totalNoGravado'] ?? 0)
            && min($amounts) >= 0 && ($document['type'] !== '01' || $vat <= $amounts['taxed']), 'Los importes fiscales del DTE '.$document['number'].' no concuerdan. Revisa el documento antes de generar el libro.');
        $annulled = $document['state'] === 'ANULADO';
        if ($annulled) {
            $amounts = array_fill_keys(self::AMOUNTS, 0);
        }

        return [...$amounts, 'date' => $document['date'], 'time' => $document['time'], 'type' => $document['type'],
            'number' => $document['number'], 'uuid' => $document['uuid'], 'register' => $document['register'], 'annulled' => $annulled,
            'client' => $annulled && $document['type'] === '03' ? 'ANULADO' : $document['client'], 'nrc' => (string) ($fiscal['receptor']['nrc'] ?? ''),
            'concept' => implode('; ', array_column($fiscal['cuerpoDocumento'], 'descripcion')), 'thirdParty' => ! empty($fiscal['ventaTercero']),
            'netTaxed' => $amounts['taxed'] - ($document['type'] === '01' ? $amounts['vat'] : 0)];
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>> */
    private function daily(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $key = $row['date'];
            if (! isset($groups[$key])) {
                $groups[$key] = [...$row, ...array_fill_keys(self::AMOUNTS, 0), 'first' => $row['number'], 'firstUuid' => $row['uuid'],
                    'firstClient' => $row['client'], 'firstConcept' => $row['concept'],
                    'last' => $row['number'], 'lastUuid' => $row['uuid'], 'documents' => 0, 'annulledCount' => 0];
            }
            $groups[$key]['last'] = $row['number'];
            $groups[$key]['lastUuid'] = $row['uuid'];
            $groups[$key]['lastClient'] = $row['client'];
            $groups[$key]['lastConcept'] = $row['concept'];
            $groups[$key]['documents']++;
            $groups[$key]['annulledCount'] += (int) $row['annulled'];
            foreach (self::AMOUNTS as $field) {
                $groups[$key][$field] += $row[$field];
            }
        }

        return array_values($groups);
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<array{label: string, values: list<int|null>}> */
    private function operations(array $rows): array
    {
        $result = [];
        foreach (['taxed' => 'Gravadas', 'exempt' => 'Exentas', 'nonSubject' => 'No Sujetas'] as $field => $label) {
            $subtotal = array_fill(0, 5, 0);
            foreach (['03' => 'Contribuyentes', '01' => 'Consumidores'] as $type => $recipient) {
                $values = array_fill(0, 5, 0);
                foreach ($rows as $row) {
                    if ($row['type'] !== (string) $type) {
                        continue;
                    }
                    $offset = $row['thirdParty'] ? 2 : 0;
                    $values[$offset] += $field === 'taxed' ? $row['netTaxed'] : $row[$field];
                    if ($field === 'taxed') {
                        $values[$offset + 1] += $row['vat'];
                        $values[4] += $row['retention'];
                    }
                }
                $result[] = ['label' => 'Ventas Internas '.$label.' a '.$recipient, 'values' => $values];
                $result[] = ['label' => 'Devoluciones Internas '.$label.' a '.$recipient, 'values' => array_fill(0, 5, null)];
                foreach ($values as $i => $value) {
                    $subtotal[$i] += $value;
                }
            }
            $result[] = ['label' => 'TOTAL Operaciones Internas '.$label.' incluidas', 'values' => $subtotal];
        }
        $result[] = ['label' => 'Ventas por Exportación (fuera del alcance)', 'values' => array_fill(0, 5, null)];
        $result[] = ['label' => 'Devoluciones por Exportación (fuera del alcance)', 'values' => array_fill(0, 5, null)];
        $total = array_fill(0, 5, 0);
        foreach ($rows as $row) {
            $offset = $row['thirdParty'] ? 2 : 0;
            $total[$offset] += $row['netTaxed'] + $row['exempt'] + $row['nonSubject'];
            $total[$offset + 1] += $row['vat'];
            $total[4] += $row['retention'];
        }
        $result[] = ['label' => 'TOTAL Operaciones de Venta incluidas (01 y 03)', 'values' => $total];

        return $result;
    }

    /** @param list<array<string, mixed>> $rows
     * @return array{headers: list<string>, rows: list<list<string|null>>, moneyColumns: list<int>} */
    private function table(array $rows, string $type): array
    {
        $headers = $type === '03'
            ? ['#', 'Fecha', 'Doc', 'Número de control', 'Código de Generación', 'NRC', 'Cliente', 'Sub-Total No Sujeto', 'Sub-Total Exento', 'Sub-Total Gravado', 'IVA', 'Retención', 'Percepción', 'Total']
            : ['#', 'Fecha', 'Doc', 'Número', 'Código de Generación', 'NRC / Carné Exen.', 'Cliente', 'Concepto', 'Interno No Sujeto', 'Interno Exento', 'Interno Gravado (IVA incluido)', 'IVA incluido', 'Exportación', 'Total'];
        $cells = [];
        foreach ($rows as $index => $row) {
            $values = [(string) ($index + 1), CarbonImmutable::parse($row['date'])->format('d/m/Y'), $type];
            $values = $type === '03'
                ? [...$values, $row['number'], $row['uuid'], $row['nrc'], $row['client']]
                : [...$values, $row['number'], $row['uuid'], $row['nrc'], $row['client'].($row['annulled'] ? ' (ANULADO)' : ''), $row['concept']];
            foreach ($type === '03' ? self::AMOUNTS : ['nonSubject', 'exempt', 'taxed', 'vat'] as $field) {
                $values[] = ReceiptMoney::decimal($row[$field]);
            }
            if ($type === '01') {
                $values = [...$values, '0.00', ReceiptMoney::decimal($row['total'])];
            }
            $cells[] = $values;
            if ($type === '01' && isset($row['dayTotal'])) {
                $day = $row['dayTotal'];
                $cells[] = ['TOTAL DEL DÍA '.CarbonImmutable::parse($row['date'])->format('d/m/Y'), ...array_fill(0, 7, ''),
                    ReceiptMoney::decimal($day['nonSubject']), ReceiptMoney::decimal($day['exempt']), ReceiptMoney::decimal($day['taxed']),
                    ReceiptMoney::decimal($day['vat']), '0.00', ReceiptMoney::decimal($day['total'])];
            }
        }

        return ['headers' => $headers, 'rows' => $cells, 'moneyColumns' => $type === '03' ? range(8, 14) : range(9, 14)];
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['report' => $message]);
        }
    }
}
