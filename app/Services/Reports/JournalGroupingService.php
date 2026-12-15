<?php

namespace App\Services\Reports;

use App\Services\Libreria\ReceiptMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class JournalGroupingService
{
    /** @param list<array<string, mixed>> $entries
     * @return list<list<string>>
     */
    public function group(array $entries, string $kind): array
    {
        $descriptions = [];
        foreach (array_chunk(array_values(array_unique(array_column($entries, 'account'))), 500) as $accounts) {
            foreach (DB::table('public.catalogo_contabilidad')->whereIn('cuenta', $accounts)->get() as $account) {
                $descriptions[trim($account->cuenta)] = trim((string) ($account->descripcion ?? ''));
            }
        }
        $groups = [];
        $balances = [];
        foreach ($entries as $index => $entry) {
            $account = trim($entry['account']);
            $day = $entry['date'];
            $balances[$day] = ($balances[$day] ?? 0) + $entry['debit'] - $entry['credit'];
            if ($entry['debit'] === 0 && $entry['credit'] === 0) {
                continue;
            }
            $detail = $this->detailed($account) || ($entry['annulled'] ?? false);
            $key = json_encode([$day, $account, $entry['debit'] !== 0 ? 'D' : 'A', $detail ? $index : null], JSON_THROW_ON_ERROR);
            if (! isset($groups[$key])) {
                $groups[$key] = [...$entry, 'account' => $account, 'debit' => 0, 'credit' => 0, 'registers' => [], 'sources' => [], 'detail' => $detail, 'position' => $index];
            }
            $groups[$key]['debit'] += $entry['debit'];
            $groups[$key]['credit'] += $entry['credit'];
            $groups[$key]['stage'] = min($groups[$key]['stage'], $entry['stage']);
            $groups[$key]['registers'][$entry['register']] = true;
            $groups[$key]['sources'][$entry['source']] = true;
        }
        foreach ($balances as $day => $balance) {
            if ($balance !== 0) {
                throw ValidationException::withMessages(['report' => 'Las partidas del '.$day.' no cuadran. Revisa los documentos de origen.']);
            }
        }
        $groups = array_values($groups);
        usort($groups, fn ($a, $b): int => [$a['sortDate'] ?? $a['date'], $a['stage'], $a['account'], $a['number'], $a['source'], $a['reversal'] ?? false, $a['position']]
            <=> [$b['sortDate'] ?? $b['date'], $b['stage'], $b['account'], $b['number'], $b['source'], $b['reversal'] ?? false, $b['position']]);

        return array_map(function (array $entry) use ($descriptions, $kind): array {
            $registers = array_keys($entry['registers']);
            $sources = array_keys($entry['sources']);
            sort($registers);
            sort($sources);
            $concept = $entry['detail'] ? $entry['concept'] : ($entry['account'] === '11010101' ? 'Caja General' : (($descriptions[$entry['account']] ?? '') ?: $entry['account']));
            $reference = $entry['detail']
                ? $entry['source'].' '.$entry['register'].' '.$entry['date'].' '.$entry['number'].($entry['student'] ? ' Alumno '.$entry['student'] : '').($entry['references'] ? ' Ref. '.implode(' / ', $entry['references']) : '')
                : ucfirst($kind).' '.$entry['date'].' · Cajas '.implode('/', $registers).' · '.implode('/', $sources);
            if ($entry['annulled'] ?? false) {
                $reference .= ' · '.(($entry['reversal'] ?? false) ? (($entry['previousMonth'] ?? false) ? 'ANULACIÓN DE OTRO MES' : 'ANULACIÓN') : 'VENTA / RECIBO ORIGINAL')
                    .' · Emisión '.$entry['originalDate'].' · Anulación '.($entry['annulmentDate'] ?? 'sin fecha');
            }

            return [$entry['account'], $concept, $reference, '', $entry['debit'] === 0 ? '' : ReceiptMoney::decimal($entry['debit']), $entry['credit'] === 0 ? '' : ReceiptMoney::decimal($entry['credit'])];
        }, $groups);
    }

    private function detailed(string $account): bool
    {
        if (in_array($account, config('reports.detailed_accounts', []), true)) {
            return true;
        }
        foreach (config('reports.detailed_account_prefixes', []) as $prefix) {
            if (str_starts_with($account, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
