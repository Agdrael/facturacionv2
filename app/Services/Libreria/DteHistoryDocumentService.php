<?php

namespace App\Services\Libreria;

use Illuminate\Support\Str;
use stdClass;

class DteHistoryDocumentService
{
    public const TYPES = ['01' => 'Factura', '03' => 'Comprobante de crédito fiscal', '04' => 'Nota de remisión',
        '05' => 'Nota de crédito', '06' => 'Nota de débito', '07' => 'Comprobante de retención',
        '08' => 'Comprobante de liquidación', '09' => 'Documento contable de liquidación',
        '11' => 'Factura de exportación', '14' => 'Factura de sujeto excluido', '15' => 'Comprobante de donación'];

    public const RECIPIENT_KEYS = ['receptor', 'sujetoExcluido', 'sujetoDeRetencion', 'mandante', 'afiliado', 'donante'];

    public const TOTAL_FIELDS = ['totalPagar' => 'Total a pagar', 'montoTotalOperacion' => 'Monto total de la operación',
        'valorTotal' => 'Total de la donación', 'totalIVAretenido' => 'Total IVA retenido', 'totalCompra' => 'Total de compras',
        'liquidoApagar' => 'Líquido a pagar', 'valorOperaciones' => 'Valor de operaciones', 'totalOperaciones' => 'Total de operaciones', 'montoTotal' => 'Monto total'];

    public const DATE_PATTERN = '^[0-9]{4}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$';

    public const TIME_PATTERN = '^([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$';

    public const FISCAL_KEYS = ['identificacion', 'documentoRelacionado', 'emisor', ...self::RECIPIENT_KEYS, 'otrosDocumentos', 'ventaTercero', 'cuerpoDocumento', 'resumen', 'extension', 'apendice'];

    /** @return array<string, mixed> */
    public function decode(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function normalize(mixed $value): string
    {
        return mb_strtoupper(trim(is_scalar($value) ? (string) $value : ''));
    }

    /** @return array<string, mixed> */
    public function summaryFromRow(stdClass $row): array
    {
        $reply = $this->decode($row->respuesta2 ?? null);
        if ($reply === []) {
            $reply = $this->decode($row->respuesta_hacienda ?? null);
        }
        $body = is_array($reply['body'] ?? null) ? $reply['body'] : [];
        $document = $this->complete($body) ? $body : $this->decode($row->resultado ?? null);
        $identity = is_array($document['identificacion'] ?? null) ? $document['identificacion'] : [];
        $hacienda = $body['respuestaHacienda'] ?? $reply['respuestaHacienda'] ?? $reply;
        $hacienda = is_array($hacienda) ? $hacienda : [];
        $number = $this->normalize($identity['numeroControl'] ?? '');
        $seal = trim((string) ($hacienda['selloRecibido'] ?? $hacienda['selloRecepcion'] ?? ''));
        $response = $this->normalize($hacienda['estado'] ?? '');
        $total = $this->total($document);
        $state = match (true) {
            $identity === [] => 'REVISION',
            (bool) ($row->invalidado ?? false) => 'ANULADO',
            $response === 'RECHAZADO' => 'RECHAZADO',
            trim((string) ($row->error ?? '')) !== '' || (isset($reply['status']) && $reply['status'] !== 'OK') => 'REVISION',
            in_array($response, ['PROCESADO', 'RECIBIDO'], true) && $seal !== '' => 'ACEPTADO',
            $response === '' && ! ($row->procesado ?? false) => 'PENDIENTE',
            default => 'REVISION',
        };

        return ['id' => (int) $row->id, 'uuid' => $this->normalize($identity['codigoGeneracion'] ?? $row->dte_id ?? ''),
            'number' => $number, 'date' => (string) ($identity['fecEmi'] ?? ''), 'time' => (string) ($identity['horEmi'] ?? ''),
            'environment' => (string) ($identity['ambiente'] ?? ''), 'type' => (string) ($identity['tipoDte'] ?? ''),
            'client' => (string) ($this->recipient($document)['nombre'] ?? ''),
            'register' => preg_match('/^DTE-[0-9]{2}-[A-Z0-9]{4}(P00[1-4])-[0-9]+$/D', $number, $matches) ? $matches[1] : '',
            'total' => is_numeric($total) ? (string) $total : null, 'state' => $state, 'seal' => $seal];
    }

    /** @param array<string, mixed> $document */
    public function complete(array $document): bool
    {
        return is_array($document['emisor'] ?? null)
            && is_array($document['identificacion'] ?? null)
            && (is_array($document['resumen'] ?? null) || ($document['identificacion']['tipoDte'] ?? '') === '09')
            && is_array($document['cuerpoDocumento'] ?? null)
            && $document['cuerpoDocumento'] !== [];
    }

    /** @return array<string, mixed> */
    public function fromRow(stdClass $row): array
    {
        $reply = $this->decode($row->respuesta2 ?? null);
        if ($reply === []) {
            $reply = $this->decode($row->respuesta_hacienda ?? null);
        }
        $body = is_array($reply['body'] ?? null) ? $reply['body'] : [];
        $document = $this->complete($body) ? $body : $this->decode($row->resultado ?? null);
        $hacienda = $body['respuestaHacienda'] ?? $reply['respuestaHacienda'] ?? $reply;
        $hacienda = is_array($hacienda) ? $hacienda : [];
        $identity = is_array($document['identificacion'] ?? null) ? $document['identificacion'] : [];
        $summary = is_array($document['resumen'] ?? null) ? $document['resumen'] : [];
        $receiver = $this->recipient($document);
        $uuid = $this->normalize($identity['codigoGeneracion'] ?? '');
        $number = $this->normalize($identity['numeroControl'] ?? '');
        $environment = (string) ($identity['ambiente'] ?? '');
        $type = (string) ($identity['tipoDte'] ?? '');
        $register = preg_match('/^DTE-[0-9]{2}-[A-Z0-9]{4}(P00[1-4])-[0-9]+$/D', $number, $matches) ? $matches[1] : '';
        $seal = trim((string) ($hacienda['selloRecibido'] ?? $hacienda['selloRecepcion'] ?? ''));
        $total = $this->total($document);
        $valid = $this->complete($document) && Str::isUuid($uuid) && $register !== ''
            && preg_match('/^[0-9]{2}$/D', $type) === 1 && str_starts_with($number, 'DTE-'.$type.'-')
            && in_array($environment, ['00', '01'], true) && is_numeric($total)
            && preg_match('/'.self::DATE_PATTERN.'/D', (string) ($identity['fecEmi'] ?? '')) === 1
            && preg_match('/'.self::TIME_PATTERN.'/D', (string) ($identity['horEmi'] ?? '')) === 1;
        $canonical = array_fill_keys(self::FISCAL_KEYS, null);
        foreach (self::FISCAL_KEYS as $key) {
            $canonical[$key] = $document[$key] ?? null;
        }
        $canonical['identificacion'] = [...$identity, 'codigoGeneracion' => $uuid, 'numeroControl' => $number];
        $data = [
            'id' => (int) $row->id, 'uuid' => $uuid, 'number' => $number, 'date' => (string) ($identity['fecEmi'] ?? ''),
            'time' => (string) ($identity['horEmi'] ?? ''), 'environment' => $environment, 'type' => $type,
            'client' => (string) ($receiver['nombre'] ?? ''), 'register' => $register, 'total' => is_numeric($total) ? (string) $total : null,
            'record_uuid' => $this->normalize($row->dte_id ?? ''), 'response_uuid' => $this->normalize($hacienda['codigoGeneracion'] ?? ''),
            'response_environment' => (string) ($hacienda['ambiente'] ?? ''), 'response_state' => $this->normalize($hacienda['estado'] ?? ''),
            'reply_ok' => ! isset($reply['status']) || $reply['status'] === 'OK', 'seal' => $seal,
            'invalidated' => (bool) ($row->invalidado ?? false), 'processed' => (bool) ($row->procesado ?? false), 'error' => trim((string) ($row->error ?? '')),
            'fiscal_valid' => $valid, 'fiscal' => $canonical,
        ];
        $data['state'] = $this->state($data);
        $data['document'] = array_intersect_key($document, $canonical);
        $data['issue'] = $data['state'] === 'REVISION' ? 'Revisa la identidad, el documento fiscal y la respuesta de Hacienda; no hay una confirmación consistente.' : null;

        return $data;
    }

    /** @param array<string, mixed> $document
     * @return array<string, mixed> */
    public function recipient(array $document): array
    {
        foreach (self::RECIPIENT_KEYS as $key) {
            if (is_array($document[$key] ?? null) && $document[$key] !== []) {
                return $document[$key];
            }
        }

        return [];
    }

    /** @param array<string, mixed> $document */
    public function totalField(array $document): ?string
    {
        $summary = $document['resumen'] ?? $document['cuerpoDocumento'] ?? [];
        foreach (self::TOTAL_FIELDS as $key => $label) {
            if (is_numeric($summary[$key] ?? null)) {
                return $key;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $document */
    public function total(array $document): ?string
    {
        $key = $this->totalField($document);
        $summary = $document['resumen'] ?? $document['cuerpoDocumento'] ?? [];

        return $key === null ? null : (string) $summary[$key];
    }

    /** @param array<string, mixed> $data */
    public function state(array $data): string
    {
        if (! $data['fiscal_valid'] || $data['record_uuid'] !== $data['uuid']) {
            return 'REVISION';
        }
        if (($data['response_uuid'] !== '' && $data['response_uuid'] !== $data['uuid'])
            || ($data['response_environment'] !== '' && $data['response_environment'] !== $data['environment'])) {
            return 'REVISION';
        }
        if ($data['response_state'] === 'RECHAZADO') {
            return $data['invalidated'] ? 'REVISION' : 'RECHAZADO';
        }
        if ($data['error'] !== '' || ! $data['reply_ok']) {
            return 'REVISION';
        }
        if (in_array($data['response_state'], ['PROCESADO', 'RECIBIDO'], true)
            && $data['seal'] !== '' && $data['response_uuid'] === $data['uuid'] && $data['response_environment'] === $data['environment']) {
            return $data['invalidated'] ? 'ANULADO' : 'ACEPTADO';
        }

        return $data['response_state'] === '' && ! $data['invalidated'] && ! $data['processed'] ? 'PENDIENTE' : 'REVISION';
    }

    /** @param array<string, mixed> $data */
    public function printable(array $data): bool
    {
        return in_array($data['state'], ['ACEPTADO', 'ANULADO'], true);
    }
}
