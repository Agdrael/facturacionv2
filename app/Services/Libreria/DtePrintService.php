<?php

namespace App\Services\Libreria;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use TCPDF;

class DtePrintService
{
    public function __construct(private SaleTicketService $tickets, private DteDiscountBreakdownService $discounts, private DteHistoryDocumentService $documents) {}

    /** @param array<string, mixed> $record */
    public function render(array $record): string
    {
        $doc = $record['document'];
        $generic = ! in_array($record['type'], ['01', '03'], true);
        if (! in_array($record['state'], ['ACEPTADO', 'ANULADO'], true)
            || ! is_array($doc['cuerpoDocumento'] ?? null) || $doc['cuerpoDocumento'] === []) {
            throw ValidationException::withMessages(['document' => 'El DTE no conserva un contenido fiscal completo para imprimir.']);
        }
        $details = array_is_list($doc['cuerpoDocumento']) ? $doc['cuerpoDocumento'] : [$doc['cuerpoDocumento']];
        foreach ($details as $line) {
            if (! is_array($line) || (! $generic && (! is_numeric($line['cantidad'] ?? null) || ! is_scalar($line['descripcion'] ?? null)))
                || (isset($line['cantidad']) && ! is_numeric($line['cantidad'])) || (isset($line['descripcion']) && ! is_scalar($line['descripcion']))) {
                throw ValidationException::withMessages(['document' => 'Un detalle del DTE requiere revisión antes de imprimir.']);
            }
        }
        $logos = ['left' => $this->logo('colegiosalesiano.png', 800), 'right' => $this->logo('salesianoselsalvador.png', 300), 'brand' => $this->logo('logo_factv2_negro_color.png', 500)];
        $pdf = new class extends TCPDF
        {
            public string $reference = '';

            public string $stateMark = '';

            public bool $annulled = false;

            public function Header(): void
            {
                if ($this->getPage() > 1) {
                    $this->SetFont('dejavusans', 'B', 8);
                    $this->SetXY(8, 9);
                    $this->SetTextColor($this->stateMark === '' ? 0 : 170, 0, 0);
                    $this->Cell(194, 5, 'DOCUMENTO TRIBUTARIO ELECTRÓNICO · '.($this->stateMark ?: 'Continuación'), 0, 1, 'C');
                    $this->SetTextColor(0, 0, 0);
                    $this->SetFont('dejavusans', '', 7);
                    $this->Cell(194, 5, $this->reference, 0, 1, 'C');
                    $this->Line(8, 22, 202, 22);
                }
            }

            public function Footer(): void
            {
                if ($this->annulled) {
                    $width = $this->getPageWidth();
                    $height = $this->getPageHeight();
                    $this->StartTransform();
                    $this->Rotate(45, $width / 2, $height / 2);
                    $this->setAlpha(0.14);
                    $this->SetTextColor(175, 35, 35);
                    $this->SetFont('dejavusans', 'B', 76);
                    $this->SetXY(($width - 194) / 2, ($height - 32) / 2);
                    $this->Cell(194, 32, 'ANULADO', 0, 0, 'C');
                    $this->StopTransform();
                    $this->setAlpha(1);
                }
                $this->SetY(-15);
                $this->SetDrawColor(180, 180, 180);
                $this->Line(8, $this->GetY(), 202, $this->GetY());
                $this->SetFont('dejavusans', '', 7);
                $this->SetTextColor(90, 90, 90);
                $this->SetXY(155, $this->GetY() + 2);
                $this->Cell(47, 5, 'Página '.$this->getAliasNumPage().' de '.$this->getAliasNbPages(), 0, 0, 'R');
            }
        };
        $pdf->reference = $record['number'];
        $pdf->annulled = $record['state'] === 'ANULADO';
        $pdf->stateMark = implode(' · ', array_filter([$record['state'] === 'ANULADO' ? 'ANULADO' : null, $record['environment'] === '00' ? 'AMBIENTE DE PRUEBAS' : null]));
        $pdf->SetCreator('Facturación · Colegio Santa Cecilia');
        $pdf->SetTitle($record['number']);
        $pdf->SetAuthor('Asociación Institución Salesiana');
        $pdf->SetMargins(8, 27, 8);
        $pdf->SetHeaderMargin(8);
        $pdf->SetFooterMargin(8);
        $pdf->SetAutoPageBreak(true, 20);
        $pdf->SetFont('dejavusans', '', 7);
        $pdf->AddPage('P', 'A4');
        $pdf->SetXY(8, 10);
        $pdf->Line(8, 9, 202, 9);
        $pdf->SetFont('dejavusans', 'B', 11);
        $pdf->Cell(194, 6, 'DOCUMENTO TRIBUTARIO ELECTRÓNICO', 0, 1, 'C');
        $pdf->SetFont('dejavusans', '', 9);
        $pdf->Cell(194, 5, DteHistoryDocumentService::TYPES[$record['type']] ?? ('Documento tributario electrónico '.$record['type']), 0, 1, 'C');
        $pdf->Image('@'.$logos['left'], 9, 23, 65, 0, 'JPEG');
        $pdf->Image('@'.$logos['brand'], 121, 34, 48, 0, 'JPEG');
        $pdf->Image('@'.$logos['right'], 172, 24, 27, 0, 'JPEG');
        $pdf->write2DBarcode($this->tickets->consultationUrl($doc), 'QRCODE,H', 90, 25, 28, 28,
            ['padding' => 'auto', 'fgcolor' => [0, 0, 0], 'bgcolor' => [255, 255, 255]], 'N');
        $pdf->SetXY(8, 60);
        $pdf->SetFont('dejavusans', '', 6.6);
        if ($record['state'] === 'ANULADO' || $record['environment'] === '00') {
            $labels = array_filter([$record['state'] === 'ANULADO' ? 'ANULADO' : null, $record['environment'] === '00' ? 'AMBIENTE DE PRUEBAS' : null]);
            $pdf->SetTextColor(170, 25, 25);
            $pdf->SetFont('dejavusans', 'B', 9);
            $pdf->Cell(194, 5, implode(' · ', $labels), 0, 1, 'C');
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont('dejavusans', '', 6.6);
        }
        $catalogs = $this->catalogs();
        $discounts = $generic ? [] : $this->discounts->forDocument($doc);
        $view = view('libreria.dtes.pdf', ['record' => $record, 'doc' => $doc, 'printer' => $this, 'catalogs' => $catalogs,
            'discounts' => $discounts, 'generic' => $generic, 'documents' => $this->documents, 'detailTable' => $generic ? $this->detailTable($details, ! array_is_list($doc['cuerpoDocumento'])) : []]);
        $pdf->writeHTML($view->fragment('identity'), true, false, true, false, '');
        $pdf->Ln(2);
        $pdf->SetFont('dejavusans', '', 6.6);
        $pdf->writeHTML($view->fragment('items'), true, false, true, false, '');
        if ($pdf->getPage() === 1 && $pdf->GetY() < 207) {
            $pdf->SetY(207);
        }
        $pdf->Ln(2);
        $pdf->SetFont('dejavusans', '', 6.6);
        $pdf->writeHTML($view->fragment('summary'), false, false, true, false, '');
        $pdf->writeHTML($view->fragment('responsibles'), false, false, true, false, '');
        if (mb_strlen((string) ($doc['resumen']['observaciones'] ?? '')) > 500) {
            $pdf->Ln(3);
            if ($pdf->GetY() + 22 > $pdf->getPageHeight() - $pdf->getBreakMargin()) {
                $pdf->AddPage();
            }
            $pdf->writeHTML($view->fragment('observations'), true, false, true, false, '');
        }

        return $pdf->Output('', 'S');
    }

    /** @param list<array<string, mixed>> $details
     * @return array{columns: array<string, string>, rows: list<array<string, mixed>>} */
    private function detailTable(array $details, bool $structured = false): array
    {
        if ($structured) {
            $rows = [];
            foreach ($details[0] as $field => $value) {
                if ($value === null || in_array($field, ['observaciones', 'totalLetras'], true)) {
                    continue;
                }
                $money = array_key_exists($field, DteHistoryDocumentService::TOTAL_FIELDS)
                    || in_array($field, ['subTotal', 'iva', 'montoSujetoPercepcion', 'ivaPercibido', 'comision', 'ivaComision', 'montoSinPercepcion'], true);
                $rows[] = ['field' => DteHistoryDocumentService::TOTAL_FIELDS[$field] ?? Str::headline($field),
                    'value' => $money ? $this->amount($value) : (is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))];
            }

            return ['columns' => ['field' => 'Detalle', 'value' => 'Valor'], 'rows' => $rows];
        }
        $labels = ['numItem' => 'N.º', 'codigo' => 'Código', 'descripcion' => 'Descripción', 'cantidad' => 'Cant.', 'uniMedida' => 'Unidad',
            'precioUni' => 'Precio unitario', 'valorUni' => 'Valor unitario', 'montoDescu' => 'Descuento',
            'ventaNoSuj' => 'Ventas no sujetas', 'ventaExenta' => 'Ventas exentas', 'ventaGravada' => 'Ventas gravadas',
            'compra' => 'Compra', 'valor' => 'Valor donado', 'numeroDocumento' => 'Documento relacionado', 'numDocumento' => 'Documento',
            'fechaEmision' => 'Fecha de emisión', 'montoSujetoGrav' => 'Monto sujeto a retención', 'ivaRetenido' => 'IVA retenido'];
        $columns = array_filter($labels, fn ($field): bool => collect($details)->contains(fn ($row): bool => array_key_exists($field, $row)), ARRAY_FILTER_USE_KEY);
        if ($columns === []) {
            foreach ($details as $row) {
                foreach ($row as $field => $value) {
                    if (is_scalar($value)) {
                        $columns[$field] = Str::headline($field);
                    }
                }
            }
        }

        return ['columns' => $columns, 'rows' => $details];
    }

    /** @param array<string, array<string, string>> $catalogs */
    public function detailValue(string $field, mixed $value, array $catalogs): string
    {
        if ($field === 'uniMedida') {
            return $catalogs['units'][(string) $value] ?? (string) $value;
        }
        if (in_array($field, ['precioUni', 'valorUni', 'montoDescu', 'ventaNoSuj', 'ventaExenta', 'ventaGravada', 'compra', 'valor', 'montoSujetoGrav', 'ivaRetenido'], true)) {
            return $this->amount($value, in_array($field, ['precioUni', 'valorUni'], true) ? 5 : 2);
        }

        return is_scalar($value) ? (string) $value : '—';
    }

    private function logo(string $filename, int $maximumWidth): string
    {
        $path = public_path('images/'.$filename);
        if (! is_readable($path)) {
            throw ValidationException::withMessages(['image' => 'Falta un logo requerido para imprimir el documento.']);
        }
        $source = imagecreatefrompng($path);
        if ($source === false) {
            throw ValidationException::withMessages(['image' => 'No se pudo leer uno de los logos del documento.']);
        }
        $width = max(1, min($maximumWidth, imagesx($source)));
        $height = max(1, (int) round(imagesy($source) * $width / imagesx($source)));
        $target = imagecreatetruecolor($width, $height);
        $white = imagecolorallocate($target, 255, 255, 255);
        if ($white === false) {
            throw ValidationException::withMessages(['image' => 'No se pudo preparar el logo para imprimir.']);
        }
        imagefill($target, 0, 0, $white);
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
        unset($source);
        ob_start();
        imagejpeg($target, null, 92);
        $result = ob_get_clean();
        unset($target);

        return $result === false ? '' : $result;
    }

    public function amount(mixed $value, int $places = 2): string
    {
        if ($places < 0) {
            throw new \InvalidArgumentException('La cantidad de decimales no puede ser negativa.');
        }

        return is_numeric($value) ? '$'.BigDecimal::of((string) $value)->toScale($places, RoundingMode::HalfUp) : '—';
    }

    public function quantity(mixed $value): string
    {
        return is_numeric($value) ? (string) BigDecimal::of((string) $value)->strippedOfTrailingZeros() : '—';
    }

    /** @param array<string, mixed> $doc */
    public function operation(array $doc): string
    {
        return match ((int) ($doc['resumen']['condicionOperacion'] ?? 0)) {
            1 => 'Contado', 2 => 'Crédito', 3 => 'Otro', default => 'No especificada'
        };
    }

    /** @param array<string, mixed> $party
     * @param  array<string, array<string, string>>  $catalogs
     */
    public function address(array $party, array $catalogs): string
    {
        $address = is_array($party['direccion'] ?? null) ? $party['direccion'] : [];
        $department = (string) ($address['departamento'] ?? '');
        $municipality = (string) ($address['municipio'] ?? '');

        return implode(', ', array_filter([(string) ($address['complemento'] ?? ''),
            $catalogs['municipalities'][$department.':'.$municipality] ?? $municipality,
            $catalogs['departments'][$department] ?? $department]));
    }

    /** @return array<string, array<string, string>> */
    private function catalogs(): array
    {
        $db = DB::connection('dtesantacecilia');
        $result = ['departments' => [], 'municipalities' => [], 'units' => [], 'documents' => []];
        foreach (['CAT-012' => 'departments', 'CAT-013' => 'municipalities', 'CAT-014' => 'units', 'CAT-022' => 'documents'] as $table => $key) {
            if (! $db->getSchemaBuilder()->hasTable('public.'.$table)) {
                continue;
            }
            $rows = [];
            foreach ($db->table('public.'.$table)->get() as $row) {
                $id = $key === 'municipalities' ? $row->departamento.':'.$row->codigo : (string) $row->codigo;
                $rows[$id][] = (string) $row->valores;
            }
            foreach ($rows as $id => $names) {
                $names = array_unique($names);
                if (count($names) === 1) {
                    $result[$key][$id] = $names[0];
                }
            }
        }

        return $result;
    }
}
