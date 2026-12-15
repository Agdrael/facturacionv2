<?php

namespace App\Services\Reports;

use App\Services\Libreria\ReceiptMoney;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use stdClass;

class AccountingReportService
{
    public function __construct(private JournalGroupingService $grouping) {}

    /** @var array<int, stdClass> */
    private array $products = [];

    /** @var array<string, list<stdClass>> */
    private array $costs = [];

    /** @param array<string, mixed> $report
     * @return array<string, mixed> */
    public function build(array $report): array
    {
        abort_unless($report['area'] === 'contaduria', 403);

        $this->require($report['filters']['status'] !== 'anulados', 'Para generar partidas completas selecciona movimientos o todos los documentos.');
        if ($report['kind'] === 'ventas') {
            $this->loadProductsAndCosts($report['rows']);
        }
        $rows = [];
        $debit = $credit = 0;
        foreach ($report['rows'] as $document) {
            $this->require($document['paymentIssue'] === null, $document['number'].': sus importes requieren conciliación antes de exportar partidas.');
            $this->require(empty($document['identityIssue']) && empty($document['accountingIssue']), $document['number'].': '.($document['identityIssue'] ?? $document['accountingIssue'] ?? 'Revisa la identidad contable.'));
            $original = array_replace($document, $document['originalAmounts'] ?? []);
            $entries = $report['kind'] === 'ventas' ? $this->sale($original) : $this->receipt($original);
            foreach ($entries as $entry) {
                if ($document['reversal'] ?? false) {
                    $entry['debit'] *= -1;
                    $entry['credit'] *= -1;
                }
                $this->require(trim($entry['account']) !== '' && trim($entry['account']) !== '00', $document['number'].': falta una cuenta contable válida.');
                $debit += $entry['debit'];
                $credit += $entry['credit'];
                $rows[] = [...$entry, 'date' => $document['date'], 'register' => $document['register'], 'source' => $document['source'],
                    'number' => $document['number'], 'student' => $document['student'], 'references' => $document['references'] ?? [],
                    'annulled' => $document['annulled'], 'reversal' => $document['reversal'] ?? false, 'previousMonth' => $document['previousMonth'] ?? false,
                    'originalDate' => $document['originalDate'] ?? $document['date'], 'annulmentDate' => $document['annulmentDate'] ?? null,
                    'sortDate' => $document['sortDate'] ?? $document['date']];
            }
        }
        $this->require($debit === $credit, 'Las partidas no cuadran. Revisa las cuentas, impuestos e importes de origen.');
        $report['journal'] = ['headers' => ['CUENTA', 'CONCEPTO1', 'CONCEPTO2', 'CONTRA', 'CARGO', 'ABONO'], 'rows' => $this->grouping->group($rows, $report['kind']), 'moneyColumns' => [5, 6]];
        $report['journalTotal'] = $debit;
        $report['title'] = 'Partidas de '.$report['kind'];

        return $report;
    }

    /** @param array<string, mixed> $row
     * @return list<array{account: string, concept: string, debit: int, credit: int, stage: int}> */
    private function receipt(array $row): array
    {
        $entries = [];
        $total = 0;
        foreach ($row['lines'] as $line) {
            $data = json_decode($line->data, true, 512, JSON_THROW_ON_ERROR);
            $debit = $data['cash_account'] ?? '';
            $credit = $data['account'] ?? '';
            $amount = ReceiptMoney::cents($line->amount);
            $name = $line->description;
            $total += $amount;
            $entries[] = $this->entry($debit, 'Ingreso · '.$row['client'], $amount, 0);
            $entries[] = $this->entry($credit, $name.' · '.$row['client'], 0, $amount);
        }
        $this->require($total === $row['total'], $row['number'].': los detalles no coinciden con el total del recibo.');

        return $entries;
    }

    /** @param array<string, mixed> $row
     * @return list<array{account: string, concept: string, debit: int, credit: int, stage: int}> */
    private function sale(array $row): array
    {
        $this->require($row['fiscalIssue'] === null, $row['number'].': no tiene información fiscal suficiente para generar su partida.');
        $lines = $row['lines'];
        $this->require($lines !== [], $row['number'].': no conserva sus detalles de venta.');
        $this->require(is_array($row['document']['cuerpoDocumento'] ?? null) && count($row['document']['cuerpoDocumento']) === count($lines),
            $row['number'].': el cuerpo del DTE no coincide con los detalles guardados.');
        $weights = $taxable = [];
        foreach ($lines as $index => $line) {
            $body = $row['document']['cuerpoDocumento'][$index] ?? null;
            $weights[$index] = $this->weight($line->valor_final);
            $this->require($weights[$index] >= 0, $row['number'].': un detalle tiene importe negativo.');
            $tax = is_array($body) && (float) ($body['ventaGravada'] ?? 0) > 0;
            $taxable[$index] = $tax ? $weights[$index] : 0;
        }
        $this->require(array_sum($weights) > 0, $row['number'].': no se puede distribuir su importe entre los detalles.');
        $this->require($row['vat'] === 0 || array_sum($taxable) > 0, $row['number'].': no se pueden identificar los detalles sujetos a IVA.');
        $gross = ReceiptMoney::distribute($row['total'], $weights);
        $taxes = ReceiptMoney::distribute($row['vat'], $taxable);
        $entries = [];
        foreach ($lines as $index => $line) {
            $debit = $line->cuenta_cargo ?? '';
            $credit = trim((string) ($line->cuenta_abono ?? ''));
            $name = $line->nombre;
            $this->require($gross[$index] >= $taxes[$index], $row['number'].': el impuesto excede el importe del detalle.');
            $entries[] = $this->entry($debit, 'Venta · '.$row['client'], $gross[$index], 0);
            $entries[] = $this->entry($credit, $name, 0, $gross[$index] - $taxes[$index]);
        }
        if ($row['vat'] > 0) {
            $entries[] = $this->entry(config('reports.vat_account'), 'IVA débito fiscal', 0, $row['vat'], 2);
        }
        if ($row['operation'] === '2' && $row['collected'] > 0) {
            $initial = ReceiptMoney::distribute($row['collected'], $weights);
            $entries[] = $this->entry(config('receipts.cash_account'), 'Cobro inicial de venta a crédito', $row['collected'], 0);
            foreach ($lines as $index => $line) {
                if ($initial[$index] > 0) {
                    $entries[] = $this->entry($line->cuenta_cargo ?? '', 'Abono inicial a CXC', 0, $initial[$index]);
                }
            }
        }
        $seen = [];
        foreach ($lines as $index => $line) {
            $productId = (int) $line->producto_id;
            $product = $this->products[$productId] ?? null;
            $inventoryAccount = $row['source'] === 'V1' ? ($row['inventoryAccounts'][$productId] ?? '') : ($product->c_inv ?? '');
            $body = $row['document']['cuerpoDocumento'][$index] ?? [];
            $goods = (int) ($body['tipoItem'] ?? 0) === 1;
            if (! $goods || isset($seen[$productId])) {
                continue;
            }
            $seen[$productId] = true;
            $movements = $row['source'] === 'V1' ? ($row['inventoryCosts'][$productId] ?? []) : ($this->costs[$row['inventoryId'].':'.$productId] ?? []);
            $this->require($movements !== [], $row['number'].': no hay costo histórico de salida para uno de sus productos.');
            $cost = BigDecimal::zero();
            foreach ($movements as $movement) {
                $this->require(in_array($movement->propiedad, ['PROPIO', 'CONSIGNA', 'CONSIGNADO'], true), $row['number'].': el kardex no identifica la propiedad del inventario.');
                if ($movement->propiedad === 'PROPIO') {
                    $this->require(is_numeric($movement->costo_total_mov), $row['number'].': el kardex no conserva un costo válido.');
                    $cost = $cost->plus((string) $movement->costo_total_mov);
                }
            }
            $this->require(! $cost->isNegative(), $row['number'].': el costo de salida no puede ser negativo.');
            $amount = ReceiptMoney::cents((string) $cost->toScale(2, RoundingMode::HalfUp));
            if ($amount > 0) {
                $entries[] = $this->entry(config('reports.cost_account'), 'Costo de venta (kardex)', $amount, 0, 1);
                $entries[] = $this->entry($inventoryAccount, 'Salida de inventario', 0, $amount, 3);
            }
        }

        return $entries;
    }

    /** @param list<array<string, mixed>> $rows */
    private function loadProductsAndCosts(array $rows): void
    {
        $this->products = $this->costs = [];
        $ids = [];
        $documents = [];
        foreach ($rows as $row) {
            if ($row['source'] === 'V1') {
                continue;
            }
            foreach ($row['lines'] as $line) {
                $ids[] = (int) $line->producto_id;
            }
            if ($row['inventoryId'] !== null) {
                $documents[] = (int) $row['inventoryId'];
            }
        }
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            foreach (DB::table('public.productos')->whereIn('id_producto', $chunk)->get(['id_producto', 'c_inv']) as $product) {
                $this->products[(int) $product->id_producto] = $product;
            }
        }
        if ($documents !== [] && Schema::hasTable('inv.inv_kardex')) {
            foreach (array_chunk(array_values(array_unique($documents)), 500) as $chunk) {
                foreach (DB::table('inv.inv_kardex')->whereIn('doc_id', $chunk)->where('tipo_mov', 'VENTA')->get(['doc_id', 'producto_id', 'propiedad', 'costo_total_mov']) as $movement) {
                    $this->costs[$movement->doc_id.':'.$movement->producto_id][] = $movement;
                }
            }
        }
    }

    /** @return array{account: string, concept: string, debit: int, credit: int, stage: int} */
    private function entry(string $account, string $concept, int $debit, int $credit, ?int $stage = null): array
    {
        $account = trim($account);
        $stage ??= $debit > 0 ? 0 : 4;

        return compact('account', 'concept', 'debit', 'credit', 'stage');
    }

    private function weight(mixed $value): int
    {
        $this->require(is_numeric($value), 'Un detalle de venta no conserva un importe válido.');

        return BigDecimal::of((string) $value)->multipliedBy(100000000)->toScale(0, RoundingMode::HalfUp)->toInt();
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['report' => $message]);
        }
    }
}
