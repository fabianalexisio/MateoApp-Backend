<?php

namespace App\Documents;

use Carbon\Carbon;
use FPDF;
use RuntimeException;

/** Geometría y encabezados del libro imprimible de Mateo Laravel. */
final class ClassBookPdf
{
    public function render(string $level, int $part, array $students, int $startNumber): string
    {
        $early = $level === 'parvularia';
        $basic = [
            1 => [185.0, ['N°', 'Nombre del Estudiante', 'RUN', 'SX', 'F.Nac.', 'Comuna'], [14.0, 85.0, 26.0, 5.0, 22.0, 33.0], ['number', 'student', 'run', 'sex', 'birth', 'commune']],
            2 => [190.0, ['Domicilio', 'Procedencia', 'F.Incorp.', 'Prom.'], [93.0, 43.0, 31.0, 23.0], ['address', 'previous', 'joined', 'average']],
            3 => [188.0, ['Vive Con', 'Padre', 'Madre', 'Apoderado'], [26.0, 46.0, 46.0, 70.0], ['lives', 'father', 'mother', 'guardian']],
            4 => [189.0, ['Domicilio Apod.', 'Teléfono', 'Email'], [70.0, 53.0, 66.0], ['guardian_address', 'guardian_phone', 'guardian_email']],
            5 => [191.0, ['Info. Salud', 'Datos Interés', 'Tel. Emergencia'], [71.0, 60.0, 60.0], ['health', 'interests', 'emergency_phone']],
        ];
        $preschoolColumns = [
            ['student', 'Apellido Paterno + Apellido Materno + Nombres', 82.0, 'L'], ['run', 'RUN', 28.0, 'C'],
            ['birth', 'Fecha Nacimiento', 23.0, 'C'], ['address', 'Domicilio', 41.0, 'L'], ['support', 'Nee Apoyo', 23.0, 'C'],
            ['previous', 'Procedencia', 29.0, 'L'], ['joined', 'Fecha Ingreso', 19.0, 'C'], ['exit', 'Fecha Egreso', 19.0, 'C'],
            ['father', 'Padre', 23.0, 'L'], ['mother', 'Madre', 23.0, 'L'], ['lives', 'Persona con quien vive', 32.0, 'L'],
            ['guardian', 'Nombre', 60.0, 'L'], ['guardian_address', 'Domicilio', 69.0, 'L'],
            ['guardian_phone', 'Telefono', 38.0, 'L'], ['guardian_email', 'Correo electronico', 45.0, 'L'],
        ];
        if ($early) {
            $pages = [];
            foreach ($preschoolColumns as $column) {
                $last = count($pages) - 1;
                if ($last < 0 || array_sum(array_column($pages[$last], 2)) + $column[2] > 259.4) {
                    $pages[] = [];
                    $last++;
                }
                $pages[$last][] = $column;
            }
            $cols = $pages[$part - 1] ?? throw new RuntimeException('Parte de libro no válida.');
            $headers = array_column($cols, 1); $widths = array_column($cols, 2); $keys = array_column($cols, 0); $align = array_column($cols, 3);
            $pdf = new FPDF('L', 'mm', 'Letter');
            $margin = 10.0; $tableHeight = 152.0; $headerHeight = 6.0; $limit = 25;
            $top = max(8.0, ($pdf->GetPageHeight() - $tableHeight - $headerHeight) / 2.0);
        } else {
            [$width, $headers, $widths, $keys] = $basic[$part] ?? throw new RuntimeException('Parte de libro no válida.');
            $pdf = new FPDF('P', 'mm', 'A4');
            $margin = (210.0 - $width) / 2.0; $tableHeight = 277.0; $headerHeight = 5.0; $limit = 50; $top = (297.0 - $tableHeight) / 2.0;
            $align = [];
        }
        $pdf->SetMargins($margin, $top, $margin);
        $pdf->SetAutoPageBreak(false);
        $pages = array_chunk($students, $limit);
        if (! $pages) $pages = [[]];
        $encode = static fn (string $value): string => iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $value) ?: '';
        $normal = static function (string $value): string {
            $value = trim((string) preg_replace('/\s+/u', ' ', $value));
            $letters = preg_replace('/[^\p{L}]+/u', '', $value);
            return $letters !== '' && $letters === mb_strtoupper($letters, 'UTF-8') ? mb_convert_case($value, MB_CASE_TITLE, 'UTF-8') : $value;
        };
        $date = static fn ($value): string => $value ? Carbon::parse($value)->format('d/m/Y') : '';
        $number = $startNumber;
        foreach ($pages as $page) {
            $pdf->AddPage();
            $pdf->SetFont('Arial', 'B', $early ? 7 : 9); $pdf->SetFillColor(240, 240, 240); $pdf->SetDrawColor(0, 0, 0); $pdf->SetLineWidth(0.2);
            foreach ($headers as $i => $header) $pdf->Cell($widths[$i], $headerHeight, $encode($header), 1, $i === count($headers) - 1 ? 1 : 0, 'C', true);
            $startY = $pdf->GetY(); $pdf->SetFont('Arial', '', 9);
            for ($i = 0; $i < $limit; $i++) {
                $height = $i === $limit - 1 ? max(0.1, $tableHeight - ($pdf->GetY() - $startY)) : ($early ? 152.0 / 25.0 : ($i === 2 ? 6.0 : 5.54));
                $s = $page[$i] ?? null;
                $v = $s ? ['number' => (string) $number++, 'student' => trim(($s->paternal_surname ?? '').' '.($s->maternal_surname ?? '').' '.($s->given_names ?? '')),
                    'run' => $s->formatted_document ?? '', 'sex' => $s->declared_sex ?? '', 'birth' => $date($s->birth_date ?? null), 'commune' => $s->commune ?? '',
                    'address' => $s->address ?? '', 'previous' => $s->previous_school ?? '', 'joined' => $date($s->enrolled_on ?? null), 'average' => '',
                    'lives' => $s->lives_with ?? '', 'father' => $s->father ?? '', 'mother' => $s->mother ?? '', 'guardian' => $s->guardian ?? '',
                    'guardian_address' => $s->guardian_address ?? '', 'guardian_phone' => $s->guardian_phone ?? '', 'guardian_email' => $s->guardian_email ?? '',
                    'health' => $s->health ?? '', 'interests' => '', 'emergency_phone' => $s->guardian_phone ?? '', 'support' => '', 'exit' => ''] : [];
                foreach (['address', 'guardian_address'] as $addressKey) {
                    if (isset($v[$addressKey])) $v[$addressKey] = mb_convert_case(trim((string) $v[$addressKey]), MB_CASE_TITLE, 'UTF-8');
                }
                if (! $early) foreach (['father', 'mother'] as $parentKey) {
                    $parts = preg_split('/\s+/u', trim((string) ($v[$parentKey] ?? ''))) ?: [];
                    if (count($parts) > 3) { unset($parts[1]); $v[$parentKey] = implode(' ', $parts); }
                }
                foreach ($keys as $j => $key) {
                    $value = (string) ($v[$key] ?? '');
                    if (! $early && $key !== 'previous') $value = $normal($value);
                    $position = $early ? $align[$j] : (in_array($key, ['number', 'sex', 'birth', 'joined', 'average'], true) ? 'C' : 'L');
                    $pdf->Cell($widths[$j], $height, $encode($value), 1, $j === count($keys) - 1 ? 1 : 0, $position);
                }
            }
        }
        return $pdf->Output('S');
    }
}
