<?php

namespace App\Services\Reports;

use App\Exceptions\VatBookReviewRequired;
use App\Models\User;
use App\Services\Libreria\DteHistoryDocumentService;
use App\Services\Libreria\ReceiptMoney;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class VatBookService
{
    private const AMOUNTS = ['nonSubject', 'exempt', 'taxed', 'vat', 'retention', 'perception', 'total'];

    public const SCOPE = 'Solo DTE 01 y 03. No incluye notas de crédito, notas de débito ni exportaciones. No es un archivo de carga de anexos F-07.';

    public function __construct(private DteHistoryDocumentService $documents, private VatBookDiagnosticService $diagnostics, private ReportAnnulmentService $annulments) {}

    /** @param array<string, mixed> $filters
     * @return array<string, mixed> */
    public function build(User $user, array $filters): array
    {
        $analysis = $this->analyze($user, $filters);
        if ($analysis['issues'] !== []) {
            $error = VatBookReviewRequired::withMessages(['vat_book_review' => 'Hay '.count($analysis['issues']).' documentos por revisar. '.$analysis['issues'][0]['messages'][0].' Abre «Revisar documentos» en el Libro de IVA.']);
            $error->review = $this->reviewResult($user, $filters, $analysis);
            throw $error;
        }
        $rows = $analysis['rows'];
        $excluded = $analysis['excluded'];
        $issuer = $analysis['issuer'];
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
            $daily = $this->daily($selected);
            $dailyTotals = array_column($daily, null, 'date');
            $withDailyTotals = [];
            $lastByDay = [];
            foreach ($selected as $index => $row) {
                $lastByDay[$row['date']] = $index;
            }
            foreach ($selected as $index => $row) {
                if ($lastByDay[$row['date']] === $index) {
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
            'count' => count(array_filter($selected, fn (array $row): bool => ! $row['reversal'])), 'annulled' => count(array_filter($selected, fn (array $row): bool => $row['reversal'])),
            'table' => $this->table($selected, $filters['document_type']), 'scope' => self::SCOPE];
    }

    /** @param array<string, mixed> $filters
     * @return array<string, mixed> */
    public function review(User $user, array $filters): array
    {
        $analysis = $this->analyze($user, $filters);

        return $this->reviewResult($user, $filters, $analysis);
    }

    /** @param array<string, mixed> $filters
     * @param array<string, mixed> $analysis
     * @return array<string, mixed> */
    private function reviewResult(User $user, array $filters, array $analysis): array
    {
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
        $annulmentDate = $row['invalidated'] ? $this->annulments->fiscalDate($raw) : null;
        abort_unless($row['environment'] === config('services.factec.environment', '00')
            && in_array($row['type'], $filters['document_type'] === '03' ? ['01', '03'] : ['01'], true)
            && (($row['date'] >= $filters['from'] && $row['date'] <= $filters['to'])
                || ($annulmentDate !== null && $annulmentDate >= $filters['from'] && $annulmentDate <= $filters['to'])), 404);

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
        $started = hrtime(true);
        $issues = [];
        $checked = 0;
        $documents = $this->read($filters, $issues, $checked);
        $validationTime = 0;
        $rows = [];
        $excluded = ['PENDIENTE' => 0, 'RECHAZADO' => 0];
        $issuer = null;
        foreach ($documents as $document) {
            $validationStarted = hrtime(true);
            if (isset($excluded[$document['state']])) {
                $excluded[$document['state']]++;
                $validationTime += hrtime(true) - $validationStarted;

                continue;
            }
            try {
                $this->require(in_array($document['state'], ['ACEPTADO', 'ANULADO'], true), 'El DTE '.$document['number'].' requiere revisar su identidad o confirmación de Hacienda antes de generar el libro.');
                $current = $document['fiscal']['emisor'];
                $this->require(! empty($current['nit']) && ! empty($current['nrc']), 'El DTE '.$document['number'].' no conserva el NIT y NRC del emisor.');
                $this->require($issuer === null || $issuer['nit'] === $current['nit'], 'Hay DTE de emisores diferentes. NIT esperado: '.($issuer['nit'] ?? '').'; recibido: '.$current['nit'].'. No es posible mezclarlos en el mismo libro.');
                $row = $this->row($document);
                $issuer ??= $current;
                foreach ($this->annulments->movements([$row], $filters, [...self::AMOUNTS, 'netTaxed']) as $movement) {
                    $rows[] = $movement;
                }
            } catch (ValidationException $error) {
                $issues[] = $this->diagnostics->issue($document, array_values(array_merge(...array_values($error->errors()))));
            }
            $validationTime += hrtime(true) - $validationStarted;
        }

        Log::channel('reports')->info('VAT_BOOK_ANALYSIS', [
            'user_id' => $user->id, 'from' => $filters['from'], 'to' => $filters['to'], 'document_type' => $filters['document_type'],
            'checked' => $checked, 'issues' => count($issues),
            'read_ms' => round((hrtime(true) - $started - $validationTime) / 1e6, 2),
            'validation_ms' => round($validationTime / 1e6, 2),
        ]);

        usort($rows, fn (array $a, array $b): int => [$a['sortDate'], $a['number'], $a['uuid'], $a['reversal']] <=> [$b['sortDate'], $b['number'], $b['uuid'], $b['reversal']]);

        return compact('rows', 'issues', 'excluded', 'issuer', 'checked');
    }

    /** @param array<string, mixed> $filters
     * @param list<array<string, mixed>> $issues
     * @return Generator<int, array<string, mixed>> */
    private function read(array $filters, array &$issues, int &$checked): Generator
    {
        try {
            $db = DB::connection('dtesantacecilia');
            $columns = array_values(array_intersect(['id', 'dte_id', 'resultado', 'respuesta2', 'respuesta_hacienda', 'procesado', 'invalidado', 'error', 'json_invalid', 'respuesta_invalid'],
                $db->getSchemaBuilder()->getColumnListing('public.dte_json')));
            $query = $db->table('public.dte_json')->where(function ($query) use ($db, $filters): void {
                foreach (['resultado' => 'identificacion', 'respuesta2' => 'body.identificacion'] as $column => $path) {
                    $date = $this->jsonText($db, $column, $path.'.fecEmi');
                    $query->orWhereRaw($date.' BETWEEN ? AND ?', [$filters['from'], $filters['to']]);
                }
                $query->orWhere('invalidado', true);
            });
            $recordIds = $query->orderBy('id')->limit(config('reports.max_documents') + 1)->pluck('id')->all();
            $this->require(count($recordIds) <= config('reports.max_documents'), 'Hay demasiados registros fiscales. Reduce el período del libro.');
            $keys = [];
            $controls = [];
            foreach (array_chunk($recordIds, 25) as $ids) {
                $records = $db->table('public.dte_json')->whereIn('id', $ids)->select($columns)->orderBy('id')->get();
                foreach ($records as $record) {
                    $row = $this->documents->fromRow($record);
                    $row['annulmentDate'] = $row['invalidated'] ? $this->annulments->fiscalDate($record) : null;
                    $types = $filters['document_type'] === '03' ? ['01', '03'] : ['01'];
                    if ($row['environment'] !== config('services.factec.environment', '00') || ! in_array($row['type'], $types, true)
                        || $row['date'] > $filters['to'] || ($row['date'] < $filters['from'] && (! $row['invalidated'] || ($row['annulmentDate'] !== null && ($row['annulmentDate'] < $filters['from'] || $row['annulmentDate'] > $filters['to']))))) {
                        continue;
                    }
                    if ($row['uuid'] === '') {
                        $checked++;
                        $issues[] = $this->diagnostics->issue($row, ['El registro fiscal #'.$row['id'].' no identifica su código de generación.']);

                        continue;
                    }
                    $keys[$row['uuid']] = true;
                    $controls[$row['number']][$row['uuid']] = true;
                }
            }
            unset($records, $record, $row);
            if ($keys === []) {
                return;
            }
            $copyIndex = $this->copyIndex($db, array_keys($keys));
            // Verify every stored copy, including copies whose date differs from the requested period.
            foreach (array_chunk(array_keys($keys), 50) as $uuids) {
                $groups = [];
                $copyIds = [];
                foreach ($uuids as $uuid) {
                    $this->require(isset($copyIndex[$uuid]), 'El documento fiscal '.$uuid.' cambió durante la consulta. Vuelve a revisar el período.');
                    foreach ($copyIndex[$uuid] as $id) {
                        $copyIds[$id] = $id;
                    }
                }
                $this->require(count($copyIds) <= config('reports.max_documents'), 'Hay demasiadas copias fiscales para verificar el libro. Reduce el período.');
                ksort($copyIds);
                foreach (array_chunk(array_values($copyIds), 25) as $ids) {
                    $copies = $db->table('public.dte_json')->whereIn('id', $ids)->select($columns)->orderBy('id')->get();
                    foreach ($copies as $copy) {
                        $row = $this->documents->fromRow($copy);
                        $row['annulmentDate'] = $row['invalidated'] ? $this->annulments->fiscalDate($copy) : null;
                        $key = in_array($row['uuid'], $uuids, true) ? $row['uuid'] : $row['record_uuid'];
                        if (in_array($key, $uuids, true) && $row['environment'] === config('services.factec.environment', '00')) {
                            $this->rememberCopy($groups, $key, $row);
                        }
                    }
                }
                unset($copies, $copy);
                foreach ($groups as $uuid => $group) {
                    $checked++;
                    $row = $group['confirmed'] ?? $group['first'];
                    $messages = $group['messages'];
                    if (count($controls[$row['number']] ?? []) > 1) {
                        $messages[] = 'El número de control '.$row['number'].' tiene más de un código de generación: '.implode(', ', array_keys($controls[$row['number']])).'.';
                    }
                    if ($group['confirmed'] !== null && $group['invalidated']) {
                        $row['state'] = 'ANULADO';
                        $dates = array_keys($group['dates']);
                        if (count($dates) > 1) {
                            $messages[] = 'Las copias conservan fechas de invalidación contradictorias.';
                        }
                        $row['annulmentDate'] = $dates[0] ?? null;
                    }
                    if ($messages !== []) {
                        $issues[] = $this->diagnostics->issue($row, $messages, $group['copies']);

                        continue;
                    }
                    yield $row;
                }
                unset($groups, $group, $row);
            }
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['report' => 'No se pudo consultar el almacén fiscal de DTE. No se generará un libro incompleto.']);
        }
    }

    /** @param list<string> $uuids
     * @return array<string, list<int>> */
    private function copyIndex(Connection $db, array $uuids): array
    {
        $expressions = ['stored_uuid' => 'UPPER(TRIM(dte_id))',
            'original_uuid' => 'UPPER(TRIM('.$this->jsonText($db, 'resultado', 'identificacion.codigoGeneracion').'))',
            'confirmed_uuid' => 'UPPER(TRIM('.$this->jsonText($db, 'respuesta2', 'body.identificacion.codigoGeneracion').'))'];
        $selection = json_encode($uuids, JSON_THROW_ON_ERROR);
        $setQuery = $db->getDriverName() === 'pgsql' ? 'SELECT jsonb_array_elements_text(?::jsonb)' : 'SELECT value FROM json_each(?)';
        $query = $db->table('public.dte_json')->select('id')->where(function ($query) use ($expressions, $selection, $setQuery): void {
            foreach ($expressions as $expression) {
                $query->orWhereRaw($expression.' IN ('.$setQuery.')', [$selection]);
            }
        });
        foreach ($expressions as $alias => $expression) {
            $query->selectRaw($expression.' AS '.$alias);
        }
        $limit = config('reports.max_documents') * 4;
        $copies = $query->orderBy('id')->limit($limit + 1)->get();
        $this->require($copies->count() <= $limit, 'Hay demasiadas copias fiscales para verificar el libro. Reduce el período.');
        $wanted = array_fill_keys($uuids, true);
        $index = [];
        foreach ($copies as $copy) {
            foreach (array_keys($expressions) as $field) {
                $uuid = $copy->{$field};
                if (isset($wanted[$uuid])) {
                    $index[$uuid][(int) $copy->id] = (int) $copy->id;
                }
            }
        }

        return array_map(fn (array $ids): array => array_values($ids), $index);
    }

    /** @param array<string, array<string, mixed>> $groups
     * @param array<string, mixed> $row */
    private function rememberCopy(array &$groups, string $uuid, array $row): void
    {
        $hash = hash('sha256', json_encode($this->canonical($row['fiscal']), JSON_THROW_ON_ERROR));
        $groups[$uuid] ??= ['first' => $row, 'hash' => $hash, 'confirmed' => null, 'messages' => [], 'copies' => [], 'dates' => [], 'invalidated' => false];
        $group = &$groups[$uuid];
        if ($row['uuid'] !== $uuid || $row['record_uuid'] !== $uuid || $hash !== $group['hash']) {
            $group['messages'][] = 'Hay copias contradictorias del DTE '.$uuid.' (registros #'.$group['first']['id'].' y #'.$row['id'].').';
            $group['messages'] = [...$group['messages'], ...$this->diagnostics->differences($group['first']['fiscal'], $row['fiscal'])];
        }
        if (in_array($row['state'], ['ACEPTADO', 'ANULADO'], true) && ($group['confirmed'] === null || $group['confirmed']['state'] !== 'ANULADO')) {
            $group['confirmed'] = $row;
        }
        if ($row['response_uuid'] !== '' && $row['response_uuid'] !== $uuid) {
            $group['messages'][] = 'La confirmación de Hacienda del registro #'.$row['id'].' no corresponde al DTE '.$uuid.'.';
        }
        if ($row['invalidated']) {
            $group['invalidated'] = true;
            if ($row['annulmentDate'] !== null) {
                $group['dates'][$row['annulmentDate']] = true;
            }
        }
        $group['copies'][] = $this->diagnostics->copy($row);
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

        return [...$amounts, 'date' => $document['date'], 'time' => $document['time'], 'type' => $document['type'],
            'annulmentDate' => $document['annulmentDate'] ?? null,
            'number' => $document['number'], 'uuid' => $document['uuid'], 'register' => $document['register'], 'annulled' => $annulled,
            'client' => $document['client'], 'nrc' => (string) ($fiscal['receptor']['nrc'] ?? ''),
            'concept' => implode('; ', array_column($fiscal['cuerpoDocumento'], 'descripcion')), 'thirdParty' => ! empty($fiscal['ventaTercero']),
            'netTaxed' => $amounts['taxed'] - ($document['type'] === '01' ? $amounts['vat'] : 0)];
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>> */
    private function daily(array $rows): array
    {
        usort($rows, fn (array $a, array $b): int => [$a['date'], $a['time'], $a['number'], $a['uuid'], $a['reversal']] <=> [$b['date'], $b['time'], $b['number'], $b['uuid'], $b['reversal']]);
        $groups = [];
        foreach ($rows as $row) {
            $key = $row['date'];
            if (! isset($groups[$key])) {
                $groups[$key] = [...$row, ...array_fill_keys(self::AMOUNTS, 0), 'first' => '', 'firstUuid' => '',
                    'firstClient' => $row['client'], 'firstConcept' => $row['concept'],
                    'last' => '', 'lastUuid' => '', 'documents' => 0, 'annulledCount' => 0];
            }
            if (! $row['reversal']) {
                if ($groups[$key]['first'] === '') {
                    $groups[$key]['first'] = $row['number'];
                    $groups[$key]['firstUuid'] = $row['uuid'];
                }
                $groups[$key]['last'] = $row['number'];
                $groups[$key]['lastUuid'] = $row['uuid'];
            }
            $groups[$key]['lastClient'] = $row['client'];
            $groups[$key]['lastConcept'] = $row['concept'];
            $groups[$key]['documents'] += (int) ! $row['reversal'];
            $groups[$key]['annulledCount'] += (int) $row['reversal'];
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
            $label = ($row['reversal'] ?? false) ? (($row['previousMonth'] ?? false) ? 'ANULACIÓN DE OTRO MES' : 'ANULACIÓN') : ($row['annulled'] ? 'ORIGINAL ANULADO' : '');
            $values = [(string) ($index + 1), CarbonImmutable::parse($row['date'])->format('d/m/Y'), $type];
            $values = $type === '03'
                ? [...$values, $row['number'], $row['uuid'], $row['nrc'], $row['client'].($label !== '' ? ' · '.$label.' · Emisión '.$row['originalDate'].' · Anulación '.$row['annulmentDate'] : '')]
                : [...$values, $row['number'], $row['uuid'], $row['nrc'], $row['client'].($label !== '' ? ' · '.$label.' · Emisión '.$row['originalDate'].' · Anulación '.$row['annulmentDate'] : ''), $row['concept']];
            foreach ($type === '03' ? self::AMOUNTS : ['nonSubject', 'exempt', 'taxed', 'vat'] as $field) {
                $values[] = ReceiptMoney::decimal($row[$field]);
            }
            if ($type === '01') {
                $values = [...$values, '0.00', ReceiptMoney::decimal($row['total'])];
            }
            $cells[] = $values;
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
