<?php

namespace App\Services\Libreria;

use App\Http\Middleware\ResolvePuntoVentaById;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use stdClass;
use Throwable;

class DteHistoryService
{
    public const STATES = ['ACEPTADO' => 'Aceptado', 'ANULADO' => 'Anulado', 'PENDIENTE' => 'Pendiente', 'RECHAZADO' => 'Rechazado', 'REVISION' => 'Requiere revisión'];

    public function __construct(private DteHistoryDocumentService $documents, private ResolvePuntoVentaById $points) {}

    public function globalAccess(User $user): bool
    {
        return $user->hasRole(['admin', 'contador']) && $user->can('libreria.dtes.ver_todos');
    }

    /** @param array<string, mixed> $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function search(User $user, array $filters, int $page = 1): LengthAwarePaginator
    {
        Gate::forUser($user)->authorize('libreria.dtes.ver');
        $data = Validator::make($filters, [
            'search' => ['nullable', 'string', 'max:150'], 'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...(! empty($filters['from']) ? ['after_or_equal:from'] : [])],
            'environment' => ['required', Rule::in(['00', '01'])],
            'status' => ['nullable', Rule::in(array_keys(self::STATES))],
            'register' => ['nullable', Rule::in(['all', 'P001', 'P002', 'P003', 'P004'])],
        ], ['after_or_equal' => 'La fecha final debe ser igual o posterior a la inicial.', 'date_format' => 'Revisa las fechas del período.'])->validate();
        $global = $this->globalAccess($user);
        $register = $global ? ($data['register'] ?? 'all') : $this->points->resolve(request());

        try {
            $db = DB::connection('dtesantacecilia');
            $revision = (string) ($db->table('public.dte_json')->max('id') ?? 0);
            $cache = Cache::store(config('libreria.dte_history_cache_store', 'file'));
            $baseKey = $this->cacheKey($db);
            $page = max(1, $page);
            $key = $baseKey.':page:'.hash('sha256', json_encode([$data, $register, $global, $page, $revision, $cache->get($baseKey.':generation')], JSON_THROW_ON_ERROR));
            $payload = $cache->remember($key, 30, function () use ($data, $global, $register, $revision, $page): array {
                $query = $this->canonical($revision, $data, $register, $global)->where(fn ($q) => $q->whereIn('type', ['01', '03'])->orWhere('type', ''))
                    ->where(fn ($q) => $q->where('environment', $data['environment'])->when($global, fn ($q) => $q->orWhere('environment', '')));
                if ($register !== 'all') {
                    $query->where('register', $register);
                }
                foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
                    if (! empty($data[$key])) {
                        $query->where(fn ($q) => $q->where('date', $operator, $data[$key])->when($global, fn ($q) => $q->orWhere('date', '')));
                    }
                }
                if (! empty($data['status'])) {
                    $query->where('state', $data['status']);
                }
                if (filled($data['search'] ?? null)) {
                    $term = '%'.$this->normalizeSearch($data['search']).'%';
                    $query->where(function ($q) use ($term): void {
                        foreach (['number', 'uuid', 'client'] as $column) {
                            $q->orWhereRaw($this->searchExpression($column).' LIKE ?', [$term]);
                        }
                    });
                }
                $rows = (clone $query)->select('documents.*')->selectRaw('COUNT(*) OVER () AS match_count')
                    ->orderByDesc('date')->orderByDesc('time')->orderByDesc('id')->offset(($page - 1) * 25)->limit(25)->get();
                $total = $rows->isEmpty() ? ($page === 1 ? 0 : $query->count()) : (int) $rows->first()->match_count;

                return ['rows' => $rows->map(fn (stdClass $row): array => (array) $row)->all(), 'total' => $total];
            });
            $result = new LengthAwarePaginator($payload['rows'], $payload['total'], 25, $page, ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'dtesPage']);
            $canPrint = $user->can('libreria.dtes.imprimir');

            return $result->through(fn (array $row): array => $this->present((object) $row, $canPrint));
        } catch (Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['source' => 'No se pudo consultar el almacén de DTE. Reintenta; no se han modificado documentos.']);
        }
    }

    /** @return array<string, mixed> */
    public function printing(User $user, int $id): array
    {
        Gate::forUser($user)->authorize('libreria.dtes.ver');
        Gate::forUser($user)->authorize('libreria.dtes.imprimir');
        try {
            $db = DB::connection('dtesantacecilia');
            $raw = $db->table('public.dte_json')->where('id', $id)->first();
        } catch (Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['source' => 'No se pudo consultar el DTE. Intenta nuevamente.']);
        }
        abort_if($raw === null, 404);
        $first = $this->documents->fromRow($raw);
        $global = $this->globalAccess($user);
        abort_unless($global || $first['register'] === $this->points->resolve(request()), 404);
        abort_unless(in_array($first['type'], ['01', '03'], true), 404);
        try {
            $copies = [];
            if ($first['uuid'] !== '') {
                $body = $this->jsonValue($db->getDriverName() === 'pgsql', $db->getDriverName() === 'pgsql' ? 'respuesta2' : "(CASE WHEN json_valid(respuesta2) THEN respuesta2 ELSE '{}' END)", 'body.identificacion.codigoGeneracion', true);
                foreach ($db->table('public.dte_json')->where(fn ($q) => $q->whereRaw('UPPER(TRIM(dte_id)) = ?', [$first['uuid']])->orWhereRaw("UPPER(TRIM($body)) = ?", [$first['uuid']]))->get() as $copy) {
                    $candidate = $this->documents->fromRow($copy);
                    if ($candidate['environment'] === $first['environment']) {
                        $copies[] = $candidate;
                    }
                }
            }
            $merged = $this->mergeCopies($copies ?: [$first])[0];
            $merged['state'] = $this->documents->state($merged);
            $data = $this->present((object) $merged, true);
        } catch (Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['source' => 'No se pudo verificar la copia fiscal del DTE. Intenta nuevamente.']);
        }
        abort_unless($global || $data['register'] === $this->points->resolve(request()), 404);
        if (! $data['canPrint']) {
            throw ValidationException::withMessages(['document' => $data['issue'] ?: 'Solo se imprimen DTE aceptados y anulados con una confirmación verificable de Hacienda.']);
        }
        $data['document'] = $merged['fiscal'];

        return $data;
    }

    public function refresh(User $user): void
    {
        Gate::forUser($user)->authorize('libreria.dtes.ver');
        $db = DB::connection('dtesantacecilia');
        $key = $this->cacheKey($db);
        $cache = Cache::store(config('libreria.dte_history_cache_store', 'file'));
        $cache->forget($key.':'.($db->table('public.dte_json')->max('id') ?? 0));
        $cache->put($key.':generation', (string) Str::uuid(), 300);
    }

    private function cacheKey(Connection $db): string
    {
        return 'dte-history-summary-v4:'.hash('sha256', json_encode([$db->getConfig('host'), $db->getConfig('port'), $db->getDatabaseName()], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function present(stdClass $row, bool $canPrint): array
    {
        $state = (string) $row->state;

        return [
            'id' => (int) $row->id, 'uuid' => $row->uuid, 'number' => $row->number, 'date' => $row->date, 'time' => $row->time,
            'type' => $row->type, 'environment' => $row->environment, 'client' => $row->client, 'register' => $row->register,
            'total' => $row->total, 'state' => $state, 'stateLabel' => self::STATES[$state], 'seal' => $row->seal,
            'issue' => $state === 'REVISION' ? 'Documento, identidad o respuesta de Hacienda inconsistentes. Requiere revisión antes de imprimir.' : null,
            'canPrint' => $canPrint && in_array($state, ['ACEPTADO', 'ANULADO'], true),
            'printUrl' => route('libreria.dtes.imprimir', (int) $row->id),
        ];
    }

    /** @param array<string, mixed> $filters */
    private function canonical(string $revision, array $filters, string $register, bool $global): Builder
    {
        $db = DB::connection('dtesantacecilia');
        $metadata = $this->metadata($db, $revision, $filters, $register, $global);
        $problem = "NOT fiscal_valid OR record_uuid <> uuid OR (response_uuid <> '' AND response_uuid <> uuid) OR (response_environment <> '' AND response_environment <> environment)";
        $state = "CASE WHEN ($problem) THEN 'REVISION'
            WHEN response_state = 'RECHAZADO' THEN CASE WHEN invalidated THEN 'REVISION' ELSE 'RECHAZADO' END
            WHEN error <> '' OR NOT reply_ok THEN 'REVISION'
            WHEN reply_ok AND response_state IN ('PROCESADO','RECIBIDO') AND seal <> '' AND response_uuid = uuid AND response_environment = environment
                THEN CASE WHEN invalidated THEN 'ANULADO' ELSE 'ACEPTADO' END
            WHEN response_state = '' AND NOT invalidated AND NOT processed THEN 'PENDIENTE' ELSE 'REVISION' END";
        $states = $db->query()->fromSub($metadata, 'metadata')->select('metadata.*')->selectRaw("$state AS state");

        return $db->query()->fromSub($states, 'documents');
    }

    /** @param array<string, mixed> $filters */
    private function metadata(Connection $db, string $revision, array $filters, string $register, bool $global): Builder
    {
        $pg = $db->getDriverName() === 'pgsql';
        $reply = $pg ? 'r.respuesta2' : "(CASE WHEN json_valid(r.respuesta2) THEN r.respuesta2 ELSE '{}' END)";
        $body = $this->jsonValue($pg, $reply, 'body');
        $complete = $pg
            ? 'jsonb_path_exists(r.respuesta2, \'$.body ? (@.emisor.type() == "object" && @.identificacion.type() == "object" && @.resumen.type() == "object" && @.cuerpoDocumento.type() == "array" && @.cuerpoDocumento.size() > 0)\')'
            : "(json_type($body, '$.emisor') = 'object' AND json_type($body, '$.identificacion') = 'object' AND json_type($body, '$.resumen') = 'object' AND json_type($body, '$.cuerpoDocumento') = 'array' AND json_array_length($body, '$.cuerpoDocumento') > 0)";
        $sourceUuid = 'UPPER(TRIM(COALESCE(NULLIF('.$this->jsonValue($pg, $body, 'identificacion.codigoGeneracion', true).", ''), r.dte_id, '')))";
        $exceptions = Cache::store(config('libreria.dte_history_cache_store', 'file'))->remember($this->cacheKey($db).':'.$revision, 30, function () use ($db, $pg, $complete, $sourceUuid): array {
            $duplicateUuids = $db->table('public.dte_json as r')->selectRaw("$sourceUuid AS uuid")
                ->whereRaw("$sourceUuid <> ''")->groupByRaw($sourceUuid)->havingRaw('COUNT(*) > 1')->pluck('uuid')->all();
            $recordDuplicates = $db->table('public.dte_json as r')->selectRaw('UPPER(TRIM(dte_id)) AS uuid')
                ->whereNotNull('dte_id')->groupByRaw('UPPER(TRIM(dte_id))')->havingRaw('COUNT(*) > 1')->pluck('uuid')->all();
            $duplicateUuids = array_values(array_unique([...$duplicateUuids, ...$recordDuplicates]));
            $fallbackRows = [];
            $completeIds = [];
            $fallbackQuery = $db->table('public.dte_json as r')->select('r.*')
                ->selectRaw('COALESCE('.$complete.', '.($pg ? 'FALSE' : '0').') AS listing_complete')
                ->where(function ($q) use ($complete, $pg, $sourceUuid, $duplicateUuids): void {
                    $q->whereRaw("NOT COALESCE($complete, ".($pg ? 'FALSE' : '0').')');
                    foreach (array_chunk($duplicateUuids, 500) as $uuids) {
                        $q->orWhereIn(DB::raw($sourceUuid), $uuids)->orWhereIn(DB::raw('UPPER(TRIM(r.dte_id))'), $uuids);
                    }
                });
            foreach ($fallbackQuery->orderBy('r.id')->lazyById(250, 'r.id', 'id') as $row) {
                $fallbackRows[$row->id] = $this->listingRow($row);
                if ($row->listing_complete) {
                    $completeIds[] = $row->id;
                }
            }
            $mismatched = array_filter($fallbackRows, fn ($row): bool => $row['uuid'] !== $row['record_uuid']);
            $uuids = array_values(array_unique(array_filter([...array_column($mismatched, 'uuid'), ...array_column($mismatched, 'record_uuid')])));
            foreach (array_chunk($uuids, 500) as $chunk) {
                foreach ($db->table('public.dte_json as r')->whereRaw($complete)->where(fn ($q) => $q->whereIn(DB::raw($sourceUuid), $chunk)->orWhereIn(DB::raw('UPPER(TRIM(r.dte_id))'), $chunk))->lazyById(250, 'r.id', 'id') as $row) {
                    if (! isset($fallbackRows[$row->id])) {
                        $fallbackRows[$row->id] = $this->listingRow($row);
                        $completeIds[] = $row->id;
                    }
                }
            }
            $duplicateIds = [];
            foreach ($this->identityGroups(array_values($fallbackRows)) as $group) {
                if (count($group) > 1) {
                    array_push($duplicateIds, ...array_column($group, 'id'));
                }
            }
            foreach (array_chunk($duplicateIds, 250) as $ids) {
                foreach ($db->table('public.dte_json')->whereIn('id', $ids)->get() as $row) {
                    $fallbackRows[$row->id]['fiscal'] = $this->documents->fromRow($row)['fiscal'];
                }
            }
            $rows = array_map(function (array $row): array {
                unset($row['fiscal']);

                return $row;
            }, $this->mergeCopies(array_values($fallbackRows)));

            return ['rows' => $rows, 'ids' => $completeIds];
        });
        $fallback = array_values(array_filter($exceptions['rows'], fn (array $row): bool => $this->inScope($row, $filters, $register, $global)));
        $uuid = $this->upperExpression($this->jsonText($pg, $body, 'identificacion.codigoGeneracion'));
        $number = $this->upperExpression($this->jsonText($pg, $body, 'identificacion.numeroControl'));
        $environment = $this->jsonText($pg, $body, 'identificacion.ambiente');
        $type = $this->jsonText($pg, $body, 'identificacion.tipoDte');
        $total = 'COALESCE(NULLIF('.$this->jsonText($pg, $body, 'resumen.totalPagar').", ''), NULLIF(".$this->jsonText($pg, $body, 'resumen.montoTotalOperacion').", ''))";
        $numberRegex = '^DTE-(01|03)-[A-Z0-9]{4}(P00[1-4])-[0-9]+$';
        $uuidRegex = '^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$';
        $register = 'CASE WHEN '.$this->matchesExpression($pg, $number, $numberRegex)." THEN SUBSTR($number, 12, 4) ELSE '' END";
        $expressions = [
            'id' => 'r.id', 'uuid' => $uuid, 'number' => $number, 'date' => $this->jsonText($pg, $body, 'identificacion.fecEmi'), 'time' => $this->jsonText($pg, $body, 'identificacion.horEmi'),
            'environment' => $environment, 'type' => $type, 'client' => $this->jsonText($pg, $body, 'receptor.nombre'), 'register' => $register, 'total' => $total,
            'record_uuid' => $this->upperExpression("COALESCE(r.dte_id, '')"), 'response_uuid' => $this->upperExpression($this->responseField($pg, $reply, 'codigoGeneracion')),
            'response_environment' => $this->responseField($pg, $reply, 'ambiente'), 'response_state' => $this->upperExpression($this->responseField($pg, $reply, 'estado')),
            'reply_ok' => '('.$this->jsonValue($pg, $reply, 'status', true).' IS NULL OR '.$this->jsonValue($pg, $reply, 'status', true)." = 'OK')",
            'seal' => 'TRIM(COALESCE(NULLIF('.$this->responseField($pg, $reply, 'selloRecibido').", ''), ".$this->responseField($pg, $reply, 'selloRecepcion').'))',
            'processed' => 'COALESCE(r.procesado, '.($pg ? 'FALSE' : '0').')',
            'invalidated' => 'COALESCE(r.invalidado, '.($pg ? 'FALSE' : '0').')', 'error' => "TRIM(COALESCE(r.error, ''))",
            'fiscal_valid' => '('.$this->matchesExpression($pg, $uuid, $uuidRegex)." AND $register <> '' AND $type IN ('01','03') AND SUBSTR($number,5,2) = $type AND $environment IN ('00','01') AND ".$this->matchesExpression($pg, "COALESCE($total, '')", '^[0-9]+([.][0-9]+)?$').' AND '.$this->matchesExpression($pg, $this->jsonText($pg, $body, 'identificacion.fecEmi'), DteHistoryDocumentService::DATE_PATTERN).' AND '.$this->matchesExpression($pg, $this->jsonText($pg, $body, 'identificacion.horEmi'), DteHistoryDocumentService::TIME_PATTERN).')',
        ];
        $query = $db->table('public.dte_json as r')->whereRaw($complete);
        foreach (array_chunk($exceptions['ids'], 500) as $ids) {
            $query->whereNotIn('r.id', $ids);
        }
        foreach ($expressions as $key => $expression) {
            $query->selectRaw($expression.' AS '.('"'.$key.'"'));
        }
        if ($fallback !== []) {
            $encoded = json_encode($fallback, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if ($pg) {
                $columns = [];
                foreach (array_keys($expressions) as $key) {
                    $type = match ($key) {
                        'id' => 'bigint', 'reply_ok', 'invalidated', 'processed', 'fiscal_valid' => 'boolean', default => 'text'
                    };
                    $columns[] = '"'.$key.'" '.$type;
                }
                $extra = $db->query()->fromRaw('jsonb_to_recordset(CAST(? AS jsonb)) AS f('.implode(', ', $columns).')', [$encoded])->select('f.*');
            } else {
                $extra = $db->query()->fromRaw('json_each(?) AS f', [$encoded]);
                foreach (array_keys($expressions) as $key) {
                    $extra->selectRaw("json_extract(f.value, '$.$key') AS ".('"'.$key.'"'));
                }
            }
            $query->unionAll($extra);
        }

        return $query;
    }

    /** @return array<string, mixed> */
    private function listingRow(stdClass $row): array
    {
        $data = $this->documents->fromRow($row);
        unset($data['document'], $data['issue']);
        $data['fiscal'] = null;

        return $data;
    }

    /** @param array<string, mixed> $row
     * @param array<string, mixed> $filters */
    private function inScope(array $row, array $filters, string $register, bool $global): bool
    {
        if ($register !== 'all' && $row['register'] !== $register) {
            return false;
        }
        if ($row['environment'] !== $filters['environment'] && ! ($global && $row['environment'] === '')) {
            return false;
        }
        if (! ($global && $row['date'] === '')) {
            if (! empty($filters['from']) && strcmp($row['date'], $filters['from']) < 0) {
                return false;
            }
            if (! empty($filters['to']) && strcmp($row['date'], $filters['to']) > 0) {
                return false;
            }
        }

        return true;
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function mergeCopies(array $rows): array
    {
        $groups = $this->identityGroups($rows);
        $result = [];
        $priority = ['ANULADO' => 0, 'ACEPTADO' => 1, 'REVISION' => 2, 'RECHAZADO' => 3, 'PENDIENTE' => 4];
        foreach ($groups as $copies) {
            usort($copies, fn ($a, $b): int => [$priority[$a['state']], $a['id']] <=> [$priority[$b['state']], $b['id']]);
            $selected = $copies[0];
            $conflict = false;
            foreach ($copies as $copy) {
                if ($copy['fiscal'] != $selected['fiscal'] || ! $copy['fiscal_valid'] || $copy['record_uuid'] !== $copy['uuid']
                    || ($copy['response_uuid'] !== '' && $copy['response_uuid'] !== $copy['uuid'])
                    || ($copy['response_environment'] !== '' && $copy['response_environment'] !== $copy['environment'])) {
                    $conflict = true;
                }
                $selected['invalidated'] = $selected['invalidated'] || $copy['invalidated'];
            }
            if ($conflict) {
                foreach ($copies as $copy) {
                    $copy['fiscal_valid'] = false;
                    unset($copy['state'], $copy['document'], $copy['issue']);
                    $result[] = $copy;
                }

                continue;
            }
            unset($selected['state'], $selected['document'], $selected['issue']);
            $result[] = $selected;
        }

        return $result;
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<list<array<string, mixed>>>
     */
    private function identityGroups(array $rows): array
    {
        $parents = array_keys($rows);
        $identities = [];
        foreach ($rows as $index => $row) {
            foreach (['uuid', 'record_uuid'] as $field) {
                if (! Str::isUuid($row[$field])) {
                    continue;
                }
                $key = $row['environment'].':'.$row[$field];
                if (isset($identities[$key])) {
                    $left = $this->identityRoot($parents, $index);
                    $right = $this->identityRoot($parents, $identities[$key]);
                    $parents[$right] = $left;
                } else {
                    $identities[$key] = $index;
                }
            }
        }
        $groups = [];
        foreach ($rows as $index => $row) {
            $root = $this->identityRoot($parents, $index);
            if (! isset($groups[$root])) {
                $groups[$root] = [];
            }
            $groups[$root][] = $row;
        }

        return array_values($groups);
    }

    /** @param array<int, int> $parents */
    private function identityRoot(array &$parents, int $index): int
    {
        $root = $index;
        while ($parents[$root] !== $root) {
            $root = $parents[$root];
        }
        while ($parents[$index] !== $index) {
            $next = $parents[$index];
            $parents[$index] = $root;
            $index = $next;
        }

        return $root;
    }

    /** @param literal-string $column
     * @return literal-string
     */
    private function jsonValue(bool $pg, string $column, string $path, bool $text = false): string
    {
        $paths = [
            'ambiente' => ['{ambiente}', '$.ambiente'],
            'apendice' => ['{apendice}', '$.apendice'],
            'body' => ['{body}', '$.body'],
            'body.identificacion.codigoGeneracion' => ['{body,identificacion,codigoGeneracion}', '$.body.identificacion.codigoGeneracion'],
            'body.respuestaHacienda.ambiente' => ['{body,respuestaHacienda,ambiente}', '$.body.respuestaHacienda.ambiente'],
            'body.respuestaHacienda.codigoGeneracion' => ['{body,respuestaHacienda,codigoGeneracion}', '$.body.respuestaHacienda.codigoGeneracion'],
            'body.respuestaHacienda.estado' => ['{body,respuestaHacienda,estado}', '$.body.respuestaHacienda.estado'],
            'body.respuestaHacienda.selloRecepcion' => ['{body,respuestaHacienda,selloRecepcion}', '$.body.respuestaHacienda.selloRecepcion'],
            'body.respuestaHacienda.selloRecibido' => ['{body,respuestaHacienda,selloRecibido}', '$.body.respuestaHacienda.selloRecibido'],
            'codigoGeneracion' => ['{codigoGeneracion}', '$.codigoGeneracion'],
            'cuerpoDocumento' => ['{cuerpoDocumento}', '$.cuerpoDocumento'],
            'documentoRelacionado' => ['{documentoRelacionado}', '$.documentoRelacionado'],
            'emisor' => ['{emisor}', '$.emisor'],
            'estado' => ['{estado}', '$.estado'],
            'extension' => ['{extension}', '$.extension'],
            'identificacion' => ['{identificacion}', '$.identificacion'],
            'identificacion.ambiente' => ['{identificacion,ambiente}', '$.identificacion.ambiente'],
            'identificacion.codigoGeneracion' => ['{identificacion,codigoGeneracion}', '$.identificacion.codigoGeneracion'],
            'identificacion.fecEmi' => ['{identificacion,fecEmi}', '$.identificacion.fecEmi'],
            'identificacion.horEmi' => ['{identificacion,horEmi}', '$.identificacion.horEmi'],
            'identificacion.numeroControl' => ['{identificacion,numeroControl}', '$.identificacion.numeroControl'],
            'identificacion.tipoDte' => ['{identificacion,tipoDte}', '$.identificacion.tipoDte'],
            'otrosDocumentos' => ['{otrosDocumentos}', '$.otrosDocumentos'],
            'receptor' => ['{receptor}', '$.receptor'],
            'receptor.nombre' => ['{receptor,nombre}', '$.receptor.nombre'],
            'respuestaHacienda.ambiente' => ['{respuestaHacienda,ambiente}', '$.respuestaHacienda.ambiente'],
            'respuestaHacienda.codigoGeneracion' => ['{respuestaHacienda,codigoGeneracion}', '$.respuestaHacienda.codigoGeneracion'],
            'respuestaHacienda.estado' => ['{respuestaHacienda,estado}', '$.respuestaHacienda.estado'],
            'respuestaHacienda.selloRecepcion' => ['{respuestaHacienda,selloRecepcion}', '$.respuestaHacienda.selloRecepcion'],
            'respuestaHacienda.selloRecibido' => ['{respuestaHacienda,selloRecibido}', '$.respuestaHacienda.selloRecibido'],
            'resumen' => ['{resumen}', '$.resumen'],
            'resumen.montoTotalOperacion' => ['{resumen,montoTotalOperacion}', '$.resumen.montoTotalOperacion'],
            'resumen.totalPagar' => ['{resumen,totalPagar}', '$.resumen.totalPagar'],
            'selloRecepcion' => ['{selloRecepcion}', '$.selloRecepcion'],
            'selloRecibido' => ['{selloRecibido}', '$.selloRecibido'],
            'status' => ['{status}', '$.status'],
            'ventaTercero' => ['{ventaTercero}', '$.ventaTercero'],
        ];
        if (! isset($paths[$path])) {
            throw new \InvalidArgumentException('Ruta fiscal no permitida.');
        }
        [$postgres, $sqlite] = $paths[$path];
        if ($pg && $column === "(r.respuesta2 #> '{body}')") {
            $column = 'r.respuesta2';
            $postgres = '{body,'.substr($postgres, 1);
        }

        return $pg ? "($column ".($text ? '#>>' : '#>')." '$postgres')" : "json_extract($column, '$sqlite')";
    }

    /** @param literal-string $column
     * @return literal-string
     */
    private function jsonText(bool $pg, string $column, string $path): string
    {
        return 'COALESCE('.$this->jsonValue($pg, $column, $path, true).", '')";
    }

    /** @param literal-string $value
     * @return literal-string
     */
    private function upperExpression(string $value): string
    {
        return "UPPER(TRIM($value))";
    }

    /** @param literal-string $value
     * @param  literal-string  $pattern
     * @return literal-string
     */
    private function matchesExpression(bool $pg, string $value, string $pattern): string
    {
        return "($value ".($pg ? '~' : 'REGEXP')." '$pattern')";
    }

    /** @param literal-string $reply
     * @return literal-string
     */
    private function responseField(bool $pg, string $reply, string $field): string
    {
        return 'COALESCE('.$this->jsonValue($pg, $reply, 'body.respuestaHacienda.'.$field, true).', '.$this->jsonValue($pg, $reply, 'respuestaHacienda.'.$field, true).', '.$this->jsonValue($pg, $reply, $field, true).", '')";
    }

    private function normalizeSearch(string $value): string
    {
        return strtr(mb_strtoupper(trim($value)), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
    }

    private function searchExpression(string $column): string
    {
        if (DB::connection('dtesantacecilia')->getDriverName() === 'pgsql') {
            return "TRANSLATE(UPPER($column), 'ÁÉÍÓÚÜÑ', 'AEIOUUN')";
        }

        return "normalize_search($column)";
    }
}
