<?php

namespace App\Documents;

use Carbon\Carbon;
use FPDF;
use RuntimeException;

/** Formato del libro de matrícula del proyecto Mateo. */
final class EnrollmentBookPdf
{
    public function render(int $year, string $level, array $students, int $rowCount, ?string $logoPath, string $today): string
    {
        $temporary = null;
        try {
            if ($logoPath && strtolower((string) pathinfo($logoPath, PATHINFO_EXTENSION)) === 'webp') {
                $image = imagecreatefromwebp($logoPath);
                $directory = storage_path('app/tmp-pdf');
                if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                    throw new RuntimeException('No se pudo preparar el logo.');
                }
                $temporary = tempnam($directory, 'book-logo-');
                if ($image === false || $temporary === false || ! imagepng($image, $temporary)) {
                    throw new RuntimeException('No se pudo preparar el logo.');
                }
                $logoPath = $temporary;
            }
            $pdf = new FPDF('L', 'mm', [820, 210]);
            $pdf->SetMargins(10, 10, 10);
            $pdf->SetAutoPageBreak(true, 15);
            $pdf->AliasNbPages();
            $headers = [
                [8, 'Nº'], [65, 'Nombre del Estudiante'], [8, 'SX'], [20, 'RUN'], [25, 'Fecha Nacimiento'], [25, 'Edad'],
                [35, 'Nivel'], [20, 'Curso'], [70, 'Domicilio'], [10, 'COM'], [55, 'Procedencia'], [25, 'Fecha Matrícula'],
                [25, 'Fecha Retiro'], [45, 'Causal del Retiro'], [15, 'Vive Con'], [55, 'Nombre Apoderado 1'],
                [70, 'Domicilio Apoderado 1'], [20, 'Teléfono'], [55, 'Nombre Apoderado 2'],
                [70, 'Domicilio Apoderado 2'], [20, 'Teléfono'], [45, 'Observaciones'],
            ];
            $text = fn (?string $value): string => iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $value ?? '') ?: '';
            $header = function () use ($pdf, $headers, $level, $year, $logoPath, $temporary, $text): void {
                $pdf->AddPage();
                $pdf->SetFont('Arial', 'B', 10);
                $x = $pdf->GetX();
                $y = $pdf->GetY();
                $pdf->Cell(786, 25, '', 1, 1, 'C');
                if ($logoPath && is_file($logoPath)) {
                    $imageSize = getimagesize($logoPath);
                    if ($imageSize && $imageSize[0] > 0 && $imageSize[1] > 0) {
                        $logoWidth = min(11, 13 * $imageSize[0] / $imageSize[1]);
                        $pdf->Image($logoPath, $x + (786 - $logoWidth) / 2, $y + 2, $logoWidth, 0, $temporary ? 'PNG' : '');
                    }
                }
                $pdf->SetY($y + 15);
                $pdf->Cell(786, 8, $text('LIBRO DE MATRÍCULA ENSEÑANZA '.($level === 'parvularia' ? 'PREBÁSICA' : 'BÁSICA').' AÑO '.$year), 0, 1, 'C');
                $pdf->SetY($pdf->GetY() + 2);
                $pdf->SetFont('Arial', 'B', 7);
                $pdf->Cell(286, 5, $text('ANTECEDENTES DEL ESTUDIANTE'), 1, 0, 'C');
                $pdf->Cell(150, 5, $text('ANTECEDENTES ESCOLARES'), 1, 0, 'C');
                $pdf->Cell(350, 5, $text('ANTECEDENTES FAMILIARES'), 1, 1, 'C');
                foreach ($headers as [$width, $title]) {
                    $pdf->Cell($width, 5, $text($title), 1, 0, 'C');
                }
                $pdf->Ln();
            };
            $header();
            for ($index = 0; $index < $rowCount; $index++) {
                if ($pdf->GetY() > 188) {
                    $header();
                }
                $student = $students[$index] ?? null;
                $guardian1 = $student->guardians[0] ?? null;
                $guardian2 = $student->guardians[1] ?? null;
                $name = fn ($person): string => $person ? trim(($person->paternal_surname ?? '').' '.($person->maternal_surname ?? '').' '.($person->given_names ?? '')) : '';
                $date = fn ($value): string => $value ? Carbon::parse($value)->format('d/m/Y') : '';
                $age = '';
                if ($student && $student->birth_date) {
                    $difference = Carbon::parse($student->birth_date)->diff(Carbon::parse($today));
                    $age = $difference->y.' años '.$difference->m.' meses';
                }
                $sex = mb_strtoupper(trim((string) ($student->declared_sex ?? '')), 'UTF-8');
                $sex = in_array(mb_substr($sex, 0, 1), ['M', 'F'], true) ? mb_substr($sex, 0, 1) : '';
                $commune = trim((string) ($student->declared_commune ?? ''));
                if ($commune === '') {
                    $commune = trim((string) ($student->address_commune_code ?? ''));
                }
                if (in_array(mb_strtolower($commune, 'UTF-8'), ['los ángeles', 'los angeles', '08301'], true)) {
                    $commune = 'LA';
                }
                $livesWith = trim((string) ($student->lives_with ?? ''));
                if (mb_strtolower($livesWith, 'UTF-8') === 'ambos padres') {
                    $livesWith = 'Padres';
                }
                $document = trim((string) ($student->document_number ?? ''));
                if (($student->document_type ?? '') === 'rut') {
                    $digits = strtoupper((string) preg_replace('/[^0-9k]/i', '', $document));
                    if (strlen($digits) >= 2) {
                        $document = number_format((int) substr($digits, 0, -1), 0, '', '.').'-'.substr($digits, -1);
                    }
                }
                $values = [(string) ($index + 1), $name($student), $sex, $document, $date($student->birth_date ?? null), $age,
                    $student ? ($level === 'parvularia' ? 'Educación Parvularia' : 'Educación Básica') : '', $student->course ?? '', $student->address ?? '', $commune,
                    $student->previous_school ?? '', $date($student->enrolled_on ?? null), '', '', $livesWith, $name($guardian1), $guardian1->address_line ?? '',
                    $guardian1->phone ?? '', $name($guardian2), $guardian2->address_line ?? '', $guardian2->phone ?? '', ''];
                foreach ($headers as $i => [$width]) {
                    $pdf->SetFont('Arial', $i === 0 ? 'B' : '', 7);
                    $pdf->Cell($width, 5, $text((string) $values[$i]), 1, $i === count($headers) - 1 ? 1 : 0, in_array($i, [0, 2, 4, 9, 11], true) ? 'C' : 'L');
                }
            }
            $binary = $pdf->Output('S');
            if (! is_string($binary)) {
                throw new RuntimeException('No fue posible generar el libro.');
            }

            return $binary;
        } finally {
            if ($temporary && is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
