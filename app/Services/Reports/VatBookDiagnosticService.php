<?php

namespace App\Services\Reports;

use App\Services\Libreria\DteHistoryDocumentService;
use Illuminate\Support\Str;

class VatBookDiagnosticService
{
    public function __construct(private DteHistoryDocumentService $documents) {}

    /** @param array<string, mixed> $row
     * @return list<array{label: string, ok: bool, expected: string, actual: string, hint: string}> */
    public function checks(array $row): array
    {
        $identity = $row['fiscal']['identificacion'] ?? [];
        $checks = [];
        $add = function (string $label, bool $ok, string $expected, string $actual, string $hint) use (&$checks): void {
            $checks[] = compact('label', 'ok', 'expected', 'actual', 'hint');
        };
        $add('Documento fiscal completo', $this->documents->complete($row['fiscal']), 'Emisor, identificación, resumen y detalles', $this->documents->complete($row['fiscal']) ? 'Completo' : 'Faltan secciones', 'Revisar el documento almacenado; no reconstruir importes a partir de otras ventas.');
        $add('Formato del UUID', Str::isUuid($row['uuid']), 'Código de generación UUID válido', $row['uuid'], 'Revisar el código de generación del documento original.');
        $add('UUID del registro y del documento', $row['record_uuid'] === $row['uuid'], $row['uuid'], $row['record_uuid'], 'Comparar dte_id con identificacion.codigoGeneracion.');
        $add('Número de control y tipo', preg_match('/^DTE-[0-9]{2}-[A-Z0-9]{4}P00[1-4]-[0-9]+$/D', $row['number']) === 1 && str_starts_with($row['number'], 'DTE-'.$row['type'].'-'), 'Número de control correspondiente al tipo '.$row['type'], $row['number'], 'Revisar el tipo y punto de venta del documento original.');
        $add('Tipo de documento', preg_match('/^[0-9]{2}$/D', $row['type']) === 1, 'Código de dos dígitos', $row['type'], 'Revisar identificacion.tipoDte.');
        $add('Ambiente del documento', in_array($row['environment'], ['00', '01'], true), '00 (pruebas) o 01 (producción)', $row['environment'], 'Revisar identificacion.ambiente.');
        $add('Fecha de emisión', preg_match('/'.DteHistoryDocumentService::DATE_PATTERN.'/D', $row['date']) === 1, 'AAAA-MM-DD', $row['date'], 'Revisar identificacion.fecEmi.');
        $time = (string) ($identity['horEmi'] ?? '');
        $add('Hora de emisión', preg_match('/'.DteHistoryDocumentService::TIME_PATTERN.'/D', $time) === 1, 'HH:MM:SS', $time, 'Revisar identificacion.horEmi.');
        $add('Importe del documento', is_numeric($row['total']), 'Total fiscal numérico', (string) ($row['total'] ?? ''), 'Revisar el resumen fiscal del documento.');
        $add('UUID de la respuesta de Hacienda', $row['response_uuid'] !== '' && $row['response_uuid'] === $row['uuid'], $row['uuid'], $row['response_uuid'], 'Recuperar la respuesta existente que corresponda a este UUID.');
        $add('Ambiente de la respuesta de Hacienda', $row['response_environment'] !== '' && $row['response_environment'] === $row['environment'], $row['environment'], $row['response_environment'], 'Comparar el ambiente de la respuesta con el del documento.');
        $add('Estado de Hacienda', in_array($row['response_state'], ['PROCESADO', 'RECIBIDO'], true), 'PROCESADO o RECIBIDO', $row['response_state'], 'Consultar la respuesta original; volver a comprobar no retransmite el DTE.');
        $add('Sello de recepción', $row['seal'] !== '', 'Sello de recepción presente', $row['seal'], 'Recuperar el sello de la confirmación original de Hacienda.');
        $add('Estado de la respuesta almacenada', $row['reply_ok'], 'OK o sin indicador de error', $row['reply_ok'] ? 'Sin error de respuesta' : 'Respuesta marcada con error', 'Revisar cómo quedó almacenada la respuesta del servicio.');
        $add('Error guardado', $row['error'] === '', 'Sin error pendiente', mb_substr($row['error'], 0, 500), 'Revisar el error y su respuesta original antes de corregir el registro.');

        return $checks;
    }

    /** @param array<string, mixed> $row
     * @param list<string> $messages
     * @param list<array<string, mixed>> $copies
     * @return array<string, mixed> */
    public function issue(array $row, array $messages, array $copies = []): array
    {
        $checks = $this->checks($row);
        if ($row['state'] === 'REVISION') {
            foreach ($checks as $check) {
                if (! $check['ok']) {
                    $messages[] = $check['label'].': '.($check['actual'] === '' ? 'sin dato' : $check['actual']).'.';
                }
            }
        }

        return ['key' => $row['uuid'] ?: 'registro-'.$row['id'], ...$this->metadata($row), 'messages' => array_values(array_unique($messages)),
            'checks' => $checks, 'copies' => array_map(fn (array $copy): array => isset($copy['checks']) ? $copy : $this->copy($copy), $copies ?: [$row])];
    }

    /** @param array<string, mixed> $row
     * @return array<string, mixed> */
    public function copy(array $row): array
    {
        return [...$this->metadata($row), 'checks' => $this->checks($row)];
    }

    /** @param array<string, mixed> $row
     * @return array<string, mixed> */
    private function metadata(array $row): array
    {
        return ['id' => $row['id'], 'number' => $row['number'], 'uuid' => $row['uuid'], 'date' => $row['date'], 'client' => $row['client'],
            'state' => $row['state'], 'invalidated' => $row['invalidated']];
    }

    /** @return list<string> */
    public function differences(mixed $expected, mixed $actual, string $path = ''): array
    {
        if (is_array($expected) && is_array($actual)) {
            $differences = [];
            foreach (array_unique([...array_keys($expected), ...array_keys($actual)]) as $key) {
                $differences = [...$differences, ...$this->differences($expected[$key] ?? null, $actual[$key] ?? null, $path === '' ? (string) $key : $path.'.'.$key)];
                if (count($differences) >= 12) {
                    break;
                }
            }

            return array_slice($differences, 0, 12);
        }
        $left = is_scalar($expected) || $expected === null ? (string) $expected : '[datos]';
        $right = is_scalar($actual) || $actual === null ? (string) $actual : '[datos]';

        return $left === $right ? [] : [$path.': «'.mb_substr($left, 0, 100).'» / «'.mb_substr($right, 0, 100).'».'];
    }
}
