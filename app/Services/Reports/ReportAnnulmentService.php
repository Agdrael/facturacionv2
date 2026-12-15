<?php

namespace App\Services\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use stdClass;

class ReportAnnulmentService
{
    public function date(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}(?::?\d{2})?)$/D', $value)) {
            return CarbonImmutable::parse($value)->setTimezone('America/El_Salvador')->toDateString();
        }
        foreach (['Y-m-d', 'd/m/Y'] as $format) {
            $date = substr(trim($value), 0, 10);
            if (CarbonImmutable::canBeCreatedFromFormat($date, $format)) {
                $parsed = CarbonImmutable::createFromFormat($format, $date, 'America/El_Salvador');
                if ($parsed->format($format) === $date) {
                    return $parsed->format('Y-m-d');
                }
            }
        }

        return null;
    }

    public function fiscalDate(stdClass $record): ?string
    {
        $event = $this->json($record->json_invalid ?? null);
        $original = $this->json($record->resultado ?? null);
        $originalUuid = strtoupper(trim((string) ($original['identificacion']['codigoGeneracion'] ?? $record->dte_id ?? '')));
        $eventOriginal = strtoupper(trim((string) ($event['documento']['codigoGeneracion'] ?? '')));
        if ($eventOriginal !== '' && $eventOriginal !== $originalUuid) {
            return null;
        }
        $response = $this->json($record->respuesta_invalid ?? null);
        foreach ([$response['body']['respuestaHacienda'] ?? [], $response['respuestaHacienda'] ?? [], $response['body'] ?? [], $response] as $body) {
            if (is_array($body) && ! empty($body['estado']) && ! in_array(strtoupper($body['estado']), ['PROCESADO', 'RECIBIDO'], true)) {
                return null;
            }
            if (is_array($body) && ! empty($body['codigoGeneracion']) && ! empty($event['identificacion']['codigoGeneracion'])
                && strcasecmp($body['codigoGeneracion'], $event['identificacion']['codigoGeneracion']) !== 0) {
                return null;
            }
            if (is_array($body) && ($date = $this->date($body['fhProcesamiento'] ?? null)) !== null) {
                return $date;
            }
        }

        return $this->date($event['identificacion']['fecAnula'] ?? null)
            ?? (($original['identificacion']['tipoDte'] ?? '') === '03' ? null : $this->date($event['identificacion']['fecEmi'] ?? null));
    }

    /** @return array<string, mixed> */
    private function json(mixed $value): array
    {
        $data = is_string($value) ? json_decode($value, true) : $value;

        return is_array($data) ? $data : [];
    }

    /** @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $filters
     * @param list<string> $amounts
     * @return list<array<string, mixed>> */
    public function movements(array $rows, array $filters, array $amounts): array
    {
        $result = [];
        foreach ($rows as $row) {
            $originalDate = $row['date'];
            $annulmentDate = $row['annulmentDate'] ?? null;
            $row = [...$row, 'originalDate' => $originalDate, 'reversal' => false, 'previousMonth' => false, 'sortDate' => $originalDate];
            if ($row['annulled'] && ($annulmentDate === null || $annulmentDate < $originalDate)) {
                throw ValidationException::withMessages(['report' => $row['number'].': no conserva una fecha de anulación válida y verificable. Revisa su evento de invalidación o registro de anulación.']);
            }
            if ($row['annulled']) {
                $row['state'] = 'ORIGINAL ANULADO · Emisión '.$originalDate.' · Anulación '.$annulmentDate;
            }
            if ($originalDate >= $filters['from'] && $originalDate <= $filters['to']) {
                $result[] = $row;
            }
            if (! $row['annulled'] || $annulmentDate < $filters['from'] || $annulmentDate > $filters['to']) {
                continue;
            }
            $negative = [...$row, 'date' => $annulmentDate, 'reversal' => true,
                'previousMonth' => substr($originalDate, 0, 7) !== substr($annulmentDate, 0, 7), 'originalAmounts' => []];
            foreach ($amounts as $field) {
                $negative['originalAmounts'][$field] = $row[$field];
                $negative[$field] = $row[$field] === null ? null : -$row[$field];
            }
            if (isset($row['payments'])) {
                $negative['payments'] = array_map(fn (int $amount): int => -$amount, $row['payments']);
            }
            $negative['state'] = ($negative['previousMonth'] ? 'ANULACIÓN DE OTRO MES' : 'ANULACIÓN').' · Emisión '.$originalDate.' · Anulación '.$annulmentDate;
            $negative['sortDate'] = ! $negative['previousMonth'] && $originalDate >= $filters['from'] ? $originalDate : $annulmentDate;
            $result[] = $negative;
        }
        usort($result, fn (array $a, array $b): int => [$a['sortDate'], $a['number'], $a['uuid'], $a['source'] ?? '', $a['reversal']]
            <=> [$b['sortDate'], $b['number'], $b['uuid'], $b['source'] ?? '', $b['reversal']]);

        return $result;
    }
}
