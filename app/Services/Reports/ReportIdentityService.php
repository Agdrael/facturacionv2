<?php

namespace App\Services\Reports;

use App\Services\Libreria\ReceiptMoney;
use Illuminate\Support\Facades\DB;
use stdClass;

class ReportIdentityService
{
    public static function normalize(mixed $value): string
    {
        return mb_strtolower(trim((string) $value));
    }

    /** @param list<array<string, mixed>> $native
     * @param  list<array<string, mixed>>  $legacy
     * @return list<array<string, mixed>>
     */
    public function sales(array $native, array $legacy): array
    {
        $lookup = $this->nativeIdentities($legacy);
        $selected = [];
        foreach ($native as $index => $row) {
            $selected[$row['id']] = $index;
        }
        $groups = $this->groupIdentities($legacy);
        $result = [];
        foreach ($groups as $copies) {
            usort($copies, fn ($a, $b): int => [$a['annulled'], $a['id']] <=> [$b['annulled'], $b['id']]);
            $row = $copies[0];
            $conflict = false;
            $matches = [];
            foreach ($copies as $copy) {
                if (! $this->same($row, $copy) || $row['annulled'] !== $copy['annulled']) {
                    $conflict = true;
                }
                foreach (['uuid' => $copy['uuid'], 'number' => $copy['number']] as $field => $value) {
                    foreach ($lookup[$field][self::normalize($value)] ?? [] as $match) {
                        $matches[$match->sale_id] = $match;
                    }
                }
            }
            if (count($matches) === 1) {
                $match = array_values($matches)[0];
                foreach ($copies as $copy) {
                    $conflict = $conflict || ! $this->same($copy, ['uuid' => $match->codigo_generacion, 'number' => $match->numero_control, 'type' => $match->tipo_documento, 'total' => ReceiptMoney::cents($match->total), 'document' => json_decode($match->documento, true)]);
                }
                if (! $conflict) {
                    continue;
                }
            } elseif (count($matches) > 1) {
                $conflict = true;
            }
            if ($conflict) {
                $message = 'Identidad duplicada o contradictoria entre documentos. Revisa UUID, número de control e importes.';
                foreach ($matches as $match) {
                    if (isset($selected[$match->sale_id])) {
                        $native[$selected[$match->sale_id]]['identityIssue'] = $message;
                    }
                }
                foreach ($copies as $copy) {
                    $copy['identityIssue'] = $message;
                    $result[] = $copy;
                }

                continue;
            }
            $result[] = $row;
        }

        return [...$native, ...$result];
    }

    /** @param list<array<string, mixed>> $rows
     * @return list<list<array<string, mixed>>>
     */
    private function groupIdentities(array $rows): array
    {
        $parents = array_keys($rows);
        $identities = [];
        foreach ($rows as $index => $row) {
            foreach (['uuid', 'number'] as $field) {
                $value = self::normalize($row[$field]);
                if ($value === '') {
                    continue;
                }
                $key = $field.':'.$value;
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

    /** @param list<array<string, mixed>> $legacy
     * @return array<string, array<string, list<stdClass>>>
     */
    private function nativeIdentities(array $legacy): array
    {
        $index = ['uuid' => [], 'number' => []];
        foreach (['uuid' => 'd.codigo_generacion', 'number' => 'd.numero_control'] as $key => $column) {
            $values = array_values(array_unique(array_filter(array_map(fn ($row): string => self::normalize($row[$key]), $legacy))));
            foreach (array_chunk($values, 500) as $chunk) {
                $rows = DB::table('libreria.venta_dtes as d')->join('libreria.ventas as v', 'v.id', '=', 'd.venta_id')
                    ->whereIn(DB::raw('LOWER(TRIM(CAST('.$column.' AS VARCHAR)))'), $chunk)
                    ->get(['v.id as sale_id', 'v.total', 'v.tipo_documento', 'd.codigo_generacion', 'd.numero_control', 'd.documento']);
                foreach ($rows as $row) {
                    $identity = self::normalize($key === 'uuid' ? $row->codigo_generacion : $row->numero_control);
                    $index[$key][$identity][] = $row;
                }
            }
        }

        return $index;
    }

    /** @param array<string, mixed> $a
     * @param  array<string, mixed>  $b
     */
    private function same(array $a, array $b): bool
    {
        $uuidA = self::normalize($a['uuid']);
        $uuidB = self::normalize($b['uuid']);
        $numberA = self::normalize($a['number']);
        $numberB = self::normalize($b['number']);

        return ! ($uuidA !== '' && $uuidB !== '' && $uuidA !== $uuidB)
            && $numberA !== '' && $numberA === $numberB
            && $a['total'] !== null && $a['total'] === $b['total']
            && $a['type'] !== '' && $a['type'] === $b['type']
            && (($uuidA !== '' && $uuidB !== '') || $this->hasFiscalProof($a['document'] ?? [], $b['document'] ?? []))
            && $this->sameFiscalData($a['document'] ?? [], $b['document'] ?? []);
    }

    /** @param array<string, mixed> $a
     * @param  array<string, mixed>  $b
     */
    private function hasFiscalProof(array $a, array $b): bool
    {
        foreach ([$a, $b] as $document) {
            if (empty($document['identificacion']['tipoDte']) || ! isset($document['resumen']['montoTotalOperacion']) || empty($document['cuerpoDocumento'])) {
                return false;
            }
            foreach ($document['cuerpoDocumento'] as $line) {
                if (! is_array($line) || count(array_intersect_key($line, array_flip(['tipoItem', 'codigo', 'cantidad', 'ventaExenta', 'ventaGravada']))) !== 5) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @param array<string, mixed>|null $a
     * @param  array<string, mixed>|null  $b
     */
    private function sameFiscalData(?array $a, ?array $b): bool
    {
        if (($a['_conflict'] ?? false) || ($b['_conflict'] ?? false)) {
            return false;
        }
        if (empty($a) || empty($b)) {
            return true;
        }
        foreach (['identificacion' => ['ambiente', 'tipoDte', 'fecEmi'], 'emisor' => ['nit'], 'receptor' => ['tipoDocumento', 'numDocumento', 'nit'],
            'resumen' => ['totalExenta', 'totalGravada', 'totalNoSuj', 'totalDescu', 'totalIva', 'montoTotalOperacion', 'totalPagar', 'tributos']] as $section => $fields) {
            if (! is_array($a[$section] ?? []) || ! is_array($b[$section] ?? [])) {
                return false;
            }
            $left = array_intersect_key($a[$section] ?? [], array_flip($fields));
            $right = array_intersect_key($b[$section] ?? [], array_flip($fields));
            if (array_intersect_key($left, $right) != array_intersect_key($right, $left)) {
                return false;
            }
        }
        $left = $a['cuerpoDocumento'] ?? [];
        $right = $b['cuerpoDocumento'] ?? [];
        if (! is_array($left) || ! is_array($right)) {
            return false;
        }
        if ($left !== [] && $right !== []) {
            if (count($left) !== count($right)) {
                return false;
            }
            $fields = array_flip(['tipoItem', 'codigo', 'cantidad', 'precioUni', 'montoDescu', 'ventaNoSuj', 'ventaExenta', 'ventaGravada']);
            foreach ($left as $index => $line) {
                $other = $right[$index] ?? [];
                if (! is_array($line) || ! is_array($other)) {
                    return false;
                }
                if (array_intersect_key($line, $fields, $other) != array_intersect_key($other, $fields, $line)) {
                    return false;
                }
            }
        }

        return true;
    }
}
