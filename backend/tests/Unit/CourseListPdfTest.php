<?php

namespace Tests\Unit;

use App\Documents\CourseListPdf;
use Tests\TestCase;

class CourseListPdfTest extends TestCase
{
    public function test_uses_course_layout_and_continues_on_another_page(): void
    {
        $students = [];
        for ($i = 1; $i <= 48; $i++) {
            $students[] = (object) ['given_names' => 'Nombre '.$i, 'paternal_surname' => 'Apellido', 'maternal_surname' => 'Prueba', 'document_type' => 'passport', 'document_number' => 'P-'.$i, 'declared_sex' => 'F'];
        }
        $pdf = (new CourseListPdf)->render('Colegio de prueba', '1 Básico', 2027, $students, null);
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertMatchesRegularExpression('~/Count\s+[2-9]~', $pdf);
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $matches);
        $content = implode('', array_map(fn ($stream) => @gzuncompress($stream) ?: '', $matches[1]));
        self::assertStringContainsString('Total estudiantes: 48', $content);
        self::assertStringContainsString('P-1', $content);
        self::assertStringContainsString('P-48', $content);
        self::assertStringContainsString('Apellido Paterno', $content);
    }
}
