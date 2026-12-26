<?php

namespace App\Documents;

use FPDF;
use RuntimeException;

/** Course roster based on the original Mateo letter-sized PDF layout. */
final class CourseListPdf
{
    public function render(string $school, string $course, int $year, array $students, ?string $logoPath): string
    {
        $temporary = null;
        try {
            if ($logoPath && strtolower((string) pathinfo($logoPath, PATHINFO_EXTENSION)) === 'webp') {
                $image = imagecreatefromwebp($logoPath);
                if ($image === false) {
                    throw new RuntimeException('No se pudo abrir el logo.');
                }
                $directory = storage_path('app/tmp-pdf');
                if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                    throw new RuntimeException('No se pudo preparar el logo.');
                }
                $temporary = tempnam($directory, 'course-logo-');
                if ($temporary === false || ! imagepng($image, $temporary)) {
                    throw new RuntimeException('No se pudo preparar el logo.');
                }
                $logoPath = $temporary;
            }
            $pdf = new FPDF('P', 'mm', 'Letter');
            $fontPath = resource_path('fonts/fpdf').DIRECTORY_SEPARATOR;
            $pdf->AddFont('GoogleSansFlex', '', 'GoogleSansFlex-Regular.json', $fontPath);
            $pdf->AddFont('GoogleSansFlex', 'B', 'GoogleSansFlex-Bold.json', $fontPath);
            $pdf->SetMargins(12, 12, 12);
            $pdf->SetAutoPageBreak(true, 12);
            $pdf->AddPage();
            $width = 215.9;
            if ($logoPath && is_file($logoPath)) {
                $size = getimagesize($logoPath);
                if ($size && $size[1] > 0) {
                    $height = 80 * (25.4 / 96);
                    $logoWidth = min(50, $height * $size[0] / $size[1]);
                    $pdf->Image($logoPath, ($width - $logoWidth) / 2, 12, $logoWidth, 0, $temporary ? 'PNG' : '');
                }
            }
            $pdf->SetY(36.2);
            $pdf->SetTextColor(45, 55, 72);
            $pdf->SetFont('GoogleSansFlex', 'B', 10);
            $pdf->Cell(0, 5, $this->fit($pdf, $school, 185), 0, 1, 'C');
            $pdf->SetFont('GoogleSansFlex', '', 9.5);
            $pdf->Cell(0, 5, $this->text('Unidad Técnico Pedagógica'), 0, 1, 'C');
            $pdf->Ln(6);
            $pdf->SetFont('GoogleSansFlex', 'B', 13);
            $pdf->Cell(0, 7, $this->fit($pdf, 'Lista de Curso '.$course.' · '.$year, 185), 0, 1, 'C');
            $men = count(array_filter($students, fn ($s) => strtoupper((string) ($s->declared_sex ?? '')) === 'M'));
            $women = count(array_filter($students, fn ($s) => strtoupper((string) ($s->declared_sex ?? '')) === 'F'));
            $pdf->SetFont('GoogleSansFlex', '', 9.3);
            $pdf->Cell(0, 7, $this->text('Total estudiantes: '.count($students).'   |   Hombres: '.$men.'   Mujeres: '.$women), 0, 1, 'C');
            $pdf->Ln(3);
            $columns = [12, 34, 44, 44, 44];
            $tableX = ($width - array_sum($columns)) / 2;
            $header = function () use ($pdf, $columns, $tableX): void {
                $pdf->SetFillColor(230, 236, 243);
                $pdf->SetDrawColor(145, 145, 145);
                $pdf->SetLineWidth(.75 * 25.4 / 96);
                $pdf->SetFont('GoogleSansFlex', 'B', 8.5);
                $pdf->SetX($tableX);
                foreach (['N°', 'Documento', 'Apellido Paterno', 'Apellido Materno', 'Nombres'] as $i => $title) {
                    $pdf->Cell($columns[$i], 8, $this->text($title), 1, $i === 4 ? 1 : 0, 'C', true);
                }
            };
            $header();
            foreach ($students as $index => $student) {
                if ($pdf->GetY() + 8 > 267) {
                    $pdf->AddPage();
                    $header();
                }
                $pdf->SetFont('GoogleSansFlex', '', 8.3);
                $pdf->SetX($tableX);
                $values = [(string) ($index + 1), $this->document($student), $student->paternal_surname ?? '', $student->maternal_surname ?? '', $student->given_names ?? ''];
                foreach ($values as $i => $value) {
                    $pdf->Cell($columns[$i], 8, $this->fit($pdf, (string) $value, $columns[$i] - 2), 1, $i === 4 ? 1 : 0, 'C');
                }
            }
            if ($students === []) {
                $pdf->SetX($tableX);
                $pdf->SetFont('GoogleSansFlex', '', 8.3);
                $pdf->Cell(array_sum($columns), 8, $this->text('No hay estudiantes en este curso.'), 1, 1, 'C');
            }
            $out = $pdf->Output('S');
            if (! is_string($out)) {
                throw new RuntimeException('No se pudo generar la lista.');
            }

            return $out;
        } finally {
            if ($temporary && is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function text(string $value): string
    {
        return iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $value) ?: '';
    }

    private function fit(FPDF $pdf, string $value, float $width): string
    {
        $text = $this->text($value);
        if ($pdf->GetStringWidth($text) <= $width) {
            return $text;
        }
        while ($text !== '' && $pdf->GetStringWidth($text.'...') > $width) {
            $text = substr($text, 0, -1);
        }

        return $text.'...';
    }

    private function document(object $student): string
    {
        $number = trim((string) ($student->document_number ?? ''));
        if ($number === '') {
            return '—';
        }
        if (($student->document_type ?? '') !== 'rut') {
            return $number;
        }
        $digits = strtoupper((string) preg_replace('/[^0-9k]/i', '', $number));
        if (strlen($digits) < 2) {
            return $number;
        }

        return number_format((int) substr($digits, 0, -1), 0, '', '.').'-'.substr($digits, -1);
    }
}
