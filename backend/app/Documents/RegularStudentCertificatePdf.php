<?php

namespace App\Documents;

use App\Enrollment\EnrollmentFichaPdf;
use DateTimeImmutable;
use FPDF;
use RuntimeException;

final class RegularStudentCertificatePdf
{
    /**
     * @param  array{name: string, commune: string, rbd: string, person_name: string, role_title: string}  $school
     * @param  array{name: string, document: string, document_type?: string, text: string, issued_on: DateTimeImmutable}  $student
     * @param  array{logo: string, signature: string, stamp: string}  $images  Authorized paths belonging to the school.
     */
    public function render(array $school, array $student, array $images): string
    {
        $temporary = [];
        try {
            foreach (['logo', 'signature', 'stamp'] as $kind) {
                $images[$kind] = $this->prepareImage($images[$kind], $temporary, $kind === 'signature');
            }
            $pdf = new FPDF('P', 'mm', 'Letter');
            $pdf->SetTitle($this->text('Certificado '.$student['name']));
            $pdf->SetSubject($this->text('Certificado de Alumno Regular'));
            $pdf->SetMargins(18, 16, 18);
            $pdf->SetAutoPageBreak(false);
            $pdf->AddPage();
            $px = static fn (float $value): float => $value * (25.4 / 96);
            $pageWidth = 216.0;
            $bgX = $px(30);
            $bgY = $px(30);
            $bgW = $pageWidth - 2 * $bgX;
            $bgH = 279.0 - 2 * $bgY;
            $textX = 30.0;
            $textW = 156.0;
            $background = app(EnrollmentFichaPdf::class)->generateDynamicBackgroundImage($images['logo']);
            if ($background !== null) {
                $temporary[] = $background;
                $pdf->Image($background, $bgX, $bgY, $bgW, $bgH, 'PNG');
            }
            $pdf->SetDrawColor(0, 0, 0);
            $pdf->SetLineWidth($px(0.75));
            $pdf->Rect($bgX, $bgY, $bgW, $bgH);

            $logoSize = $px(108);
            $logoY = $bgY + $px(50);
            [$logoWidth, $logoHeight] = getimagesize($images['logo']);
            $scale = min($logoSize / $logoWidth, $logoSize / $logoHeight);
            $drawWidth = $logoWidth * $scale;
            $drawHeight = $logoHeight * $scale;
            $pdf->Image($images['logo'], $bgX + ($bgW - $drawWidth) / 2, $logoY, $drawWidth, $drawHeight, 'PNG');

            $pdf->SetFont('Times', '', 9);
            $pdf->SetXY($bgX + $bgW - $px(10) - 35, $bgY + $px(14));
            $folio = strtoupper(preg_replace('/[^0-9a-z]/i', '', $student['document']));
            $pdf->Cell(35, 5, $this->fit($pdf, 'Folio: '.$folio, 35, 9), 0, 1, 'R');
            $pdf->SetY($logoY + $drawHeight + 6);
            $pdf->SetFont('Times', '', 11.5);
            $pdf->SetX($textX);
            $pdf->Cell($textW, 5, $this->fit($pdf, mb_strtoupper($school['name']), $textW, 11.5), 0, 1, 'C');
            $pdf->SetX($textX);
            $pdf->Cell($textW, 5, $this->fit($pdf, mb_strtoupper($school['commune']), $textW, 11.5), 0, 1, 'C');
            $pdf->SetFont('Times', '', 9.5);
            $pdf->SetX($textX);
            $pdf->Cell($textW, 4.5, $this->fit($pdf, 'R.B.D '.mb_strtoupper($school['rbd']), $textW, 9.5), 0, 1, 'C');
            $pdf->SetY(max($pdf->GetY() + $px(22), 90));
            $pdf->SetFont('Times', 'B', 18);
            $pdf->SetX($textX);
            $pdf->Cell($textW, 7, $this->fit($pdf, 'CERTIFICADO DE ESTUDIANTE REGULAR', $textW, 18), 0, 1, 'C');
            $pdf->SetY(max($pdf->GetY() + $px(10), 110));
            $pdf->SetFont('Times', '', 12);
            $pdf->SetX($textX);
            $pdf->MultiCell($textW, 7, $this->text('El '.$school['name'].' certifica que:'), 0, 'J');
            $pdf->Ln(8);
            $pdf->SetFont('Times', 'B', 16);
            $pdf->SetX($textX);
            $pdf->MultiCell($textW, 9, $this->text(mb_strtoupper($student['name'])), 0, 'C');
            $pdf->SetFont('Times', 'I', 12);
            $pdf->Ln(1.5);
            $pdf->SetX($textX);
            $isRun = in_array(strtolower($student['document_type'] ?? ''), ['rut', 'run'], true);
            $documentLabel = $isRun ? 'RUN: ' : 'Documento: ';
            $pdf->MultiCell($textW, 6, $this->text($documentLabel.($isRun ? $this->formatRun($student['document']) : $student['document'])), 0, 'C');
            $pdf->Ln(14);
            $pdf->SetFont('Times', '', 12);
            $pdf->SetX($textX);
            $pdf->MultiCell($textW, 6.5, $this->text($student['text']), 0, 'J');
            $pdf->Ln(2.2);
            $pdf->SetX($textX);
            $pdf->MultiCell($textW, 6.5, $this->text('Se extiende el presente certificado a petición del interesado/a para los fines que estime conveniente.'), 0, 'J');
            $lastParagraphY = $pdf->GetY();
            $footerDateY = $bgY + $bgH - $px(75);
            $validityY = $bgY + $bgH - $px(22);
            $signatureW = $px(300);
            $signatureH = $px(100);
            $stampW = $px(95);
            $stampH = $px(95);
            $signatureCenter = $bgX + $bgW - $px(80) - $px(185) / 2;
            $maxSignatureY = $footerDateY - $signatureH - $px(26);
            $signatureY = $lastParagraphY + $px(24);
            if ($signatureY > $maxSignatureY) {
                throw new RuntimeException('El contenido excede el espacio disponible del certificado.');
            }
            $this->image($pdf, $images['signature'], $signatureCenter - $signatureW / 2, $signatureY, $signatureW, $signatureH);
            $this->image($pdf, $images['stamp'], ($pageWidth - $stampW) / 2, $signatureY + ($signatureH - $stampH) / 2 + $px(60), $stampW, $stampH);
            $nameW = $px(201);
            $nameX = $signatureCenter - $nameW / 2;
            $pdf->SetXY($nameX, $signatureY + $signatureH + $px(8));
            $pdf->SetFont('Times', '', 12);
            $pdf->Cell($nameW, 4.5, $this->fit($pdf, $school['person_name'], $nameW, 12), 0, 1, 'C');
            $pdf->SetX($nameX);
            $pdf->SetFont('Times', 'B', 12.5);
            $pdf->Cell($nameW, 4.5, $this->fit($pdf, $school['role_title'], $nameW, 12.5), 0, 1, 'C');
            $pdf->SetFont('Times', '', 12);
            $pdf->SetXY($bgX + $px(30), $footerDateY);
            $pdf->Cell($bgW - $px(20), 6, $this->fit($pdf, $school['commune'].', '.$this->spanishDate($student['issued_on']), $bgW - $px(20), 12), 0, 1, 'L');
            $pdf->SetY($validityY);
            $pdf->SetX($textX);
            $pdf->SetFont('Times', 'I', 8);
            $pdf->Cell($textW, 4, $this->fit($pdf, 'Este certificado tiene una validez de 30 días desde su emisión.', $textW, 8), 0, 1, 'C');
            $output = $pdf->Output('S');
            if (! is_string($output)) {
                throw new RuntimeException('No fue posible generar el certificado.');
            }

            return $output;
        } finally {
            foreach ($temporary as $path) {
                @unlink($path);
            }
        }
    }

    private function fit(FPDF $pdf, string $text, float $width, float $size): string
    {
        $encoded = $this->text($text);
        $pdf->SetFontSize($size);
        while ($pdf->GetStringWidth($encoded) > $width - 2 && $size > 7) {
            $size -= 0.5;
            $pdf->SetFontSize($size);
        }
        if ($pdf->GetStringWidth($encoded) > $width - 2) {
            throw new RuntimeException('Un texto excede el espacio disponible del certificado.');
        }

        return $encoded;
    }

    private function spanishDate(DateTimeImmutable $date): string
    {
        $months = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

        return $date->format('j').' de '.$months[(int) $date->format('n')].' del '.$date->format('Y');
    }

    private function formatRun(string $document): string
    {
        if (! preg_match('/^[0-9.kK\s-]+$/', $document)) {
            return $document;
        }
        $normalized = strtoupper(preg_replace('/[^0-9kK]/', '', $document));
        if (! preg_match('/^([0-9]{1,8})([0-9K])$/', $normalized, $match)) {
            return $document;
        }

        return number_format((int) $match[1], 0, ',', '.').'-'.$match[2];
    }

    private function text(string $text): string
    {
        $value = iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);
        if ($value === false) {
            throw new RuntimeException('No fue posible preparar el texto del certificado.');
        }

        return $value;
    }

    /** @param list<string> $temporary */
    private function prepareImage(string $path, array &$temporary, bool $trimWhitespace = false): string
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Falta una imagen institucional necesaria para el certificado.');
        }
        $image = @imagecreatefromstring((string) file_get_contents($path));
        if ($image === false) {
            throw new RuntimeException('No fue posible abrir una imagen institucional.');
        }
        if ($trimWhitespace) {
            $image = $this->trimSignature($image);
        }
        $directory = storage_path('app/tmp-pdf');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('No fue posible preparar el certificado.');
        }
        $file = tempnam($directory, 'certificate-');
        if ($file === false) {
            throw new RuntimeException('No fue posible preparar una imagen institucional.');
        }
        $temporary[] = $file;
        imagesavealpha($image, true);
        if (! imagepng($image, $file)) {
            throw new RuntimeException('No fue posible preparar una imagen institucional.');
        }

        return $file;
    }

    private function trimSignature(\GdImage $image): \GdImage
    {
        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $minX = $width;
        $minY = $height;
        $maxX = -1;
        $maxY = -1;
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgba = imagecolorat($image, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;
                $red = ($rgba >> 16) & 0xFF;
                $green = ($rgba >> 8) & 0xFF;
                $blue = $rgba & 0xFF;
                if ($alpha >= 120 || ($red >= 245 && $green >= 245 && $blue >= 245)) {
                    continue;
                }
                $minX = min($minX, $x);
                $minY = min($minY, $y);
                $maxX = max($maxX, $x);
                $maxY = max($maxY, $y);
            }
        }
        if ($maxX <= $minX || $maxY <= $minY) {
            return $image;
        }
        $minX = max(0, $minX - 4);
        $minY = max(0, $minY - 4);
        $maxX = min($width - 1, $maxX + 4);
        $maxY = min($height - 1, $maxY + 4);
        $cropped = imagecrop($image, ['x' => $minX, 'y' => $minY, 'width' => $maxX - $minX + 1, 'height' => $maxY - $minY + 1]);

        return $cropped ?: $image;
    }

    private function image(FPDF $pdf, string $path, float $x, float $y, float $maxWidth, float $maxHeight): void
    {
        [$width, $height] = getimagesize($path);
        $scale = min($maxWidth / $width, $maxHeight / $height);
        $w = $width * $scale;
        $h = $height * $scale;
        $pdf->Image($path, $x + ($maxWidth - $w) / 2, $y + ($maxHeight - $h) / 2, $w, $h, 'PNG');
    }
}
