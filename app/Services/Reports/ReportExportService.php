<?php

namespace App\Services\Reports;

use App\Services\Libreria\CashMovementCalculator;
use App\Services\Libreria\ReceiptMoney;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use TCPDF;

class ReportExportService
{
    /** @param array<string, mixed> $report
     * @return array{headers: list<string>, rows: list<list<string|null>>, moneyColumns: list<int>} */
    public function table(array $report): array
    {
        if (isset($report['inventory'])) {
            return $report['inventory']['table'];
        }
        if (isset($report['journal'])) {
            return $report['journal'];
        }
        $sale = $report['kind'] === 'ventas';
        $headers = ['Origen', 'Caja', 'Fecha', $sale ? 'DTE' : 'Recibo', $sale ? 'Código de generación' : 'Referencia', 'Cliente / destinatario',
            'Alumno / carnet', 'Conceptos', 'Observación', 'Operador', 'Estado', 'Medios de pago', 'Total', 'Cobrado', 'Crédito pendiente al emitir'];
        if ($sale) {
            $headers = [...$headers, 'Ventas exentas', 'Ventas gravadas', 'IVA'];
        }
        $headers[] = 'Datos por revisar';
        $rows = [];
        foreach ($report['rows'] as $row) {
            $cells = [$row['source'], $row['register'], $row['date'], $row['number'], $row['uuid'], $row['client'], $row['student'],
                $row['description'], $row['observation'], $row['operator'], $row['state'], $this->methods($row['payments']),
                $this->amount($row['total']), $this->amount($row['collected']), $this->amount($row['credit'])];
            if ($sale) {
                $cells = [...$cells, $this->amount($row['exempt']), $this->amount($row['taxed']), $this->amount($row['vat'])];
            }
            $cells[] = implode(' ', array_filter([$row['paymentIssue'], $row['fiscalIssue'], $row['identityIssue'] ?? null, $row['accountingIssue'] ?? null]));
            $rows[] = $cells;
        }

        return ['headers' => $headers, 'rows' => $rows, 'moneyColumns' => $sale ? [13, 14, 15, 16, 17, 18] : [13, 14, 15]];
    }

    /** @param array<array-key, int> $payments */
    public function methods(array $payments): string
    {
        $labels = [];
        foreach ($payments as $method => $amount) {
            if ($amount !== 0) {
                $labels[] = (CashMovementCalculator::METHOD_LABELS[$method] ?? 'Medio '.$method).': $'.ReceiptMoney::decimal($amount);
            }
        }

        return implode('; ', $labels);
    }

    private function amount(?int $cents): ?string
    {
        return $cents === null ? null : ReceiptMoney::decimal($cents);
    }

    /** @param array<string, mixed> $report
     * @param resource $stream */
    public function csv(array $report, $stream): void
    {
        fwrite($stream, "\xEF\xBB\xBF");
        $table = $this->table($report);
        fputcsv($stream, $table['headers'], ',', '"', '', "\r\n");
        foreach ($table['rows'] as $row) {
            $row = array_map(fn (?string $value): string => $value !== null && preg_match('/^[\s]*[=+@-]/u', $value) && ! preg_match('/^-\d+\.\d{2}$/D', $value) ? "'".$value : ($value ?? ''), $row);
            fputcsv($stream, $row, ',', '"', '', "\r\n");
        }
    }

    /** @param array<string, mixed> $report
     * @param resource|string $target */
    public function xlsx(array $report, mixed $target): void
    {
        if (isset($report['inventory'])) {
            $this->inventoryXlsx($report, $target);

            return;
        }
        $table = $this->table($report);
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('Colegio Santa Cecilia')->setTitle($report['title']);
        $sheet = $book->getActiveSheet()->setTitle('Detalle');
        $last = Coordinate::stringFromColumnIndex(count($table['headers']));
        $sheet->mergeCells('A1:'.$last.'1')->setCellValueExplicit('A1', 'Colegio Santa Cecilia · '.$report['title'], DataType::TYPE_STRING);
        $sheet->mergeCells('A2:'.$last.'2')->setCellValueExplicit('A2', 'Del '.$report['filters']['from'].' al '.$report['filters']['to'].' · Caja '.$report['filters']['register'].' · Origen '.($report['filters']['origin'] === 'all' ? 'V1 + V2' : strtoupper($report['filters']['origin'])), DataType::TYPE_STRING);
        $sheet->mergeCells('A3:'.$last.'3')->setCellValueExplicit('A3', 'Generado '.$report['generatedAt'].' por '.$report['generatedBy'].' · Importes en USD · Estado: '.$report['filters']['status'], DataType::TYPE_STRING);
        foreach ($table['headers'] as $index => $header) {
            $column = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->setCellValueExplicit($column.'5', $header, DataType::TYPE_STRING);
            $sheet->getColumnDimension($column)->setWidth(in_array($index, [3, 4, 5, 7, 8, 11, count($table['headers']) - 1], true) ? 38 : 18);
        }
        foreach ($table['rows'] as $index => $row) {
            foreach ($row as $position => $value) {
                if ($value !== null && ! ($value === '' && in_array($position + 1, $table['moneyColumns'], true))) {
                    $sheet->setCellValueExplicit([$position + 1, $index + 6], $value, in_array($position + 1, $table['moneyColumns'], true) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                }
            }
            if (str_contains(implode(' ', $row), 'ANULACIÓN DE OTRO MES')) {
                $sheet->getStyle('A'.($index + 6).':'.$last.($index + 6))->getFill()->setFillType('solid')->getStartColor()->setARGB('FFDDF2FC');
            }
        }
        $end = max(6, count($table['rows']) + 5);
        $sheet->getStyle('A1:'.$last.$end)->getFont()->setName('Aptos')->setSize(10);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
        $sheet->getStyle('A2:A3')->getFont()->setSize(10)->getColor()->setARGB('FF666666');
        $sheet->getStyle('A5:'.$last.'5')->getFill()->setFillType('solid')->getStartColor()->setARGB('FFFFD900');
        $sheet->getStyle('A5:'.$last.'5')->getFont()->setBold(true);
        $sheet->getStyle('A5:'.$last.$end)->getAlignment()->setWrapText(true)->setVertical('top');
        $sheet->getRowDimension(1)->setRowHeight(28);
        $sheet->getRowDimension(5)->setRowHeight(30);
        $sheet->setAutoFilter('A5:'.$last.max(5, count($table['rows']) + 5));
        $sheet->freezePane('D6');
        foreach ($table['moneyColumns'] as $position) {
            $column = Coordinate::stringFromColumnIndex($position);
            $sheet->getStyle($column.'6:'.$column.$end)->getNumberFormat()->setFormatCode('"$"#,##0.00;[Red]("$"#,##0.00)');
        }
        $summary = $book->createSheet()->setTitle('Resumen');
        $summary->setCellValue('A1', 'Resumen de importes verificados (USD)');
        $summary->getStyle('A1')->getFont()->setBold(true)->setSize(16);
        $summary->getColumnDimension('A')->setWidth(55);
        $summary->getColumnDimension('B')->setWidth(24);
        $values = ['Documentos mostrados' => count($report['rows']), 'Documentos pendientes de conciliación' => $report['summary']['unverified'],
            ($report['area'] === 'contaduria' ? 'Total neto de movimientos' : 'Total vigente verificado') => $this->amount($report['summary']['total']), 'Cobrado neto de cambio' => $this->amount($report['summary']['collected']),
            'Crédito pendiente al emitir (no saldo actual CXC)' => $this->amount($report['summary']['credit']),
            'Documentos anulados' => $report['summary']['annulled'], 'Importe original de anulados (no devolución)' => $this->amount($report['summary']['annulledAmount'])];
        foreach ($report['summary']['methods'] as $method => $value) {
            $values[CashMovementCalculator::METHOD_LABELS[$method] ?? 'Medio '.$method] = $this->amount($value);
        }
        foreach ($values as $label => $value) {
            $row = array_search($label, array_keys($values), true) + 3;
            $summary->setCellValueExplicit('A'.$row, $label, DataType::TYPE_STRING)->setCellValueExplicit('B'.$row, $value, DataType::TYPE_NUMERIC);
            if (! is_int($value)) {
                $summary->getStyle('B'.$row)->getNumberFormat()->setFormatCode('"$"#,##0.00;[Red]("$"#,##0.00)');
            }
        }
        $summary->setCellValue('A'.(count($values) + 5), $report['area'] === 'contaduria'
            ? 'La emisión conserva sus importes; la anulación los resta en su propia fecha. Celeste: emisión de otro mes. No implica devolución de dinero.'
            : 'Los totales vigentes excluyen anulados y documentos con importes o identidad por conciliar.');
        $summary->setCellValue('A'.(count($values) + 6), 'Los importes desconocidos se dejan en blanco; no se estiman.');
        $book->setActiveSheetIndex(0);
        try {
            (new Xlsx($book))->save($target);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    /** @param array<string, mixed> $report */
    public function pdf(array $report): string
    {
        $pdf = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->setFooterMargin(8);
        $pdf->setFooterFont(['dejavusans', '', 7]);
        $pdf->SetMargins(9, 10, 9);
        $pdf->SetAutoPageBreak(true, 13);
        $pdf->SetCreator('Colegio Santa Cecilia');
        $pdf->SetTitle($report['title']);
        $pdf->SetFont('dejavusans', '', 7);
        $pdf->AddPage();
        $this->writePdfRows($pdf, isset($report['inventory']) ? 'reportes.inventario-pdf' : 'reportes.pdf', $report);

        return $pdf->Output('', 'S');
    }

    /** @param view-string $view
     * @param array<string, mixed> $report */
    protected function writePdfRows(TCPDF $pdf, string $view, array $report): void
    {
        $path = isset($report['inventory']) ? 'inventory.table.rows' : (isset($report['journal']) ? 'journal.rows' : 'rows');
        $rows = data_get($report, $path, []);
        $total = count($rows);
        $offset = 0;
        do {
            $part = $report;
            data_set($part, $path, array_slice($rows, $offset, 40));
            $html = view($view, ['report' => $part, 'export' => $this, 'pdfFirst' => $offset === 0,
                'pdfLast' => $offset + 40 >= $total, 'pdfOffset' => $offset, 'pdfTotalRows' => $total,
                'pdfDocumentCount' => count($report['rows'] ?? [])])->render();
            $pdf->writeHTML($html, true, false, true, false, '');
            unset($html, $part);
            $offset += 40;
        } while ($offset < $total);
    }

    /** @param array<string, mixed> $report
     * @param resource|string $target */
    private function inventoryXlsx(array $report, mixed $target): void
    {
        $table = $this->table($report);
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('Colegio Santa Cecilia')->setTitle($report['title']);
        $sheet = $book->getActiveSheet()->setTitle('Existencias');
        $sheet->mergeCells('A1:H1')->setCellValueExplicit('A1', 'Colegio Santa Cecilia · '.$report['title'], DataType::TYPE_STRING);
        $sheet->mergeCells('A2:H2')->setCellValueExplicit('A2', 'Bodega 1 (punto de venta) · Existencias actuales · Generado '.$report['generatedAt'].' por '.$report['generatedBy'], DataType::TYPE_STRING);
        $sheet->mergeCells('A3:H3')->setCellValueExplicit('A3', 'Precios de costo y venta del catálogo, en USD. El precio de venta no incluye IVA.', DataType::TYPE_STRING);
        foreach ($table['headers'] as $index => $header) {
            $sheet->setCellValueExplicit([$index + 1, 5], $header, DataType::TYPE_STRING);
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index + 1))->setWidth($index === 1 ? 48 : 22);
        }
        foreach ($table['rows'] as $index => $row) {
            foreach ($row as $position => $value) {
                if ($value !== null) {
                    $sheet->setCellValueExplicit([$position + 1, $index + 6], $value,
                        in_array($position, [2, 6, 7], true) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                }
            }
        }
        $last = count($table['rows']) + 5;
        $sheet->setCellValue('A'.($last + 2), 'Productos: '.count($table['rows']));
        $sheet->setCellValueExplicit('B'.($last + 2), 'Existencia total', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('C'.($last + 2), $report['inventory']['quantity'], DataType::TYPE_NUMERIC);
        $sheet->getStyle('C6:C'.($last + 2))->getNumberFormat()->setFormatCode('#,##0.0000');
        $sheet->getStyle('G6:H'.max(6, $last))->getNumberFormat()->setFormatCode('"$"#,##0.000000');
        $sheet->getStyle('A1:H'.($last + 2))->getFont()->setName('Aptos')->setSize(10);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
        $sheet->getStyle('A2:A3')->getFont()->getColor()->setARGB('FF666666');
        $sheet->getStyle('A5:H5')->getFont()->setBold(true);
        $sheet->getStyle('A5:H5')->getFill()->setFillType('solid')->getStartColor()->setARGB('FFFFD900');
        $sheet->getStyle('A5:H'.max(6, $last))->getAlignment()->setWrapText(true)->setVertical('top');
        $sheet->getRowDimension(1)->setRowHeight(30);
        $sheet->getRowDimension(5)->setRowHeight(25);
        $sheet->setAutoFilter('A5:H'.$last);
        $sheet->freezePane('C6');
        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(5, 5);
        try {
            (new Xlsx($book))->save($target);
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
