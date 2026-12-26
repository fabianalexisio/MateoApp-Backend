<?php

namespace App\Enrollment;

use DOMDocument;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SigeHistoricalReport
{
    /** @return array{year:int, sha256:string, rows:array, total:int, active:int, withdrawn:int, courses:array} */
    public function parse(string $bytes, string $rbd, string $schoolUuid): array
    {
        if (strlen($bytes) > 2 * 1024 * 1024 || ! str_contains(strtolower(substr($bytes, 0, 4096)), '<table')) {
            $this->invalid('Selecciona una nómina SIGE en formato HTML .xls de hasta 2 MB.');
        }
        $rbd = trim(explode('-', trim($rbd))[0]);
        if (! ctype_digit($rbd) || (int) $rbd < 1) {
            $this->invalid('El colegio necesita un RBD configurado antes de importar.');
        }
        $key = config('app.key');
        if (! is_string($key) || ! str_starts_with($key, 'base64:') || ($master = base64_decode(substr($key, 7), true)) === false || strlen($master) < 32) {
            $this->invalid('No está disponible la clave de protección de identidades históricas.');
        }
        $schoolKey = hash_hkdf('sha256', $master, 32, 'mateoapp:sige-history:v1:'.$schoolUuid);
        $text = mb_check_encoding($bytes, 'UTF-8') ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        $document = new DOMDocument;
        $old = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$text, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
        $tables = $document->getElementsByTagName('table');
        if ($tables->length !== 1) {
            $this->invalid('La nómina debe contener una sola tabla SIGE.');
        }
        $required = ['Año', 'RBD', 'Cod Tipo Enseñanza', 'Cod Grado', 'Desc Grado', 'Letra Curso', 'Run', 'Dígito Ver.', 'Genero', 'Fecha Nacimiento', 'Fecha Incorporación Curso', 'Fecha Retiro', '%Asistenca', 'Promedio Final'];
        $header = null;
        $rows = [];
        $year = null;
        $seen = [];
        $sourceRows = [];
        $duplicateTokens = [];
        $sourceRowNumber = 0;
        foreach ($tables->item(0)->getElementsByTagName('tr') as $tr) {
            $sourceRowNumber++;
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if (in_array(strtolower($cell->nodeName), ['td', 'th'], true)) {
                    $cells[] = trim(preg_replace('/\s+/u', ' ', $cell->textContent) ?? '');
                }
            }
            if ($header === null) {
                if (count($cells) !== count(array_unique($cells)) || array_diff($required, $cells)) {
                    $this->invalid('Las columnas no coinciden con la nómina SIGE reconocida.');
                }
                $header = array_flip($cells);

                continue;
            }
            if (count($cells) !== count($header) || $sourceRowNumber > 10001) {
                $this->invalid('La nómina contiene filas incompletas o supera 10.000 registros.');
            }
            $get = static fn (string $name): string => $cells[$header[$name]];
            $rowYear = $get('Año');
            if (! preg_match('/^(19|20)\d{2}$/', $rowYear) || ($year !== null && $year !== (int) $rowYear)) {
                $this->invalid('La nómina debe pertenecer a un único año válido.');
            }
            $year = (int) $rowYear;
            if (! ctype_digit($get('RBD')) || (int) $get('RBD') !== (int) $rbd) {
                $this->invalid('El RBD de la nómina no coincide con el colegio seleccionado.');
            }
            $run = ltrim($get('Run'), '0');
            $dv = strtoupper($get('Dígito Ver.'));
            if (! preg_match('/^[0-9]{1,12}$/', $run) || ! preg_match('/^[0-9K]$/', $dv)) {
                $this->invalid('Hay un RUN inválido en la fila '.$sourceRowNumber.'.');
            }
            $token = hash_hmac('sha256', $run.'-'.$dv, $schoolKey, true);
            $tokenHex = bin2hex($token);
            if (isset($seen[$tokenHex])) {
                $duplicateTokens[$tokenHex] = true;
            }
            $seen[$tokenHex] = true;
            $sourceRows[$tokenHex][] = ['row' => $sourceRowNumber, 'cells' => $cells];
            $grade = $get('Desc Grado');
            $type = $get('Cod Tipo Enseñanza');
            $gradeCode = $get('Cod Grado');
            $letter = $get('Letra Curso');
            if ($grade === '' || mb_strlen($grade) > 120 || ! preg_match('/^[0-9]{1,16}$/', $type) || ! preg_match('/^[0-9]{1,16}$/', $gradeCode) || $letter === '' || mb_strlen($letter) > 16) {
                $this->invalid('Hay un curso inválido en la fila '.$sourceRowNumber.'.');
            }
            $birth = $this->date($get('Fecha Nacimiento'), false);
            $joined = $this->date($get('Fecha Incorporación Curso'), true);
            $retired = $this->date($get('Fecha Retiro'), true);
            if ($joined !== null && (int) substr($joined, 0, 4) !== $year || $retired !== null && (int) substr($retired, 0, 4) !== $year) {
                $this->invalid('Hay una fecha de incorporación o retiro fuera del año de la nómina.');
            }
            $attendance = $this->number($get('%Asistenca'), 100);
            $average = $this->number($get('Promedio Final'), 10);
            $gender = strtoupper($get('Genero'));
            if (! in_array($gender, ['M', 'F', ''], true)) {
                $this->invalid('Hay un valor de género no reconocido en la nómina.');
            }
            $rows[] = ['source_row_number' => $sourceRowNumber, 'student_token' => $token, 'education_type_code' => $type, 'grade_code' => $gradeCode, 'grade_label' => $grade, 'course_letter' => $letter, 'gender_code' => $gender ?: null, 'birth_year' => $birth ? (int) substr($birth, 0, 4) : null, 'joined_on' => $joined, 'withdrawn_on' => $retired, 'attendance_percent' => $attendance, 'final_average' => $average === 0.0 ? null : $average];
        }
        if ($year === null || count($rows) === 0) {
            $this->invalid('La nómina no contiene estudiantes.');
        }

        $duplicateRows = [];
        foreach (array_keys($duplicateTokens) as $token) {
            array_push($duplicateRows, ...$sourceRows[$token]);
        }
        usort($duplicateRows, static fn (array $a, array $b): int => $a['row'] <=> $b['row']);
        $groups = [];
        foreach ($rows as $row) {
            $groups[bin2hex($row['student_token'])][] = $row;
        }
        $rows = [];
        $conflictingStudents = 0;
        foreach ($groups as $group) {
            $first = $group[0];
            $comparable = $first;
            unset($comparable['source_row_number']);
            $conflict = false;
            foreach (array_slice($group, 1) as $row) {
                unset($row['source_row_number']);
                if ($row !== $comparable) {
                    $conflict = true;
                    break;
                }
            }
            if ($conflict) {
                $conflictingStudents++;
            } else {
                $rows[] = $first;
            }
        }
        $courses = [];
        $withdrawn = 0;
        foreach ($rows as $row) {
            $label = $row['grade_label'].' '.$row['course_letter'];
            $courses[$label] = ($courses[$label] ?? 0) + 1;
            $withdrawn += $row['withdrawn_on'] !== null ? 1 : 0;
        }

        return ['year' => $year, 'sha256' => hash('sha256', $bytes), 'rows' => $rows, 'total' => count($rows), 'active' => count($rows) - $withdrawn, 'withdrawn' => $withdrawn, 'courses' => $courses,
            'duplicate_count' => count($duplicateRows), 'duplicate_students' => count($duplicateTokens), 'conflicting_students' => $conflictingStudents,
            'duplicate_headers' => array_keys($header), 'duplicate_rows' => $duplicateRows];
    }

    public function save(ConnectionInterface $db, array $parsed, string $actor, ?string $ip): void
    {
        if ($parsed['total'] === 0) {
            $this->invalid('No hay filas disponibles para importar; revisa los registros repetidos.');
        }
        $db->transaction(function () use ($db, $parsed, $actor, $ip): void {
            $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first();
            if ($db->table('gestion_historical_enrollment_reports')->where('school_year', $parsed['year'])->where('source_system', 'sige')->where('source_sha256', hex2bin($parsed['sha256']))->exists()) {
                $this->invalid('Este archivo ya fue importado para ese año.');
            }
            $key = (string) Str::ulid();
            $now = now();
            $lastImportedAt = $db->table('gestion_historical_enrollment_reports')->where('school_year', $parsed['year'])->orderByDesc('imported_at')->value('imported_at');
            $importedAt = $now->copy();
            if ($lastImportedAt !== null && $importedAt->lessThanOrEqualTo(Carbon::parse($lastImportedAt))) {
                $importedAt = Carbon::parse($lastImportedAt)->addMicrosecond();
            }
            $db->table('gestion_historical_enrollment_reports')->insert(['report_key' => $key, 'school_year' => $parsed['year'], 'source_system' => 'sige', 'source_sha256' => hex2bin($parsed['sha256']), 'identity_key_version' => 'app-hkdf-v1', 'record_count' => $parsed['total'], 'imported_by_platform_user_uuid' => $actor, 'imported_at' => $importedAt->format('Y-m-d H:i:s.u')]);
            foreach (array_chunk($parsed['rows'], 200) as $chunk) {
                $db->table('gestion_historical_enrollment_rows')->insert(array_map(fn (array $row): array => ['report_key' => $key, ...$row], $chunk));
            }
            $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $actor, 'actor_staff_key' => null, 'action' => 'enrollment.historical_imported', 'target_type' => 'historical_report', 'target_key' => $key, 'metadata_json' => json_encode(['year' => $parsed['year'], 'rows' => $parsed['total'], 'duplicate_students' => $parsed['duplicate_students'], 'conflicting_students' => $parsed['conflicting_students']], JSON_THROW_ON_ERROR), 'ip_address' => $ip, 'occurred_at' => $now]);
        });
    }

    public function summaries(ConnectionInterface $db): array
    {
        $reports = $db->table('gestion_historical_enrollment_reports')->orderByDesc('school_year')->orderByDesc('imported_at')->orderByDesc('report_key')->get();
        $result = [];
        $laterYear = null;
        $laterTokens = [];
        $laterIdentityVersion = null;
        foreach ($reports as $report) {
            if (isset($result[$report->school_year])) {
                continue;
            }
            $rows = $db->table('gestion_historical_enrollment_rows')->where('report_key', $report->report_key)->get(['student_token', 'education_type_code', 'grade_label', 'course_letter', 'gender_code', 'withdrawn_on']);
            $activeRows = $rows->whereNull('withdrawn_on');
            $year = (int) $report->school_year;
            $tokens = $activeRows->mapWithKeys(fn ($row) => [bin2hex($row->student_token) => true])->all();
            $courseBreakdown = $rows->groupBy(fn ($row) => json_encode([$row->education_type_code, $row->grade_label, $row->course_letter]))->map(fn ($group) => ['type' => $group->first()->education_type_code, 'name' => $group->first()->grade_label.' '.$group->first()->course_letter, 'total' => $group->count(), 'active' => $group->whereNull('withdrawn_on')->count()])->sortBy([['type', 'asc'], ['name', 'asc']])->values()->all();
            $result[$report->school_year] = ['year' => (int) $report->school_year, 'total' => $rows->count(), 'active' => $activeRows->count(), 'active_preschool' => $activeRows->where('education_type_code', '10')->count(), 'active_basic' => $activeRows->where('education_type_code', '110')->count(), 'withdrawn' => $rows->whereNotNull('withdrawn_on')->count(), 'male' => $rows->where('gender_code', 'M')->count(), 'female' => $rows->where('gender_code', 'F')->count(), 'preschool' => $rows->where('education_type_code', '10')->count(), 'basic' => $rows->where('education_type_code', '110')->count(), 'courses' => $rows->groupBy(fn ($row) => $row->grade_label.' '.$row->course_letter)->map(fn ($group) => $group->count())->all(), 'course_breakdown' => $courseBreakdown];
            $result[$year]['annual_retention_percent'] = $rows->count() > 0 ? round($activeRows->count() * 100 / $rows->count(), 1) : null;
            $result[$year]['continuity_previous_year'] = $year - 1;
            $result[$year]['continuity_base'] = null;
            $result[$year]['continuity_retained'] = null;
            $result[$year]['continuity_percent'] = null;
            if ($laterYear === $year + 1 && $laterIdentityVersion === $report->identity_key_version) {
                $base = count($tokens);
                $result[$laterYear]['continuity_base'] = $base;
                if ($base > 0) {
                    $retained = count(array_intersect_key($tokens, $laterTokens));
                    $result[$laterYear]['continuity_retained'] = $retained;
                    $result[$laterYear]['continuity_percent'] = round($retained * 100 / $base, 1);
                }
            }
            $laterYear = $year;
            $laterTokens = $tokens;
            $laterIdentityVersion = $report->identity_key_version;
        }

        return array_values($result);
    }

    private function date(string $value, bool $nullable): ?string
    {
        if ($nullable && ($value === '' || $value === '1900-01-01')) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (! $date || $date->format('Y-m-d') !== $value) {
            $this->invalid('La nómina contiene una fecha inválida.');
        }

        return $value;
    }

    private function number(string $value, int $max): ?float
    {
        if ($value === '') {
            return null;
        }
        $value = str_replace(',', '.', $value);
        if (! is_numeric($value) || (float) $value < 0 || (float) $value > $max) {
            $this->invalid('La nómina contiene un valor numérico inválido.');
        }

        return (float) $value;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
