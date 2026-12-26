<?php

namespace App\Http\Controllers\Api\V1\School;

use App\Documents\CertificateInstitutionalResources;
use App\Documents\ClassBookPdf;
use App\Documents\CourseListPdf;
use App\Documents\EnrollmentBookPdf;
use App\Documents\GuardianCertificateAccess;
use App\Documents\RegularStudentCertificateData;
use App\Documents\RegularStudentCertificatePdf;
use App\Enrollment\PreEnrollmentCipher;
use App\Enrollment\HealthRecordCipher;
use App\Enrollment\HealthRecordStore;
use App\Enrollment\GuardianSchoolEligibility;
use App\Http\Controllers\Controller;
use App\InstitutionalLogoStorage;
use App\Models\School;
use App\SchoolDatabaseResolver;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class RegularStudentCertificateController extends Controller
{
    public function classBookIssue(Request $request, School $school, SchoolDatabaseResolver $resolver): Response
    {
        $data = $request->validate(['year_key' => ['required', 'ulid'], 'course_key' => ['required', 'ulid'], 'part' => ['required', 'integer', 'between:1,5']]);

        return $this->run($request, $school, $resolver, function (ConnectionInterface $db, bool $admin, string $today) use ($request, $school, $data): Response {
            abort_unless($admin, 403);
            $course = $db->table('gestion_courses')->where('course_key', $data['course_key'])->where('academic_year_key', $data['year_key'])->first(['course_key', 'name', 'education_level_code']);
            abort_unless($course, 404);
            if (! in_array($course->education_level_code, ['parvularia', 'basica'], true) || ($course->education_level_code === 'parvularia' && $data['part'] > 3)) {
                throw ValidationException::withMessages(['part' => 'La parte seleccionada no corresponde al nivel del curso.']);
            }
            $fields = ['e.enrollment_key', 'e.student_key', 'e.enrolled_on', 'p.person_key', 'p.given_names', 'p.paternal_surname', 'p.maternal_surname', 'p.document_number', 'p.birth_date', 'profile.declared_sex', 'profile.declared_commune', 'profile.previous_school', 'profile.lives_with'];
            if ($db->getSchemaBuilder()->hasColumn('gestion_people', 'document_type')) $fields[] = 'p.document_type';
            $students = $db->table('gestion_enrollments as e')->join('gestion_students as s', 's.student_key', '=', 'e.student_key')
                ->join('gestion_people as p', 'p.person_key', '=', 's.person_key')->leftJoin('gestion_enrollment_profiles as profile', 'profile.enrollment_key', '=', 'e.enrollment_key')
                ->where('e.academic_year_key', $data['year_key'])->where('e.course_key', $data['course_key'])->whereIn('e.status', ['active', 'enrolled'])
                ->orderBy('p.paternal_surname')->orderBy('p.maternal_surname')->orderBy('p.given_names')->limit(501)->get($fields);
            if ($students->count() > 500) throw ValidationException::withMessages(['course' => 'El curso supera el límite de 500 estudiantes.']);
            $courses = $db->table('gestion_courses')->where('academic_year_key', $data['year_key'])->where('education_level_code', $course->education_level_code)->get(['course_key', 'name'])->sort(fn ($a, $b) => strnatcasecmp(Str::ascii($a->name), Str::ascii($b->name)))->values();
            $before = [];
            foreach ($courses as $item) { if ($item->course_key === $course->course_key) break; $before[] = $item->course_key; }
            $start = 1 + $db->table('gestion_enrollments')->where('academic_year_key', $data['year_key'])->whereIn('course_key', $before)->whereIn('status', ['active', 'enrolled'])->count();
            $healthEnabled = $course->education_level_code === 'basica' && (int) $data['part'] === 5 && in_array($school->uuid, config('enrollment-health.enabled_schools', []), true);
            $store = $healthEnabled ? new HealthRecordStore(new HealthRecordCipher(config('enrollment-health.keys', []))) : null;
            foreach ($students as $student) {
                $address = $db->table('gestion_person_addresses')->where('person_key', $student->person_key)->where('is_primary', true)->orderByDesc('created_at')->first(['address_line', 'commune_code']);
                $student->address = $address->address_line ?? ''; $student->commune = $student->declared_commune ?: ($address->commune_code ?? '');
                $student->formatted_document = (string) ($student->document_number ?? '');
                if (($student->document_type ?? '') === 'rut') {
                    $digits = strtoupper((string) preg_replace('/[^0-9k]/i', '', $student->formatted_document));
                    if (strlen($digits) >= 2) $student->formatted_document = number_format((int) substr($digits, 0, -1), 0, '', '.').'-'.substr($digits, -1);
                }
                $sex = mb_strtoupper((string) ($student->declared_sex ?? ''));
                $student->declared_sex = in_array(mb_substr($sex, 0, 1), ['M', 'F'], true) ? mb_substr($sex, 0, 1) : '';
                $guardians = $db->table('gestion_student_guardians as link')->join('gestion_guardians as g', 'g.guardian_key', '=', 'link.guardian_key')
                    ->join('gestion_people as p', 'p.person_key', '=', 'g.person_key')->leftJoin('gestion_guardian_contact_profiles as profile', 'profile.student_guardian_key', '=', 'link.student_guardian_key')
                    ->where('link.student_key', $student->student_key)->where('link.effective_from', '<=', $today)->where(fn ($q) => $q->whereNull('link.effective_until')->orWhere('link.effective_until', '>=', $today))
                    ->orderByDesc('link.is_primary_contact')->orderBy('link.created_at')->get(['link.relationship_label', 'link.is_primary_contact', 'link.is_emergency_contact', 'p.given_names', 'p.paternal_surname', 'p.maternal_surname', 'p.phone', 'p.email', 'profile.address_line']);
                $name = static fn ($p): string => $p ? trim(($p->given_names ?? '').' '.($p->paternal_surname ?? '').' '.($p->maternal_surname ?? '')) : '';
                $primary = $guardians->first(fn ($g) => (bool) $g->is_primary_contact);
                $student->guardian = $name($primary); $student->guardian_address = $primary->address_line ?? ''; $student->guardian_phone = $primary->phone ?? ''; $student->guardian_email = $primary->email ?? '';
                foreach (['father' => ['padre', 'papa'], 'mother' => ['madre', 'mama']] as $field => $terms) {
                    $relative = $guardians->first(fn ($g) => Str::contains(mb_strtolower(Str::ascii(trim((string) $g->relationship_label))), $terms));
                    $student->$field = $course->education_level_code === 'parvularia' ? (explode(' ', trim((string) ($relative->given_names ?? '')))[0] ?? '') : $name($relative);
                }
                if ($store) {
                    $health = $store->read($db, $school->uuid, $student->student_key, $request->user()->uuid, $today);
                    $student->health = trim((string) (($health['treatments'] ?? '') ?: ($health['allergies'] ?? '')));
                }
            }
            $pdf = app(ClassBookPdf::class)->render($course->education_level_code, (int) $data['part'], $students->all(), $start);
            $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'documents.class_book_issued', 'target_type' => 'course', 'target_key' => $data['course_key'], 'metadata_json' => json_encode(['academic_year_key' => $data['year_key'], 'part' => (int) $data['part'], 'student_count' => $students->count()], JSON_THROW_ON_ERROR), 'ip_address' => $request->ip(), 'occurred_at' => now()]);
            $name = preg_replace('/[^A-Za-z0-9]/', '', Str::ascii((string) $course->name)) ?: 'Curso';
            return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="LibroClases'.$name.'Parte'.$data['part'].'.pdf"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        });
    }

    public function enrollmentBookIssue(Request $request, School $school, SchoolDatabaseResolver $resolver): Response
    {
        $data = $request->validate(['year_key' => ['required', 'ulid'], 'level' => ['required', 'in:parvularia,basica']]);

        return $this->run($request, $school, $resolver, function (ConnectionInterface $db, bool $admin, string $today) use ($request, $school, $data): Response {
            abort_unless($admin, 403);
            $year = $db->table('gestion_academic_years')->where('academic_year_key', $data['year_key'])->first(['year_number']);
            abort_unless($year, 404);
            $courses = $db->table('gestion_courses')->where('academic_year_key', $data['year_key'])->where('education_level_code', $data['level'])->get(['course_key', 'name', 'capacity']);
            if ($courses->sum('capacity') > 5000) {
                throw ValidationException::withMessages(['level' => 'La capacidad del nivel supera el límite de 5000 filas.']);
            }
            $keys = $courses->pluck('course_key')->all();
            $fields = ['e.enrollment_key', 'e.student_key', 'e.enrolled_on', 'c.name as course', 'p.person_key', 'p.given_names', 'p.paternal_surname', 'p.maternal_surname', 'p.document_number', 'p.birth_date', 'profile.declared_sex', 'profile.declared_commune', 'profile.previous_school', 'profile.lives_with'];
            if ($db->getSchemaBuilder()->hasColumn('gestion_people', 'document_type')) {
                $fields[] = 'p.document_type';
            }
            $students = $db->table('gestion_enrollments as e')->join('gestion_courses as c', 'c.course_key', '=', 'e.course_key')
                ->join('gestion_students as s', 's.student_key', '=', 'e.student_key')->join('gestion_people as p', 'p.person_key', '=', 's.person_key')
                ->leftJoin('gestion_enrollment_profiles as profile', 'profile.enrollment_key', '=', 'e.enrollment_key')
                ->where('e.academic_year_key', $data['year_key'])->whereIn('e.course_key', $keys)->whereIn('e.status', ['active', 'enrolled'])
                ->limit(5001)->get($fields);
            if ($students->count() > 5000) {
                throw ValidationException::withMessages(['level' => 'El nivel supera el límite de 5000 estudiantes.']);
            }
            $students = $students->sort(function ($a, $b): int {
                $rank = static function (string $name): int {
                    $name = mb_strtolower(Str::ascii($name));
                    if (str_contains($name, 'prekinder')) {
                        return 0;
                    }
                    if (str_contains($name, 'kinder')) {
                        return 1;
                    }

                    return 2;
                };
                $course = ($rank($a->course) <=> $rank($b->course)) ?: strnatcasecmp(Str::ascii($a->course), Str::ascii($b->course));

                return $course ?: strcasecmp(Str::ascii(trim($a->paternal_surname.' '.$a->maternal_surname.' '.$a->given_names)), Str::ascii(trim($b->paternal_surname.' '.$b->maternal_surname.' '.$b->given_names)));
            })->values();
            foreach ($students as $student) {
                $address = $db->table('gestion_person_addresses')->where('person_key', $student->person_key)->where('is_primary', true)->orderByDesc('created_at')->first(['address_line', 'commune_code']);
                $student->address = $address->address_line ?? null;
                $student->address_commune_code = $address->commune_code ?? null;
                $student->guardians = $db->table('gestion_student_guardians as link')->join('gestion_guardians as g', 'g.guardian_key', '=', 'link.guardian_key')
                    ->join('gestion_people as person', 'person.person_key', '=', 'g.person_key')->leftJoin('gestion_guardian_contact_profiles as profile', 'profile.student_guardian_key', '=', 'link.student_guardian_key')
                    ->where('link.student_key', $student->student_key)->where('link.effective_from', '<=', $today)
                    ->where(fn ($q) => $q->whereNull('link.effective_until')->orWhere('link.effective_until', '>=', $today))
                    ->orderByDesc('link.is_primary_contact')->orderByDesc('link.is_alternate_contact')->orderBy('link.created_at')
                    ->limit(2)->get(['person.given_names', 'person.paternal_surname', 'person.maternal_surname', 'person.phone', 'profile.address_line'])->all();
            }
            $logo = app(InstitutionalLogoStorage::class)->latest($school);
            $logoPath = $logo && Storage::disk('local')->exists($logo->storage_path) ? Storage::disk('local')->path($logo->storage_path) : null;
            $pdf = app(EnrollmentBookPdf::class)->render((int) $year->year_number, $data['level'], $students->all(), max($students->count(), (int) $courses->sum('capacity')), $logoPath, $today);
            $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null,
                'action' => 'documents.enrollment_book_issued', 'target_type' => 'academic_year', 'target_key' => $data['year_key'],
                'metadata_json' => json_encode(['level' => $data['level'], 'student_count' => $students->count()], JSON_THROW_ON_ERROR), 'ip_address' => $request->ip(), 'occurred_at' => now()]);

            return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="LibroMatricula'.($data['level'] === 'parvularia' ? 'Parvularia' : 'Basica').'.pdf"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        });
    }

    public function courseListIndex(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        $data = $request->validate(['year_key' => ['nullable', 'ulid']]);

        return $this->run($request, $school, $resolver, function (ConnectionInterface $db, bool $admin) use ($data): JsonResponse {
            abort_unless($admin, 403);
            $years = $db->table('gestion_academic_years')->orderByDesc('year_number')->get(['academic_year_key', 'year_number']);
            $courses = empty($data['year_key']) ? collect() : $db->table('gestion_courses')->where('academic_year_key', $data['year_key'])->orderBy('name')->get(['course_key', 'name', 'education_level_code']);

            return response()->json(['data' => ['years' => $years, 'courses' => $courses]])->header('Cache-Control', 'private, no-store');
        });
    }

    public function courseListIssue(Request $request, School $school, SchoolDatabaseResolver $resolver): Response
    {
        $data = $request->validate(['year_key' => ['required', 'ulid'], 'course_key' => ['required', 'ulid']]);

        return $this->run($request, $school, $resolver, function (ConnectionInterface $db, bool $admin) use ($request, $school, $data): Response {
            abort_unless($admin, 403);
            $course = $db->table('gestion_courses as c')->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'c.academic_year_key')
                ->where('c.course_key', $data['course_key'])->where('c.academic_year_key', $data['year_key'])->first(['c.name', 'y.year_number']);
            abort_unless($course, 404);
            $query = $db->table('gestion_enrollments as e')->join('gestion_students as s', 's.student_key', '=', 'e.student_key')
                ->join('gestion_people as p', 'p.person_key', '=', 's.person_key')
                ->where('e.academic_year_key', $data['year_key'])->where('e.course_key', $data['course_key'])->whereIn('e.status', ['active', 'enrolled']);
            $fields = ['p.given_names', 'p.paternal_surname', 'p.maternal_surname', 'p.document_number'];
            if ($db->getSchemaBuilder()->hasColumn('gestion_people', 'document_type')) {
                $fields[] = 'p.document_type';
            }
            if ($db->getSchemaBuilder()->hasTable('gestion_enrollment_profiles')) {
                $query->leftJoin('gestion_enrollment_profiles as profile', 'profile.enrollment_key', '=', 'e.enrollment_key');
                $fields[] = 'profile.declared_sex';
            }
            $students = $query->orderBy('p.paternal_surname')->orderBy('p.maternal_surname')->orderBy('p.given_names')->limit(501)->get($fields);
            if ($students->count() > 500) {
                throw ValidationException::withMessages(['course' => 'El curso supera el límite de 500 estudiantes.']);
            }
            $logo = app(InstitutionalLogoStorage::class)->latest($school);
            $logoPath = $logo && Storage::disk('local')->exists($logo->storage_path) ? Storage::disk('local')->path($logo->storage_path) : null;
            $pdf = app(CourseListPdf::class)->render($school->name, $course->name, (int) $course->year_number, $students->all(), $logoPath);
            $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null,
                'action' => 'documents.course_list_issued', 'target_type' => 'course', 'target_key' => $data['course_key'],
                'metadata_json' => json_encode(['academic_year_key' => $data['year_key'], 'student_count' => $students->count()], JSON_THROW_ON_ERROR), 'ip_address' => $request->ip(), 'occurred_at' => now()]);
            $courseName = Str::ascii((string) preg_replace('/[°º]/u', '', $course->name));
            $courseName = preg_replace('/[^A-Za-z0-9]/', '', $courseName) ?: 'Curso';

            return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="Lista'.$courseName.'.pdf"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        });
    }

    public function index(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        $data = $request->validate(['course_key' => ['nullable', 'ulid'], 'year_key' => ['nullable', 'ulid']]);

        return $this->run($request, $school, $resolver, function (ConnectionInterface $db, bool $admin, string $today) use ($request, $school, $data): JsonResponse {
            $year = (int) substr($today, 0, 4);
            $years = $admin ? $db->table('gestion_academic_years')->whereIn('year_number', [$year, $year + 1])->orderBy('year_number')->get(['academic_year_key', 'year_number']) : collect();
            $courseFields = ['course_key', 'name'];
            if ($db->getSchemaBuilder()->hasColumn('gestion_courses', 'education_level_code')) {
                $courseFields[] = 'education_level_code';
            }
            $courses = $admin && ! empty($data['year_key']) ? $db->table('gestion_courses')->where('academic_year_key', $data['year_key'])->orderBy('name')->get($courseFields) : collect();
            $students = $db->table('gestion_students as s')->join('gestion_people as person', 'person.person_key', '=', 's.person_key')
                ->join('gestion_enrollments as e', 'e.student_key', '=', 's.student_key')
                ->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'e.academic_year_key')
                ->whereIn('y.year_number', [$year, $year + 1])->whereIn('e.status', ['active', 'enrolled'])->whereNotNull('e.enrolled_on')->where('e.enrolled_on', '<=', $today);
            if ($admin) {
                if (empty($data['course_key']) || empty($data['year_key'])) {
                    $students->whereRaw('1 = 0');
                } else {
                    $students->where('e.academic_year_key', $data['year_key'])->where('e.course_key', $data['course_key']);
                }
            } else {
                $students->whereExists(fn ($q) => $q->selectRaw('1')->from('gestion_student_guardians as g')
                    ->join('gestion_guardian_account_links as a', 'a.guardian_key', '=', 'g.guardian_key')
                    ->whereColumn('g.student_key', 's.student_key')->where('a.platform_user_uuid', $request->user()->uuid)
                    ->where('a.status', 'active')->whereNull('a.revoked_at')->where(fn ($access) => \App\Enrollment\StudentGuardianAccess::excludeBlocked($access, $db, 'g.student_key', 'a.platform_user_uuid'))->where('g.effective_from', '<=', $today)
                    ->where(fn ($q) => $q->whereNull('g.effective_until')->orWhere('g.effective_until', '>=', $today)))
                    ->whereIn('y.status', ['active', 'preparation'])
                    ->when($db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures'), fn ($q) => $q->whereNotExists(fn ($c) => $c->selectRaw('1')->from('gestion_pre_enrollment_annual_closures as closure')
                        ->whereColumn('closure.source_year_key', 'e.academic_year_key')->where('closure.status', 'closed')));
            }
            $fields = ['s.student_key', 'person.given_names', 'person.paternal_surname', 'person.maternal_surname', 'person.document_number'];
            if ($db->getSchemaBuilder()->hasColumn('gestion_people', 'document_type')) {
                $fields[] = 'person.document_type';
            }
            if ($db->getSchemaBuilder()->hasTable('gestion_enrollment_profiles')) {
                $students->leftJoin('gestion_enrollment_profiles as profile', 'profile.enrollment_key', '=', 'e.enrollment_key');
                $fields[] = 'profile.declared_sex';
            }
            $items = $students->orderBy('y.year_number')->orderBy('person.paternal_surname')->limit(1001)->get($fields)->unique('student_key')->values();
            if ($items->count() > 500) {
                throw ValidationException::withMessages(['course' => 'El curso supera el límite de selección.']);
            }
            $items = $items->map(fn ($item) => ['kind' => 'student', 'key' => $item->student_key, 'name' => trim(implode(' ', array_filter([$item->given_names, $item->paternal_surname, $item->maternal_surname]))),
                'given_names' => $item->given_names, 'paternal_surname' => $item->paternal_surname, 'maternal_surname' => $item->maternal_surname,
                'document_number' => $item->document_number, 'document_type' => $item->document_type ?? '', 'declared_sex' => $item->declared_sex ?? '']);
            $pre = $db->table('gestion_pre_enrollments as p')->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'p.academic_year_key')
                ->join('gestion_pre_enrollment_revisions as r', 'r.pre_enrollment_key', '=', 'p.pre_enrollment_key')
                ->join('gestion_pre_enrollment_confirmations as c', function ($join): void {
                    $join->on('c.pre_enrollment_key', '=', 'r.pre_enrollment_key')->on('c.revision_number', '=', 'r.revision_number');
                })->whereIn('y.year_number', [$year, $year + 1])->whereIn('p.status', ['pending', 'in_review'])
                ->whereRaw('r.revision_number = (SELECT MAX(r2.revision_number) FROM gestion_pre_enrollment_revisions r2 WHERE r2.pre_enrollment_key = p.pre_enrollment_key)');
            if ($admin) {
                if (empty($data['course_key']) || empty($data['year_key'])) {
                    $pre->whereRaw('1 = 0');
                } else {
                    $pre->where('p.academic_year_key', $data['year_key'])->where('p.course_key', $data['course_key']);
                }
            } else {
                $pre->whereExists(fn ($q) => $q->selectRaw('1')->from('gestion_pre_guardian_links as l')
                    ->join('gestion_guardian_account_links as a', 'a.guardian_account_link_key', '=', 'l.guardian_account_link_key')
                    ->whereColumn('l.pre_enrollment_key', 'p.pre_enrollment_key')->whereColumn('l.revision_number', 'r.revision_number')
                    ->where('l.status', 'active')->whereNull('l.revoked_at')->where('a.platform_user_uuid', $request->user()->uuid)
                    ->where('a.status', 'active')->whereNull('a.revoked_at')->where(fn ($access) => \App\Enrollment\StudentGuardianAccess::excludeBlocked($access, $db, 'p.student_key', 'a.platform_user_uuid')))
                    ->when($db->getSchemaBuilder()->hasTable('gestion_pre_enrollment_annual_closures'), fn ($q) => $q->whereNotExists(fn ($c) => $c->selectRaw('1')->from('gestion_pre_enrollment_annual_closures as closure')
                        ->where('closure.status', 'closed')->where(fn ($years) => $years->whereColumn('closure.source_year_key', 'p.academic_year_key')->orWhere(fn ($other) => $other->whereColumn('closure.destination_year_key', 'p.academic_year_key')))))
                    ->where(function ($q): void {
                        $q->whereNotExists(function ($w): void {
                            $w->selectRaw('1')->from('gestion_enrollments as w')->whereColumn('w.student_key', 'p.student_key')
                                ->whereColumn('w.academic_year_key', 'p.academic_year_key')->where('w.status', 'withdrawn');
                        })->orWhereExists(function ($a): void {
                            $a->selectRaw('1')->from('gestion_enrollments as a')->whereColumn('a.student_key', 'p.student_key')
                                ->whereColumn('a.academic_year_key', 'p.academic_year_key')->whereIn('a.status', ['active', 'enrolled']);
                        });
                    });
            }
            $preRows = $pre->limit(501)->get(['p.pre_enrollment_key', 'p.student_key', 'r.revision_number', 'r.payload_ciphertext', 'r.payload_sha256', 'r.encryption_key_version']);
            if ($preRows->count() > 500) {
                throw ValidationException::withMessages(['course' => 'El curso supera el límite de selección.']);
            }
            $cipher = new PreEnrollmentCipher(config('pre-enrollment.keys', []));
            foreach ($preRows as $row) {
                if ($row->student_key && $items->contains(fn ($i) => $i['kind'] === 'student' && $i['key'] === $row->student_key)) {
                    continue;
                }
                $payload = $cipher->decrypt($row->payload_ciphertext, $row->payload_sha256, $school->uuid, $row->pre_enrollment_key, (int) $row->revision_number, $row->encryption_key_version);
                $items->push(['kind' => 'pre', 'key' => $row->pre_enrollment_key, 'name' => trim(implode(' ', array_filter([$payload['given_names'] ?? '', $payload['paternal_surname'] ?? '', $payload['maternal_surname'] ?? '']))),
                    'given_names' => $payload['given_names'] ?? '', 'paternal_surname' => $payload['paternal_surname'] ?? '', 'maternal_surname' => $payload['maternal_surname'] ?? '',
                    'document_number' => $payload['document_number'] ?? '', 'document_type' => $payload['document_type'] ?? '', 'declared_sex' => $payload['profile']['declared_sex'] ?? '']);
            }

            return response()->json(['data' => ['admin' => $admin, 'years' => $years, 'courses' => $courses, 'students' => $items->sortBy(fn ($item) => mb_strtolower(trim(($item['paternal_surname'] ?? '').' '.($item['maternal_surname'] ?? '').' '.($item['given_names'] ?? ''))))->values()]])->header('Cache-Control', 'private, no-store');
        });
    }

    public function issue(Request $request, School $school, SchoolDatabaseResolver $resolver): Response
    {
        $data = $request->validate(['kind' => ['required', 'in:student,pre'], 'key' => ['required', 'ulid']]);

        return $this->run($request, $school, $resolver, function (ConnectionInterface $db, bool $admin, string $today) use ($request, $school, $data): Response {
            if (! $admin) {
                $access = app(GuardianCertificateAccess::class);
                $permitted = $data['kind'] === 'student' ? $access->student($db, $request->user()->uuid, $data['key'], $today) : $access->preEnrollment($db, $request->user()->uuid, $data['key']);
                abort_unless($permitted, 404);
            }
            $student = app(RegularStudentCertificateData::class)->prepare($db, $school->uuid, $data['kind'], $data['key'], $today);
            $resources = app(CertificateInstitutionalResources::class)->forSchool($school);
            $pdf = app(RegularStudentCertificatePdf::class)->render($resources['school'], $student, $resources['images']);
            $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid,
                'actor_staff_key' => null, 'action' => 'documents.regular_student_issued', 'target_type' => $data['kind'], 'target_key' => $data['key'],
                'metadata_json' => json_encode(['role_revision' => $resources['role_revision']], JSON_THROW_ON_ERROR), 'ip_address' => $request->ip(), 'occurred_at' => now()]);

            return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="certificado-estudiante-regular.pdf"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        });
    }

    private function run(Request $request, School $school, SchoolDatabaseResolver $resolver, callable $action): Response|JsonResponse
    {
        $roles = DB::table('school_memberships as m')->join('school_membership_roles as r', 'r.membership_id', '=', 'm.id')
            ->where('m.school_id', $school->id)->where('m.user_id', $request->user()->id)->where('m.status', 'active')->pluck('r.role_key')->all();
        $enabled = DB::table('school_modules as i')->join('platform_modules as m', 'm.id', '=', 'i.platform_module_id')
            ->where('i.school_id', $school->id)->where('i.module_key', 'documents')->where('m.module_key', 'documents')
            ->whereIn('m.status', ['available', 'experimental'])->where('i.status', 'enabled')->where('i.is_enabled', true)->exists();
        $admin = in_array('school_admin', $roles, true);
        abort_unless($school->status === 'active' && $enabled && ($admin || in_array('guardian', $roles, true)), 403);
        $connection = null;
        try {
            $connection = $resolver->connectionName($school, 'gestion');
            $db = DB::connection($connection);
            $installation = $db->table('gestion_installations')->where('installation_id', 1)->first(['school_uuid', 'timezone']);
            if (! $installation || ! hash_equals($school->uuid, (string) $installation->school_uuid) || ! in_array($installation->timezone, timezone_identifiers_list(), true)) {
                throw ValidationException::withMessages(['school' => 'No fue posible verificar la identidad y zona horaria del colegio.']);
            }

            $today = now($installation->timezone)->toDateString();
            if (! $admin) {
                abort_unless((new GuardianSchoolEligibility)->allows($db, $request->user()->uuid, $today), 403);
            }

            return $action($db, $admin, $today);
        } catch (ValidationException|HttpException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            abort(503, 'No fue posible preparar el certificado del colegio.');
        } finally {
            if ($connection !== null) {
                $resolver->disconnect($connection);
            }
        }
    }
}
