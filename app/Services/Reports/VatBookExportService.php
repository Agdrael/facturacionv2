<?php

namespace App\Services\Reports;

use App\Services\Libreria\ReceiptMoney;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use TCPDF;
use ZipArchive;

class VatBookExportService extends ReportExportService
{
    /** @param array<string, mixed> $report
     * @return array{headers: list<string>, rows: list<list<string|null>>, moneyColumns: list<int>} */
    public function table(array $report): array
    {
        return $report['table'];
    }

    /** @param array<string, mixed> $report
     * @param array<string, mixed> $summary
     * @return array<string, mixed> */
    public function summaryDocument(array $report, array $summary): array
    {
        $totalRow = array_fill(0, count($summary['headers']), '');
        $totalRow[0] = 'TOTAL GENERAL';
        $fields = ['nonSubject', 'exempt', 'taxed', 'vat', 'total'];
        foreach ($summary['moneyColumns'] as $index => $column) {
            $totalRow[$column - 1] = ReceiptMoney::decimal($report['totals'][$fields[$index]]);
        }

        return [...$report, 'title' => $summary['title'], 'standaloneSummary' => true,
            'summary' => [...$summary, 'totalRow' => array_values($totalRow)], 'rows' => $summary['rows'],
            'table' => ['headers' => $summary['headers'], 'rows' => $summary['rows'], 'moneyColumns' => $summary['moneyColumns']], 'summaries' => []];
    }

    /** @param array<string, mixed> $report */
    public function archive(array $report): string
    {
        $format = $report['filters']['format'];
        if (! in_array($format, ['pdf', 'csv', 'xlsx'], true)) {
            throw new RuntimeException('Selecciona un formato válido para los reportes.');
        }
        $target = $this->temporaryFile();
        $files = [];
        $zip = new ZipArchive;
        $opened = false;
        $complete = false;
        try {
            if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('No se pudo preparar la descarga de reportes.');
            }
            $opened = true;
            $documents = ['detalle' => $report];
            foreach ($report['summaries'] ?? [] as $summary) {
                $key = $summary['sheet'] === 'Resumen diario' ? 'resumen-diario' : 'primer-ultimo-dte';
                $documents[$key] = $this->summaryDocument($report, $summary);
            }
            $prefix = 'libro-iva-'.$report['filters']['document_type'].'-'.$report['filters']['from'].'-'.$report['filters']['to'];
            foreach ($documents as $key => $document) {
                $file = $this->temporaryFile();
                $files[] = $file;
                if ($format === 'xlsx') {
                    $this->xlsx($document, $file);
                } elseif ($format === 'pdf') {
                    if (file_put_contents($file, $this->pdf($document)) === false) {
                        throw new RuntimeException('No se pudo guardar el PDF para su descarga.');
                    }
                } else {
                    $stream = fopen($file, 'wb');
                    if ($stream === false) {
                        throw new RuntimeException('No se pudo preparar el CSV para su descarga.');
                    }
                    try {
                        $this->csv($document, $stream);
                    } finally {
                        fclose($stream);
                    }
                }
                if (! $zip->addFile($file, $prefix.'-'.$key.'.'.$format)) {
                    throw new RuntimeException('No se pudo añadir un documento a la descarga.');
                }
            }
            $closed = $zip->close();
            $opened = false;
            if (! $closed) {
                throw new RuntimeException('No se pudo completar la descarga de reportes.');
            }
            clearstatcache(true, $target);
            $complete = true;

            return $target;
        } finally {
            if ($opened) {
                $zip->close();
            }
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if (! $complete && is_file($target)) {
                unlink($target);
            }
        }
    }

    private function temporaryFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'vat-book-');
        if ($path === false) {
            throw new RuntimeException('No hay almacenamiento temporal disponible para generar el reporte.');
        }

        return $path;
    }

    /** @param array<string, mixed> $report
     * @param resource $stream */
    public function csv(array $report, $stream): void
    {
        parent::csv($report, $stream);
        if (isset($report['standaloneSummary'])) {
            $this->csvLine($stream, $report['summary']['totalRow']);
            $this->csvLine($stream, [$report['scope']]);

            return;
        }
        $this->csvLine($stream, [$report['filters']['document_type'] === '01' ? 'TOTAL GENERAL' : 'TOTALES', '', '', ...array_fill(0, count($report['table']['headers']) - 3, '')]);
        $this->csvLine($stream, ['Concepto', 'No sujeto', 'Exento', 'Gravado', 'IVA', 'Retención', 'Percepción', 'Total']);
        $this->csvLine($stream, ['Totales del libro', ...array_map(ReceiptMoney::decimal(...), array_values($report['totals']))]);
        if ($report['filters']['document_type'] === '03') {
            $this->csvLine($stream, ['RESUMEN DE OPERACIONES DE VENTA (01 y 03)']);
            $this->csvLine($stream, ['Operación', 'Propias: valor neto', 'Propias: débito fiscal', 'A cta de terceros: valor neto', 'A cta de terceros: débito fiscal', 'IVA retenido']);
            foreach ($report['operations'] as $operation) {
                $this->csvLine($stream, [$operation['label'], ...array_map(fn (?int $value): string => $value === null ? 'No incluido' : ReceiptMoney::decimal($value), array_values($operation['values']))]);
            }
        }
        $this->csvLine($stream, [$report['scope']]);
        $this->csvLine($stream, ['Ambiente', $report['environment'], 'Pendientes excluidos', (string) $report['excluded']['PENDIENTE'], 'Rechazados excluidos', (string) $report['excluded']['RECHAZADO']]);
    }

    /** @param resource $stream
     * @param list<string> $values */
    private function csvLine($stream, array $values): void
    {
        $values = array_map(fn (string $value): string => preg_match('/^[\s]*[=+@-]/u', $value) ? "'".$value : $value, $values);
        fputcsv($stream, $values, ',', '"', '', "\r\n");
    }

    /** @param array<string, mixed> $report */
    public function pdf(array $report): string
    {
        $pdf = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->setFooterMargin(7);
        $pdf->setFooterFont(['dejavusans', '', 7]);
        $pdf->SetMargins(8, 8, 8);
        $pdf->SetAutoPageBreak(true, 12);
        $pdf->SetCreator('Facturación V2');
        $pdf->SetTitle($report['title']);
        $pdf->SetFont('dejavusans', '', 7);
        $pdf->AddPage();
        $this->writePdfRows($pdf, isset($report['standaloneSummary']) ? 'reportes.iva-summary-pdf' : 'reportes.iva-pdf', $report);

        return $pdf->Output('', 'S');
    }

    /** @param array<string, mixed> $report
     * @param resource|string $target */
    public function xlsx(array $report, mixed $target): void
    {
        $book = new Spreadsheet;
        try {
            $book->getProperties()->setCreator('Facturación V2')->setTitle($report['title']);
            if (isset($report['standaloneSummary'])) {
                $this->summarySheet($book, $report['summary'], $report);
                $book->removeSheetByIndex(0);
                $book->setActiveSheetIndex(0);
                (new Xlsx($book))->save($target);

                return;
            }
            $sheet = $book->getActiveSheet()->setTitle($report['filters']['document_type'] === '03' ? 'Contribuyentes' : 'Consumidor final');
            $table = $report['table'];
            $last = Coordinate::stringFromColumnIndex(count($table['headers']));
            $headings = [$report['title'], ($report['issuer']['nombre'] ?? '').' · NRC '.($report['issuer']['nrc'] ?? ''),
                'Desde '.$report['filters']['from'].' hasta '.$report['filters']['to'].' · USD · '.($report['environment'] === '01' ? 'Producción' : 'PRUEBAS'), $report['scope']];
            foreach ($headings as $index => $title) {
                $row = $index + 1;
                $sheet->mergeCells('A'.$row.':'.$last.$row)->setCellValueExplicit('A'.$row, $title, DataType::TYPE_STRING);
            }
            foreach ($table['headers'] as $index => $header) {
                $sheet->setCellValueExplicit([$index + 1, 6], $header, DataType::TYPE_STRING);
                $sheet->getColumnDimensionByColumn($index + 1)->setWidth(in_array($index + 1, $table['moneyColumns'], true) ? 17 : ($index > 2 ? 35 : 13));
            }
            foreach ($table['rows'] as $index => $row) {
                foreach ($row as $column => $value) {
                    $sheet->setCellValueExplicit([$column + 1, $index + 7], $value ?? '', in_array($column + 1, $table['moneyColumns'], true) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                }
                if ($report['filters']['document_type'] === '01' && str_starts_with($row[0] ?? '', 'TOTAL DEL DÍA ')) {
                    $line = $index + 7;
                    $sheet->mergeCells('A'.$line.':H'.$line);
                    $sheet->getStyle('A'.$line.':'.$last.$line)->getFont()->setBold(true);
                    $sheet->getStyle('A'.$line.':'.$last.$line)->getFill()->setFillType('solid')->getStartColor()->setARGB('FFEEEEEE');
                }
            }
            $end = count($table['rows']) + 7;
            $firstMoney = $table['moneyColumns'][0];
            $sheet->setCellValueExplicit('A'.$end, $report['filters']['document_type'] === '01' ? 'TOTAL GENERAL' : 'TOTALES', DataType::TYPE_STRING);
            $fields = $report['filters']['document_type'] === '03' ? ['nonSubject', 'exempt', 'taxed', 'vat', 'retention', 'perception', 'total'] : ['nonSubject', 'exempt', 'taxed', 'vat', 'export', 'total'];
            foreach ($fields as $index => $field) {
                $sheet->setCellValueExplicit([$firstMoney + $index, $end], ReceiptMoney::decimal($report['totals'][$field] ?? 0), DataType::TYPE_NUMERIC);
            }
            $this->style($sheet, $last, $end, 6);
            $sheet->getStyle('A1')->getFont()->setSize(16)->setBold(true);
            $sheet->getStyle('A'.$end.':'.$last.$end)->getFont()->setBold(true);
            $sheet->getStyle('A1:'.$last.'4')->getAlignment()->setWrapText(true);
            $sheet->getRowDimension(4)->setRowHeight(28);
            foreach ($table['moneyColumns'] as $column) {
                $sheet->getStyle(Coordinate::stringFromColumnIndex($column).'7:'.Coordinate::stringFromColumnIndex($column).$end)->getNumberFormat()->setFormatCode('#,##0.00');
            }
            $sheet->setAutoFilter('A6:'.$last.max(6, $end - 1));
            $sheet->freezePane('D7');
            $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, 6);
            $sheet->mergeCells('A'.($end + 2).':'.$last.($end + 2))->setCellValueExplicit('A'.($end + 2), 'Documentos: '.$report['count'].' · Anulados (sin sumar): '.$report['annulled'].' · Pendientes excluidos: '.$report['excluded']['PENDIENTE'].' · Rechazados excluidos: '.$report['excluded']['RECHAZADO'], DataType::TYPE_STRING);
            if ($report['filters']['document_type'] === '03') {
                $summary = $book->createSheet()->setTitle('Resumen de operaciones');
                $summary->mergeCells('A1:F1')->setCellValue('A1', 'RESUMEN DE OPERACIONES DE VENTA (01 y 03)');
                $summary->mergeCells('A2:F2')->setCellValueExplicit('A2', $report['scope'], DataType::TYPE_STRING);
                $headers = ['Operación', 'Propias: valor neto', 'Propias: débito fiscal', 'A cta de terceros: valor neto', 'A cta de terceros: débito fiscal', 'IVA retenido'];
                $summary->fromArray($headers, null, 'A4');
                foreach ($report['operations'] as $index => $operation) {
                    $summary->setCellValueExplicit([1, $index + 5], $operation['label'], DataType::TYPE_STRING);
                    foreach ($operation['values'] as $column => $value) {
                        $summary->setCellValueExplicit([$column + 2, $index + 5], $value === null ? 'No incluido' : ReceiptMoney::decimal($value), $value === null ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                    }
                }
                $this->style($summary, 'F', count($report['operations']) + 4, 4);
                $summary->getColumnDimension('A')->setWidth(62);
                foreach (range('B', 'F') as $column) {
                    $summary->getColumnDimension($column)->setWidth(22);
                }
                $summary->getStyle('B5:F'.(count($report['operations']) + 4))->getNumberFormat()->setFormatCode('#,##0.00');
                $summary->getStyle('A2:F2')->getAlignment()->setWrapText(true);
                $summary->getRowDimension(2)->setRowHeight(30);
                $summary->freezePane('B5');
            }
            $book->setActiveSheetIndex(0);
            (new Xlsx($book))->save($target);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    /** @param array<string, mixed> $summary
     * @param array<string, mixed> $report */
    private function summarySheet(Spreadsheet $book, array $summary, array $report): void
    {
        $sheet = $book->createSheet()->setTitle($summary['sheet']);
        $last = Coordinate::stringFromColumnIndex(count($summary['headers']));
        $sheet->mergeCells('A1:'.$last.'1')->setCellValueExplicit('A1', $summary['title'].' · Todas las cajas', DataType::TYPE_STRING);
        $sheet->mergeCells('A2:'.$last.'2')->setCellValueExplicit('A2', ($report['issuer']['nombre'] ?? '').' · NRC '.($report['issuer']['nrc'] ?? '').' · Del '.$report['filters']['from'].' al '.$report['filters']['to'].' · USD', DataType::TYPE_STRING);
        foreach ($summary['headers'] as $index => $header) {
            $sheet->setCellValueExplicit([$index + 1, 3], $header, DataType::TYPE_STRING);
            $sheet->getColumnDimensionByColumn($index + 1)->setWidth(in_array($index + 1, $summary['moneyColumns'], true) ? 20 : 34);
        }
        foreach ($summary['rows'] as $index => $row) {
            foreach ($row as $column => $value) {
                $sheet->setCellValueExplicit([$column + 1, $index + 4], $value, in_array($column + 1, $summary['moneyColumns'], true) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }
        $end = count($summary['rows']) + 4;
        foreach ($summary['totalRow'] as $column => $value) {
            $sheet->setCellValueExplicit([$column + 1, $end], $value, in_array($column + 1, $summary['moneyColumns'], true) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
        }
        $sheet->mergeCells('A'.$end.':'.Coordinate::stringFromColumnIndex($summary['moneyColumns'][0] - 1).$end);
        $this->style($sheet, $last, $end, 3);
        $sheet->getStyle('A'.$end.':'.$last.$end)->getFont()->setBold(true);
        foreach ($summary['moneyColumns'] as $column) {
            $name = Coordinate::stringFromColumnIndex($column);
            $sheet->getStyle($name.'4:'.$name.$end)->getNumberFormat()->setFormatCode('#,##0.00');
        }
        $sheet->freezePane('B4');
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, 3);
    }

    private function style(Worksheet $sheet, string $last, int $end, int $header): void
    {
        $sheet->getStyle('A1:'.$last.$end)->getFont()->setName('Aptos')->setSize(10);
        $sheet->getStyle('A'.$header.':'.$last.$header)->getFont()->setBold(true);
        $sheet->getStyle('A'.$header.':'.$last.$header)->getFill()->setFillType('solid')->getStartColor()->setARGB('FFE8E8E8');
        $sheet->getStyle('A'.$header.':'.$last.$end)->getAlignment()->setWrapText(true)->setVertical('top');
        $sheet->getRowDimension($header)->setRowHeight(34);
        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
    }
}
