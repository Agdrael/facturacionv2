<?php

namespace App\Services\Libreria;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Throwable;

class DteDiscountBreakdownService
{
    private const GROUPS = ['ventaNoSuj' => 'descuNoSuj', 'ventaExenta' => 'descuExenta', 'ventaGravada' => 'descuGravada'];

    public function __construct(private DteHistoryDocumentService $documents) {}

    /** @param array<string, mixed> $document
     * @return array{lines: list<array{individual: string, general: ?string, total: string}>, hasGeneral: bool, unallocated: string}
     */
    public function forDocument(array $document): array
    {
        $body = array_values($document['cuerpoDocumento']);
        $lines = array_map(fn ($line): array => ['individual' => (string) ($line['montoDescu'] ?? 0), 'general' => '0.00', 'total' => $this->decimal($line['montoDescu'] ?? 0)], $body);
        $poolUnits = [];
        foreach (self::GROUPS as $field) {
            $poolUnits[] = $this->units($document['resumen'][$field] ?? 0);
        }
        $global = BigDecimal::of(array_sum($poolUnits))->dividedBy('1000000', 0, RoundingMode::HalfUp)->toInt();
        if ($global === 0) {
            return ['lines' => $lines, 'hasGeneral' => false, 'unallocated' => '0.00'];
        }
        $pools = ReceiptMoney::distribute($global, $poolUnits);
        $historical = $this->nativeWeights($document);
        $unallocated = 0;
        foreach (array_keys(self::GROUPS) as $group => $field) {
            if ($pools[$group] === 0) {
                continue;
            }
            $candidates = [];
            foreach ($body as $index => $line) {
                if ($this->units($line[$field] ?? 0) > 0) {
                    $candidates[$index] = $this->units($line[$field]);
                    $lines[$index] = ['individual' => (string) ($line['montoDescu'] ?? 0), 'general' => null, 'total' => $this->decimal($line['montoDescu'] ?? 0)];
                }
            }
            $weights = $historical[$field] ?? (count($candidates) === 1 ? $candidates : []);
            if (array_sum($weights) === 0) {
                $unallocated += $pools[$group];

                continue;
            }
            $allocated = ReceiptMoney::distribute($pools[$group], $weights);
            foreach ($body as $index => $line) {
                if (! array_key_exists($index, $allocated)) {
                    continue;
                }
                $individual = (string) ($line['montoDescu'] ?? 0);
                $general = ReceiptMoney::decimal($allocated[$index]);
                $lines[$index] = ['individual' => $individual, 'general' => $general, 'total' => $this->decimal(BigDecimal::of($individual)->plus($general))];
            }
        }

        return ['lines' => $lines, 'hasGeneral' => true, 'unallocated' => ReceiptMoney::decimal($unallocated)];
    }

    /** @param array<string, mixed> $document
     * @return array<string, array<int, int>>|null
     */
    private function nativeWeights(array $document): ?array
    {
        try {
            $db = DB::connection();
            if (! $db->getSchemaBuilder()->hasTable('libreria.venta_dtes') || ! $db->getSchemaBuilder()->hasTable('libreria.venta_detalles')) {
                return null;
            }
            $id = $document['identificacion'];
            $journals = $db->table('libreria.venta_dtes')->whereRaw('UPPER(TRIM(CAST(codigo_generacion AS VARCHAR))) = ?', [$this->documents->normalize($id['codigoGeneracion'])])
                ->limit(2)->get(['venta_id', 'documento']);
            if ($journals->count() !== 1) {
                return null;
            }
            $journal = $journals->sole();
            $saved = $this->documents->decode($journal->documento);
            foreach (['codigoGeneracion', 'numeroControl', 'ambiente', 'tipoDte'] as $key) {
                if ($this->documents->normalize($saved['identificacion'][$key] ?? '') !== $this->documents->normalize($id[$key] ?? '')) {
                    return null;
                }
            }
            $body = array_values($document['cuerpoDocumento']);
            if (($saved['cuerpoDocumento'] ?? null) != $body) {
                return null;
            }
            foreach (['descuNoSuj', 'descuExenta', 'descuGravada', 'totalDescu', 'totalPagar', 'montoTotalOperacion'] as $field) {
                if (($saved['resumen'][$field] ?? 0) != ($document['resumen'][$field] ?? 0)) {
                    return null;
                }
            }
            $details = $db->table('libreria.venta_detalles')->where('venta_id', $journal->venta_id)->orderBy('id')
                ->get(['nombre', 'cantidad', 'valor_unitario', 'valor_descuento']);
            if ($details->count() !== count($body)) {
                return null;
            }
            $weights = array_fill_keys(array_keys(self::GROUPS), []);
            foreach ($body as $index => $line) {
                $detail = $details[$index];
                $group = null;
                foreach (array_keys(self::GROUPS) as $field) {
                    if ($this->units($line[$field] ?? 0) > 0) {
                        if ($group !== null) {
                            return null;
                        }
                        $group = $field;
                    }
                }
                $factor = $id['tipoDte'] === '01' && $group === 'ventaGravada' ? '1.13' : '1';
                if (trim($detail->nombre) !== trim((string) $line['descripcion'])
                    || ! BigDecimal::of((string) $detail->cantidad)->isEqualTo((string) $line['cantidad'])
                    || $this->units(BigDecimal::of((string) $detail->valor_unitario)->multipliedBy($factor)) !== $this->units($line['precioUni'])) {
                    return null;
                }
                $general = $this->units(BigDecimal::of((string) $detail->valor_descuento)->multipliedBy($factor)) - $this->units($line['montoDescu'] ?? 0);
                if ($general < -1 || ($group !== null && $general > $this->units($line[$group]) + 1)) {
                    return null;
                }
                if ($group !== null) {
                    $weights[$group][$index] = max(0, min($general, $this->units($line[$group])));
                } elseif ($general > 1) {
                    return null;
                }
            }
            foreach (self::GROUPS as $group => $field) {
                $expected = $this->units($document['resumen'][$field] ?? 0);
                if (abs(array_sum($weights[$group]) - $expected) > max(1, count($body) * 2)) {
                    return null;
                }
            }

            return $weights;
        } catch (Throwable $error) {
            report($error);

            return null;
        }
    }

    private function units(mixed $value): int
    {
        return BigDecimal::of((string) $value)->multipliedBy('100000000')->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    private function decimal(mixed $value): string
    {
        return (string) BigDecimal::of((string) $value)->toScale(2, RoundingMode::HalfUp);
    }
}
