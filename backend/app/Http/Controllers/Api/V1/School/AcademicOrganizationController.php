<?php

namespace App\Http\Controllers\Api\V1\School;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\SchoolDatabaseResolver;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class AcademicOrganizationController extends Controller
{
    private const PRESCHOOL_NUCLEI = [
        ['code' => 'identity_autonomy', 'name' => 'Identidad y Autonomía', 'domain' => 'Desarrollo Personal y Social'],
        ['code' => 'coexistence_citizenship', 'name' => 'Convivencia y Ciudadanía', 'domain' => 'Desarrollo Personal y Social'],
        ['code' => 'body_movement', 'name' => 'Corporalidad y Movimiento', 'domain' => 'Desarrollo Personal y Social'],
        ['code' => 'verbal_language', 'name' => 'Lenguaje Verbal', 'domain' => 'Comunicación Integral'],
        ['code' => 'artistic_languages', 'name' => 'Lenguajes Artísticos', 'domain' => 'Comunicación Integral'],
        ['code' => 'natural_environment', 'name' => 'Exploración del Entorno Natural', 'domain' => 'Interacción y Comprensión del Entorno'],
        ['code' => 'sociocultural_environment', 'name' => 'Comprensión del Entorno Sociocultural', 'domain' => 'Interacción y Comprensión del Entorno'],
        ['code' => 'mathematical_thinking', 'name' => 'Pensamiento Matemático', 'domain' => 'Interacción y Comprensión del Entorno'],
    ];

    public function index(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db): array {
            $ready = $this->subjectSchemaReady($db);
            $preschoolReady = $ready && $this->preschoolCurriculumReady($db);
            $courseDaysReady = $this->courseDaySchemaReady($db);

            return [
                'years' => $db->table('gestion_academic_years')->orderByDesc('year_number')->get(),
                'staff_start_ready' => $db->getSchemaBuilder()->hasColumn('gestion_academic_years', 'staff_starts_on'),
                'staff_end_ready' => $db->getSchemaBuilder()->hasColumn('gestion_academic_years', 'staff_ends_on'),
                'courses' => $db->table('gestion_courses')->orderBy('name')->get(),
                'course_days_ready' => $courseDaysReady,
                'course_days' => $courseDaysReady ? $db->table('gestion_course_day_profiles')->get(['course_key', 'day_type', 'session_code']) : [],
                'year_settings' => $db->table('gestion_academic_year_settings')->get(['academic_year_key', 'regime_code']),
                'periods' => $db->table('gestion_academic_periods')->orderBy('period_order')->get(),
                'subjects_ready' => $ready,
                'subject_icons_ready' => $ready && $db->getSchemaBuilder()->hasColumn('gestion_subjects', 'icon_key'),
                'subject_short_names_ready' => $ready && $db->getSchemaBuilder()->hasColumn('gestion_subjects', 'short_name'),
                'preschool_curriculum_ready' => $preschoolReady,
                'preschool_nuclei' => self::PRESCHOOL_NUCLEI,
                'preschool_subject_nuclei' => $preschoolReady ? $db->table('gestion_preschool_subject_nuclei')->where('is_active', true)->get(['subject_key', 'nucleus_code']) : [],
                'subjects' => $ready ? $db->table('gestion_subjects')->orderBy('name')->get() : [],
                'course_subjects' => $ready ? $db->table('gestion_course_subjects')->get(['course_key', 'subject_key', 'is_active']) : [],
            ];
        });
    }

    public function saveYear(Request $request, School $school, SchoolDatabaseResolver $resolver, ?string $yearKey = null): JsonResponse
    {
        $data = $request->validate([
            'year_number' => ['required', 'integer', 'between:2000,2100'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'staff_starts_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'staff_ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'regime' => ['sometimes', 'required', 'in:semester,trimester,custom'],
            'periods' => ['required_with:regime', 'array', 'min:1', 'max:6'],
            'periods.*.name' => ['required', 'string', 'max:80', 'regex:/\S/u'],
            'periods.*.starts_on' => ['nullable', 'date_format:Y-m-d'],
            'periods.*.ends_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $data['starts_on'] = $data['starts_on'] ?? null;
        $data['ends_on'] = $data['ends_on'] ?? null;
        foreach (['starts_on', 'ends_on'] as $field) {
            if ($data[$field] !== null && (int) substr($data[$field], 0, 4) !== (int) $data['year_number']) {
                throw ValidationException::withMessages([$field => 'Las fechas deben pertenecer al año seleccionado.']);
            }
        }
        if (isset($data['staff_starts_on']) && (int) substr($data['staff_starts_on'], 0, 4) !== (int) $data['year_number']) {
            throw ValidationException::withMessages(['staff_starts_on' => 'La fecha de funcionarios debe pertenecer al año seleccionado.']);
        }
        if (isset($data['staff_ends_on']) && (int) substr($data['staff_ends_on'], 0, 4) !== (int) $data['year_number']) {
            throw ValidationException::withMessages(['staff_ends_on' => 'La fecha de funcionarios debe pertenecer al año seleccionado.']);
        }
        if ($data['starts_on'] !== null && $data['ends_on'] !== null && $data['starts_on'] > $data['ends_on']) {
            throw ValidationException::withMessages(['ends_on' => 'El término no puede ser anterior al inicio.']);
        }

        if (isset($data['periods']) && ! isset($data['regime'])) {
            throw ValidationException::withMessages(['regime' => 'Selecciona el régimen escolar.']);
        }
        if (isset($data['regime'])) {
            $expected = ['semester' => 2, 'trimester' => 3][$data['regime']] ?? null;
            if ($expected !== null && count($data['periods']) !== $expected) {
                throw ValidationException::withMessages(['periods' => 'La cantidad de períodos no corresponde al régimen seleccionado.']);
            }
            $this->validatePeriods($data['periods'], $data['starts_on'], $data['ends_on'], (int) $data['year_number']);
        }
        $regime = $data['regime'] ?? null;
        $periods = $data['periods'] ?? null;
        unset($data['regime'], $data['periods']);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $data, $yearKey, $regime, $periods): array {
            return $db->transaction(function () use ($db, $request, $school, $data, $yearKey, $regime, $periods): array {
                $establishmentKey = $this->ensureEstablishment($db, $school);
                if (array_key_exists('staff_starts_on', $data) && ! $db->getSchemaBuilder()->hasColumn('gestion_academic_years', 'staff_starts_on')) {
                    throw ValidationException::withMessages(['staff_starts_on' => 'La base del colegio debe actualizarse para registrar el inicio de funcionarios.']);
                }
                if (array_key_exists('staff_ends_on', $data) && ! $db->getSchemaBuilder()->hasColumn('gestion_academic_years', 'staff_ends_on')) {
                    throw ValidationException::withMessages(['staff_ends_on' => 'La base del colegio debe actualizarse para registrar el término de funcionarios.']);
                }
                if ($yearKey !== null && (! Str::isUlid($yearKey) || ! $db->table('gestion_academic_years')->where('academic_year_key', $yearKey)->where('establishment_key', $establishmentKey)->exists())) {
                    abort(404);
                }
                $duplicate = $db->table('gestion_academic_years')->where('establishment_key', $establishmentKey)->where('year_number', $data['year_number']);
                if ($yearKey !== null) {
                    $duplicate->where('academic_year_key', '!=', $yearKey);
                }
                if ($duplicate->exists()) {
                    throw ValidationException::withMessages(['year_number' => 'Este año escolar ya existe.']);
                }
                $key = $yearKey ?? (string) Str::ulid();
                $existing = $yearKey === null ? null : $db->table('gestion_academic_years')->where('academic_year_key', $key)->lockForUpdate()->first();
                foreach (['staff_starts_on', 'staff_ends_on'] as $field) {
                    $value = array_key_exists($field, $data) ? $data[$field] : ($existing->$field ?? null);
                    if ($value !== null && (int) substr($value, 0, 4) !== (int) $data['year_number']) {
                        throw ValidationException::withMessages([$field => 'Actualiza la fecha de funcionarios al cambiar el año escolar.']);
                    }
                }
                $staffStart = array_key_exists('staff_starts_on', $data) ? $data['staff_starts_on'] : ($existing->staff_starts_on ?? null);
                $staffEnd = array_key_exists('staff_ends_on', $data) ? $data['staff_ends_on'] : ($existing->staff_ends_on ?? null);
                if ($staffStart !== null && $staffEnd !== null && $staffStart > $staffEnd) {
                    throw ValidationException::withMessages(['staff_ends_on' => 'El término de funcionarios no puede ser anterior a su inicio.']);
                }
                if ($yearKey === null) {
                    $db->table('gestion_academic_years')->insert(['academic_year_key' => $key, 'establishment_key' => $establishmentKey, ...$data, 'status' => 'preparation', 'created_at' => now(), 'updated_at' => now()]);
                } else {
                    if ((int) $existing->year_number !== (int) $data['year_number'] && $db->table('gestion_courses')->where('academic_year_key', $key)->exists()) {
                        throw ValidationException::withMessages(['year_number' => 'No se puede cambiar el año cuando ya tiene cursos.']);
                    }
                    if ($periods === null) {
                        $stored = $db->table('gestion_academic_periods')->where('academic_year_key', $key)->orderBy('period_order')->get()->map(fn (object $p): array => ['name' => $p->name, 'starts_on' => $p->starts_on, 'ends_on' => $p->ends_on])->all();
                        $this->validatePeriods($stored, $data['starts_on'], $data['ends_on'], (int) $data['year_number']);
                    }
                    $db->table('gestion_academic_years')->where('academic_year_key', $key)->update([...$data, 'updated_at' => now()]);
                }
                if ($regime !== null && $periods !== null) {
                    $db->table('gestion_academic_year_settings')->updateOrInsert(['academic_year_key' => $key], ['regime_code' => $regime, 'updated_at' => now()]);
                    $existingPeriods = $db->table('gestion_academic_periods')->where('academic_year_key', $key)->lockForUpdate()->get()->keyBy('period_order');
                    foreach (array_values($periods) as $index => $period) {
                        $order = $index + 1;
                        $values = ['name' => trim($period['name']), 'starts_on' => $period['starts_on'] ?? null, 'ends_on' => $period['ends_on'] ?? null, 'updated_at' => now()];
                        if (isset($existingPeriods[$order])) {
                            $db->table('gestion_academic_periods')->where('academic_period_key', $existingPeriods[$order]->academic_period_key)->update($values);
                        } else {
                            $db->table('gestion_academic_periods')->insert(['academic_period_key' => (string) Str::ulid(), 'academic_year_key' => $key, 'period_order' => $order, ...$values, 'created_at' => now()]);
                        }
                    }
                    $db->table('gestion_academic_periods')->where('academic_year_key', $key)->where('period_order', '>', count($periods))->delete();
                }
                $this->audit($db, $request, $yearKey ? 'academic.year_updated' : 'academic.year_created', 'academic_year', $key);

                return ['academic_year_key' => $key];
            });
        }, $yearKey ? 200 : 201);
    }

    /** @param list<array{name: string, starts_on?: ?string, ends_on?: ?string}> $periods */
    private function validatePeriods(array $periods, ?string $yearStart, ?string $yearEnd, int $yearNumber): void
    {
        $previousEnd = null;
        $previousStart = null;
        foreach ($periods as $period) {
            $start = $period['starts_on'] ?? null;
            $end = $period['ends_on'] ?? null;
            foreach ([$start, $end] as $date) {
                if ($date !== null && ((int) substr($date, 0, 4) !== $yearNumber || ($yearStart !== null && $date < $yearStart) || ($yearEnd !== null && $date > $yearEnd))) {
                    throw ValidationException::withMessages(['periods' => 'Las fechas informadas deben estar dentro del año escolar.']);
                }
            }
            if (($start !== null && $end !== null && $end < $start)
                || ($start !== null && $previousEnd !== null && $start <= $previousEnd)
                || ($start !== null && $previousStart !== null && $start <= $previousStart)
                || ($end !== null && $previousEnd !== null && $end <= $previousEnd)
                || ($end !== null && $previousStart !== null && $end <= $previousStart)) {
                throw ValidationException::withMessages(['periods' => 'Las fechas informadas deben estar ordenadas y no pueden superponerse.']);
            }
            if ($start !== null) {
                $previousStart = $start;
            }
            if ($end !== null) {
                $previousEnd = $end;
            }
        }
    }

    public function saveCourse(Request $request, School $school, SchoolDatabaseResolver $resolver, ?string $courseKey = null): JsonResponse
    {
        $data = $request->validate([
            'academic_year_key' => ['required', 'ulid'], 'name' => ['required', 'string', 'max:120', 'regex:/\S/u'],
            'education_level_code' => ['nullable', 'string', 'max:30'], 'grade_code' => ['nullable', 'string', 'max:30'],
            'section_code' => ['nullable', 'string', 'max:20'], 'shift_code' => ['nullable', 'string', 'max:30'],
            'capacity' => ['nullable', 'integer', 'between:1,999'],
            'day_type' => ['sometimes', 'nullable', 'in:half_day,full_day'],
            'session_code' => ['sometimes', 'nullable', 'in:morning,afternoon,evening,mixed'],
        ]);
        $data['name'] = trim($data['name']);
        $hasDayProfile = array_key_exists('day_type', $data) || array_key_exists('session_code', $data);
        $dayProfile = array_intersect_key($data, array_flip(['day_type', 'session_code']));
        unset($data['day_type'], $data['session_code']);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $data, $courseKey, $hasDayProfile, $dayProfile): array {
            if ($hasDayProfile && ! $this->courseDaySchemaReady($db)) {
                throw ValidationException::withMessages(['day_type' => 'La base del colegio debe actualizarse para configurar la jornada.']);
            }

            return $db->transaction(function () use ($db, $request, $data, $courseKey, $hasDayProfile, $dayProfile): array {
                $year = $db->table('gestion_academic_years')->where('academic_year_key', $data['academic_year_key'])->lockForUpdate()->first();
                if (! $year) {
                    throw ValidationException::withMessages(['academic_year_key' => 'Selecciona un año escolar existente.']);
                }
                if ($courseKey !== null) {
                    if (! Str::isUlid($courseKey)) {
                        abort(404);
                    }
                    $existing = $db->table('gestion_courses')->where('course_key', $courseKey)->lockForUpdate()->first();
                    if (! $existing) {
                        abort(404);
                    }
                    if ($existing->academic_year_key !== $data['academic_year_key']) {
                        throw ValidationException::withMessages(['academic_year_key' => 'Un curso no puede cambiar de año.']);
                    }
                    $nextLevel = array_key_exists('education_level_code', $data) ? $data['education_level_code'] : $existing->education_level_code;
                    if ($nextLevel !== 'parvularia' && $this->subjectSchemaReady($db) && $this->preschoolCurriculumReady($db)
                        && $db->table('gestion_course_subjects as link')->join('gestion_subjects as subject', 'subject.subject_key', '=', 'link.subject_key')
                            ->where('link.course_key', $courseKey)->where('link.is_active', true)->where('subject.curriculum_scope', 'preschool')->exists()) {
                        throw ValidationException::withMessages(['education_level_code' => 'Desvincula primero los espacios de Parvularia de este curso.']);
                    }
                    if (isset($data['capacity']) && $db->table('gestion_enrollments')->where('course_key', $courseKey)->whereIn('status', ['active', 'enrolled'])->count() > $data['capacity']) {
                        throw ValidationException::withMessages(['capacity' => 'El cupo no puede ser menor que las matrículas existentes.']);
                    }
                }
                $duplicate = $db->table('gestion_courses')->where('academic_year_key', $data['academic_year_key'])->where('name', $data['name']);
                if ($courseKey !== null) {
                    $duplicate->where('course_key', '!=', $courseKey);
                }
                if ($duplicate->exists()) {
                    throw ValidationException::withMessages(['name' => 'Ya existe un curso con este nombre en el año seleccionado.']);
                }
                $key = $courseKey ?? (string) Str::ulid();
                if ($courseKey === null) {
                    $db->table('gestion_courses')->insert(['course_key' => $key, ...$data, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
                } else {
                    $db->table('gestion_courses')->where('course_key', $key)->update([...$data, 'updated_at' => now()]);
                }
                if ($hasDayProfile) {
                    $existingProfile = $db->table('gestion_course_day_profiles')->where('course_key', $key)->lockForUpdate()->first();
                    if ($existingProfile === null) {
                        $db->table('gestion_course_day_profiles')->insert(['course_key' => $key, 'day_type' => $dayProfile['day_type'] ?? null, 'session_code' => $dayProfile['session_code'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
                    } else {
                        $db->table('gestion_course_day_profiles')->where('course_key', $key)->update([...$dayProfile, 'updated_at' => now()]);
                    }
                }
                $this->audit($db, $request, $courseKey ? 'academic.course_updated' : 'academic.course_created', 'course', $key);

                return ['course_key' => $key];
            });
        }, $courseKey ? 200 : 201);
    }

    public function saveSubject(Request $request, School $school, SchoolDatabaseResolver $resolver, ?string $subjectKey = null): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160', 'regex:/\S/u'],
            'short_name' => ['sometimes', 'nullable', 'string', 'max:80', 'regex:/\S/u'],
            'education_code' => ['nullable', 'string', 'max:40', 'regex:/\S/u'],
            'assessment_type' => ['required', 'in:numeric,conceptual,none'],
            'icon_key' => ['sometimes', 'nullable', 'in:language,math,physical,science,history,english,music,art,technology,religion,orientation,nursing,construction,mechanics,electricity,gastronomy,computing'],
            'curriculum_scope' => ['sometimes', 'in:general,preschool'],
            'nuclei' => ['sometimes', 'array', 'max:8'],
            'nuclei.*' => ['required', 'distinct', 'in:identity_autonomy,coexistence_citizenship,body_movement,verbal_language,artistic_languages,natural_environment,sociocultural_environment,mathematical_thinking'],
            'color_hex' => ['nullable', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'is_active' => ['required', 'boolean'],
        ]);
        $data['name'] = trim($data['name']);
        if (array_key_exists('short_name', $data)) {
            $data['short_name'] = $data['short_name'] === null ? null : trim($data['short_name']);
        }
        $data['education_code'] = isset($data['education_code']) ? trim($data['education_code']) : null;
        $data['color_hex'] = isset($data['color_hex']) ? strtoupper($data['color_hex']) : null;
        $requestedScope = $data['curriculum_scope'] ?? null;
        $nuclei = $data['nuclei'] ?? null;
        unset($data['curriculum_scope'], $data['nuclei']);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $data, $subjectKey, $requestedScope, $nuclei): array {
            $this->requireSubjectSchema($db);
            $preschoolReady = $this->preschoolCurriculumReady($db);
            if (array_key_exists('icon_key', $data) && ! $db->getSchemaBuilder()->hasColumn('gestion_subjects', 'icon_key')) {
                throw ValidationException::withMessages(['icon_key' => 'La base del colegio debe actualizarse para personalizar el ícono.']);
            }
            if (array_key_exists('short_name', $data) && ! $db->getSchemaBuilder()->hasColumn('gestion_subjects', 'short_name')) {
                throw ValidationException::withMessages(['short_name' => 'La base del colegio debe actualizarse para usar nombres abreviados.']);
            }
            if (! $preschoolReady && ($requestedScope === 'preschool' || $nuclei !== null)) {
                throw ValidationException::withMessages(['curriculum_scope' => 'La base del colegio debe actualizarse para configurar Parvularia.']);
            }

            return $db->transaction(function () use ($db, $request, $school, $data, $subjectKey, $requestedScope, $nuclei, $preschoolReady): array {
                $establishmentKey = $this->ensureEstablishment($db, $school);
                $existing = null;
                if ($subjectKey !== null) {
                    abort_unless(Str::isUlid($subjectKey), 404);
                    $existing = $db->table('gestion_subjects')->where('subject_key', $subjectKey)->where('establishment_key', $establishmentKey)->lockForUpdate()->first();
                    abort_unless($existing !== null, 404);
                    if (! $data['is_active'] && $db->table('gestion_course_subjects')->where('subject_key', $subjectKey)->where('is_active', true)->exists()) {
                        throw ValidationException::withMessages(['is_active' => 'Desvincula la asignatura de sus cursos antes de desactivarla.']);
                    }
                    if (! $data['is_active'] && $db->table('gestion_teaching_assignments')->where('subject_key', $subjectKey)
                        ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>=', now('America/Santiago')->toDateString()))->exists()) {
                        throw ValidationException::withMessages(['is_active' => 'La asignatura tiene docentes vigentes o programados; primero debes gestionar sus asignaciones.']);
                    }
                }
                $scope = $existing->curriculum_scope ?? $requestedScope ?? 'general';
                if ($existing !== null && $requestedScope !== null && $requestedScope !== $scope) {
                    throw ValidationException::withMessages(['curriculum_scope' => 'No se puede cambiar el ámbito de una asignatura existente.']);
                }
                if (($scope === 'preschool' && $data['assessment_type'] !== 'none') || ($scope === 'general' && $data['assessment_type'] === 'none')) {
                    throw ValidationException::withMessages(['assessment_type' => 'El tipo de evaluación no corresponde al ámbito seleccionado.']);
                }
                if ($scope !== 'preschool' && $nuclei !== null) {
                    throw ValidationException::withMessages(['nuclei' => 'Los núcleos corresponden a espacios de Parvularia.']);
                }
                $duplicate = $db->table('gestion_subjects')->where('establishment_key', $establishmentKey)->whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])]);
                if ($preschoolReady) {
                    $duplicate->where('curriculum_scope', $scope);
                }
                if ($subjectKey !== null) {
                    $duplicate->where('subject_key', '!=', $subjectKey);
                }
                if ($duplicate->exists()) {
                    throw ValidationException::withMessages(['name' => 'Ya existe una asignatura con este nombre.']);
                }
                if ($data['education_code'] !== null) {
                    $duplicateCode = $db->table('gestion_subjects')->where('establishment_key', $establishmentKey)->where('education_code', $data['education_code']);
                    if ($subjectKey !== null) {
                        $duplicateCode->where('subject_key', '!=', $subjectKey);
                    }
                    if ($duplicateCode->exists()) {
                        throw ValidationException::withMessages(['education_code' => 'Este código ya está registrado.']);
                    }
                }
                $key = $subjectKey ?? (string) Str::ulid();
                if ($preschoolReady) {
                    $data['curriculum_scope'] = $scope;
                }
                if ($existing === null) {
                    $db->table('gestion_subjects')->insert(['subject_key' => $key, 'establishment_key' => $establishmentKey, ...$data, 'created_at' => now(), 'updated_at' => now()]);
                } else {
                    $db->table('gestion_subjects')->where('subject_key', $key)->update([...$data, 'updated_at' => now()]);
                }
                if ($scope === 'preschool' && $nuclei !== null) {
                    $db->table('gestion_preschool_subject_nuclei')->where('subject_key', $key)->update(['is_active' => false, 'updated_at' => now()]);
                    foreach ($nuclei as $nucleus) {
                        $db->table('gestion_preschool_subject_nuclei')->updateOrInsert(
                            ['subject_key' => $key, 'nucleus_code' => $nucleus],
                            ['is_active' => true, 'updated_at' => now()],
                        );
                    }
                }
                $this->audit($db, $request, $existing ? 'academic.subject_updated' : 'academic.subject_created', 'subject', $key);

                return ['subject_key' => $key];
            });
        }, $subjectKey ? 200 : 201);
    }

    public function setCourseSubject(Request $request, School $school, string $courseKey, string $subjectKey, SchoolDatabaseResolver $resolver): JsonResponse
    {
        abort_unless(Str::isUlid($courseKey) && Str::isUlid($subjectKey), 404);
        $data = $request->validate(['is_active' => ['required', 'boolean']]);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $courseKey, $subjectKey, $data): array {
            $this->requireSubjectSchema($db);

            return $db->transaction(function () use ($db, $request, $school, $courseKey, $subjectKey, $data): array {
                $establishmentKey = $this->ensureEstablishment($db, $school);
                $course = $db->table('gestion_courses as course')->join('gestion_academic_years as year', 'year.academic_year_key', '=', 'course.academic_year_key')
                    ->where('course.course_key', $courseKey)->where('year.establishment_key', $establishmentKey)->lockForUpdate()->first(['course.course_key', 'course.education_level_code']);
                $subject = $db->table('gestion_subjects')->where('subject_key', $subjectKey)->where('establishment_key', $establishmentKey)->lockForUpdate()->first();
                abort_unless($course !== null && $subject !== null, 404);
                if ($data['is_active'] && ($subject->curriculum_scope ?? 'general') === 'preschool' && $course->education_level_code !== 'parvularia') {
                    throw ValidationException::withMessages(['course' => 'Este espacio solo puede vincularse a cursos de Parvularia.']);
                }
                if ($data['is_active'] && ! $subject->is_active) {
                    throw ValidationException::withMessages(['is_active' => 'Activa la asignatura antes de incorporarla al curso.']);
                }
                if (! $data['is_active'] && $db->table('gestion_teaching_assignments')->where('course_key', $courseKey)->where('subject_key', $subjectKey)
                    ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>=', now('America/Santiago')->toDateString()))->exists()) {
                    throw ValidationException::withMessages(['is_active' => 'La asignatura tiene docentes vigentes o programados; primero debes gestionar sus asignaciones.']);
                }
                $link = $db->table('gestion_course_subjects')->where('course_key', $courseKey)->where('subject_key', $subjectKey)->lockForUpdate()->first();
                if ($link === null) {
                    if (! $data['is_active']) {
                        return ['course_key' => $courseKey, 'subject_key' => $subjectKey, 'is_active' => false];
                    }
                    $key = (string) Str::ulid();
                    $db->table('gestion_course_subjects')->insert(['course_subject_key' => $key, 'course_key' => $courseKey, 'subject_key' => $subjectKey, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
                } else {
                    $key = $link->course_subject_key;
                    if ((bool) $link->is_active === (bool) $data['is_active']) {
                        return ['course_key' => $courseKey, 'subject_key' => $subjectKey, 'is_active' => (bool) $data['is_active']];
                    }
                    $db->table('gestion_course_subjects')->where('course_subject_key', $key)->update(['is_active' => $data['is_active'], 'updated_at' => now()]);
                }
                $this->audit($db, $request, $data['is_active'] ? 'academic.course_subject_enabled' : 'academic.course_subject_disabled', 'course_subject', $key);

                return ['course_key' => $courseKey, 'subject_key' => $subjectKey, 'is_active' => (bool) $data['is_active']];
            });
        });
    }

    public function courseSchedule(Request $request, School $school, string $courseKey, SchoolDatabaseResolver $resolver): JsonResponse
    {
        abort_unless(Str::isUlid($courseKey), 404);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($courseKey): array {
            $course = $db->table('gestion_courses as course')
                ->join('gestion_academic_years as year', 'year.academic_year_key', '=', 'course.academic_year_key')
                ->join('gestion_establishments as establishment', 'establishment.establishment_key', '=', 'year.establishment_key')
                ->where('course.course_key', $courseKey)->where('establishment.is_active', true)
                ->first(['course.course_key', 'course.academic_year_key', 'course.name']);
            abort_unless($course !== null, 404);
            $schema = Schema::connection($db->getName());
            foreach (['gestion_schedule_templates', 'gestion_schedule_template_blocks', 'gestion_course_schedule_templates', 'gestion_schedule_versions', 'gestion_schedule_version_courses', 'gestion_schedule_activities', 'gestion_schedule_activity_courses', 'gestion_schedule_activity_staff'] as $table) {
                if (! $schema->hasTable($table)) {
                    return ['ready' => false, 'course' => $course, 'templates' => [], 'blocks' => [], 'template_assignments' => [], 'versions' => [], 'activities' => [], 'staff' => []];
                }
            }
            $templates = $db->table('gestion_schedule_templates')->where('academic_year_key', $course->academic_year_key)->orderBy('name')->get();
            $templateKeys = $templates->pluck('schedule_template_key')->all();
            $versions = $db->table('gestion_schedule_versions as version')->join('gestion_schedule_version_courses as link', 'link.schedule_version_key', '=', 'version.schedule_version_key')
                ->where('link.course_key', $courseKey)->where('version.academic_year_key', $course->academic_year_key)->orderByDesc('version.created_at')->get(['version.*']);
            $versionKeys = $versions->pluck('schedule_version_key')->all();
            $activities = $db->table('gestion_schedule_activities as activity')->join('gestion_schedule_activity_courses as link', function ($join): void {
                $join->on('link.schedule_activity_key', '=', 'activity.schedule_activity_key')->on('link.schedule_version_key', '=', 'activity.schedule_version_key');
            })->where('link.course_key', $courseKey)->whereIn('activity.schedule_version_key', $versionKeys)
                ->orderBy('activity.weekday')->orderBy('activity.starts_at')->get(['activity.*']);

            return [
                'ready' => true,
                'course' => $course,
                'templates' => $templates,
                'blocks' => $db->table('gestion_schedule_template_blocks')->whereIn('schedule_template_key', $templateKeys)->orderBy('weekday')->orderBy('block_order')->get(),
                'template_assignments' => $db->table('gestion_course_schedule_templates')->where('course_key', $courseKey)->whereIn('schedule_template_key', $templateKeys)->orderBy('effective_from')->get(),
                'versions' => $versions,
                'activities' => $activities,
                'staff' => $db->table('gestion_schedule_activity_staff')->whereIn('schedule_activity_key', $activities->pluck('schedule_activity_key')->all())->get(),
            ];
        });
    }

    public function createScheduleTemplate(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        $data = $request->validate([
            'academic_year_key' => ['required', 'ulid'],
            'name' => ['required', 'string', 'max:120', 'regex:/\S/u'],
            'blocks' => ['required', 'array', 'min:1', 'max:150'],
            'blocks.*.weekday' => ['required', 'integer', 'between:1,7'],
            'blocks.*.name' => ['required', 'string', 'max:120', 'regex:/\S/u'],
            'blocks.*.block_type' => ['required', 'in:class,break,meal,other'],
            'blocks.*.starts_at' => ['required', 'date_format:H:i'],
            'blocks.*.ends_at' => ['required', 'date_format:H:i'],
        ]);
        $byDay = [];
        foreach ($data['blocks'] as $block) {
            if ($block['starts_at'] >= $block['ends_at']) {
                throw ValidationException::withMessages(['blocks' => 'El término de cada bloque debe ser posterior a su inicio.']);
            }
            foreach ($byDay[$block['weekday']] ?? [] as $other) {
                if ($block['starts_at'] < $other['ends_at'] && $other['starts_at'] < $block['ends_at']) {
                    throw ValidationException::withMessages(['blocks' => 'Los bloques de un mismo día no pueden superponerse.']);
                }
            }
            $byDay[$block['weekday']][] = $block;
        }

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $data, $byDay): array {
            $schema = Schema::connection($db->getName());
            if (! $schema->hasTable('gestion_schedule_templates') || ! $schema->hasTable('gestion_schedule_template_blocks')) {
                throw ValidationException::withMessages(['schedule' => 'La base del colegio debe actualizarse para usar horarios.']);
            }

            return $db->transaction(function () use ($db, $request, $school, $data, $byDay): array {
                $establishment = $this->ensureEstablishment($db, $school);
                $year = $db->table('gestion_academic_years')->where('academic_year_key', $data['academic_year_key'])->where('establishment_key', $establishment)->lockForUpdate()->first();
                abort_unless($year, 404);
                if ($db->table('gestion_schedule_templates')->where('academic_year_key', $year->academic_year_key)->where('name', trim($data['name']))->exists()) {
                    throw ValidationException::withMessages(['name' => 'Ya existe una plantilla con ese nombre en el año.']);
                }
                $key = (string) Str::ulid();
                $db->table('gestion_schedule_templates')->insert(['schedule_template_key' => $key, 'academic_year_key' => $year->academic_year_key, 'name' => trim($data['name']), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
                foreach ($byDay as $day => $blocks) {
                    usort($blocks, fn ($a, $b) => strcmp($a['starts_at'], $b['starts_at']));
                    foreach ($blocks as $index => $block) {
                        $db->table('gestion_schedule_template_blocks')->insert(['schedule_template_block_key' => (string) Str::ulid(), 'schedule_template_key' => $key, 'weekday' => $day, 'block_order' => $index + 1, 'name' => trim($block['name']), 'block_type' => $block['block_type'], 'starts_at' => $block['starts_at'].':00', 'ends_at' => $block['ends_at'].':00', 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
                $this->audit($db, $request, 'academic.schedule_template_created', 'schedule_template', $key);

                return ['schedule_template_key' => $key];
            });
        }, 201);
    }

    public function createScheduleDraft(Request $request, School $school, string $courseKey, SchoolDatabaseResolver $resolver): JsonResponse
    {
        abort_unless(Str::isUlid($courseKey), 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:120', 'regex:/\S/u']]);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $courseKey, $data): array {
            $schema = Schema::connection($db->getName());
            if (! $schema->hasTable('gestion_schedule_versions') || ! $schema->hasTable('gestion_schedule_version_courses')) {
                throw ValidationException::withMessages(['schedule' => 'La base del colegio debe actualizarse para usar horarios.']);
            }

            return $db->transaction(function () use ($db, $request, $school, $courseKey, $data): array {
                $establishment = $this->ensureEstablishment($db, $school);
                $course = $db->table('gestion_courses as course')->join('gestion_academic_years as year', 'year.academic_year_key', '=', 'course.academic_year_key')
                    ->where('course.course_key', $courseKey)->where('year.establishment_key', $establishment)->lockForUpdate()->first(['course.course_key', 'course.academic_year_key']);
                abort_unless($course, 404);
                $key = (string) Str::ulid();
                $db->table('gestion_schedule_versions')->insert([
                    'schedule_version_key' => $key, 'academic_year_key' => $course->academic_year_key,
                    'name' => trim($data['name']), 'status' => 'draft', 'effective_from' => null,
                    'effective_until' => null, 'revision' => 1, 'published_at' => null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $db->table('gestion_schedule_version_courses')->insert(['schedule_version_key' => $key, 'course_key' => $courseKey]);
                $this->audit($db, $request, 'academic.schedule_draft_created', 'schedule_version', $key);

                return ['schedule_version_key' => $key, 'revision' => 1];
            });
        }, 201);
    }

    public function copySchedule(Request $request, School $school, string $courseKey, string $versionKey, SchoolDatabaseResolver $resolver): JsonResponse
    {
        abort_unless(Str::isUlid($courseKey) && Str::isUlid($versionKey), 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:120', 'regex:/\S/u'], 'revision' => ['required', 'integer', 'min:1']]);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $courseKey, $versionKey, $data): array {
            return $db->transaction(function () use ($db, $request, $school, $courseKey, $versionKey, $data): array {
                $establishment = $this->ensureEstablishment($db, $school);
                $course = $db->table('gestion_courses as c')->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'c.academic_year_key')
                    ->where('c.course_key', $courseKey)->where('y.establishment_key', $establishment)->lockForUpdate()->first(['c.academic_year_key']);
                abort_unless($course, 404);
                $source = $db->table('gestion_schedule_versions')->where('schedule_version_key', $versionKey)->where('academic_year_key', $course->academic_year_key)->lockForUpdate()->first();
                abort_unless($source && $db->table('gestion_schedule_version_courses')->where('schedule_version_key', $versionKey)->where('course_key', $courseKey)->exists(), 404);
                if ((int) $source->revision !== (int) $data['revision']) {
                    abort(409, 'El horario cambió. Actualiza antes de continuar.');
                }
                if ($db->table('gestion_schedule_version_courses')->where('schedule_version_key', $versionKey)->count() !== 1) {
                    throw ValidationException::withMessages(['schedule' => 'No se pueden copiar horarios compartidos sin gestión coordinada.']);
                }
                $activities = $db->table('gestion_schedule_activities')->where('schedule_version_key', $versionKey)->get();
                foreach ($activities as $activity) {
                    if ($db->table('gestion_schedule_activity_courses')->where('schedule_activity_key', $activity->schedule_activity_key)->where('course_key', $courseKey)->count() !== 1
                        || $db->table('gestion_schedule_activity_courses')->where('schedule_activity_key', $activity->schedule_activity_key)->count() !== 1
                        || $db->table('gestion_schedule_activity_staff')->where('schedule_activity_key', $activity->schedule_activity_key)->exists()) {
                        throw ValidationException::withMessages(['schedule' => 'No se puede copiar una clase compartida o con funcionarios asignados.']);
                    }
                }
                $key = (string) Str::ulid();
                $db->table('gestion_schedule_versions')->insert(['schedule_version_key' => $key, 'academic_year_key' => $course->academic_year_key, 'name' => trim($data['name']), 'status' => 'draft', 'effective_from' => null, 'effective_until' => null, 'revision' => 1, 'published_at' => null, 'created_at' => now(), 'updated_at' => now()]);
                $db->table('gestion_schedule_version_courses')->insert(['schedule_version_key' => $key, 'course_key' => $courseKey]);
                foreach ($activities as $activity) {
                    $activityKey = (string) Str::ulid();
                    $db->table('gestion_schedule_activities')->insert(['schedule_activity_key' => $activityKey, 'schedule_version_key' => $key, 'subject_key' => $activity->subject_key, 'activity_type' => $activity->activity_type, 'title' => $activity->title, 'weekday' => $activity->weekday, 'starts_at' => $activity->starts_at, 'ends_at' => $activity->ends_at, 'created_at' => now(), 'updated_at' => now()]);
                    $db->table('gestion_schedule_activity_courses')->insert(['schedule_activity_key' => $activityKey, 'schedule_version_key' => $key, 'course_key' => $courseKey]);
                }
                $this->audit($db, $request, 'academic.schedule_copied', 'schedule_version', $key);

                return ['schedule_version_key' => $key, 'revision' => 1];
            });
        }, 201);
    }

    public function endSchedule(Request $request, School $school, string $courseKey, string $versionKey, SchoolDatabaseResolver $resolver): JsonResponse
    {
        abort_unless(Str::isUlid($courseKey) && Str::isUlid($versionKey), 404);
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'effective_until' => ['required', 'date_format:Y-m-d']]);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $courseKey, $versionKey, $data): array {
            return $db->transaction(function () use ($db, $request, $school, $courseKey, $versionKey, $data): array {
                $establishment = $this->ensureEstablishment($db, $school);
                $course = $db->table('gestion_courses as c')->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'c.academic_year_key')
                    ->where('c.course_key', $courseKey)->where('y.establishment_key', $establishment)->lockForUpdate()->first(['c.academic_year_key', 'y.year_number']);
                abort_unless($course, 404);
                $version = $db->table('gestion_schedule_versions')->where('schedule_version_key', $versionKey)->where('academic_year_key', $course->academic_year_key)->lockForUpdate()->first();
                abort_unless($version && $db->table('gestion_schedule_version_courses')->where('schedule_version_key', $versionKey)->where('course_key', $courseKey)->exists(), 404);
                if ((int) $version->revision !== (int) $data['revision']) {
                    abort(409, 'El horario cambió. Actualiza antes de continuar.');
                }
                if ($version->status !== 'published' || $db->table('gestion_schedule_version_courses')->where('schedule_version_key', $versionKey)->count() !== 1) {
                    throw ValidationException::withMessages(['schedule' => 'Solo se puede finalizar un horario publicado individual.']);
                }
                if ((int) substr($data['effective_until'], 0, 4) !== (int) $course->year_number || $data['effective_until'] < $version->effective_from || $data['effective_until'] < now('America/Santiago')->toDateString() || ($version->effective_until !== null && $data['effective_until'] >= $version->effective_until)) {
                    throw ValidationException::withMessages(['effective_until' => 'Selecciona una fecha vigente que acorte el horario sin modificar el pasado.']);
                }
                $template = $db->table('gestion_course_schedule_templates')->where('course_key', $courseKey)->where('effective_from', $version->effective_from)->lockForUpdate()->first();
                if (! $template || $template->effective_until !== $version->effective_until) {
                    throw ValidationException::withMessages(['schedule' => 'La vigencia de la plantilla no coincide con el horario.']);
                }
                $db->table('gestion_schedule_versions')->where('schedule_version_key', $versionKey)->update(['effective_until' => $data['effective_until'], 'revision' => (int) $version->revision + 1, 'updated_at' => now()]);
                $db->table('gestion_course_schedule_templates')->where('course_schedule_template_key', $template->course_schedule_template_key)->update(['effective_until' => $data['effective_until'], 'updated_at' => now()]);
                $this->audit($db, $request, 'academic.schedule_end_changed', 'schedule_version', $versionKey);

                return ['schedule_version_key' => $versionKey, 'revision' => (int) $version->revision + 1];
            });
        });
    }

    public function addScheduleActivity(Request $request, School $school, string $courseKey, string $versionKey, SchoolDatabaseResolver $resolver, ?string $activityKey = null): JsonResponse
    {
        abort_unless(Str::isUlid($courseKey) && Str::isUlid($versionKey) && ($activityKey === null || Str::isUlid($activityKey)), 404);
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'subject_key' => ['required', 'ulid'],
            'weekday' => ['required', 'integer', 'between:1,7'],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'],
        ]);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $courseKey, $versionKey, $activityKey, $data): array {
            $schema = Schema::connection($db->getName());
            foreach (['gestion_schedule_versions', 'gestion_schedule_version_courses', 'gestion_schedule_activities', 'gestion_schedule_activity_courses', 'gestion_course_subjects'] as $table) {
                if (! $schema->hasTable($table)) {
                    throw ValidationException::withMessages(['schedule' => 'La base del colegio debe actualizarse para usar horarios.']);
                }
            }

            return $db->transaction(function () use ($db, $request, $school, $courseKey, $versionKey, $activityKey, $data): array {
                $establishment = $this->ensureEstablishment($db, $school);
                $course = $db->table('gestion_courses as course')->join('gestion_academic_years as year', 'year.academic_year_key', '=', 'course.academic_year_key')
                    ->where('course.course_key', $courseKey)->where('year.establishment_key', $establishment)->lockForUpdate()->first(['course.course_key', 'course.academic_year_key']);
                abort_unless($course, 404);
                $version = $db->table('gestion_schedule_versions')->where('schedule_version_key', $versionKey)->where('academic_year_key', $course->academic_year_key)->lockForUpdate()->first();
                abort_unless($version && $db->table('gestion_schedule_version_courses')->where('schedule_version_key', $versionKey)->where('course_key', $courseKey)->exists(), 404);
                if ($version->status !== 'draft') {
                    throw ValidationException::withMessages(['schedule' => 'Solo se pueden editar horarios en borrador.']);
                }
                if ((int) $version->revision !== (int) $data['revision']) {
                    abort(409, 'El horario cambió. Actualiza antes de continuar.');
                }
                if (! $db->table('gestion_course_subjects as link')->join('gestion_subjects as subject', 'subject.subject_key', '=', 'link.subject_key')
                    ->where('link.course_key', $courseKey)->where('link.subject_key', $data['subject_key'])->where('link.is_active', true)->where('subject.is_active', true)->where('subject.establishment_key', $establishment)->exists()) {
                    throw ValidationException::withMessages(['subject_key' => 'Selecciona una asignatura activa del curso.']);
                }
                if ($activityKey !== null) {
                    $existing = $db->table('gestion_schedule_activities as activity')->join('gestion_schedule_activity_courses as link', 'link.schedule_activity_key', '=', 'activity.schedule_activity_key')
                        ->where('activity.schedule_activity_key', $activityKey)->where('activity.schedule_version_key', $versionKey)->where('link.course_key', $courseKey)->first(['activity.schedule_activity_key']);
                    abort_unless($existing, 404);
                    if ($db->table('gestion_schedule_activity_courses')->where('schedule_activity_key', $activityKey)->count() !== 1 || $db->table('gestion_schedule_activity_staff')->where('schedule_activity_key', $activityKey)->exists()) {
                        throw ValidationException::withMessages(['schedule' => 'Esta clase compartida o con funcionarios requiere gestión coordinada.']);
                    }
                }
                $starts = $data['starts_at'].':00';
                $ends = $data['ends_at'].':00';
                $conflict = $db->table('gestion_schedule_activities as activity')->join('gestion_schedule_activity_courses as link', function ($join): void {
                    $join->on('link.schedule_activity_key', '=', 'activity.schedule_activity_key')->on('link.schedule_version_key', '=', 'activity.schedule_version_key');
                })->where('activity.schedule_version_key', $versionKey)->where('link.course_key', $courseKey)->where('activity.weekday', $data['weekday'])
                    ->where('activity.starts_at', '<', $ends)->where('activity.ends_at', '>', $starts);
                if ($activityKey !== null) {
                    $conflict->where('activity.schedule_activity_key', '!=', $activityKey);
                }
                if ($conflict->exists()) {
                    throw ValidationException::withMessages(['schedule' => 'El curso ya tiene una clase que se superpone en ese horario.']);
                }
                $key = $activityKey ?? (string) Str::ulid();
                $values = ['subject_key' => $data['subject_key'], 'weekday' => $data['weekday'], 'starts_at' => $starts, 'ends_at' => $ends, 'updated_at' => now()];
                if ($activityKey === null) {
                    $db->table('gestion_schedule_activities')->insert(['schedule_activity_key' => $key, 'schedule_version_key' => $versionKey, 'activity_type' => 'class', 'title' => null, 'created_at' => now(), ...$values]);
                    $db->table('gestion_schedule_activity_courses')->insert(['schedule_activity_key' => $key, 'schedule_version_key' => $versionKey, 'course_key' => $courseKey]);
                } else {
                    $db->table('gestion_schedule_activities')->where('schedule_activity_key', $key)->update($values);
                }
                $db->table('gestion_schedule_versions')->where('schedule_version_key', $versionKey)->update(['revision' => (int) $version->revision + 1, 'updated_at' => now()]);
                $this->audit($db, $request, $activityKey === null ? 'academic.schedule_activity_created' : 'academic.schedule_activity_updated', 'schedule_activity', $key);

                return ['schedule_activity_key' => $key, 'revision' => (int) $version->revision + 1];
            });
        }, $activityKey === null ? 201 : 200);
    }

    public function swapScheduleActivities(Request $request, School $school, string $courseKey, string $versionKey, SchoolDatabaseResolver $resolver): JsonResponse
    {
        abort_unless(Str::isUlid($courseKey) && Str::isUlid($versionKey), 404);
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'first' => ['required', 'ulid'], 'second' => ['required', 'ulid', 'different:first']]);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $courseKey, $versionKey, $data): array {
            return $db->transaction(function () use ($db, $request, $school, $courseKey, $versionKey, $data): array {
                $establishment = $this->ensureEstablishment($db, $school);
                $course = $db->table('gestion_courses as c')->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'c.academic_year_key')
                    ->where('c.course_key', $courseKey)->where('y.establishment_key', $establishment)->lockForUpdate()->first(['c.academic_year_key']);
                abort_unless($course, 404);
                $version = $db->table('gestion_schedule_versions')->where('schedule_version_key', $versionKey)->where('academic_year_key', $course->academic_year_key)->lockForUpdate()->first();
                abort_unless($version && $db->table('gestion_schedule_version_courses')->where('schedule_version_key', $versionKey)->where('course_key', $courseKey)->exists(), 404);
                if ($version->status !== 'draft') {
                    throw ValidationException::withMessages(['schedule' => 'Solo se pueden editar horarios en borrador.']);
                }
                if ((int) $version->revision !== (int) $data['revision']) {
                    abort(409, 'El horario cambió. Actualiza antes de continuar.');
                }
                $activities = [];
                foreach ([$data['first'], $data['second']] as $key) {
                    $activity = $db->table('gestion_schedule_activities as a')->join('gestion_schedule_activity_courses as ac', 'ac.schedule_activity_key', '=', 'a.schedule_activity_key')
                        ->where('a.schedule_activity_key', $key)->where('a.schedule_version_key', $versionKey)->where('ac.course_key', $courseKey)->first(['a.*']);
                    abort_unless($activity, 404);
                    if ($activity->activity_type !== 'class' || $db->table('gestion_schedule_activity_courses')->where('schedule_activity_key', $key)->count() !== 1 || $db->table('gestion_schedule_activity_staff')->where('schedule_activity_key', $key)->exists()) {
                        throw ValidationException::withMessages(['schedule' => 'Las clases compartidas o con funcionarios requieren gestión coordinada.']);
                    }
                    $activities[] = $activity;
                }
                foreach ([0, 1] as $index) {
                    $target = $activities[1 - $index];
                    $db->table('gestion_schedule_activities')->where('schedule_activity_key', $activities[$index]->schedule_activity_key)->update(['weekday' => $target->weekday, 'starts_at' => $target->starts_at, 'ends_at' => $target->ends_at, 'updated_at' => now()]);
                }
                $db->table('gestion_schedule_versions')->where('schedule_version_key', $versionKey)->update(['revision' => (int) $version->revision + 1, 'updated_at' => now()]);
                $this->audit($db, $request, 'academic.schedule_activities_swapped', 'schedule_version', $versionKey);

                return ['revision' => (int) $version->revision + 1];
            });
        });
    }

    public function deleteScheduleActivity(Request $request, School $school, string $courseKey, string $versionKey, string $activityKey, SchoolDatabaseResolver $resolver): JsonResponse
    {
        abort_unless(Str::isUlid($courseKey) && Str::isUlid($versionKey) && Str::isUlid($activityKey), 404);
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1']]);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $courseKey, $versionKey, $activityKey, $data): array {
            return $db->transaction(function () use ($db, $request, $school, $courseKey, $versionKey, $activityKey, $data): array {
                $establishment = $this->ensureEstablishment($db, $school);
                $course = $db->table('gestion_courses as course')->join('gestion_academic_years as year', 'year.academic_year_key', '=', 'course.academic_year_key')
                    ->where('course.course_key', $courseKey)->where('year.establishment_key', $establishment)->lockForUpdate()->first(['course.academic_year_key']);
                abort_unless($course, 404);
                $version = $db->table('gestion_schedule_versions')->where('schedule_version_key', $versionKey)->where('academic_year_key', $course->academic_year_key)->lockForUpdate()->first();
                abort_unless($version && $db->table('gestion_schedule_version_courses')->where('schedule_version_key', $versionKey)->where('course_key', $courseKey)->exists(), 404);
                if ($version->status !== 'draft') {
                    throw ValidationException::withMessages(['schedule' => 'Solo se pueden editar horarios en borrador.']);
                }
                if ((int) $version->revision !== (int) $data['revision']) {
                    abort(409, 'El horario cambió. Actualiza antes de continuar.');
                }
                $activity = $db->table('gestion_schedule_activities as a')->join('gestion_schedule_activity_courses as ac', 'ac.schedule_activity_key', '=', 'a.schedule_activity_key')
                    ->where('a.schedule_activity_key', $activityKey)->where('a.schedule_version_key', $versionKey)->where('ac.course_key', $courseKey)->first(['a.schedule_activity_key']);
                abort_unless($activity, 404);
                if ($db->table('gestion_schedule_activity_courses')->where('schedule_activity_key', $activityKey)->count() !== 1 || $db->table('gestion_schedule_activity_staff')->where('schedule_activity_key', $activityKey)->exists()) {
                    throw ValidationException::withMessages(['schedule' => 'Esta clase compartida o con funcionarios requiere gestión coordinada.']);
                }
                $db->table('gestion_schedule_activity_courses')->where('schedule_activity_key', $activityKey)->where('schedule_version_key', $versionKey)->where('course_key', $courseKey)->delete();
                $db->table('gestion_schedule_activities')->where('schedule_activity_key', $activityKey)->where('schedule_version_key', $versionKey)->delete();
                $db->table('gestion_schedule_versions')->where('schedule_version_key', $versionKey)->update(['revision' => (int) $version->revision + 1, 'updated_at' => now()]);
                $this->audit($db, $request, 'academic.schedule_activity_removed', 'schedule_activity', $activityKey);

                return ['revision' => (int) $version->revision + 1];
            });
        });
    }

    public function publishSchedule(Request $request, School $school, string $courseKey, string $versionKey, SchoolDatabaseResolver $resolver): JsonResponse
    {
        abort_unless(Str::isUlid($courseKey) && Str::isUlid($versionKey), 404);
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'schedule_template_key' => ['required', 'ulid'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
        ]);
        $data['effective_until'] = $data['effective_until'] ?? null;

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $courseKey, $versionKey, $data): array {
            return $db->transaction(function () use ($db, $request, $school, $courseKey, $versionKey, $data): array {
                $establishment = $this->ensureEstablishment($db, $school);
                $course = $db->table('gestion_courses as course')->join('gestion_academic_years as year', 'year.academic_year_key', '=', 'course.academic_year_key')
                    ->where('course.course_key', $courseKey)->where('year.establishment_key', $establishment)->lockForUpdate()->first(['course.course_key', 'course.academic_year_key', 'year.year_number']);
                abort_unless($course, 404);
                $version = $db->table('gestion_schedule_versions')->where('schedule_version_key', $versionKey)->where('academic_year_key', $course->academic_year_key)->lockForUpdate()->first();
                abort_unless($version && $db->table('gestion_schedule_version_courses')->where('schedule_version_key', $versionKey)->where('course_key', $courseKey)->exists(), 404);
                if ($version->status !== 'draft' || $db->table('gestion_schedule_version_courses')->where('schedule_version_key', $versionKey)->count() !== 1) {
                    throw ValidationException::withMessages(['schedule' => 'Solo se puede publicar un borrador individual del curso.']);
                }
                if ((int) $version->revision !== (int) $data['revision']) {
                    abort(409, 'El horario cambió. Actualiza antes de continuar.');
                }
                if ((int) substr($data['effective_from'], 0, 4) !== (int) $course->year_number || ($data['effective_until'] !== null && (int) substr($data['effective_until'], 0, 4) !== (int) $course->year_number)) {
                    throw ValidationException::withMessages(['effective_from' => 'Las fechas deben pertenecer al año escolar del curso.']);
                }
                $template = $db->table('gestion_schedule_templates')->where('schedule_template_key', $data['schedule_template_key'])->where('academic_year_key', $course->academic_year_key)->where('is_active', true)->lockForUpdate()->first();
                if (! $template) {
                    throw ValidationException::withMessages(['schedule_template_key' => 'Selecciona una plantilla activa del año escolar.']);
                }
                $activities = $db->table('gestion_schedule_activities as a')->join('gestion_schedule_activity_courses as ac', 'ac.schedule_activity_key', '=', 'a.schedule_activity_key')
                    ->where('a.schedule_version_key', $versionKey)->where('ac.course_key', $courseKey)->get(['a.*']);
                if ($activities->isEmpty()) {
                    throw ValidationException::withMessages(['schedule' => 'Agrega al menos una clase antes de publicar.']);
                }
                $other = $db->table('gestion_schedule_versions as v')->join('gestion_schedule_version_courses as vc', 'vc.schedule_version_key', '=', 'v.schedule_version_key')
                    ->where('vc.course_key', $courseKey)->where('v.status', 'published')->where('v.schedule_version_key', '!=', $versionKey)
                    ->where(fn ($q) => $q->whereNull('v.effective_until')->orWhere('v.effective_until', '>=', $data['effective_from']));
                if ($data['effective_until'] !== null) {
                    $other->where('v.effective_from', '<=', $data['effective_until']);
                }
                if ($other->exists()) {
                    throw ValidationException::withMessages(['schedule' => 'El curso ya tiene un horario publicado para esa vigencia.']);
                }
                foreach ($activities as $activity) {
                    if (! $db->table('gestion_schedule_template_blocks')->where('schedule_template_key', $template->schedule_template_key)->where('weekday', $activity->weekday)->where('block_type', 'class')->where('starts_at', '<=', $activity->starts_at)->where('ends_at', '>=', $activity->ends_at)->exists()) {
                        throw ValidationException::withMessages(['schedule' => 'Cada clase debe caber en un bloque de clases de la plantilla elegida.']);
                    }
                    $courseCount = $db->table('gestion_schedule_activity_courses')->where('schedule_activity_key', $activity->schedule_activity_key)->count();
                    if ($courseCount !== 1 || $activity->activity_type !== 'class' || ! $db->table('gestion_course_subjects as link')->join('gestion_subjects as subject', 'subject.subject_key', '=', 'link.subject_key')
                        ->where('link.course_key', $courseKey)->where('link.subject_key', $activity->subject_key)->where('link.is_active', true)->where('subject.is_active', true)->where('subject.establishment_key', $establishment)->exists()) {
                        throw ValidationException::withMessages(['schedule' => 'El borrador contiene clases compartidas o asignaturas que ya no están habilitadas.']);
                    }
                    $overlap = $db->table('gestion_schedule_activities as a')->join('gestion_schedule_activity_courses as ac', 'ac.schedule_activity_key', '=', 'a.schedule_activity_key')
                        ->where('ac.course_key', $courseKey)->where('a.schedule_version_key', $versionKey)->where('a.schedule_activity_key', '!=', $activity->schedule_activity_key)
                        ->where('a.weekday', $activity->weekday)->where('a.starts_at', '<', $activity->ends_at)->where('a.ends_at', '>', $activity->starts_at)->exists();
                    if ($overlap) {
                        throw ValidationException::withMessages(['schedule' => 'El curso tiene clases superpuestas en el borrador.']);
                    }
                    $staffKeys = $db->table('gestion_schedule_activity_staff')->where('schedule_activity_key', $activity->schedule_activity_key)->pluck('staff_key');
                    if ($staffKeys->isEmpty()) {
                        continue;
                    }
                    $localConflict = $db->table('gestion_schedule_activity_staff as person')->join('gestion_schedule_activities as a', 'a.schedule_activity_key', '=', 'person.schedule_activity_key')
                        ->whereIn('person.staff_key', $staffKeys)->where('a.schedule_version_key', $versionKey)->where('a.schedule_activity_key', '!=', $activity->schedule_activity_key)
                        ->where('a.weekday', $activity->weekday)->where('a.starts_at', '<', $activity->ends_at)->where('a.ends_at', '>', $activity->starts_at)->exists();
                    if ($localConflict) {
                        throw ValidationException::withMessages(['schedule' => 'Un funcionario tiene clases superpuestas en el borrador.']);
                    }
                    $conflict = $db->table('gestion_schedule_activity_staff as person')->join('gestion_schedule_activities as a', 'a.schedule_activity_key', '=', 'person.schedule_activity_key')
                        ->join('gestion_schedule_versions as v', 'v.schedule_version_key', '=', 'a.schedule_version_key')
                        ->whereIn('person.staff_key', $staffKeys)->where('a.weekday', $activity->weekday)->where('a.starts_at', '<', $activity->ends_at)->where('a.ends_at', '>', $activity->starts_at)
                        ->where('v.status', 'published')->where('v.academic_year_key', $course->academic_year_key)->where('v.schedule_version_key', '!=', $versionKey)
                        ->where(fn ($q) => $q->whereNull('v.effective_until')->orWhere('v.effective_until', '>=', $data['effective_from']));
                    if ($data['effective_until'] !== null) {
                        $conflict->where('v.effective_from', '<=', $data['effective_until']);
                    }
                    if ($conflict->exists()) {
                        throw ValidationException::withMessages(['schedule' => 'Un funcionario ya tiene otra clase publicada en ese horario.']);
                    }
                }
                $templateOverlap = $db->table('gestion_course_schedule_templates')->where('course_key', $courseKey)
                    ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $data['effective_from']));
                if ($data['effective_until'] !== null) {
                    $templateOverlap->where('effective_from', '<=', $data['effective_until']);
                }
                if ($templateOverlap->exists()) {
                    throw ValidationException::withMessages(['schedule' => 'El curso ya tiene una plantilla para esa vigencia.']);
                }
                $db->table('gestion_course_schedule_templates')->insert(['course_schedule_template_key' => (string) Str::ulid(), 'course_key' => $courseKey, 'schedule_template_key' => $template->schedule_template_key, 'effective_from' => $data['effective_from'], 'effective_until' => $data['effective_until'], 'created_at' => now(), 'updated_at' => now()]);
                $db->table('gestion_schedule_versions')->where('schedule_version_key', $versionKey)->update(['status' => 'published', 'effective_from' => $data['effective_from'], 'effective_until' => $data['effective_until'], 'published_at' => now(), 'revision' => (int) $version->revision + 1, 'updated_at' => now()]);
                $this->audit($db, $request, 'academic.schedule_published', 'schedule_version', $versionKey);

                return ['schedule_version_key' => $versionKey, 'revision' => (int) $version->revision + 1];
            });
        });
    }

    public function teams(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db): array {
            $ready = Schema::connection($db->getName())->hasTable('gestion_course_support_assignments');
            if (! $ready) {
                return ['ready' => false, 'staff' => [], 'support' => [], 'leads' => [], 'teaching' => []];
            }

            return [
                'ready' => true,
                'staff' => $db->table('gestion_staff as staff')->join('gestion_people as person', 'person.person_key', '=', 'staff.person_key')
                    ->orderBy('person.given_names')->get(['staff.staff_key', 'staff.employment_status', 'person.given_names', 'person.paternal_surname', 'person.maternal_surname']),
                'support' => $db->table('gestion_course_support_assignments')->get(),
                'leads' => $db->table('gestion_course_lead_assignments')->get(['course_key', 'staff_key', 'role_code', 'effective_from', 'effective_until']),
                'teaching' => $db->table('gestion_teaching_assignments')->get(['course_key', 'staff_key', 'subject_key', 'role_label', 'effective_from', 'effective_until']),
            ];
        });
    }

    public function saveSupportAssignment(Request $request, School $school, SchoolDatabaseResolver $resolver, ?string $assignmentKey = null): JsonResponse
    {
        if ($assignmentKey !== null) {
            abort_unless(Str::isUlid($assignmentKey), 404);
        }
        $data = $request->validate([
            'course_key' => ['required', 'ulid'],
            'staff_key' => ['required', 'ulid'],
            'role_code' => ['required', 'in:pie_teacher,pie_professional,support'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
        ]);
        $data['effective_until'] = $data['effective_until'] ?? null;

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $assignmentKey, $data): array {
            if (! Schema::connection($db->getName())->hasTable('gestion_course_support_assignments')) {
                throw ValidationException::withMessages(['team' => 'La base del colegio debe actualizarse para usar equipos de aula.']);
            }

            return $db->transaction(function () use ($db, $request, $school, $assignmentKey, $data): array {
                $establishment = $this->ensureEstablishment($db, $school);
                $course = $db->table('gestion_courses as course')->join('gestion_academic_years as year', 'year.academic_year_key', '=', 'course.academic_year_key')
                    ->where('course.course_key', $data['course_key'])->where('year.establishment_key', $establishment)->lockForUpdate()->first(['course.course_key', 'year.year_number']);
                $staff = $db->table('gestion_staff')->where('staff_key', $data['staff_key'])->lockForUpdate()->first();
                abort_unless($course && $staff, 404);
                if ($assignmentKey === null && $staff->employment_status !== 'active') {
                    throw ValidationException::withMessages(['staff_key' => 'Selecciona un funcionario activo.']);
                }
                if ((int) substr($data['effective_from'], 0, 4) !== (int) $course->year_number || ($data['effective_until'] !== null && (int) substr($data['effective_until'], 0, 4) !== (int) $course->year_number)) {
                    throw ValidationException::withMessages(['effective_from' => 'Las fechas deben pertenecer al año escolar del curso.']);
                }
                $existing = $assignmentKey ? $db->table('gestion_course_support_assignments')->where('course_support_assignment_key', $assignmentKey)->lockForUpdate()->first() : null;
                if ($assignmentKey !== null) {
                    abort_unless($existing !== null && $existing->course_key === $data['course_key'], 404);
                    if ($existing->staff_key !== $data['staff_key'] || $existing->role_code !== $data['role_code'] || $existing->effective_from !== $data['effective_from']) {
                        throw ValidationException::withMessages(['team' => 'Para cambiar la persona, función o inicio, registra una asignación nueva.']);
                    }
                }
                $overlap = $db->table('gestion_course_support_assignments')->where('course_key', $data['course_key'])->where('staff_key', $data['staff_key'])->where('role_code', $data['role_code'])
                    ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>=', $data['effective_from']));
                if ($data['effective_until'] !== null) {
                    $overlap->where('effective_from', '<=', $data['effective_until']);
                }
                if ($assignmentKey !== null) {
                    $overlap->where('course_support_assignment_key', '!=', $assignmentKey);
                }
                if ($overlap->exists()) {
                    throw ValidationException::withMessages(['team' => 'Ya existe una asignación de esta función para el período indicado.']);
                }
                $key = $assignmentKey ?? (string) Str::ulid();
                if ($assignmentKey === null) {
                    $db->table('gestion_course_support_assignments')->insert(['course_support_assignment_key' => $key, ...$data, 'created_at' => now(), 'updated_at' => now()]);
                } else {
                    $db->table('gestion_course_support_assignments')->where('course_support_assignment_key', $key)->update(['effective_until' => $data['effective_until'], 'updated_at' => now()]);
                }
                $this->audit($db, $request, $assignmentKey ? 'academic.support_updated' : 'academic.support_created', 'course_support_assignment', $key);

                return ['course_support_assignment_key' => $key];
            });
        }, $assignmentKey === null ? 201 : 200);
    }

    private function courseDaySchemaReady(ConnectionInterface $db): bool
    {
        return Schema::connection($db->getName())->hasTable('gestion_course_day_profiles');
    }

    private function subjectSchemaReady(ConnectionInterface $db): bool
    {
        $schema = Schema::connection($db->getName());

        return $schema->hasTable('gestion_course_subjects') && $schema->hasColumn('gestion_subjects', 'color_hex');
    }

    private function requireSubjectSchema(ConnectionInterface $db): void
    {
        if (! $this->subjectSchemaReady($db)) {
            throw ValidationException::withMessages(['subjects' => 'La base del colegio aún debe actualizarse para usar asignaturas.']);
        }
    }

    private function preschoolCurriculumReady(ConnectionInterface $db): bool
    {
        $schema = $db->getSchemaBuilder();

        return $schema->hasColumn('gestion_subjects', 'curriculum_scope') && $schema->hasTable('gestion_preschool_subject_nuclei');
    }

    private function ensureEstablishment(ConnectionInterface $db, School $school): string
    {
        $installation = $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first();
        if ($installation && $installation->school_uuid !== $school->uuid) {
            throw ValidationException::withMessages(['school' => 'La instalación del colegio no está configurada correctamente.']);
        }
        if (! $installation) {
            if ($db->table('gestion_installations')->exists()) {
                throw ValidationException::withMessages(['school' => 'La instalación de Gestión tiene una identidad incompatible.']);
            }
            $version = DB::table('school_databases')->where('school_id', $school->id)->where('purpose', 'gestion')->where('status', 'ready')->value('schema_version');
            if (! is_string($version) || ! $db->table('gestion_schema_versions')->where('version_code', $version)->exists()) {
                throw ValidationException::withMessages(['school' => 'No fue posible comprobar la versión de la base Gestión.']);
            }
            $db->table('gestion_installations')->insert(['installation_id' => 1, 'school_uuid' => $school->uuid, 'schema_version' => $version, 'timezone' => 'America/Santiago', 'created_at' => now()]);
        }
        $establishments = $db->table('gestion_establishments')->where('is_active', true)->lockForUpdate()->get();
        if ($establishments->count() > 1) {
            throw ValidationException::withMessages(['school' => 'La instalación contiene más de un establecimiento activo.']);
        }
        $establishment = $establishments->first();
        if ($establishment !== null) {
            return $establishment->establishment_key;
        }
        $key = (string) Str::ulid();
        $db->table('gestion_establishments')->insert(['establishment_key' => $key, 'official_name' => $school->name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return $key;
    }

    private function audit(ConnectionInterface $db, Request $request, string $action, string $type, string $key): void
    {
        $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => $action, 'target_type' => $type, 'target_key' => $key, 'metadata_json' => null, 'ip_address' => $request->ip(), 'occurred_at' => now()]);
    }

    private function operate(Request $request, School $school, SchoolDatabaseResolver $resolver, callable $operation, int $status = 200): JsonResponse
    {
        $allowed = $school->status === 'active' && DB::table('school_memberships as membership')->join('school_membership_roles as role', 'role.membership_id', '=', 'membership.id')->where('membership.school_id', $school->id)->where('membership.user_id', $request->user()->id)->where('membership.status', 'active')->where('role.role_key', 'school_admin')->exists();
        $enabled = DB::table('school_modules as installation')->join('platform_modules as module', 'module.id', '=', 'installation.platform_module_id')->where('installation.school_id', $school->id)->where('installation.module_key', 'academic-organization')->where('module.module_key', 'academic-organization')->whereIn('module.status', ['available', 'experimental'])->where('installation.status', 'enabled')->where('installation.is_enabled', true)->exists();
        abort_unless($allowed && $enabled, 403);
        $connection = null;
        try {
            $connection = $resolver->connectionName($school, 'gestion');

            $db = DB::connection($connection);
            $installation = $db->table('gestion_installations')->where('installation_id', 1)->first();
            if (($installation && $installation->school_uuid !== $school->uuid)
                || (! $installation && $db->table('gestion_installations')->exists())) {
                throw ValidationException::withMessages(['school' => 'La identidad de la base Gestión no coincide con este colegio.']);
            }

            return response()->json(['data' => $operation($db)], $status)->header('Cache-Control', 'private, no-store');
        } catch (ValidationException|HttpException $exception) {
            throw $exception;
        } catch (Throwable) {
            abort(503, 'No fue posible acceder a la organización académica del colegio.');
        } finally {
            if ($connection !== null) {
                $resolver->disconnect($connection);
            }
        }
    }
}
