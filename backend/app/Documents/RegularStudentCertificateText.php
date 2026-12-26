<?php

namespace App\Documents;

use DateTimeImmutable;
use InvalidArgumentException;

final class RegularStudentCertificateText
{
    /**
     * @param  array{year: int, course: string}|null  $enrollment  Matrícula vigente en el año calendario.
     * @param  array{year: int, course: string}|null  $confirmedPreEnrollment  Última ficha confirmada.
     */
    public function compose(DateTimeImmutable $issuedOn, ?array $enrollment, ?array $confirmedPreEnrollment, ?string $declaredSex = null): string
    {
        $year = (int) $issuedOn->format('Y');
        $clauses = [];
        $gendered = match (strtoupper(trim((string) $declaredSex))) {
            'F' => 'matriculada',
            'M' => 'matriculado',
            default => 'matriculado/a',
        };
        if ($enrollment !== null && $enrollment['year'] === $year && trim($enrollment['course']) !== '') {
            $clauses[] = 'Se encuentra '.$gendered.' en nuestro Establecimiento Educacional, cursando actualmente el '.$this->formalCourse($enrollment['course']).' durante el Año Escolar '.$year.'.';
        }
        if ($confirmedPreEnrollment !== null && trim($confirmedPreEnrollment['course']) !== '') {
            $preYear = $confirmedPreEnrollment['year'];
            if ($preYear === $year + 1 || ($preYear === $year && $clauses === [])) {
                $clauses[] = ($clauses === [] ? 'Se encuentra ' : 'Además, se encuentra ').$gendered.' para el Año Escolar '.$preYear.' en '.($this->formalPreschoolCourse($confirmedPreEnrollment['course']) ?? trim($confirmedPreEnrollment['course'])).' de nuestro Establecimiento Educacional.';
            }
        }
        if ($clauses === []) {
            throw new InvalidArgumentException('No hay matrícula vigente ni prematrícula confirmada para emitir el documento.');
        }

        return implode(' ', $clauses);
    }

    private function formalCourse(string $course): string
    {
        $course = trim($course);
        $preschool = $this->formalPreschoolCourse($course);
        if ($preschool !== null) {
            return $preschool;
        }
        if (preg_match('/^(\d+)[°º]?\s*b[aá]sico$/iu', $course, $match)) {
            return $match[1].'º Año de Educación General Básica';
        }
        if (preg_match('/^(\d+)[°º]?\s*medio$/iu', $course, $match)) {
            return $match[1].'º Año de Educación Media';
        }

        return $course;
    }

    private function formalPreschoolCourse(string $course): ?string
    {
        if (preg_match('/pre[\s-]*k[ií]nder(.*)$/iu', trim($course), $match)) {
            return 'Primer Nivel de Transición de Educación Parvularia (Prekinder)'.$match[1];
        }
        if (preg_match('/k[ií]nder(.*)$/iu', trim($course), $match)) {
            return 'Segundo Nivel de Transición de Educación Parvularia (Kinder)'.$match[1];
        }

        return null;
    }
}
