<?php

namespace App\Enrollment;

use Illuminate\Support\Facades\Log;

final class EnrollmentFichaPdf
{
    public function render(object $matricula, object $establecimiento, ?string $logoPath, bool $blank = false): string
    {
        return $this->renderMany([$matricula], $establecimiento, $logoPath, $blank);
    }

    /** @param list<object> $matriculas */
    public function renderMany(array $matriculas, object $establecimiento, ?string $logoPath, bool $blank = false): string
    {
        $temporaryLogo = null;
        try {
            // FPDF accepts PNG/JPEG, while institutional uploads also allow WebP.
            if ($logoPath && strtolower((string) pathinfo($logoPath, PATHINFO_EXTENSION)) === 'webp') {
                $image = $this->loadImageResource($logoPath);
                if ($image === false || $image === null) {
                    throw new \RuntimeException('No se pudo abrir el logo institucional.');
                }
                $directory = storage_path('app/tmp-pdf');
                if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                    throw new \RuntimeException('No se pudo preparar el directorio temporal.');
                }
                $temporaryLogo = tempnam($directory, 'logo-');
                if (! $temporaryLogo || ! imagepng($image, $temporaryLogo)) {
                    throw new \RuntimeException('No se pudo preparar el logo institucional.');
                }
                $logoPath = $temporaryLogo;
            }

            if ($matriculas === []) {
                throw new \InvalidArgumentException('No hay fichas para imprimir.');
            }
            $pdf = $this->newFpdfInstance();
            foreach ($matriculas as $matricula) {
                $this->renderFicha($pdf, $matricula, $establecimiento, $logoPath, $blank);
            }
            $out = $pdf->Output('S');
            if (! is_string($out)) {
                throw new \RuntimeException('No fue posible obtener el binario del PDF.');
            }

            return $out;
        } finally {
            if ($temporaryLogo && is_file($temporaryLogo)) {
                unlink($temporaryLogo);
            }
        }
    }

    public function renderBlank(object $establecimiento, ?string $logoPath): string
    {
        $fields = ['year_number', 'fecha_matricula', 'run_formatted', 'nombre_estudiante', 'apellido_paterno', 'apellido_materno', 'curso', 'fecha_nacimiento', 'nacionalidad', 'comuna', 'vive_con', 'domicilio', 'procedencia', 'alergico', 'detalle_alergia', 'tratamiento_medico', 'detalle_tratamiento', 'medicamentos', 'detalle_medicamento', 'seguro_salud', 'centro_salud', 'autorizacion_religion', 'autorizacion_imagenes', 'inhabilidades_judiciales', 'adhesion_reglamentos'];
        foreach ([1, 2, 3] as $index) {
            foreach (['run', 'nombre', 'parentesco', 'telefono', 'domicilio', 'nivel_estudios', 'profesion'] as $field) {
                $fields[] = $field.'_apoderado'.$index;
            }
        }
        $blank = array_fill_keys($fields, null);
        $blank['year_number'] = '________';

        return $this->render((object) $blank, $establecimiento, $logoPath, true);
    }

    private function renderFicha(object $pdf, object $matricula, object $establecimiento, ?string $logoPath, bool $blank = false): void
    {
        $addField = function ($pdf, float $width, string $label, string $value, int $line, float $height, float $left) use ($blank): void {
            $this->addLegacyField($pdf, $width, $label, $blank ? '' : $value, $line, $height, $left);
        };

        // Constantes heredadas del diseño legacy.
        $marginLeft = 12.0;
        $marginTop = 10.0;
        $marginRight = 12.0;
        $cellHeight = 9.0;
        $pageWidth = 216.0 - $marginLeft - $marginRight;
        $pageHeight = 279.0;
        $whiteBorderMm = 20 * (25.4 / 96); // ~20px por lado
        $mosaicX = $whiteBorderMm;
        $mosaicY = $whiteBorderMm;
        $mosaicW = $pageWidth + ($marginLeft + $marginRight) - (2 * $whiteBorderMm);
        $mosaicH = $pageHeight - (2 * $whiteBorderMm);

        $pdf->SetMargins($marginLeft, $marginTop, $marginRight);
        $pdf->SetAutoPageBreak(false);
        $pdf->AddPage();
        $pdf->SetLineWidth($this->legacyBorderWidthMm());

        $backgroundPath = $this->generateDynamicBackgroundImage($logoPath);
        if ($backgroundPath && is_file($backgroundPath)) {
            try {
                $imageType = strtoupper((string) pathinfo($backgroundPath, PATHINFO_EXTENSION));
                if ($imageType === '') {
                    $imageType = 'PNG';
                }
                $pdf->Image(
                    $backgroundPath,
                    $mosaicX,
                    $mosaicY,
                    $mosaicW,
                    $mosaicH,
                    $imageType
                );
            } catch (\Throwable $e) {
                Log::warning('No se pudo renderizar fondo dinámico en ficha PDF.', [
                    'path' => $backgroundPath,
                    'error' => $e->getMessage(),
                ]);
            }
        }
        // Borde gris del área de mosaico.
        $pdf->SetDrawColor(145, 145, 145);
        $pdf->SetLineWidth($this->legacyBorderWidthMm());
        $pdf->Rect($mosaicX, $mosaicY, $mosaicW, $mosaicH);

        $schoolName = trim((string) ($establecimiento->nombre_establecimiento ?? 'COLEGIO'));
        $schoolName = $schoolName !== '' ? $schoolName : 'COLEGIO';
        $schoolRbd = $this->fVal($establecimiento->rbd ?? '-');
        $fechaMostrar = $blank ? '____________________' : (! empty($matricula->fecha_matricula)
            ? date('d/m/Y', strtotime((string) $matricula->fecha_matricula))
            : $this->fVal(null));

        // Logo institucional centrado sobre el nombre del colegio.
        if ($logoPath && is_file($logoPath)) {
            try {
                $logoHeightMm = 90 * (25.4 / 96); // 90px -> mm (96dpi)
                $logoWidthMm = $logoHeightMm;
                $imgSize = @getimagesize($logoPath);
                if (is_array($imgSize) && ! empty($imgSize[0]) && ! empty($imgSize[1])) {
                    $logoWidthMm = $logoHeightMm * ((float) $imgSize[0] / (float) $imgSize[1]);
                }
                $logoX = (216 - $logoWidthMm) / 2;
                $pdf->Image($logoPath, $logoX, 10, 0, $logoHeightMm, pathinfo($logoPath, PATHINFO_EXTENSION) ? '' : 'PNG');
            } catch (\Throwable $e) {
                // Si falla el render del logo, continúa sin romper la ficha.
            }
        }

        // Header exacto estilo legacy (sin imagen de fondo).
        $pdf->SetTextColor(66, 72, 81);
        $pdf->SetDrawColor(66, 72, 81);
        $pdf->SetY(38);
        $this->setLegacyPdfFont($pdf, 'B', 9);
        $pdf->Cell(0, 4, $this->toPdfText($schoolName), 0, 1, 'C');
        $this->setLegacyPdfFont($pdf, 'B', 8);
        $pdf->Cell(0, 4, $this->toPdfText((string) ($establecimiento->commune ?? '')), 0, 1, 'C');
        $pdf->Cell(0, 4, $this->toPdfText('RBD '.$schoolRbd), 0, 1, 'C');

        $pdf->SetY(55);
        $this->setLegacyPdfFont($pdf, 'B', 13);
        $title = ! empty($matricula->is_pre_enrollment) ? 'FICHA DE PREMATRÍCULA AÑO ESCOLAR ' : 'FICHA DE MATRÍCULA AÑO ESCOLAR ';
        $pdf->Cell(0, 6, $this->toPdfText($title.(string) $matricula->year_number), 0, 1, 'C');
        $this->setLegacyPdfFont($pdf, '', 9);
        $dateLabel = ! empty($matricula->is_pre_enrollment) ? 'Fecha de confirmación: ' : 'Fecha de Matrícula: ';
        $pdf->Cell(0, 5, $this->toPdfText($dateLabel.$fechaMostrar), 0, 1, 'C');
        $pdf->Ln(4);

        // --- 1. ANTECEDENTES DEL ESTUDIANTE ---
        $this->addLegacySectionTitle($pdf, '1. ANTECEDENTES DEL ESTUDIANTE', $marginLeft, $marginRight);

        $w1 = 30;
        $w2 = 112;
        $w3 = $pageWidth - $w1 - $w2;
        $addField($pdf, $w1, 'R.U.N.', $this->fVal($matricula->run_formatted), 0, $cellHeight, $marginLeft);
        $fullName = implode(' ', array_filter([$matricula->nombre_estudiante, $matricula->apellido_paterno, $matricula->apellido_materno], fn ($part) => trim((string) $part) !== ''));
        $addField($pdf, $w2, 'Nombre Completo', $this->fVal($fullName), 0, $cellHeight, $marginLeft);
        $addField($pdf, $w3, 'Curso Solicitado', $this->fVal($matricula->curso), 1, $cellHeight, $marginLeft);

        $w4 = 25;
        $w5 = 35;
        $w6 = 40;
        $w7 = $pageWidth - $w4 - $w5 - $w6;
        $addField($pdf, $w4, 'F. Nacim.', $this->fVal($matricula->fecha_nacimiento), 0, $cellHeight, $marginLeft);
        $addField($pdf, $w5, 'Nacionalidad', $this->fVal($matricula->nacionalidad), 0, $cellHeight, $marginLeft);
        $addField($pdf, $w6, 'Comuna', $this->fVal($matricula->comuna), 0, $cellHeight, $marginLeft);
        $addField($pdf, $w7, 'Vive Con', $this->fVal($matricula->vive_con), 1, $cellHeight, $marginLeft);

        $w8 = 96;
        $w9 = $pageWidth - $w8;
        $addField($pdf, $w8, 'Domicilio', $this->fVal($matricula->domicilio), 0, $cellHeight, $marginLeft);
        $addField($pdf, $w9, 'Procedencia / Colegio Anterior', $this->fVal($matricula->procedencia), 1, $cellHeight, $marginLeft);

        // --- 2. SALUD ---
        $pdf->Ln(2);
        $this->addLegacySectionTitle($pdf, '2. SALUD Y SEGURIDAD', $marginLeft, $marginRight);
        $wSm = 18;
        $wLg = ($pageWidth - ($wSm * 2)) / 2;
        $addField($pdf, $wSm, 'Alergias', $this->snVal($matricula->alergico), 0, $cellHeight, $marginLeft);
        $addField($pdf, $wLg, 'Detalle Alergia', $this->fVal($matricula->detalle_alergia), 0, $cellHeight, $marginLeft);
        $addField($pdf, $wSm, 'Tratam.', $this->snVal($matricula->tratamiento_medico), 0, $cellHeight, $marginLeft);
        $addField($pdf, $pageWidth - $wSm - $wLg - $wSm, 'Detalle Tratamiento', $this->fVal($matricula->detalle_tratamiento), 1, $cellHeight, $marginLeft);

        $wMed = 18;
        $wDosis = 60;
        $wSeguro = 40;
        $wCesfam = $pageWidth - $wMed - $wDosis - $wSeguro;
        $addField($pdf, $wMed, 'Medicamen.', $this->snVal($matricula->medicamentos), 0, $cellHeight, $marginLeft);
        $addField($pdf, $wDosis, 'Nombre/Dosis', $this->fVal($matricula->detalle_medicamento), 0, $cellHeight, $marginLeft);
        $addField($pdf, $wSeguro, 'Seguro Salud', $this->fVal($matricula->seguro_salud), 0, $cellHeight, $marginLeft);
        $addField($pdf, $wCesfam, 'Centro de Salud / CESFAM', $this->fVal($matricula->centro_salud), 1, $cellHeight, $marginLeft);

        // --- 3. APODERADO TITULAR ---
        $pdf->Ln(2);
        $this->addLegacySectionTitle($pdf, '3. APODERADO TITULAR (PRINCIPAL)', $marginLeft, $marginRight);
        $wRun = 30;
        $wNom = 85;
        $wPar = 35;
        $wTel = $pageWidth - $wRun - $wNom - $wPar;
        $addField($pdf, $wRun, 'R.U.N.', $this->fVal($matricula->run_apoderado1), 0, $cellHeight, $marginLeft);
        $addField($pdf, $wNom, 'Nombre Completo', $this->fVal($matricula->nombre_apoderado1), 0, $cellHeight, $marginLeft);
        $addField($pdf, $wPar, 'Parentesco', $this->fVal($matricula->parentesco_apoderado1), 0, $cellHeight, $marginLeft);
        $addField($pdf, $wTel, 'Teléfono', $this->fVal($matricula->telefono_apoderado1), 1, $cellHeight, $marginLeft);

        $wDom = 85;
        $wEst = 50;
        $wProf = $pageWidth - $wDom - $wEst;
        $addField($pdf, $wDom, 'Domicilio', $this->fVal($matricula->domicilio_apoderado1), 0, $cellHeight, $marginLeft);
        $addField($pdf, $wEst, 'Nivel Estudios', $this->fVal($matricula->nivel_estudios_apoderado1), 0, $cellHeight, $marginLeft);
        $addField($pdf, $wProf, 'Profesión / Oficio', $this->fVal($matricula->profesion_apoderado1), 1, $cellHeight, $marginLeft);

        // --- 4. APODERADO SUPLENTE ---
        $pdf->Ln(2);
        $this->addLegacySectionTitle($pdf, '4. APODERADO SUPLENTE', $marginLeft, $marginRight);
        if ($blank || ! empty($matricula->run_apoderado2) || ! empty($matricula->nombre_apoderado2)) {
            $addField($pdf, $wRun, 'R.U.N.', $this->fVal($matricula->run_apoderado2), 0, $cellHeight, $marginLeft);
            $addField($pdf, $wNom, 'Nombre Completo', $this->fVal($matricula->nombre_apoderado2), 0, $cellHeight, $marginLeft);
            $addField($pdf, $wPar, 'Parentesco', $this->fVal($matricula->parentesco_apoderado2), 0, $cellHeight, $marginLeft);
            $addField($pdf, $wTel, 'Teléfono', $this->fVal($matricula->telefono_apoderado2), 1, $cellHeight, $marginLeft);
            $addField($pdf, $wDom, 'Domicilio', $this->fVal($matricula->domicilio_apoderado2), 0, $cellHeight, $marginLeft);
            $addField($pdf, $wEst, 'Nivel Estudios', $this->fVal($matricula->nivel_estudios_apoderado2), 0, $cellHeight, $marginLeft);
            $addField($pdf, $wProf, 'Profesión / Oficio', $this->fVal($matricula->profesion_apoderado2), 1, $cellHeight, $marginLeft);
        } else {
            $this->setLegacyPdfFont($pdf, 'I', 8);
            $pdf->SetTextColor(150);
            $pdf->Cell($pageWidth, $cellHeight * 2, $this->toPdfText('No se ha registrado apoderado suplente'), 1, 1, 'C');
        }

        // --- 5. APODERADO EMERGENCIA ---
        $pdf->Ln(2);
        $this->addLegacySectionTitle($pdf, '5. APODERADO EMERGENCIA', $marginLeft, $marginRight);
        if ($blank || ! empty($matricula->run_apoderado3) || ! empty($matricula->nombre_apoderado3)) {
            $addField($pdf, $wRun, 'R.U.N.', $this->fVal($matricula->run_apoderado3), 0, $cellHeight, $marginLeft);
            $addField($pdf, $wNom, 'Nombre Completo', $this->fVal($matricula->nombre_apoderado3), 0, $cellHeight, $marginLeft);
            $addField($pdf, $wPar, 'Parentesco', $this->fVal($matricula->parentesco_apoderado3), 0, $cellHeight, $marginLeft);
            $addField($pdf, $wTel, 'Teléfono', $this->fVal($matricula->telefono_apoderado3), 1, $cellHeight, $marginLeft);
            $addField($pdf, $wDom, 'Domicilio', $this->fVal($matricula->domicilio_apoderado3), 0, $cellHeight, $marginLeft);
            $addField($pdf, $wEst, 'Nivel Estudios', $this->fVal($matricula->nivel_estudios_apoderado3), 0, $cellHeight, $marginLeft);
            $addField($pdf, $wProf, 'Profesión / Oficio', $this->fVal($matricula->profesion_apoderado3), 1, $cellHeight, $marginLeft);
        } else {
            $this->setLegacyPdfFont($pdf, 'I', 8);
            $pdf->SetTextColor(150);
            $pdf->Cell($pageWidth, $cellHeight * 2, $this->toPdfText('No se ha registrado apoderado de emergencia'), 1, 1, 'C');
        }

        // --- 6. AUTORIZACIONES ---
        $pdf->Ln(2);
        $this->addLegacySectionTitle($pdf, '6. AUTORIZACIONES', $marginLeft, $marginRight);
        $addField($pdf, 45, 'Act. y Clases de Religión', $this->fVal($matricula->autorizacion_religion), 0, $cellHeight, $marginLeft);
        $addField($pdf, 36, 'Uso de Información', $this->fVal($matricula->autorizacion_imagenes), 0, $cellHeight, $marginLeft);
        $addField($pdf, 47, 'Inhabilidades Judiciales', $this->fVal($matricula->inhabilidades_judiciales), 0, $cellHeight, $marginLeft);
        $addField($pdf, $pageWidth - 128, 'Adhesión a RICE, PEI y Reglamentos', $this->fVal($matricula->adhesion_reglamentos), 1, $cellHeight, $marginLeft);

        // Declaración.
        $pdf->Ln(2);
        $this->setLegacyPdfFont($pdf, '', 7);
        $pdf->SetTextColor(66, 72, 81);
        $declaration = 'DECLARACIÓN JURADA: Declaro que los datos entregados en esta ficha son fidedignos. Tomo conocimiento y acepto el Proyecto Educativo Institucional (PEI) y el Reglamento Interno de Convivencia Escolar (RICE). Me comprometo a mantener actualizada la información de contacto ante el establecimiento.';
        $pdf->MultiCell(0, 3, $this->toPdfText($declaration), 0, 'J');
        $website = trim(preg_replace('/[\r\n\t]+/', ' ', (string) ($establecimiento->website_url ?? '')));
        $website = preg_replace('#^https?://#i', '', $website);
        $pdf->Ln(1);
        $this->setLegacyPdfFont($pdf, '', 6.5);
        $notice = $website !== ''
            ? 'Toda la información de reglamentos y del colegio se encuentra en '.$website.' para su descarga.'
            : 'Consulta al colegio dónde descargar la información y los reglamentos.';
        $pdf->MultiCell(0, 3, $this->toPdfText($notice), 0, 'L');

        // Firmas en la misma posición del legacy.
        $yFirmas = 254;
        $pdf->SetY($yFirmas);
        $anchoHoja = 216;
        $centroHoja = $anchoHoja / 2;
        $gapDesdeCentro = 21;
        $wFirma = 55;
        $xFirmaIzq = $centroHoja - $gapDesdeCentro - $wFirma;
        $xFirmaDer = $centroHoja + $gapDesdeCentro;

        $pdf->SetDrawColor(0);
        $pdf->SetLineWidth($this->legacyBorderWidthMm());
        $pdf->Line($xFirmaIzq, $yFirmas, $xFirmaIzq + $wFirma, $yFirmas);
        $pdf->SetXY($xFirmaIzq, $yFirmas + 1);
        $this->setLegacyPdfFont($pdf, 'B', 7);
        $pdf->Cell($wFirma, 3, $this->toPdfText('FIRMA APODERADO TITULAR'), 0, 2, 'C');
        $this->setLegacyPdfFont($pdf, '', 7);
        $pdf->Cell($wFirma, 3, $this->toPdfText('RUN: '.($blank ? '____________________' : $this->fVal($matricula->run_apoderado1))), 0, 0, 'C');

        $pdf->Line($xFirmaDer, $yFirmas, $xFirmaDer + $wFirma, $yFirmas);
        $pdf->SetXY($xFirmaDer, $yFirmas + 1);
        $this->setLegacyPdfFont($pdf, 'B', 7);
        $pdf->Cell($wFirma, 3, $this->toPdfText('TIMBRE Y FIRMA'), 0, 2, 'C');
        $this->setLegacyPdfFont($pdf, '', 7);
        $pdf->Cell($wFirma, 3, $this->toPdfText('Encargado de Matrícula'), 0, 0, 'C');

        if ($backgroundPath && is_file($backgroundPath)) {
            @unlink($backgroundPath);
        }
    }

    private function newFpdfInstance()
    {
        if (class_exists('\\setasign\\Fpdf\\Fpdf')) {
            $class = '\\setasign\\Fpdf\\Fpdf';

            return new $class('P', 'mm', 'Letter');
        }

        if (class_exists('\\FPDF')) {
            return new \FPDF('P', 'mm', 'Letter');
        }

        throw new \RuntimeException('No se encontró una clase FPDF disponible.');
    }

    private function addLegacySectionTitle($pdf, string $title, float $marginLeft, float $marginRight): void
    {
        $pdf->SetFillColor(228, 228, 228);
        $pdf->SetTextColor(66, 72, 81);
        $pdf->SetDrawColor(100);
        $pdf->SetLineWidth($this->legacyBorderWidthMm());
        $this->setLegacyPdfFont($pdf, 'B', 9);
        $usableWidth = 216 - $marginLeft - $marginRight;
        $pdf->Cell($usableWidth, 6, $this->toPdfText('  '.$title), 1, 1, 'L', true);
    }

    private function addLegacyField($pdf, float $w, string $label, string $value, int $ln, float $cellHeight, float $marginLeft): void
    {
        $pdf->SetDrawColor(100);
        $pdf->SetLineWidth($this->legacyBorderWidthMm());
        $x = $pdf->GetX();
        $y = $pdf->GetY();

        $pdf->Rect($x, $y, $w, $cellHeight);

        $pdf->SetXY($x + 1, $y + 1);
        $this->setLegacyPdfFont($pdf, 'B', 6.5);
        $pdf->SetTextColor(100);
        $pdf->Cell($w - 2, 3, $this->toPdfText($label), 0, 2, 'L');

        $pdf->SetXY($x + 1, $y + 4);
        $text = $this->toPdfText($value);
        $size = 8.0;
        $this->setLegacyPdfFont($pdf, '', $size);
        while ($size > 5.5 && $pdf->GetStringWidth($text) > $w - 2) {
            $size -= 0.5;
            $this->setLegacyPdfFont($pdf, '', $size);
        }
        if ($pdf->GetStringWidth($text) > $w - 2) {
            while ($text !== '' && $pdf->GetStringWidth($text.'...') > $w - 2) {
                $text = substr($text, 0, -1);
            }
            $text .= '...';
        }
        $pdf->SetTextColor(0);
        $pdf->Cell($w - 2, 5, $text, 0, 0, 'L');

        if ($ln === 1) {
            $pdf->SetXY($marginLeft, $y + $cellHeight);

            return;
        }

        $pdf->SetXY($x + $w, $y);
    }

    private function fVal($value): string
    {
        $txt = trim((string) ($value ?? ''));

        return $txt !== '' ? $txt : '-';
    }

    private function snVal($value): string
    {
        $txt = strtoupper(trim((string) ($value ?? '')));
        if ($txt === 'SI' || $txt === 'SÍ' || $txt === 'YES' || $txt === 'AUTORIZO') {
            return 'SÍ';
        }

        return $txt === 'NO' ? 'NO' : '-';
    }

    private function toPdfText(string $text): string
    {
        $converted = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $text);
        if ($converted === false) {
            return $text;
        }

        return $converted;
    }

    private function legacyBorderWidthMm(): float
    {
        // 0.75px convertido a milímetros (96dpi)
        return 0.75 * (25.4 / 96);
    }

    private function setLegacyPdfFont($pdf, string $style, float $size): void
    {
        $fontDir = resource_path('fonts/fpdf').DIRECTORY_SEPARATOR;
        $pdf->AddFont('GoogleSansFlex', '', 'GoogleSansFlex-Regular.json', $fontDir);
        $pdf->AddFont('GoogleSansFlex', 'B', 'GoogleSansFlex-Bold.json', $fontDir);
        $pdf->SetFont('GoogleSansFlex', str_contains(strtoupper($style), 'B') ? 'B' : '', $size);
    }

    public function generateDynamicBackgroundImage(?string $logoPath): ?string
    {
        if (! function_exists('imagecreatetruecolor')) {
            return null;
        }

        // Escala 2x para aumentar la nitidez del mosaico al insertarlo en PDF.
        $scale = 2;
        $width = 900 * $scale;
        $height = 1160 * $scale;
        $img = @imagecreatetruecolor($width, $height);
        if (! $img) {
            return null;
        }

        imagealphablending($img, true);
        $white = imagecolorallocate($img, 255, 255, 255);
        imagefilledrectangle($img, 0, 0, $width, $height, $white);

        // Mosaico inclinado del logo institucional.
        $logoImage = $logoPath ? $this->loadImageResource($logoPath) : null;
        if ($logoImage) {
            $tile = $this->createMosaicLogoTile($logoImage, 64 * $scale, -22, 15);
            unset($logoImage);

            if ($tile) {
                $tileW = imagesx($tile);
                $tileH = imagesy($tile);
                $pitchX = max(38 * $scale, (int) round($tileW * 1.22));
                $pitchY = max(42 * $scale, (int) round($tileH * 1.26));

                $row = 0;
                for ($yy = -$pitchY; $yy < $height + $pitchY; $yy += $pitchY) {
                    $rowOffset = ($row % 2 === 0) ? 0 : (int) round($pitchX / 2);
                    for ($xx = -$pitchX; $xx < $width + $pitchX; $xx += $pitchX) {
                        imagecopy($img, $tile, $xx + $rowOffset, $yy, 0, 0, $tileW, $tileH);
                    }
                    $row++;
                }

                unset($tile);
            }
        }

        $tmpDir = storage_path('app/tmp-pdf');
        if (! is_dir($tmpDir)) {
            @mkdir($tmpDir, 0755, true);
        }
        if (! is_dir($tmpDir) || ! is_writable($tmpDir)) {
            unset($img);

            return null;
        }

        $tmpPng = rtrim($tmpDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'m2bg_'.uniqid('', true).'.png';
        // PNG sin pérdida para preservar calidad del logo.
        $ok = @imagepng($img, $tmpPng, 2);
        unset($img);

        return $ok ? $tmpPng : null;
    }

    private function loadImageResource(string $path)
    {
        if (! is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }

        $img = @imagecreatefromstring($raw);
        if (! $img) {
            return null;
        }

        imagealphablending($img, true);
        imagesavealpha($img, true);

        return $img;
    }

    private function createMosaicLogoTile($sourceLogo, int $maxHeightPx, int $angleDeg, int $opacityPercent)
    {
        $source = $this->cropImageToContent($sourceLogo) ?: $sourceLogo;
        $srcW = imagesx($source);
        $srcH = imagesy($source);
        if ($srcW < 1 || $srcH < 1) {
            return null;
        }

        $targetH = max(1, min(220, $maxHeightPx));
        $targetW = max(1, (int) round($srcW * ($targetH / $srcH)));

        $scaled = imagecreatetruecolor($targetW, $targetH);
        if (! $scaled) {
            return null;
        }

        imagealphablending($scaled, false);
        imagesavealpha($scaled, true);
        $transparent = imagecolorallocatealpha($scaled, 255, 255, 255, 127);
        imagefill($scaled, 0, 0, $transparent);
        imagecopyresampled($scaled, $source, 0, 0, 0, 0, $targetW, $targetH, $srcW, $srcH);

        $rotateBg = imagecolorallocatealpha($scaled, 255, 255, 255, 127);
        $rotated = imagerotate($scaled, $angleDeg, $rotateBg);
        unset($scaled);
        if ($source !== $sourceLogo) {
            unset($source);
        }

        if (! $rotated) {
            return null;
        }

        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);
        $this->applyImageOpacity($rotated, $opacityPercent);

        return $rotated;
    }

    private function cropImageToContent($img)
    {
        $w = imagesx($img);
        $h = imagesy($img);
        if ($w < 2 || $h < 2) {
            return null;
        }

        $minX = $w;
        $minY = $h;
        $maxX = -1;
        $maxY = -1;

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgba = imagecolorat($img, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;
                if ($alpha < 120) {
                    if ($x < $minX) {
                        $minX = $x;
                    }
                    if ($y < $minY) {
                        $minY = $y;
                    }
                    if ($x > $maxX) {
                        $maxX = $x;
                    }
                    if ($y > $maxY) {
                        $maxY = $y;
                    }
                }
            }
        }

        if ($maxX <= $minX || $maxY <= $minY) {
            return null;
        }

        $cropW = $maxX - $minX + 1;
        $cropH = $maxY - $minY + 1;
        $cropped = imagecreatetruecolor($cropW, $cropH);
        if (! $cropped) {
            return null;
        }

        imagealphablending($cropped, false);
        imagesavealpha($cropped, true);
        $transparent = imagecolorallocatealpha($cropped, 255, 255, 255, 127);
        imagefill($cropped, 0, 0, $transparent);
        imagecopy($cropped, $img, 0, 0, $minX, $minY, $cropW, $cropH);

        return $cropped;
    }

    private function applyImageOpacity($img, int $opacityPercent): void
    {
        $opacityPercent = max(0, min(100, $opacityPercent));
        $factor = $opacityPercent / 100;
        $w = imagesx($img);
        $h = imagesy($img);

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgba = imagecolorat($img, $x, $y);
                $a = ($rgba >> 24) & 0x7F;
                if ($a >= 127) {
                    continue;
                }

                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;

                $newAlpha = (int) round(127 - (127 - $a) * $factor);
                $newAlpha = max(0, min(127, $newAlpha));
                $newColor = imagecolorallocatealpha($img, $r, $g, $b, $newAlpha);
                imagesetpixel($img, $x, $y, $newColor);
            }
        }
    }
}
