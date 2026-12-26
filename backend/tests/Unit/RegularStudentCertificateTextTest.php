<?php

namespace Tests\Unit;

use App\Documents\RegularStudentCertificateText;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class RegularStudentCertificateTextTest extends TestCase
{
    public function test_current_enrollment_and_confirmed_future_pre_enrollment_are_both_described(): void
    {
        $text = (new RegularStudentCertificateText)->compose(new DateTimeImmutable('2026-12-10'), ['year' => 2026, 'course' => '2.º Básico'], ['year' => 2027, 'course' => '3.º Básico']);
        self::assertStringContainsString('matriculado/a en nuestro Establecimiento Educacional, cursando actualmente el 2.º Básico durante el Año Escolar 2026', $text);
        self::assertStringContainsString('Además, se encuentra matriculado/a para el Año Escolar 2027 en 3.º Básico de nuestro Establecimiento Educacional.', $text);
    }

    public function test_unconfirmed_future_does_not_appear(): void
    {
        $text = (new RegularStudentCertificateText)->compose(new DateTimeImmutable('2026-12-10'), ['year' => 2026, 'course' => '2.º Básico'], null);
        self::assertStringNotContainsString('2027', $text);
    }

    public function test_calendar_year_rollover_uses_the_confirmed_year(): void
    {
        $text = (new RegularStudentCertificateText)->compose(new DateTimeImmutable('2027-01-01'), ['year' => 2026, 'course' => '2.º Básico'], ['year' => 2027, 'course' => '3.º Básico']);
        self::assertStringContainsString('Se encuentra matriculado/a para el Año Escolar 2027 en 3.º Básico de nuestro Establecimiento Educacional.', $text);
        self::assertStringNotContainsString('2026', $text);
    }

    public function test_new_student_can_have_confirmed_pre_enrollment_for_next_year(): void
    {
        $text = (new RegularStudentCertificateText)->compose(new DateTimeImmutable('2026-12-10'), null, ['year' => 2027, 'course' => 'Kínder'], 'F');
        self::assertSame('Se encuentra matriculada para el Año Escolar 2027 en Segundo Nivel de Transición de Educación Parvularia (Kinder) de nuestro Establecimiento Educacional.', $text);
    }

    public function test_rejects_unrelated_historical_data(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new RegularStudentCertificateText)->compose(new DateTimeImmutable('2027-01-01'), ['year' => 2026, 'course' => '2.º Básico'], null);
    }

    public function test_rules_work_for_later_calendar_years(): void
    {
        $text = (new RegularStudentCertificateText)->compose(new DateTimeImmutable('2034-12-10'), ['year' => 2034, 'course' => '2 Básico'], ['year' => 2035, 'course' => '3 Básico']);
        self::assertStringContainsString('2034', $text);
        self::assertStringContainsString('2035', $text);
    }

    public function test_uses_the_declared_sex_in_the_original_wording(): void
    {
        $text = (new RegularStudentCertificateText)->compose(new DateTimeImmutable('2026-06-10'), ['year' => 2026, 'course' => 'Kínder'], null, 'F');
        self::assertStringContainsString('Se encuentra matriculada en nuestro Establecimiento Educacional', $text);
        self::assertStringContainsString('Segundo Nivel de Transición de Educación Parvularia', $text);
    }

    public function test_formal_course_names_match_the_original_certificate(): void
    {
        $text = (new RegularStudentCertificateText)->compose(new DateTimeImmutable('2026-06-10'), ['year' => 2026, 'course' => '2° Básico'], null, 'M');
        self::assertStringContainsString('2º Año de Educación General Básica', $text);
    }

    public function test_preschool_courses_use_requested_names_for_current_and_future_enrollments(): void
    {
        $service = new RegularStudentCertificateText;
        $date = new DateTimeImmutable('2026-12-10');
        $first = 'Primer Nivel de Transición de Educación Parvularia (Prekinder)';
        $second = 'Segundo Nivel de Transición de Educación Parvularia (Kinder)';

        foreach (['Prekinder', 'Prekínder', 'Pre-Kínder'] as $course) {
            $current = $service->compose($date, ['year' => 2026, 'course' => $course], null);
            $future = $service->compose($date, null, ['year' => 2027, 'course' => $course]);
            self::assertStringContainsString($first, $current);
            self::assertStringContainsString($first, $future);
            self::assertStringNotContainsString($second, $current);
        }

        foreach (['Kinder', 'Kínder'] as $course) {
            $current = $service->compose($date, ['year' => 2026, 'course' => $course], null);
            $future = $service->compose($date, null, ['year' => 2027, 'course' => $course]);
            self::assertStringContainsString($second, $current);
            self::assertStringContainsString($second, $future);
        }

        $section = $service->compose($date, null, ['year' => 2027, 'course' => 'Kínder A']);
        self::assertStringContainsString($second.' A', $section);
        $prefixed = $service->compose($date, ['year' => 2026, 'course' => 'NT1 - Prekinder'], null);
        self::assertStringContainsString($first, $prefixed);
    }
}
