<?php

namespace Tests\Unit;

use App\Documents\RegularStudentCertificatePdf;
use App\Documents\RegularStudentCertificateText;
use DateTimeImmutable;
use RuntimeException;
use Tests\TestCase;

class RegularStudentCertificatePdfTest extends TestCase
{
    public function test_it_generates_a_pdf_using_institutional_images(): void
    {
        $path = storage_path('app/test-certificate-image.png');
        $image = imagecreatetruecolor(10, 10);
        imagepng($image, $path);
        try {
            $issuedOn = new DateTimeImmutable('2026-12-10');
            $text = (new RegularStudentCertificateText)->compose($issuedOn, ['year' => 2026, 'course' => '2° Básico'], ['year' => 2027, 'course' => '3° Básico'], 'F');
            $pdf = (new RegularStudentCertificatePdf)->render(
                ['name' => 'Colegio de prueba', 'commune' => 'Comuna', 'rbd' => '123', 'person_name' => 'Nombre de prueba', 'role_title' => 'Dirección'],
                ['name' => 'Estudiante de prueba', 'document' => 'TEST', 'text' => $text, 'issued_on' => $issuedOn],
                ['logo' => $path, 'signature' => $path, 'stamp' => $path],
            );
            self::assertStringStartsWith('%PDF-', $pdf);
        } finally {
            @unlink($path);
        }
    }

    public function test_it_fits_preschool_names_for_current_and_next_year(): void
    {
        $path = storage_path('app/test-certificate-preschool.png');
        $image = imagecreatetruecolor(10, 10);
        imagepng($image, $path);
        try {
            $issuedOn = new DateTimeImmutable('2026-12-10');
            $text = (new RegularStudentCertificateText)->compose($issuedOn, ['year' => 2026, 'course' => 'Prekinder'], ['year' => 2027, 'course' => 'Kinder']);
            $pdf = (new RegularStudentCertificatePdf)->render(
                ['name' => 'Colegio de prueba', 'commune' => 'Comuna', 'rbd' => '123', 'person_name' => 'Nombre de prueba', 'role_title' => 'Dirección'],
                ['name' => 'Estudiante de prueba', 'document' => 'TEST', 'text' => $text, 'issued_on' => $issuedOn],
                ['logo' => $path, 'signature' => $path, 'stamp' => $path],
            );
            self::assertStringStartsWith('%PDF-', $pdf);
        } finally {
            @unlink($path);
        }
    }

    public function test_it_rejects_a_missing_institutional_image(): void
    {
        $this->expectException(RuntimeException::class);
        (new RegularStudentCertificatePdf)->render(
            ['name' => 'Colegio', 'commune' => 'Comuna', 'rbd' => '123', 'person_name' => 'Nombre', 'role_title' => 'Dirección'],
            ['name' => 'Estudiante', 'document' => 'TEST', 'text' => 'Texto', 'issued_on' => new DateTimeImmutable('2026-12-10')],
            ['logo' => '/missing', 'signature' => '/missing', 'stamp' => '/missing'],
        );
    }
}
