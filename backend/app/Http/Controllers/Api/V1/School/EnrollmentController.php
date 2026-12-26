<?php

namespace App\Http\Controllers\Api\V1\School;

use App\Enrollment\AdminPreEnrollmentConfirmation;
use App\Enrollment\CourseEnrollmentSummary;
use App\Enrollment\CourseProgression;
use App\Enrollment\EnrollmentFichaPdf;
use App\Enrollment\EnrollmentGuardianAccounts;
use App\Enrollment\FamilyPreEnrollment;
use App\Enrollment\GuardianAccountEditor;
use App\Enrollment\GuardianAccountProvisioner;
use App\Enrollment\GuardianAccountUpdate;
use App\Enrollment\GuardianSchoolEligibility;
use App\Enrollment\HealthRecordCipher;
use App\Enrollment\HealthRecordStore;
use App\Enrollment\PreEnrollmentCipher;
use App\Enrollment\PreEnrollmentContinuation;
use App\Enrollment\PreEnrollmentCourseChange;
use App\Enrollment\PreEnrollmentCourseRoster;
use App\Enrollment\PreEnrollmentGuardianCandidates;
use App\Enrollment\PreEnrollmentGuardianLinks;
use App\Enrollment\PreEnrollmentGuardianResolution;
use App\Enrollment\PreEnrollmentGuardianTransfer;
use App\Enrollment\PreEnrollmentImport;
use App\Enrollment\PreEnrollmentNextYearPreview;
use App\Enrollment\PreEnrollmentNextYearCreate;
use App\Enrollment\PreEnrollmentAnnualReconciliation;
use App\Enrollment\PreEnrollmentSensitiveTransfer;
use App\Enrollment\PreEnrollmentTransfer;
use App\Enrollment\PreEnrollmentTransferPreview;
use App\Enrollment\SigeHistoricalReport;
use App\Http\Controllers\Controller;
use App\InstitutionalLogoStorage;
use App\Models\School;
use App\Rules\ChileanRut;
use App\SchoolDatabaseResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class EnrollmentController extends Controller
{
    private function familyPreEnrollment(School $school): FamilyPreEnrollment
    {
        $this->preEnrollmentService($school);

        return new FamilyPreEnrollment(new PreEnrollmentCipher(config('pre-enrollment.keys', [])), (string) config('pre-enrollment.key_version'));
    }

    public function familyAccess(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $data = $request->validate(['academic_year_key' => ['required', 'ulid']]);
            if (! $db->table('gestion_academic_years')->where('academic_year_key', $data['academic_year_key'])->exists()) {
                throw ValidationException::withMessages(['academic_year_key' => 'El año escolar no existe.']);
            }

            return ['enabled' => $this->familyPreEnrollment($school)->isOpen($db, $data['academic_year_key'])];
        });
    }

    public function setFamilyAccess(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'enabled' => ['required', 'boolean']]);
            $enabled = (bool) $data['enabled'];
            $this->familyPreEnrollment($school)->setOpen($db, $data['academic_year_key'], $enabled, $request->user()->uuid, $request->ip());

            return ['enabled' => $enabled];
        });
    }

    public function familyPending(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, fn (ConnectionInterface $db): array => [
            'records' => $this->familyPreEnrollment($school)->pending($db, $school->uuid, $request->user()->uuid),
            'confirmed_count' => $this->familyPreEnrollment($school)->confirmedCount($db, $request->user()->uuid),
            'confirmed_records' => $this->familyPreEnrollment($school)->confirmedStudents($db, $school->uuid, $request->user()->uuid),
        ], 200, false, true);
    }

    public function familyRecord(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, fn (ConnectionInterface $db): array => $this->familyPreEnrollment($school)->read($db, $school->uuid, $request->user()->uuid, $preEnrollment), 200, false, true);
    }

    public function familyConfirm(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->familyWrite($request, $school, $resolver, $preEnrollment, true);
    }

    public function familyDraft(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->familyWrite($request, $school, $resolver, $preEnrollment, false);
    }

    public function adminPreEnrollmentEditRead(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment): array {
            $this->preEnrollmentService($school);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid']]);

            return $this->familyPreEnrollment($school)->read($db, $school->uuid, $request->user()->uuid, $preEnrollment, $data['academic_year_key']);
        });
    }

    public function adminPreEnrollmentEditSave(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->familyWrite($request, $school, $resolver, $preEnrollment, false, true);
    }

    public function adminPreEnrollmentSensitiveSave(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment, string $section): JsonResponse
    {
        if ($section === 'health') {
            $this->authorizeHealth($request, $school);
        } elseif ($section === 'declarations') {
            $this->authorizeDeclarations($request, $school);
        } else {
            abort(404);
        }

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment, $section): array {
            $this->preEnrollmentService($school);
            $data = $request->validate($this->familySensitiveRules($section) + ['academic_year_key' => ['required', 'ulid']]);

            return ['revision_number' => $this->familyPreEnrollment($school)->saveSensitive($db, $school->uuid, $request->user()->uuid, $preEnrollment, (int) $data['revision_number'], $section, $data['data'], $request->ip(), $data['academic_year_key'])];
        });
    }

    public function preEnrollmentRecord(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment): array {
            $this->preEnrollmentService($school);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid']]);
            $pre = $db->table('gestion_pre_enrollments')->where('pre_enrollment_key', $preEnrollment)->where('academic_year_key', $data['academic_year_key'])->first();
            if (! $pre) {
                abort(404, 'La ficha no está disponible.');
            }
            $revision = $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $preEnrollment)->orderByDesc('revision_number')->first();
            if (! $revision) {
                abort(404, 'La ficha no está disponible.');
            }
            $record = (new PreEnrollmentCipher(config('pre-enrollment.keys', [])))->decrypt($revision->payload_ciphertext, $revision->payload_sha256, $school->uuid, $preEnrollment, (int) $revision->revision_number, $revision->encryption_key_version);
            unset($record['_sensitive_health'], $record['_sensitive_declarations']);
            unset($record['existing_student_key'], $record['existing_student_review']);
            foreach ($record['guardians'] ?? [] as $i => $guardian) {
                if (is_array($guardian)) {
                    unset($record['guardians'][$i]['existing_person_key'], $record['guardians'][$i]['existing_person_review']);
                }
            }
            $confirmation = $db->table('gestion_pre_enrollment_confirmations')->where('pre_enrollment_key', $preEnrollment)->where('revision_number', $revision->revision_number)->first(['confirmed_by_platform_user_uuid', 'confirmed_at']);
            $record['profile'] = array_replace(is_array($record['profile'] ?? null) ? $record['profile'] : [], ['is_new_student' => false]);
            if ($confirmation) {
                $timezone = $db->table('gestion_installations')->where('installation_id', 1)->value('timezone') ?: 'America/Santiago';
                if (! in_array($timezone, timezone_identifiers_list(), true)) {
                    throw ValidationException::withMessages(['school' => 'La zona horaria del colegio no es válida.']);
                }
                $firstConfirmedAt = $db->table('gestion_pre_enrollment_confirmations')->where('pre_enrollment_key', $preEnrollment)->where('revision_number', '<=', $revision->revision_number)->orderBy('revision_number')->value('confirmed_at');
                $record['enrolled_on'] = Carbon::parse($firstConfirmedAt, 'UTC')->setTimezone($timezone)->toDateString();
            } else {
                $record['enrolled_on'] = null;
            }

            return ['record' => $record, 'revision_number' => (int) $revision->revision_number, 'status' => $pre->status, 'confirmation' => $confirmation];
        });
    }

    public function familySensitiveRead(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment, string $section): JsonResponse
    {
        $this->authorizeFamilySensitive($school, $section);

        return $this->operate($request, $school, $resolver, fn (ConnectionInterface $db): array => $this->familyPreEnrollment($school)->readSensitive($db, $school->uuid, $request->user()->uuid, $preEnrollment, $section, $request->ip()), 200, false, true);
    }

    public function familySensitiveSave(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment, string $section): JsonResponse
    {
        $this->authorizeFamilySensitive($school, $section);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment, $section): array {
            $data = $request->validate($this->familySensitiveRules($section));
            $revision = $this->familyPreEnrollment($school)->saveSensitive($db, $school->uuid, $request->user()->uuid, $preEnrollment, (int) $data['revision_number'], $section, $data['data'], $request->ip());

            return ['revision_number' => $revision];
        }, 200, false, true);
    }

    public function preEnrollmentSensitiveRead(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment, string $section): JsonResponse
    {
        if ($section === 'health') {
            $this->authorizeHealth($request, $school);
        } elseif ($section === 'declarations') {
            $this->authorizeDeclarations($request, $school);
        } else {
            abort(404);
        }

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment, $section): array {
            $data = $request->validate(['academic_year_key' => ['required', 'ulid']]);

            return $this->familyPreEnrollment($school)->readSensitive($db, $school->uuid, $request->user()->uuid, $preEnrollment, $section, $request->ip(), $data['academic_year_key']);
        });
    }

    private function authorizeFamilySensitive(School $school, string $section): void
    {
        if (! in_array($section, ['health', 'declarations'], true)) {
            abort(404);
        }
        $schoolKey = $section === 'health' ? 'enabled_schools' : 'declarations_enabled_schools';
        abort_unless(in_array($school->uuid, config('enrollment-health.'.$schoolKey, []), true), 403);
    }

    private function familySensitiveRules(string $section): array
    {
        $rules = ['revision_number' => ['required', 'integer', 'min:1']];
        if ($section === 'health') {
            $rules['data'] = ['required', 'array:allergies,allergies_status,treatments,treatments_status,medications,medications_status,physical_activity,physical_activity_status,health_insurance,insurer,health_center,food_adjustments,medication_instructions,emergency_instructions'];
            foreach (['allergies', 'treatments', 'medications', 'physical_activity', 'food_adjustments', 'medication_instructions', 'emergency_instructions'] as $field) {
                $rules['data.'.$field] = ['nullable', 'string', 'max:1000'];
            }
            foreach (['allergies_status', 'treatments_status', 'medications_status', 'physical_activity_status'] as $field) {
                $rules['data.'.$field] = ['nullable', 'in:yes,no'];
            }
            $rules['data.health_insurance'] = ['nullable', 'string', 'max:100'];
            foreach (['insurer', 'health_center'] as $field) {
                $rules['data.'.$field] = ['nullable', 'string', 'max:160'];
            }
        } else {
            $rules['data'] = ['required', 'array:image_permission,support_network_data_permission,religion_option,documentation_acknowledged,judicial_restrictions,judicial_restrictions_status,pei_acknowledged,rules_acknowledged,latitude,longitude'];
            foreach (['image_permission', 'support_network_data_permission', 'documentation_acknowledged', 'judicial_restrictions_status', 'pei_acknowledged', 'rules_acknowledged'] as $field) {
                $rules['data.'.$field] = ['nullable', 'in:yes,no'];
            }
            $rules['data.religion_option'] = ['nullable', 'in:classes,exemption'];
            $rules['data.judicial_restrictions'] = ['nullable', 'string', 'max:1000'];
            $rules['data.latitude'] = ['nullable', 'required_with:data.longitude', 'numeric', 'between:-90,90'];
            $rules['data.longitude'] = ['nullable', 'required_with:data.latitude', 'numeric', 'between:-180,180'];
        }

        return $rules;
    }

    private function familyWrite(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment, bool $confirm, bool $admin = false): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment, $confirm, $admin): array {
            if ($admin) {
                $this->preEnrollmentService($school);
            }
            $data = $request->validate([
                'revision_number' => ['required', 'integer', 'min:1'],
                'academic_year_key' => [$admin ? 'required' : 'sometimes', 'ulid'],
                'changes' => ['present', 'array:given_names,first_given_name,other_given_names,paternal_surname,maternal_surname,document_type,document_number,birth_date,email,phone,address_line,commune_code,region_code,country_code,profile,guardian_contact,other_contacts'],
                'changes.given_names' => ['sometimes', 'required', 'string', 'max:160', 'regex:/\\S/u'],
                'changes.first_given_name' => ['sometimes', 'nullable', 'string', 'max:100'],
                'changes.other_given_names' => ['sometimes', 'nullable', 'string', 'max:160'],
                'changes.paternal_surname' => ['sometimes', 'nullable', 'string', 'max:100'],
                'changes.maternal_surname' => ['sometimes', 'nullable', 'string', 'max:100'],
                'changes.document_type' => ['sometimes', 'nullable', 'in:rut,ipe,passport,other'],
                'changes.document_number' => ['sometimes', 'nullable', 'string', 'max:30'],
                'changes.birth_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
                'changes.email' => ['sometimes', 'nullable', 'email:rfc', 'max:255'],
                'changes.phone' => ['sometimes', 'nullable', 'string', 'max:40'],
                'changes.address_line' => ['sometimes', 'nullable', 'string', 'max:255'],
                'changes.commune_code' => ['sometimes', 'nullable', 'string', 'max:30'],
                'changes.region_code' => ['sometimes', 'nullable', 'string', 'max:30'],
                'changes.country_code' => ['sometimes', 'nullable', 'string', 'max:3'],
                'changes.profile' => ['sometimes', 'array:declared_sex,declared_nationality,declared_commune,previous_school,lives_with,sibling_count,siblings_courses,siblings_course_keys,is_new_student'],
                'changes.profile.declared_sex' => ['sometimes', 'nullable', 'in:F,M,X'],
                'changes.profile.declared_nationality' => ['sometimes', 'nullable', 'string', 'max:100'],
                'changes.profile.declared_commune' => ['sometimes', 'nullable', 'string', 'max:100'],
                'changes.profile.previous_school' => ['sometimes', 'nullable', 'string', 'max:160'],
                'changes.profile.lives_with' => ['sometimes', 'nullable', 'string', 'max:160'],
                'changes.profile.sibling_count' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:5'],
                'changes.profile.siblings_courses' => ['sometimes', 'nullable', 'string', 'max:160'],
                'changes.profile.siblings_course_keys' => ['sometimes', 'nullable', 'array', 'list', 'max:5'],
                'changes.profile.siblings_course_keys.*' => ['required', 'ulid', 'distinct'],
                'changes.profile.is_new_student' => ['sometimes', 'nullable', 'boolean'],
                'changes.guardian_contact' => ['sometimes', $admin ? 'array:given_names,document_number,email,phone,relationship_label,profile' : 'array:given_names,email,phone,relationship_label,profile'],
                'changes.guardian_contact.document_number' => [$admin ? 'sometimes' : 'prohibited', 'nullable', 'string', 'max:30', new ChileanRut],
                'changes.guardian_contact.given_names' => ['sometimes', 'required', 'string', 'max:160', 'regex:/\\S/u'],
                'changes.guardian_contact.phone' => ['sometimes', 'nullable', 'string', 'max:40'],
                'changes.guardian_contact.email' => ['sometimes', 'nullable', 'email:rfc', 'max:255'],
                'changes.guardian_contact.relationship_label' => ['sometimes', 'nullable', 'string', 'max:80'],
                'changes.guardian_contact.profile' => ['sometimes', 'array:declared_nationality,address_line,education_level,occupation,work_schedule'],
                'changes.guardian_contact.profile.*' => ['nullable', 'string', 'max:255'],
                'changes.other_contacts' => ['sometimes', 'array', 'max:2', 'list'],
                'changes.other_contacts.*' => ['required', 'array:given_names,document_number,email,phone,relationship_label,is_alternate_contact,is_emergency_contact,profile'],
                'changes.other_contacts.*.given_names' => ['nullable', 'string', 'max:160'],
                'changes.other_contacts.*.document_number' => ['nullable', 'string', 'max:30', new ChileanRut],
                'changes.other_contacts.*.phone' => ['nullable', 'string', 'max:40'],
                'changes.other_contacts.*.email' => ['nullable', 'email:rfc', 'max:255'],
                'changes.other_contacts.*.relationship_label' => ['nullable', 'string', 'max:80'],
                'changes.other_contacts.*.is_alternate_contact' => ['required', 'boolean'],
                'changes.other_contacts.*.is_emergency_contact' => ['required', 'boolean'],
                'changes.other_contacts.*.profile' => ['sometimes', 'array:declared_nationality,address_line,education_level,occupation,work_schedule'],
                'changes.other_contacts.*.profile.*' => ['nullable', 'string', 'max:255'],
            ]);
            $family = $this->familyPreEnrollment($school);
            if ($confirm) {
                $family->confirm($db, $school->uuid, $request->user()->uuid, $preEnrollment, (int) $data['revision_number'], $data['changes'], $request->ip());

                return ['confirmed' => true];
            }

            return ['revision_number' => $admin
                ? $family->saveAdminDraft($db, $school->uuid, $request->user()->uuid, $preEnrollment, $data['academic_year_key'], (int) $data['revision_number'], $data['changes'], $request->ip())
                : $family->saveDraft($db, $school->uuid, $request->user()->uuid, $preEnrollment, (int) $data['revision_number'], $data['changes'], $request->ip())];
        }, 200, false, ! $admin);
    }

    public function preEnrollmentGuardianAccount(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment): array {
            $this->preEnrollmentService($school);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'revision_number' => ['required', 'integer', 'min:1']]);
            $links = new PreEnrollmentGuardianLinks(new PreEnrollmentCipher(config('pre-enrollment.keys', [])));
            $uuid = $links->verifiedAccount($db, $school->uuid, $data['academic_year_key'], $preEnrollment, (int) $data['revision_number'], true);
            if ($uuid === null) {
                return ['account' => null];
            }
            $account = DB::table('users as u')->join('school_memberships as m', 'm.user_id', '=', 'u.id')
                ->join('school_membership_roles as r', 'r.membership_id', '=', 'm.id')
                ->where('u.uuid', $uuid)->where('m.school_id', $school->id)->where('r.role_key', 'guardian')
                ->first(['u.uuid', 'u.username', 'u.status as account_status', 'm.status as membership_status']);
            if (! $account) {
                throw ValidationException::withMessages(['account' => 'La cuenta no está disponible en este colegio.']);
            }

            return ['account' => $account];
        });
    }

    public function createPreEnrollmentGuardianAccount(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment): array {
            $this->preEnrollmentService($school);
            $data = $request->validate([
                'academic_year_key' => ['required', 'ulid'],
                'revision_number' => ['required', 'integer', 'min:1'],
                'username' => ['required', 'string', 'max:80', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9._-]*\z/'],
                'password' => ['required', 'string', 'max:255', 'confirmed'],
                'guardian_name' => ['nullable', 'string', 'max:150'],
            ]);

            return (new GuardianAccountProvisioner(new PreEnrollmentCipher(config('pre-enrollment.keys', []))))->create(
                $db, $school->id, $school->uuid, $data['academic_year_key'], $preEnrollment, (int) $data['revision_number'],
                $data['username'], $data['password'], $request->user()->id, $request->user()->uuid, $request->ip(), $data['guardian_name'] ?? null
            );
        }, 201);
    }

    public function updatePreEnrollmentGuardianAccount(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment): array {
            $this->preEnrollmentService($school);
            $data = $request->validate([
                'academic_year_key' => ['required', 'ulid'],
                'revision_number' => ['required', 'integer', 'min:1'],
                'username' => ['sometimes', 'required', 'string', 'max:80', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9._-]*\z/'],
                'password' => ['sometimes', 'required', 'string', 'max:255', 'confirmed'],
            ]);
            if (! array_key_exists('username', $data) && ! array_key_exists('password', $data)) {
                throw ValidationException::withMessages(['account' => 'Indica un nombre de usuario o contraseña para actualizar.']);
            }
            $links = new PreEnrollmentGuardianLinks(new PreEnrollmentCipher(config('pre-enrollment.keys', [])));
            (new GuardianAccountUpdate($links, app(GuardianAccountEditor::class)))->update(
                $db, $school->id, $school->uuid, $data['academic_year_key'], $preEnrollment,
                (int) $data['revision_number'], $request->user()->id, $data, $request->ip()
            );

            return ['updated' => true];
        });
    }

    public function linkVerifiedPreEnrollmentGuardian(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment): array {
            $this->preEnrollmentService($school);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'revision_number' => ['required', 'integer', 'min:1']]);
            $links = new PreEnrollmentGuardianLinks(new PreEnrollmentCipher(config('pre-enrollment.keys', [])));
            $accountUuid = $links->verifiedAccount($db, $school->uuid, $data['academic_year_key'], $preEnrollment, (int) $data['revision_number']);
            $active = DB::table('school_memberships as m')->join('school_membership_roles as r', 'r.membership_id', '=', 'm.id')
                ->join('users as u', 'u.id', '=', 'm.user_id')->where('m.school_id', $school->id)->where('m.status', 'active')
                ->where('r.role_key', 'guardian')->where('u.uuid', $accountUuid)->where('u.status', 'active')->exists();
            if (! $active) {
                throw ValidationException::withMessages(['account' => 'La cuenta no tiene un perfil de apoderado activo en este colegio.']);
            }
            $links->link($db, $school->uuid, $data['academic_year_key'], $preEnrollment, (int) $data['revision_number'], $accountUuid, $request->user()->uuid, $request->ip());

            return ['linked' => true];
        });
    }

    public function linkPreEnrollmentGuardian(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment): array {
            $this->preEnrollmentService($school);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'revision_number' => ['required', 'integer', 'min:1'], 'account_uuid' => ['required', 'uuid']]);
            $active = DB::table('school_memberships as m')->join('school_membership_roles as r', 'r.membership_id', '=', 'm.id')
                ->join('users as u', 'u.id', '=', 'm.user_id')->where('m.school_id', $school->id)->where('m.status', 'active')
                ->where('r.role_key', 'guardian')->where('u.uuid', $data['account_uuid'])->where('u.status', 'active')->exists();
            if (! $active) {
                throw ValidationException::withMessages(['account_uuid' => 'La cuenta no tiene un perfil de apoderado activo en este colegio.']);
            }
            (new PreEnrollmentGuardianLinks(new PreEnrollmentCipher(config('pre-enrollment.keys', []))))->link($db, $school->uuid, $data['academic_year_key'], $preEnrollment, (int) $data['revision_number'], $data['account_uuid'], $request->user()->uuid, $request->ip());

            return ['linked' => true];
        });
    }

    public function unlinkPreEnrollmentGuardian(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment, string $link): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment, $link): array {
            $this->preEnrollmentService($school);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid']]);
            (new PreEnrollmentGuardianLinks(new PreEnrollmentCipher(config('pre-enrollment.keys', []))))->unlink($db, $data['academic_year_key'], $preEnrollment, $link, $request->user()->uuid, $request->ip());

            return ['unlinked' => true];
        });
    }

    public function reviewPreEnrollmentGuardian(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment): array {
            $this->preEnrollmentService($school);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'revision_number' => ['required', 'integer', 'min:1'], 'document_number' => ['required', 'string', 'max:30', 'regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut]]);
            (new PreEnrollmentGuardianCandidates(new PreEnrollmentCipher(config('pre-enrollment.keys', []))))->review($db, $school->uuid, $data['academic_year_key'], $preEnrollment, (int) $data['revision_number'], $data['document_number'], $request->user()->uuid, $request->ip());

            return ['reviewed' => true];
        });
    }

    public function preEnrollmentGuardianCandidates(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $this->preEnrollmentService($school);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid']]);

            return (new PreEnrollmentGuardianCandidates(new PreEnrollmentCipher(config('pre-enrollment.keys', []))))->read($db, $school->uuid, $data['academic_year_key']);
        });
    }

    public function preEnrollmentNextYearPreview(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $this->preEnrollmentService($school);
            $data = $request->validate([
                'source_year_key' => ['required', 'ulid'],
                'destination_year_key' => ['required', 'ulid'],
                'source_course_key' => ['nullable', 'ulid'],
            ]);

            return (new PreEnrollmentNextYearPreview)->assess($db, $data['source_year_key'], $data['destination_year_key'], $data['source_course_key'] ?? null);
        });
    }

    public function preEnrollmentNextYearCreate(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        $allowHealth = in_array($school->uuid, config('enrollment-health.enabled_schools', []), true);
        $allowDeclarations = in_array($school->uuid, config('enrollment-health.declarations_enabled_schools', []), true);
        if ($allowHealth) $this->authorizeHealth($request, $school);
        if ($allowDeclarations) $this->authorizeDeclarations($request, $school);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $allowHealth, $allowDeclarations): array {
            $this->preEnrollmentService($school);
            $data = $request->validate([
                'source_year_key' => ['required', 'ulid'], 'destination_year_key' => ['required', 'ulid'],
                'students' => ['required', 'array', 'min:1', 'max:250'],
                'students.*' => ['required', 'array:student_key,source_course_key,course_key'],
                'students.*.student_key' => ['required', 'ulid', 'distinct'], 'students.*.source_course_key' => ['required', 'ulid'],
                'students.*.course_key' => ['required', 'ulid'],
            ]);
            if (! array_is_list($data['students'])) {
                throw ValidationException::withMessages(['students' => 'La selección debe ser una lista.']);
            }

            return (new PreEnrollmentNextYearCreate(new PreEnrollmentCipher(config('pre-enrollment.keys', [])), new HealthRecordCipher(config('enrollment-health.keys', []))))
                ->create($db, $school->id, $school->uuid, $data['source_year_key'], $data['destination_year_key'], $data['students'], $request->user()->uuid, $this->schoolToday($db), $request->ip(), $allowHealth, $allowDeclarations);
        }, 201);
    }

    public function preEnrollmentAnnualReconciliation(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $this->preEnrollmentService($school);
            $data = $request->validate(['source_year_key' => ['required', 'ulid'], 'destination_year_key' => ['required', 'ulid']]);

            return (new PreEnrollmentAnnualReconciliation)->preview($db, $school->id, $school->uuid, $data['source_year_key'], $data['destination_year_key'], $this->schoolToday($db));
        });
    }

    public function closePreEnrollmentYear(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $this->preEnrollmentService($school);
            $data = $request->validate(['source_year_key' => ['required', 'ulid'], 'destination_year_key' => ['required', 'ulid'], 'fingerprint' => ['required', 'regex:/\A[0-9a-f]{64}\z/']]);

            return DB::transaction(fn () => (new PreEnrollmentAnnualReconciliation)->close($db, $school->id, $school->uuid, $data['source_year_key'], $data['destination_year_key'], $this->schoolToday($db), $data['fingerprint'], $request->user()->uuid, $request->ip()));
        });
    }

    public function reopenPreEnrollmentYear(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $this->preEnrollmentService($school);
            $data = $request->validate(['source_year_key' => ['required', 'ulid'], 'destination_year_key' => ['required', 'ulid']]);

            return (new PreEnrollmentAnnualReconciliation)->reopen($db, $school->uuid, $data['source_year_key'], $data['destination_year_key'], $request->user()->uuid, $request->ip());
        });
    }

    public function enrolledGuardianCandidates(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $data = $request->validate(['academic_year_key' => ['required', 'ulid']]);

            return ['students' => (new EnrollmentGuardianAccounts)->candidates($db, $data['academic_year_key'], $this->schoolToday($db)),
                'pre_enrollment_enabled' => in_array($school->uuid, config('pre-enrollment.enabled_schools', []), true)];
        });
    }

    public function enrolledGuardianAccount(Request $request, School $school, SchoolDatabaseResolver $resolver, string $enrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $enrollment): array {
            $data = $request->validate(['academic_year_key' => ['required', 'ulid']]);
            $service = new EnrollmentGuardianAccounts;
            $guardian = $service->primary($db, $data['academic_year_key'], $enrollment, $this->schoolToday($db));
            $link = $service->verifiedAccount($db, $guardian->guardian_key);
            if (! $link) {
                return ['account' => null];
            }
            $account = DB::table('users as u')->join('school_memberships as m', 'm.user_id', '=', 'u.id')
                ->join('school_membership_roles as r', 'r.membership_id', '=', 'm.id')
                ->where('u.uuid', $link->platform_user_uuid)->where('m.school_id', $school->id)->where('r.role_key', 'guardian')
                ->first(['u.uuid', 'u.username', 'u.status as account_status', 'm.status as membership_status']);
            if (! $account) {
                throw ValidationException::withMessages(['account' => 'La cuenta vinculada requiere conciliación en este colegio.']);
            }

            return ['account' => $account];
        });
    }

    public function changeEnrolledGuardianAccess(Request $request, School $school, SchoolDatabaseResolver $resolver, string $enrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $enrollment): array {
            abort_unless(Str::isUlid($enrollment), 404);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'account_uuid' => ['required', 'uuid'], 'allow' => ['required', 'boolean']]);
            (new \App\Enrollment\StudentGuardianAccess)->change($db, $school->id, $data['academic_year_key'], $enrollment,
                $this->schoolToday($db), $data['account_uuid'], $data['allow'], $request->user()->uuid, $request->ip());

            return ['updated' => true];
        });
    }

    public function saveEnrolledGuardianAccount(Request $request, School $school, SchoolDatabaseResolver $resolver, string $enrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $enrollment): array {
            $data = $request->validate([
                'academic_year_key' => ['required', 'ulid'],
                'username' => [$request->isMethod('post') ? 'required' : 'sometimes', 'required', 'string', 'max:80', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9._-]*\z/'],
                'password' => [$request->isMethod('post') ? 'required' : 'sometimes', 'required', 'string', 'max:255', 'confirmed'],
            ]);
            if ($request->isMethod('post')) {
                return (new GuardianAccountProvisioner(new PreEnrollmentCipher(config('pre-enrollment.keys', []))))->createForEnrollment(
                    $db, $school->id, $data['academic_year_key'], $enrollment, $this->schoolToday($db), $data['username'], $data['password'], $request->user()->id, $request->user()->uuid, $request->ip()
                );
            }
            if (! isset($data['username']) && ! isset($data['password'])) {
                throw ValidationException::withMessages(['account' => 'Indica un nombre de usuario o contraseña para actualizar.']);
            }
            $db->transaction(function () use ($db, $school, $request, $enrollment, $data): void {
                $service = new EnrollmentGuardianAccounts;
                $guardian = $service->primary($db, $data['academic_year_key'], $enrollment, $this->schoolToday($db), true);
                $link = $service->verifiedAccount($db, $guardian->guardian_key, true);
                if (! $link) {
                    throw ValidationException::withMessages(['account' => 'No hay una cuenta verificada para este apoderado.']);
                }
                if (isset($data['password'])) {
                    GuardianAccountProvisioner::validatePassword((string) ($guardian->document_number ?? ''), $data['password']);
                }
                app(GuardianAccountEditor::class)->update($school->id, $link->platform_user_uuid, $request->user()->id, $data, $request->ip());
            });

            return ['updated' => true];
        });
    }

    public function preEnrollmentCourseRoster(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $this->preEnrollmentService($school);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'course_key' => ['required', 'ulid'], 'page' => ['sometimes', 'integer', 'min:1'], 'not_continuing' => ['sometimes', 'boolean']]);

            return (new PreEnrollmentCourseRoster(new PreEnrollmentCipher(config('pre-enrollment.keys', []))))->read($db, $school->uuid, $data['academic_year_key'], $data['course_key'], (int) ($data['page'] ?? 1), (bool) ($data['not_continuing'] ?? false));
        });
    }

    public function confirmPreEnrollmentAsAdmin(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment): array {
            abort_unless(Str::isUlid($preEnrollment), 404);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'course_key' => ['required', 'ulid'], 'revision_number' => ['required', 'integer', 'min:1']]);
            $this->preEnrollmentService($school);

            return app(AdminPreEnrollmentConfirmation::class)->confirm($db, $preEnrollment, $data['academic_year_key'], $data['course_key'], (int) $data['revision_number'], $request->user()->uuid, $request->ip());
        });
    }

    public function setPreEnrollmentContinuation(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment): array {
            abort_unless(Str::isUlid($preEnrollment), 404);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'course_key' => ['required', 'ulid'], 'revision_number' => ['required', 'integer', 'min:1'], 'continues' => ['required', 'boolean']]);
            $this->preEnrollmentService($school);

            return app(PreEnrollmentContinuation::class)->change($db, $preEnrollment, $data['academic_year_key'], $data['course_key'], (int) $data['revision_number'], (bool) $data['continues'], $request->user()->uuid, $request->ip());
        });
    }

    public function changePreEnrollmentCourse(Request $request, School $school, SchoolDatabaseResolver $resolver, string $preEnrollment): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $preEnrollment): array {
            abort_unless(Str::isUlid($preEnrollment), 404);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'source_course_key' => ['required', 'ulid'], 'course_key' => ['required', 'ulid'], 'revision_number' => ['required', 'integer', 'min:1']]);
            $this->preEnrollmentService($school);

            return app(PreEnrollmentCourseChange::class)->change($db, $preEnrollment, $data['academic_year_key'], $data['source_course_key'], $data['course_key'], (int) $data['revision_number'], $request->user()->uuid, $request->ip());
        });
    }

    public function preEnrollmentTransferPreview(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'course_key' => ['nullable', 'ulid']]);
            $this->preEnrollmentService($school);
            $preview = (new PreEnrollmentTransferPreview(new PreEnrollmentCipher(config('pre-enrollment.keys', []))))->assess($db, $school->uuid, $data['academic_year_key'], $data['course_key'] ?? null);

            return [...$preview, 'fingerprint' => PreEnrollmentTransferPreview::fingerprint($preview)];
        });
    }

    public function preEnrollmentTransferCommit(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'course_key' => ['nullable', 'ulid'], 'fingerprint' => ['required', 'regex:/\A[0-9a-f]{64}\z/']]);
            $this->preEnrollmentService($school);
            $allowHealth = in_array($school->uuid, config('enrollment-health.enabled_schools', []), true);
            $allowDeclarations = in_array($school->uuid, config('enrollment-health.declarations_enabled_schools', []), true);
            if ($allowHealth) {
                $this->authorizeHealth($request, $school);
            }
            if ($allowDeclarations) {
                $this->authorizeDeclarations($request, $school);
            }
            $transfer = new PreEnrollmentTransfer(new PreEnrollmentCipher(config('pre-enrollment.keys', [])),
                new PreEnrollmentGuardianTransfer(new PreEnrollmentGuardianResolution),
                new PreEnrollmentSensitiveTransfer(new HealthRecordCipher(config('enrollment-health.keys', [])), (string) config('enrollment-health.key_version', '')));

            return $transfer->commit($db, $school->uuid, $request->user()->uuid, $data['academic_year_key'], $data['course_key'] ?? null, $this->schoolToday($db), $request->ip(), $allowHealth, $allowDeclarations, $data['fingerprint']);
        });
    }

    public function preEnrollmentDashboard(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $this->preEnrollmentService($school);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid']]);
            $year = $db->table('gestion_academic_years')->where('academic_year_key', $data['academic_year_key'])->first(['academic_year_key', 'year_number']);
            if (! $year) {
                throw ValidationException::withMessages(['academic_year_key' => 'Selecciona un año escolar del colegio.']);
            }
            $counts = $db->table('gestion_pre_enrollments as p')->leftJoin('gestion_courses as c', 'c.course_key', '=', 'p.course_key')
                ->where('p.academic_year_key', $year->academic_year_key)->where('p.status', '!=', 'formalized')->whereNull('p.formalized_enrollment_key')->select(['p.course_key', 'c.name', 'p.status'])
                ->selectRaw('COUNT(*) as total')->groupBy('p.course_key', 'c.name', 'p.status')->orderBy('c.name')->get();
            $confirmed = $db->table('gestion_pre_enrollments as p')->join('gestion_pre_enrollment_confirmations as c', 'c.pre_enrollment_key', '=', 'p.pre_enrollment_key')
                ->where('p.academic_year_key', $year->academic_year_key)
                ->where('p.status', '!=', 'not_continuing')
                ->where('p.status', '!=', 'formalized')->whereNull('p.formalized_enrollment_key')
                ->whereRaw('c.revision_number = (SELECT MAX(r.revision_number) FROM gestion_pre_enrollment_revisions r WHERE r.pre_enrollment_key = p.pre_enrollment_key)')
                ->select('p.course_key', 'p.status')->selectRaw('COUNT(*) as total')->groupBy('p.course_key', 'p.status')->get();

            $sexCounts = ['male' => 0, 'female' => 0, 'other' => 0];
            $cipher = new PreEnrollmentCipher(config('pre-enrollment.keys', []));
            $revisions = $db->table('gestion_pre_enrollments as p')->join('gestion_pre_enrollment_revisions as r', 'r.pre_enrollment_key', '=', 'p.pre_enrollment_key')
                ->where('p.academic_year_key', $year->academic_year_key)
                ->where('p.status', '!=', 'not_continuing')
                ->where('p.status', '!=', 'formalized')->whereNull('p.formalized_enrollment_key')
                ->whereRaw('r.revision_number = (SELECT MAX(r2.revision_number) FROM gestion_pre_enrollment_revisions r2 WHERE r2.pre_enrollment_key = p.pre_enrollment_key)')
                ->cursor(['p.pre_enrollment_key', 'r.revision_number', 'r.payload_ciphertext', 'r.payload_sha256', 'r.encryption_key_version']);
            foreach ($revisions as $revision) {
                $payload = $cipher->decrypt($revision->payload_ciphertext, $revision->payload_sha256, $school->uuid, $revision->pre_enrollment_key, (int) $revision->revision_number, $revision->encryption_key_version);
                $sex = strtoupper(trim((string) data_get($payload, 'profile.declared_sex', '')));
                $sexCounts[match ($sex) {
                    'M' => 'male', 'F' => 'female', default => 'other'
                }]++;
            }

            return ['year' => $year, 'counts' => $counts, 'confirmed' => $confirmed, 'sex_counts' => $sexCounts];
        });
    }

    public function preEnrollmentPreview(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            return $this->preEnrollmentService($school)->assess($db, $this->validatePreEnrollmentImport($request), $school->uuid);
        });
    }

    public function preEnrollmentImport(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            return $this->preEnrollmentService($school)->import($db, $this->validatePreEnrollmentImport($request), $school->uuid, $request->user()->uuid, $request->ip());
        }, 201);
    }

    public function preEnrollmentCourseCandidates(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $this->preEnrollmentService($school);
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'source_level' => ['required', 'string', 'max:30'], 'source_grade' => ['required', 'string', 'max:30']]);
            $year = $db->table('gestion_academic_years')->where('academic_year_key', $data['academic_year_key'])->whereIn('status', ['preparation', 'active'])->first();
            if (! $year) {
                throw ValidationException::withMessages(['academic_year_key' => 'Selecciona un año escolar disponible.']);
            }
            $courses = $db->table('gestion_courses')->where('academic_year_key', $year->academic_year_key)->where('status', 'active')->orderBy('name')->get(['course_key', 'name', 'status', 'education_level_code', 'grade_code']);
            $progression = new CourseProgression;

            return ['proposed_level' => $progression->nextLevel($data['source_level'], $data['source_grade']), 'courses' => $progression->candidates($data['source_level'], $data['source_grade'], $courses), 'requires_confirmation' => true];
        });
    }

    private function preEnrollmentService(School $school): PreEnrollmentImport
    {
        abort_unless(in_array($school->uuid, config('pre-enrollment.enabled_schools', []), true), 403);
        $version = (string) config('pre-enrollment.key_version', '');
        $cipher = new PreEnrollmentCipher(config('pre-enrollment.keys', []));
        // Fail closed even for preview when no usable key is configured.
        $cipher->encrypt([], $school->uuid, 'configuration-check', 1, $version);

        return new PreEnrollmentImport($cipher, $version);
    }

    private function validatePreEnrollmentImport(Request $request): array
    {
        $data = $request->validate([
            'academic_year_key' => ['required', 'ulid'],
            'source_system' => ['required', 'string', 'max:40', 'regex:/\A[a-z0-9][a-z0-9_-]*\z/'],
            'source_course_label' => ['nullable', 'string', 'max:120'],
            'rows' => ['required', 'array', 'min:1', 'max:250'],
            'rows.*' => ['required', 'array:source_id,given_names,paternal_surname,maternal_surname,document_type,document_number,birth_date,address_line,commune_code,region_code,country_code,course_key,enrolled_on,started_on,source_status,guardians,profile,existing_student_key,existing_student_review'],
        ]);
        if (! array_is_list($data['rows'])) {
            throw ValidationException::withMessages(['rows' => 'Las filas deben enviarse como una lista.']);
        }

        return $data;
    }

    public function index(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db): array {
            $years = $db->table('gestion_academic_years')->orderByDesc('year_number')
                ->get(['academic_year_key', 'year_number', 'starts_on', 'ends_on', 'status']);
            $courses = $db->table('gestion_courses')->orderBy('name')
                ->get(['course_key', 'academic_year_key', 'name', 'capacity', 'status', 'education_level_code']);

            // Cada fila representa un año y curso con matrícula registrada.
            // No se crean filas artificiales para años sin información.
            $retired = "status = 'withdrawn' AND NOT EXISTS (SELECT 1 FROM gestion_enrollments AS active_enrollment WHERE active_enrollment.academic_year_key = enrollment.academic_year_key AND active_enrollment.student_key = enrollment.student_key AND active_enrollment.status IN ('active', 'enrolled'))";
            $overview = $db->table('gestion_enrollments as enrollment')
                ->select(['enrollment.academic_year_key', 'enrollment.course_key'])
                ->selectRaw("COUNT(DISTINCT CASE WHEN enrollment.status IN ('active', 'enrolled') THEN enrollment.student_key END) AS active_students")
                ->selectRaw("COUNT(DISTINCT CASE WHEN enrollment.$retired THEN enrollment.student_key END) AS withdrawn_students")
                ->selectRaw('COUNT(*) AS records')
                ->groupBy('enrollment.academic_year_key', 'enrollment.course_key')
                ->get();
            $yearOverview = $db->table('gestion_enrollments as enrollment')
                ->select('enrollment.academic_year_key')
                ->selectRaw("COUNT(DISTINCT CASE WHEN enrollment.status IN ('active', 'enrolled') THEN enrollment.student_key END) AS active_students")
                ->selectRaw("COUNT(DISTINCT CASE WHEN enrollment.$retired THEN enrollment.student_key END) AS withdrawn_students")
                ->selectRaw('COUNT(*) AS records')
                ->groupBy('enrollment.academic_year_key')
                ->get();

            if ($db->getSchemaBuilder()->hasTable('gestion_student_guardians') && $db->getSchemaBuilder()->hasTable('gestion_guardians')) {
                $today = now()->toDateString();
                $primaryGuardians = $db->table('gestion_enrollments as enrollment')
                    ->join('gestion_student_guardians as link', 'link.student_key', '=', 'enrollment.student_key')
                    ->join('gestion_guardians as guardian', 'guardian.guardian_key', '=', 'link.guardian_key')
                    ->whereIn('enrollment.status', ['active', 'enrolled'])
                    ->where('link.is_primary_contact', true)
                    ->where('link.effective_from', '<=', $today)
                    ->where(fn ($query) => $query->whereNull('link.effective_until')->orWhere('link.effective_until', '>=', $today))
                    ->select('enrollment.academic_year_key')
                    ->selectRaw('COUNT(DISTINCT guardian.person_key) AS primary_guardians')
                    ->groupBy('enrollment.academic_year_key')
                    ->pluck('primary_guardians', 'academic_year_key');
                foreach ($yearOverview as $summary) {
                    $summary->primary_guardians = (int) ($primaryGuardians[$summary->academic_year_key] ?? 0);
                }
                $relationships = $db->table('gestion_enrollments as enrollment')
                    ->join('gestion_student_guardians as link', 'link.student_key', '=', 'enrollment.student_key')
                    ->join('gestion_guardians as guardian', 'guardian.guardian_key', '=', 'link.guardian_key')
                    ->whereIn('enrollment.status', ['active', 'enrolled'])->where('link.is_primary_contact', true)
                    ->where('link.effective_from', '<=', $today)
                    ->where(fn ($query) => $query->whereNull('link.effective_until')->orWhere('link.effective_until', '>=', $today))
                    ->distinct()->get(['enrollment.academic_year_key', 'guardian.person_key', 'link.relationship_label']);
                foreach ($yearOverview as $summary) {
                    $groups = $relationships->where('academic_year_key', $summary->academic_year_key)->groupBy('person_key');
                    $counts = ['mother' => 0, 'father' => 0, 'other' => 0, 'unknown' => 0];
                    foreach ($groups as $links) {
                        $categories = $links->map(function ($link): string {
                            $label = mb_strtolower(trim($link->relationship_label ?? ''));

                            return match ($label) {
                                'madre', 'mamá', 'mama' => 'mother',
                                'padre', 'papá', 'papa' => 'father',
                                '' => 'unknown',
                                default => 'other',
                            };
                        })->unique()->values();
                        $counts[$categories->count() === 1 ? $categories[0] : 'unknown']++;
                    }
                    foreach ($counts as $category => $count) {
                        $summary->{'guardians_'.$category} = $count;
                    }
                }
                if ($db->getSchemaBuilder()->hasTable('gestion_guardian_contact_profiles')) {
                    $education = $db->table('gestion_enrollments as enrollment')
                        ->join('gestion_student_guardians as link', 'link.student_key', '=', 'enrollment.student_key')
                        ->join('gestion_guardians as guardian', 'guardian.guardian_key', '=', 'link.guardian_key')
                        ->leftJoin('gestion_guardian_contact_profiles as profile', 'profile.student_guardian_key', '=', 'link.student_guardian_key')
                        ->whereIn('enrollment.status', ['active', 'enrolled'])->where('link.is_primary_contact', true)
                        ->where('link.effective_from', '<=', $today)
                        ->where(fn ($query) => $query->whereNull('link.effective_until')->orWhere('link.effective_until', '>=', $today))
                        ->distinct()->get(['enrollment.academic_year_key', 'guardian.person_key', 'profile.education_level']);
                    foreach ($yearOverview as $summary) {
                        $groups = $education->where('academic_year_key', $summary->academic_year_key)->groupBy('person_key');
                        $counts = ['basic' => 0, 'secondary' => 0, 'technical' => 0, 'university' => 0, 'postgraduate' => 0, 'none' => 0, 'unknown' => 0];
                        foreach ($groups as $links) {
                            $categories = $links->map(function ($link): string {
                                $value = mb_strtolower(trim($link->education_level ?? ''));

                                return match (true) {
                                    str_starts_with($value, 'básica'), str_starts_with($value, 'basica') => 'basic',
                                    str_starts_with($value, 'media') => 'secondary',
                                    str_starts_with($value, 'técnico'), str_starts_with($value, 'tecnico') => 'technical',
                                    str_starts_with($value, 'universitaria') => 'university',
                                    str_starts_with($value, 'postgrado'), str_starts_with($value, 'posgrado') => 'postgraduate',
                                    $value === 'sin estudios formales' => 'none',
                                    default => 'unknown',
                                };
                            })->unique()->values();
                            $counts[$categories->count() === 1 ? $categories[0] : 'unknown']++;
                        }
                        foreach ($counts as $category => $count) {
                            $summary->{'guardian_education_'.$category} = $count;
                        }
                    }
                }
            }

            if ($db->getSchemaBuilder()->hasTable('gestion_enrollment_profiles')) {
                $sexByStudent = $db->table('gestion_enrollments as enrollment')
                    ->leftJoin('gestion_enrollment_profiles as profile', 'profile.enrollment_key', '=', 'enrollment.enrollment_key')
                    ->whereIn('enrollment.status', ['active', 'enrolled'])
                    ->select('enrollment.academic_year_key', 'enrollment.student_key')
                    ->selectRaw("MAX(CASE WHEN UPPER(TRIM(profile.declared_sex)) = 'M' THEN 1 ELSE 0 END) AS has_male")
                    ->selectRaw("MAX(CASE WHEN UPPER(TRIM(profile.declared_sex)) = 'F' THEN 1 ELSE 0 END) AS has_female")
                    ->selectRaw("MAX(CASE WHEN UPPER(TRIM(profile.declared_sex)) = 'X' THEN 1 ELSE 0 END) AS has_other")
                    ->groupBy('enrollment.academic_year_key', 'enrollment.student_key')->get()->groupBy('academic_year_key');
                foreach ($yearOverview as $summary) {
                    $students = $sexByStudent->get($summary->academic_year_key, collect());
                    $summary->male_students = $students->filter(fn ($s) => $s->has_male && ! $s->has_female && ! $s->has_other)->count();
                    $summary->female_students = $students->filter(fn ($s) => $s->has_female && ! $s->has_male && ! $s->has_other)->count();
                    $summary->other_students = $students->count() - $summary->male_students - $summary->female_students;
                }
            }

            return ['years' => $years, 'courses' => $courses, 'overview' => $overview, 'year_overview' => $yearOverview];
        }, 200, true);
    }

    public function students(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request): array {
            $data = $request->validate(['search' => ['required', 'string', 'min:3', 'max:80']]);
            $search = trim($data['search']);
            if (mb_strlen($search) < 3) {
                throw ValidationException::withMessages(['search' => 'Ingresa al menos tres caracteres.']);
            }
            $documentSearch = $search;
            if (preg_match('/\A[0-9.kK\-\s]+\z/u', $search)) {
                $compact = strtoupper((string) preg_replace('/[^0-9K]/i', '', $search));
                if (strlen($compact) > 1) {
                    $documentSearch = (ltrim(substr($compact, 0, -1), '0') ?: '0').'-'.substr($compact, -1);
                }
            }
            $rows = $db->table('gestion_students as student')
                ->join('gestion_people as person', 'student.person_key', '=', 'person.person_key')
                ->where('student.status', 'active')
                ->where(function ($query) use ($search, $documentSearch): void {
                    $query->where('person.document_number', '=', $search)->orWhere('person.document_number', '=', $documentSearch)->orWhere('person.given_names', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%');
                })->orderBy('person.given_names')->orderBy('student.student_key')->limit(20)
                ->get(['student.student_key', 'person.given_names', 'person.paternal_surname', 'person.maternal_surname', 'person.document_type', 'person.document_number']);

            return ['students' => $rows];
        });
    }

    public function createStudent(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->createPersonOrStudent($request, $school, $resolver, true);
    }

    public function registerStudent(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        if ($request->has('health')) {
            $this->authorizeHealth($request, $school);
        }
        if ($request->has('declarations')) {
            $this->authorizeDeclarations($request, $school);
        }

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $data = $request->validate([
                'given_names' => ['required', 'string', 'max:160', 'regex:/\S/u'],
                'first_given_name' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/\S/u'],
                'other_given_names' => ['sometimes', 'nullable', 'string', 'max:160'],
                'paternal_surname' => ['nullable', 'string', 'max:100'],
                'maternal_surname' => ['nullable', 'string', 'max:100'],
                'birth_date' => ['nullable', 'date_format:Y-m-d'],
                'email' => ['nullable', 'email:rfc', 'max:255'],
                'phone' => ['nullable', 'string', 'max:40'],
                'document_type' => ['nullable', 'in:rut,ipe,passport,other'],
                'document_number' => ['nullable', 'string', 'max:30'],
                'address' => ['sometimes', 'nullable', 'array:line,commune_code,region_code'],
                'address.line' => ['required_with:address', 'string', 'max:255', 'regex:/\S/u'],
                'address.commune_code' => ['nullable', 'string', 'max:30'],
                'address.region_code' => ['nullable', 'string', 'max:30'],
                'profile' => ['sometimes', 'nullable', 'array:declared_sex,declared_nationality,declared_commune,previous_school,lives_with,sibling_count,siblings_courses,is_new_student'],
                'profile.declared_sex' => ['nullable', 'string', 'max:30'],
                'profile.declared_nationality' => ['nullable', 'string', 'max:100'],
                'profile.declared_commune' => ['nullable', 'string', 'max:100'],
                'profile.previous_school' => ['nullable', 'string', 'max:160'],
                'profile.lives_with' => ['nullable', 'string', 'max:160'],
                'profile.sibling_count' => ['nullable', 'integer', 'min:0', 'max:65535'],
                'profile.siblings_courses' => ['nullable', 'string', 'max:160'],
                'profile.is_new_student' => ['nullable', 'boolean'],
                'academic_year_key' => ['required', 'ulid'],
                'course_key' => ['required', 'ulid'],
                'enrolled_on' => ['required', 'date_format:Y-m-d'],
                'started_on' => ['required', 'date_format:Y-m-d'],
                'enrollment_kind_code' => ['required', 'in:provisional,definitive'],
                'guardians' => ['sometimes', 'array', 'max:3'],
                'guardians.*' => ['array:role,given_names,document_type,document_number,relationship_label,phone,email,profile'],
                'guardians.*.role' => ['required', 'in:primary,alternate,emergency', 'distinct'],
                'guardians.*.given_names' => ['required', 'string', 'max:160', 'regex:/\S/u'],
                'guardians.*.document_type' => ['sometimes', 'required', 'in:rut,ipe,passport'],
                'guardians.*.document_number' => ['required', 'string', 'max:30', 'regex:/\S/u'],
                'guardians.*.relationship_label' => ['nullable', 'string', 'max:80'],
                'guardians.*.phone' => ['nullable', 'string', 'max:40'],
                'guardians.*.email' => ['nullable', 'email:rfc', 'max:255'],
                ...$this->guardianProfileRules('guardians.*.profile'),
                ...$this->sensitiveRegistrationRules(),
            ]);
            $this->validateNameComponents($data);
            $this->validateNotFuture($db, $data['enrolled_on']);
            if (! empty($data['profile']) && ! $db->getSchemaBuilder()->hasTable('gestion_enrollment_profiles')) {
                throw ValidationException::withMessages(['profile' => 'La base de Gestión necesita la actualización de ficha de matrícula.']);
            }
            if (! empty($data['birth_date'])) {
                $this->validateNotFuture($db, $data['birth_date']);
            }
            $type = $data['document_type'] ?? null;
            $number = isset($data['document_number']) ? trim($data['document_number']) : null;
            if (($type === null) !== ($number === null || $number === '')) {
                throw ValidationException::withMessages(['document_number' => 'Ingresa el tipo y número de documento juntos.']);
            }
            if ($type === 'rut') {
                if (! preg_match('/\A[0-9.kK\-\s]+\z/u', $number)) {
                    throw ValidationException::withMessages(['document_number' => 'Ingresa un RUN válido.']);
                }
                validator(['run' => $number], ['run' => [new ChileanRut]])->validate();
                $compact = strtoupper((string) preg_replace('/[^0-9K]/i', '', $number));
                $number = (ltrim(substr($compact, 0, -1), '0') ?: '0').'-'.substr($compact, -1);
            }

            return $db->transaction(function () use ($db, $request, $school, $data, $type, $number): array {
                $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first();
                $duplicate = $type === 'rut'
                    ? $db->table('gestion_people')->where('document_type', 'rut')->pluck('document_number')->contains(static fn (?string $stored): bool => ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', (string) $stored)), '0') === ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', $number)), '0'))
                    : ($type !== null && $db->table('gestion_people')->where('document_type', $type)->where('document_number', $number)->exists());
                if ($duplicate) {
                    throw ValidationException::withMessages(['document_number' => 'Ya existe una persona con este documento. Busca su ficha antes de continuar.']);
                }
                $year = $db->table('gestion_academic_years')->where('academic_year_key', $data['academic_year_key'])->lockForUpdate()->first();
                if (! $year || ! in_array($year->status, ['preparation', 'active'], true)) {
                    throw ValidationException::withMessages(['academic_year_key' => 'Selecciona un año escolar disponible.']);
                }
                $course = $db->table('gestion_courses')->where('course_key', $data['course_key'])->where('academic_year_key', $data['academic_year_key'])->lockForUpdate()->first();
                if (! $course || $course->status !== 'active') {
                    throw ValidationException::withMessages(['course_key' => 'Selecciona un curso activo del año escolar.']);
                }
                if ($data['started_on'] !== $data['enrolled_on'] && (int) substr($data['started_on'], 0, 4) !== (int) $year->year_number) {
                    throw ValidationException::withMessages(['started_on' => 'El inicio debe pertenecer al año escolar o coincidir con la fecha de matrícula.']);
                }
                $occupied = $db->table('gestion_enrollments')->where('course_key', $data['course_key'])->whereIn('status', ['active', 'enrolled'])->count();
                if ($course->capacity !== null && $occupied >= $course->capacity) {
                    throw ValidationException::withMessages(['course_key' => 'El curso no tiene cupos disponibles.']);
                }
                $now = now();
                $person = (string) Str::ulid();
                $student = (string) Str::ulid();
                $enrollment = (string) Str::ulid();
                $db->table('gestion_people')->insert(['person_key' => $person, 'given_names' => trim($data['given_names']), 'first_given_name' => $data['first_given_name'] ?? null, 'other_given_names' => $data['other_given_names'] ?? null, 'paternal_surname' => $data['paternal_surname'] ?? null, 'maternal_surname' => $data['maternal_surname'] ?? null, 'birth_date' => $data['birth_date'] ?? null, 'email' => $data['email'] ?? null, 'phone' => $data['phone'] ?? null, 'document_type' => $type, 'document_number' => $number ?: null, 'created_at' => $now, 'updated_at' => $now]);
                if (! empty($data['address'])) {
                    $address = $data['address'];
                    $db->table('gestion_person_addresses')->insert(['person_address_key' => (string) Str::ulid(), 'person_key' => $person, 'address_type_code' => 'residential', 'address_line' => trim($address['line']), 'commune_code' => $address['commune_code'] ?? null, 'region_code' => $address['region_code'] ?? null, 'country_code' => 'CL', 'is_primary' => true, 'effective_from' => $this->schoolToday($db), 'created_at' => $now, 'updated_at' => $now]);
                }
                $db->table('gestion_students')->insert(['student_key' => $student, 'person_key' => $person, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
                $db->table('gestion_enrollments')->insert(['enrollment_key' => $enrollment, 'student_key' => $student, 'academic_year_key' => $data['academic_year_key'], 'course_key' => $data['course_key'], 'enrolled_on' => $data['enrolled_on'], 'started_on' => $data['started_on'], 'enrollment_kind_code' => $data['enrollment_kind_code'], 'status' => 'active', 'recorded_by_platform_user_uuid' => $request->user()->uuid, 'created_at' => $now, 'updated_at' => $now]);
                if (! empty($data['profile'])) {
                    $db->table('gestion_enrollment_profiles')->insert(['enrollment_key' => $enrollment, ...$data['profile'], 'created_at' => $now, 'updated_at' => $now]);
                }
                $db->table('gestion_enrollment_course_periods')->insert(['enrollment_course_period_key' => (string) Str::ulid(), 'enrollment_key' => $enrollment, 'course_key' => $data['course_key'], 'effective_from' => $data['started_on'], 'recorded_by_platform_user_uuid' => $request->user()->uuid, 'recorded_at' => $now]);
                $db->table('gestion_enrollment_status_events')->insert(['enrollment_status_event_key' => (string) Str::ulid(), 'enrollment_key' => $enrollment, 'status_code' => 'active', 'effective_on' => $data['started_on'], 'recorded_by_platform_user_uuid' => $request->user()->uuid, 'recorded_at' => $now]);
                $registeredGuardianRuns = [];
                foreach ($data['guardians'] ?? [] as $index => $contact) {
                    $raw = trim($contact['document_number']);
                    $guardianType = $contact['document_type'] ?? 'rut';
                    $guardianNumber = $raw;
                    if ($guardianType === 'rut') {
                        if (! preg_match('/\A[0-9.kK\-\s]+\z/u', $raw)) {
                            throw ValidationException::withMessages(["guardians.$index.document_number" => 'Ingresa un RUN válido.']);
                        }
                        validator(['run' => $raw], ['run' => [new ChileanRut]])->validate();
                        $compact = strtoupper((string) preg_replace('/[^0-9K]/i', '', $raw));
                        $guardianNumber = (ltrim(substr($compact, 0, -1), '0') ?: '0').'-'.substr($compact, -1);
                    }
                    $identity = $guardianType.':'.($guardianType === 'rut' ? ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', $guardianNumber)), '0') : mb_strtoupper($guardianNumber));
                    if (isset($registeredGuardianRuns[$identity])) {
                        throw ValidationException::withMessages(["guardians.$index.document_number" => 'El mismo documento aparece más de una vez en esta matrícula.']);
                    }
                    $registeredGuardianRuns[$identity] = true;
                    $matches = $db->table('gestion_people')->where('document_type', $guardianType)->lockForUpdate()->get()
                        ->filter(static fn ($p): bool => ($guardianType === 'rut' ? ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', (string) $p->document_number)), '0') : mb_strtoupper(trim((string) $p->document_number))) === substr($identity, strlen($guardianType) + 1));
                    if ($matches->count() > 1) {
                        throw ValidationException::withMessages(["guardians.$index.document_number" => 'Hay varias personas con este documento. El colegio debe revisar los registros antes de continuar.']);
                    }
                    $existing = $matches->first();
                    if ($existing && $existing->person_key === $person) {
                        throw ValidationException::withMessages(["guardians.$index.document_number" => 'El estudiante no puede ser su propio apoderado.']);
                    }
                    $personKey = $existing->person_key ?? (string) Str::ulid();
                    $guardians = $existing ? $db->table('gestion_guardians')->where('person_key', $personKey)->lockForUpdate()->get() : collect();
                    if ($guardians->count() > 1) {
                        throw ValidationException::withMessages(["guardians.$index.document_number" => 'Hay varias fichas de apoderado para este documento. El colegio debe revisarlas antes de continuar.']);
                    }
                    $guardianKey = $guardians->first()->guardian_key ?? (string) Str::ulid();
                    $linkKey = (string) Str::ulid();
                    if (! $existing) {
                        $db->table('gestion_people')->insert(['person_key' => $personKey, 'given_names' => trim($contact['given_names']), 'email' => $contact['email'] ?? null, 'phone' => $contact['phone'] ?? null, 'document_type' => $guardianType, 'document_number' => $guardianNumber, 'created_at' => $now, 'updated_at' => $now]);
                    }
                    if ($existing && ! empty($contact['email'])) {
                        if (! empty($existing->email) && strcasecmp($existing->email, $contact['email']) !== 0) {
                            throw ValidationException::withMessages(["guardians.$index.email" => 'El correo difiere del registrado para esta persona. Revisa su ficha antes de continuar.']);
                        }
                        if (empty($existing->email)) {
                            $db->table('gestion_people')->where('person_key', $personKey)->update(['email' => $contact['email'], 'updated_at' => $now]);
                        }
                    }
                    if ($guardians->isEmpty()) {
                        $db->table('gestion_guardians')->insert(['guardian_key' => $guardianKey, 'person_key' => $personKey, 'created_at' => $now, 'updated_at' => $now]);
                    }
                    $db->table('gestion_student_guardians')->insert(['student_guardian_key' => $linkKey, 'student_key' => $student, 'guardian_key' => $guardianKey, 'relationship_label' => $contact['relationship_label'] ?? null, 'is_primary_contact' => $contact['role'] === 'primary', 'is_alternate_contact' => $contact['role'] === 'alternate', 'is_emergency_contact' => $contact['role'] === 'emergency', 'effective_from' => $data['enrolled_on'], 'created_at' => $now]);
                    $this->insertGuardianProfile($db, $linkKey, $contact['profile'] ?? null);
                }
                $primaryPhone = $db->table('gestion_student_guardians as link')
                    ->join('gestion_guardians as guardian', 'guardian.guardian_key', '=', 'link.guardian_key')
                    ->join('gestion_people as contact', 'contact.person_key', '=', 'guardian.person_key')
                    ->where('link.student_key', $student)->where('link.is_primary_contact', true)
                    ->first(['contact.phone']);
                if ($primaryPhone) {
                    $db->table('gestion_people')->where('person_key', $person)->update(['phone' => $primaryPhone->phone, 'updated_at' => $now]);
                }
                if (isset($data['health'])) {
                    $data['health']['reviewed_academic_year_key'] = $data['academic_year_key'];
                    $this->healthStore()->createVersion($db, $school->uuid, $student, $request->user()->uuid, $this->schoolToday($db), (string) config('enrollment-health.key_version'), $data['health']);
                }
                if (isset($data['declarations'])) {
                    $this->healthStore('declaration_'.$enrollment)->createVersion($db, $school->uuid, $student, $request->user()->uuid, $this->schoolToday($db), (string) config('enrollment-health.key_version'), $data['declarations']);
                }
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.registered', 'target_type' => 'enrollment', 'target_key' => $enrollment, 'metadata_json' => null, 'ip_address' => $request->ip(), 'occurred_at' => $now]);

                return ['enrollment_key' => $enrollment, 'student_key' => $student, 'person_key' => $person];
            });
        }, 201);
    }

    private function sensitiveRegistrationRules(): array
    {
        $rules = [
            'health' => ['sometimes', 'required', 'array:allergies,allergies_status,treatments,treatments_status,medications,medications_status,physical_activity,physical_activity_status,health_insurance,insurer,health_center,food_adjustments,medication_instructions,emergency_instructions,support_need_status,support_notes,pie_reported'],
            'declarations' => ['sometimes', 'required', 'array:image_permission,support_network_data_permission,religion_option,documentation_acknowledged,judicial_restrictions,judicial_restrictions_status,pei_acknowledged,rules_acknowledged,latitude,longitude'],
        ];
        foreach (['allergies', 'treatments', 'medications', 'physical_activity', 'food_adjustments', 'medication_instructions', 'emergency_instructions', 'support_notes'] as $field) {
            $rules['health.'.$field] = ['nullable', 'string', 'max:1000'];
        }
        foreach (['allergies_status', 'treatments_status', 'medications_status', 'physical_activity_status', 'support_need_status', 'pie_reported'] as $field) {
            $rules['health.'.$field] = ['nullable', 'in:yes,no'];
        }
        $rules['health.health_insurance'] = ['nullable', 'string', 'max:100'];
        foreach (['insurer', 'health_center'] as $field) {
            $rules['health.'.$field] = ['nullable', 'string', 'max:160'];
        }
        foreach (['image_permission', 'support_network_data_permission', 'documentation_acknowledged', 'judicial_restrictions_status', 'pei_acknowledged', 'rules_acknowledged'] as $field) {
            $rules['declarations.'.$field] = ['nullable', 'in:yes,no'];
        }
        $rules['declarations.religion_option'] = ['nullable', 'in:classes,exemption'];
        $rules['declarations.judicial_restrictions'] = ['nullable', 'string', 'max:1000'];
        $rules['declarations.latitude'] = ['nullable', 'required_with:declarations.longitude', 'numeric', 'between:-90,90'];
        $rules['declarations.longitude'] = ['nullable', 'required_with:declarations.latitude', 'numeric', 'between:-180,180'];

        return $rules;
    }

    public function createPerson(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->createPersonOrStudent($request, $school, $resolver, false);
    }

    public function attachStudent(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request): array {
            $data = $request->validate(['person_key' => ['required', 'ulid']]);

            return $db->transaction(function () use ($db, $request, $data): array {
                if (! $db->table('gestion_people')->where('person_key', $data['person_key'])->lockForUpdate()->first(['person_key'])) {
                    abort(404);
                }
                $existing = $db->table('gestion_students')->where('person_key', $data['person_key'])->first();
                if ($existing) {
                    return ['student_key' => $existing->student_key];
                }
                $key = (string) Str::ulid();
                $now = now();
                $db->table('gestion_students')->insert(['student_key' => $key, 'person_key' => $data['person_key'], 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.student_attached', 'target_type' => 'student', 'target_key' => $key, 'metadata_json' => null, 'ip_address' => $request->ip(), 'occurred_at' => $now]);

                return ['student_key' => $key];
            });
        }, 201);
    }

    public function updateStudent(Request $request, School $school, SchoolDatabaseResolver $resolver, string $studentKey): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $studentKey): array {
            if (! Str::isUlid($studentKey)) {
                abort(404);
            }
            $data = $request->validate([
                'given_names' => ['required', 'string', 'max:160', 'regex:/\S/u'],
                'first_given_name' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/\S/u'],
                'other_given_names' => ['sometimes', 'nullable', 'string', 'max:160'],
                'paternal_surname' => ['nullable', 'string', 'max:100'],
                'maternal_surname' => ['nullable', 'string', 'max:100'],
                'birth_date' => ['nullable', 'date_format:Y-m-d'],
                'email' => ['nullable', 'email:rfc', 'max:255'],
                'phone' => ['nullable', 'string', 'max:40'],
                'address' => ['sometimes', 'nullable', 'array'],
                'address.line' => ['required_with:address', 'string', 'max:255', 'regex:/\S/u'],
                'address.commune_code' => ['nullable', 'string', 'max:30'],
                'address.region_code' => ['nullable', 'string', 'max:30'],
                'enrollment_key' => ['required_with:profile', 'ulid'],
                'profile' => ['sometimes', 'nullable', 'array:declared_sex,declared_nationality,declared_commune,previous_school,lives_with,sibling_count,siblings_courses,is_new_student'],
                'profile.declared_sex' => ['nullable', 'string', 'max:30'],
                'profile.declared_nationality' => ['nullable', 'string', 'max:100'],
                'profile.declared_commune' => ['nullable', 'string', 'max:100'],
                'profile.previous_school' => ['nullable', 'string', 'max:160'],
                'profile.lives_with' => ['nullable', 'string', 'max:160'],
                'profile.sibling_count' => ['nullable', 'integer', 'min:0', 'max:65535'],
                'profile.siblings_courses' => ['nullable', 'string', 'max:160'],
                'profile.is_new_student' => ['nullable', 'boolean'],
            ]);
            if (! empty($data['birth_date']) && $data['birth_date'] > $this->schoolToday($db)) {
                throw ValidationException::withMessages(['birth_date' => 'La fecha de nacimiento no puede ser futura.']);
            }
            $this->validateNameComponents($data);
            if (! empty($data['profile']) && ! $db->getSchemaBuilder()->hasTable('gestion_enrollment_profiles')) {
                throw ValidationException::withMessages(['profile' => 'La base de Gestión necesita la actualización de ficha de matrícula.']);
            }

            return $db->transaction(function () use ($db, $request, $studentKey, $data): array {
                $student = $db->table('gestion_students')->where('student_key', $studentKey)->lockForUpdate()->first(['person_key']);
                if (! $student) {
                    abort(404);
                }
                $person = $db->table('gestion_people')->where('person_key', $student->person_key)->lockForUpdate()->first(['person_key', 'given_names']);
                if (! $person) {
                    abort(404);
                }
                $values = ['given_names' => trim($data['given_names'])];
                if (array_key_exists('first_given_name', $data)) {
                    $values['first_given_name'] = $data['first_given_name'] ?? null;
                    $values['other_given_names'] = $data['other_given_names'] ?? null;
                } elseif ($person->given_names !== $values['given_names']) {
                    $values['first_given_name'] = null;
                    $values['other_given_names'] = null;
                }
                foreach (['paternal_surname', 'maternal_surname', 'birth_date', 'email', 'phone'] as $field) {
                    if (array_key_exists($field, $data)) {
                        $values[$field] = $data[$field];
                    }
                }
                $db->table('gestion_people')->where('person_key', $student->person_key)->update([...$values, 'updated_at' => now()]);
                if (! empty($data['profile'])) {
                    $enrollment = $db->table('gestion_enrollments')->where('enrollment_key', $data['enrollment_key'])->where('student_key', $studentKey)->lockForUpdate()->first();
                    if (! $enrollment) {
                        throw ValidationException::withMessages(['enrollment_key' => 'La matrícula no corresponde al estudiante.']);
                    }
                    $currentProfile = $db->table('gestion_enrollment_profiles')->where('enrollment_key', $data['enrollment_key'])->lockForUpdate()->first();
                    if ($currentProfile) {
                        $db->table('gestion_enrollment_profiles')->where('enrollment_key', $data['enrollment_key'])->update([...$data['profile'], 'updated_at' => now()]);
                    } else {
                        $db->table('gestion_enrollment_profiles')->insert(['enrollment_key' => $data['enrollment_key'], ...$data['profile'], 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
                if (array_key_exists('address', $data)) {
                    $today = $this->schoolToday($db);
                    $current = $db->table('gestion_person_addresses')->where('person_key', $student->person_key)->where('is_primary', true)->lockForUpdate()->get();
                    if ($current->count() > 1) {
                        throw ValidationException::withMessages(['address' => 'La persona tiene más de un domicilio principal; requiere revisión.']);
                    }
                    $old = $current->first();
                    $new = $data['address'] ?? null;
                    $same = $old && $new && $old->address_line === trim($new['line']) && $old->commune_code === ($new['commune_code'] ?? null) && $old->region_code === ($new['region_code'] ?? null);
                    if (! $same) {
                        if ($old) {
                            $db->table('gestion_person_addresses')->where('person_address_key', $old->person_address_key)->update(['is_primary' => false, 'effective_until' => $today, 'updated_at' => now()]);
                        }
                        if ($new) {
                            $db->table('gestion_person_addresses')->insert(['person_address_key' => (string) Str::ulid(), 'person_key' => $student->person_key, 'address_type_code' => 'residential', 'address_line' => trim($new['line']), 'commune_code' => $new['commune_code'] ?? null, 'region_code' => $new['region_code'] ?? null, 'country_code' => 'CL', 'is_primary' => true, 'effective_from' => $today, 'created_at' => now(), 'updated_at' => now()]);
                        }
                    }
                }
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.student_updated', 'target_type' => 'student', 'target_key' => $studentKey, 'metadata_json' => null, 'ip_address' => $request->ip(), 'occurred_at' => now()]);

                return ['student_key' => $studentKey];
            });
        });
    }

    private function createPersonOrStudent(Request $request, School $school, SchoolDatabaseResolver $resolver, bool $asStudent): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $asStudent): array {
            $data = $request->validate([
                'given_names' => ['required', 'string', 'max:160', 'regex:/\S/u'],
                'first_given_name' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/\S/u'],
                'other_given_names' => ['sometimes', 'nullable', 'string', 'max:160'],
                'paternal_surname' => ['nullable', 'string', 'max:100'],
                'maternal_surname' => ['nullable', 'string', 'max:100'],
                'birth_date' => ['nullable', 'date_format:Y-m-d'],
                'email' => ['nullable', 'email:rfc', 'max:255'],
                'phone' => ['nullable', 'string', 'max:40'],
                'document_type' => ['nullable', 'in:rut,ipe,passport,other'],
                'document_number' => ['nullable', 'string', 'max:30'],
                'address' => ['sometimes', 'nullable', 'array:line,commune_code,region_code'],
                'address.line' => ['required_with:address', 'string', 'max:255', 'regex:/\S/u'],
                'address.commune_code' => ['nullable', 'string', 'max:30'],
                'address.region_code' => ['nullable', 'string', 'max:30'],
            ]);
            $this->validateNameComponents($data);
            if (! empty($data['birth_date']) && $data['birth_date'] > $this->schoolToday($db)) {
                throw ValidationException::withMessages(['birth_date' => 'La fecha de nacimiento no puede ser futura.']);
            }
            $type = $data['document_type'] ?? null;
            $number = isset($data['document_number']) ? trim($data['document_number']) : null;
            if (($type === null) !== ($number === null || $number === '')) {
                throw ValidationException::withMessages(['document_number' => 'Ingresa el tipo y número de documento juntos.']);
            }
            if ($type === 'rut') {
                if (! preg_match('/\A[0-9.kK\-\s]+\z/u', $number)) {
                    throw ValidationException::withMessages(['document_number' => 'Ingresa un RUN válido.']);
                }
                validator(['run' => $number], ['run' => [new ChileanRut]])->validate();
                $compact = strtoupper((string) preg_replace('/[^0-9K]/i', '', $number));
                $number = (ltrim(substr($compact, 0, -1), '0') ?: '0').'-'.substr($compact, -1);
            }

            return $db->transaction(function () use ($db, $request, $data, $type, $number, $asStudent): array {
                // Serialize identity checks within this school, including two concurrent
                // requests for a document that does not have a row to lock yet.
                $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first();
                $duplicates = $type === 'rut'
                    ? $db->table('gestion_people')->where('document_type', 'rut')->pluck('document_number')->contains(function (?string $stored) use ($number): bool {
                        $normalize = static fn (?string $value): string => ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', (string) $value)), '0');

                        return $normalize($stored) === $normalize($number);
                    })
                    : ($type !== null && $db->table('gestion_people')->where('document_type', $type)->where('document_number', $number)->exists());
                if ($duplicates) {
                    throw ValidationException::withMessages(['document_number' => 'Ya existe una persona con este documento. Busca su ficha antes de continuar.']);
                }
                $now = now();
                $personKey = (string) Str::ulid();
                $studentKey = (string) Str::ulid();
                $db->table('gestion_people')->insert(['person_key' => $personKey, 'given_names' => trim($data['given_names']), 'first_given_name' => $data['first_given_name'] ?? null, 'other_given_names' => $data['other_given_names'] ?? null, 'paternal_surname' => $data['paternal_surname'] ?? null, 'maternal_surname' => $data['maternal_surname'] ?? null, 'birth_date' => $data['birth_date'] ?? null, 'email' => $data['email'] ?? null, 'phone' => $data['phone'] ?? null, 'document_type' => $type, 'document_number' => $number ?: null, 'created_at' => $now, 'updated_at' => $now]);
                if ($asStudent) {
                    $db->table('gestion_students')->insert(['student_key' => $studentKey, 'person_key' => $personKey, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
                }
                if (! empty($data['address'])) {
                    $address = $data['address'];
                    $db->table('gestion_person_addresses')->insert(['person_address_key' => (string) Str::ulid(), 'person_key' => $personKey, 'address_type_code' => 'residential', 'address_line' => trim($address['line']), 'commune_code' => $address['commune_code'] ?? null, 'region_code' => $address['region_code'] ?? null, 'country_code' => 'CL', 'is_primary' => true, 'effective_from' => $this->schoolToday($db), 'created_at' => $now, 'updated_at' => $now]);
                }
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => $asStudent ? 'enrollment.student_created' : 'enrollment.person_created', 'target_type' => $asStudent ? 'student' : 'person', 'target_key' => $asStudent ? $studentKey : $personKey, 'metadata_json' => null, 'ip_address' => $request->ip(), 'occurred_at' => $now]);

                return $asStudent ? ['student_key' => $studentKey, 'person_key' => $personKey] : ['person_key' => $personKey];
            });
        }, 201);
    }

    public function people(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request): array {
            $data = $request->validate(['document_type' => ['required', 'in:rut,ipe,passport,other'], 'document_number' => ['required', 'string', 'max:30']]);
            $number = trim($data['document_number']);
            if ($data['document_type'] === 'rut') {
                if (! preg_match('/\A[0-9.kK\-\s]+\z/u', $number)) {
                    throw ValidationException::withMessages(['document_number' => 'Ingresa un RUN válido.']);
                }
                validator(['run' => $number], ['run' => [new ChileanRut]])->validate();
                $compact = strtoupper((string) preg_replace('/[^0-9K]/i', '', $number));
                $number = (ltrim(substr($compact, 0, -1), '0') ?: '0').'-'.substr($compact, -1);
            }
            $query = $db->table('gestion_people')->where('document_type', $data['document_type']);
            if ($data['document_type'] === 'rut') {
                $normalize = static fn (?string $value): string => ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', (string) $value)), '0');
                $rows = $query->get(['person_key', 'given_names', 'paternal_surname', 'maternal_surname', 'document_type', 'document_number'])
                    ->filter(fn (object $person): bool => $normalize($person->document_number) === $normalize($number))->take(2)->values();
            } else {
                $rows = $query->where('document_number', $number)->limit(2)->get(['person_key', 'given_names', 'paternal_surname', 'maternal_surname', 'document_type', 'document_number']);
            }

            return ['people' => $rows];
        });
    }

    public function updateGuardianDetails(Request $request, School $school, SchoolDatabaseResolver $resolver, string $studentKey): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $studentKey): array {
            abort_unless(Str::isUlid($studentKey), 404);
            $data = $request->validate(array_merge([
                'guardians' => ['required', 'array', 'max:3'],
                'guardians.*' => ['required', 'array:link_key,role,given_names,paternal_surname,maternal_surname,document_type,document_number,original_document,original,email,phone,relationship_label,profile'],
                'guardians.*.link_key' => ['nullable', 'ulid', 'distinct'],
                'guardians.*.role' => ['required', 'in:primary,alternate,emergency', 'distinct'],
                'guardians.*.given_names' => ['required', 'string', 'max:160', 'regex:/\S/u'],
                'guardians.*.paternal_surname' => ['nullable', 'string', 'max:100'],
                'guardians.*.maternal_surname' => ['nullable', 'string', 'max:100'],
                'guardians.*.document_type' => ['required', 'in:rut,ipe,passport,other'],
                'guardians.*.document_number' => ['required', 'string', 'max:30', 'regex:/\S/u'],
                'guardians.*.original_document' => ['nullable', 'string', 'max:30'],
                'guardians.*.original' => ['nullable', 'array:given_names,paternal_surname,maternal_surname,document_type,document_number,email,phone,relationship_label,declared_nationality,address_line,education_level,occupation,work_schedule'],
                'guardians.*.original.*' => ['nullable', 'string', 'max:255'],
                'guardians.*.email' => ['nullable', 'email:rfc', 'max:255'],
                'guardians.*.phone' => ['nullable', 'string', 'max:40'],
                'guardians.*.relationship_label' => ['nullable', 'string', 'max:80'],
            ], $this->guardianProfileRules('guardians.*.profile')));

            return $db->transaction(function () use ($db, $request, $studentKey, $data): array {
                $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first();
                $student = $db->table('gestion_students')->where('student_key', $studentKey)->lockForUpdate()->first();
                abort_unless($student, 404);
                $today = $this->schoolToday($db);
                $flags = ['primary' => 'is_primary_contact', 'alternate' => 'is_alternate_contact', 'emergency' => 'is_emergency_contact'];
                $reassigned = 0;
                $affectedGuardianPeople = [];
                foreach ($data['guardians'] as $index => $contact) {
                    $this->ensureGuardianProfileTable($db, $contact['profile'] ?? null);
                    $number = trim($contact['document_number']);
                    if ($contact['document_type'] === 'rut') {
                        if (! preg_match('/\A[0-9.kK\-\s]+\z/u', $number)) {
                            throw ValidationException::withMessages(["guardians.$index.document_number" => 'Ingresa un RUN válido.']);
                        }
                        validator(['run' => $number], ['run' => [new ChileanRut]])->validate();
                        $compact = strtoupper((string) preg_replace('/[^0-9K]/i', '', $number));
                        $number = (ltrim(substr($compact, 0, -1), '0') ?: '0').'-'.substr($compact, -1);
                    }
                    $link = null;
                    $person = null;
                    if (! empty($contact['link_key'])) {
                        if (! isset($contact['original'])) {
                            throw ValidationException::withMessages(["guardians.$index" => 'Vuelve a abrir la ficha antes de guardar.']);
                        }
                        $link = $db->table('gestion_student_guardians')->where('student_guardian_key', $contact['link_key'])->where('student_key', $studentKey)->whereNull('effective_until')->lockForUpdate()->first();
                        if (! $link || ! $link->{$flags[$contact['role']]} || $link->effective_from > $today) {
                            throw ValidationException::withMessages(["guardians.$index" => 'El vínculo cambió. Vuelve a abrir la ficha.']);
                        }
                        $person = $db->table('gestion_people')->join('gestion_guardians', 'gestion_guardians.person_key', '=', 'gestion_people.person_key')->where('gestion_guardians.guardian_key', $link->guardian_key)->lockForUpdate()->first(['gestion_people.*']);
                        if (! $person || ($contact['original_document'] ?? '') !== ($person->document_number ?? '')) {
                            throw ValidationException::withMessages(["guardians.$index" => 'Los datos del apoderado cambiaron. Vuelve a abrir la ficha.']);
                        }
                    }
                    $matches = $db->table('gestion_people')->where('document_type', $contact['document_type'])->lockForUpdate()->get()->filter(static function ($candidate) use ($contact, $number): bool {
                        if ($contact['document_type'] !== 'rut') {
                            return $candidate->document_number === $number;
                        }

                        return ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', (string) $candidate->document_number)), '0') === ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', $number)), '0');
                    });
                    if ($matches->count() > 1) {
                        throw ValidationException::withMessages(["guardians.$index.document_number" => 'El documento ya corresponde a otra persona.']);
                    }
                    $matchedPerson = $matches->first();
                    if ($link && $matchedPerson && $matchedPerson->person_key !== $person->person_key) {
                        $profileBefore = $db->getSchemaBuilder()->hasTable('gestion_guardian_contact_profiles') ? $db->table('gestion_guardian_contact_profiles')->where('student_guardian_key', $link->student_guardian_key)->first() : null;
                        $personFields = ['given_names', 'paternal_surname', 'maternal_surname', 'document_type', 'document_number', 'email', 'phone'];
                        foreach (array_merge($personFields, ['relationship_label', 'declared_nationality', 'address_line', 'education_level', 'occupation', 'work_schedule']) as $field) {
                            $current = in_array($field, $personFields, true) ? ($person->{$field} ?? '') : ($field === 'relationship_label' ? ($link->relationship_label ?? '') : ($profileBefore->{$field} ?? ''));
                            if ((string) $current !== ($contact['original'][$field] ?? '')) {
                                throw ValidationException::withMessages(["guardians.$index" => 'Los datos del apoderado cambiaron. Vuelve a abrir la ficha.']);
                            }
                        }
                        if ($matchedPerson->person_key === $student->person_key) {
                            throw ValidationException::withMessages(["guardians.$index.document_number" => 'El estudiante no puede ser su propio apoderado.']);
                        }
                        $targetBefore = array_intersect_key((array) $matchedPerson, array_flip([...$personFields, 'first_given_name', 'other_given_names']));
                        $targetLink = $this->reassignGuardianRole($db, $studentKey, $link, $matchedPerson->person_key, $flags[$contact['role']], $today);
                        $personChanges = [];
                        foreach (['given_names', 'paternal_surname', 'maternal_surname', 'email', 'phone'] as $field) {
                            if ((string) ($contact[$field] ?? '') !== (string) ($contact['original'][$field] ?? '')) {
                                $personChanges[$field] = $contact[$field] ?? null;
                            }
                        }
                        if (array_key_exists('given_names', $personChanges)) {
                            $personChanges['first_given_name'] = null;
                            $personChanges['other_given_names'] = null;
                        }
                        if ($personChanges !== []) {
                            $db->table('gestion_people')->where('person_key', $matchedPerson->person_key)->update([...$personChanges, 'updated_at' => now()]);
                        }
                        $affectedGuardianPeople[] = $matchedPerson->person_key;
                        $targetBeforeLink = $db->table('gestion_student_guardians')->where('student_guardian_key', $targetLink)->first();
                        $targetBeforeProfile = $db->getSchemaBuilder()->hasTable('gestion_guardian_contact_profiles') ? $db->table('gestion_guardian_contact_profiles')->where('student_guardian_key', $targetLink)->first() : null;
                        if ((string) ($contact['relationship_label'] ?? '') !== (string) ($contact['original']['relationship_label'] ?? '')) {
                            $db->table('gestion_student_guardians')->where('student_guardian_key', $targetLink)->update(['relationship_label' => $contact['relationship_label'] ?? null]);
                        }
                        $profileChanges = [];
                        foreach (['declared_nationality', 'address_line', 'education_level', 'occupation', 'work_schedule'] as $field) {
                            if ((string) ($contact['profile'][$field] ?? '') !== (string) ($contact['original'][$field] ?? '')) {
                                $profileChanges[$field] = $contact['profile'][$field] ?? null;
                            }
                        }
                        if ($profileChanges !== []) {
                            $db->table('gestion_guardian_contact_profiles')->updateOrInsert(['student_guardian_key' => $targetLink], [...$profileChanges, 'updated_at' => now(), 'created_at' => $targetBeforeProfile->created_at ?? now()]);
                        }
                        $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.guardian_role_reassigned', 'target_type' => 'student', 'target_key' => $studentKey, 'metadata_json' => json_encode(['role' => $contact['role'], 'previous_link' => (array) $link, 'previous_profile' => $profileBefore, 'target_person_before' => $targetBefore, 'target_relationship_before' => $targetBeforeLink->relationship_label, 'target_profile_before' => $targetBeforeProfile, 'new_student_guardian_key' => $targetLink], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'ip_address' => $request->ip(), 'occurred_at' => now()]);
                        $reassigned++;

                        continue;
                    }
                    if (! $link) {
                        $person = $matches->first();
                        if ($person && $person->person_key === $student->person_key) {
                            throw ValidationException::withMessages(["guardians.$index.document_number" => 'El estudiante no puede ser su propio apoderado.']);
                        }
                        if ($person && ! empty($contact['email']) && ! empty($person->email) && strcasecmp($person->email, $contact['email']) !== 0) {
                            throw ValidationException::withMessages(["guardians.$index.email" => 'El correo difiere del registrado para esta persona.']);
                        }
                        $personKey = $person->person_key ?? (string) Str::ulid();
                        if (! $person) {
                            $db->table('gestion_people')->insert(['person_key' => $personKey, 'given_names' => trim($contact['given_names']), 'paternal_surname' => $contact['paternal_surname'] ?? null, 'maternal_surname' => $contact['maternal_surname'] ?? null, 'document_type' => $contact['document_type'], 'document_number' => $number, 'email' => $contact['email'] ?? null, 'phone' => $contact['phone'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
                        } elseif (empty($person->email) && ! empty($contact['email'])) {
                            $db->table('gestion_people')->where('person_key', $personKey)->update(['email' => $contact['email'], 'updated_at' => now()]);
                        }
                        $guardian = $db->table('gestion_guardians')->where('person_key', $personKey)->lockForUpdate()->first();
                        $guardianKey = $guardian->guardian_key ?? (string) Str::ulid();
                        if (! $guardian) {
                            $db->table('gestion_guardians')->insert(['guardian_key' => $guardianKey, 'person_key' => $personKey, 'created_at' => now(), 'updated_at' => now()]);
                        }
                        if ($db->table('gestion_student_guardians')->where('student_key', $studentKey)->where('guardian_key', $guardianKey)->whereNull('effective_until')->exists() || $db->table('gestion_student_guardians')->where('student_key', $studentKey)->where($flags[$contact['role']], true)->whereNull('effective_until')->exists()) {
                            throw ValidationException::withMessages(["guardians.$index" => 'Ya existe un vínculo para esta persona o función. Vuelve a abrir la ficha.']);
                        }
                        $linkKey = (string) Str::ulid();
                        $db->table('gestion_student_guardians')->insert(['student_guardian_key' => $linkKey, 'student_key' => $studentKey, 'guardian_key' => $guardianKey, 'relationship_label' => $contact['relationship_label'] ?? null, 'is_primary_contact' => $contact['role'] === 'primary', 'is_alternate_contact' => $contact['role'] === 'alternate', 'is_emergency_contact' => $contact['role'] === 'emergency', 'effective_from' => $today, 'created_at' => now()]);
                        $this->insertGuardianProfile($db, $linkKey, $contact['profile'] ?? null);
                        $before = null;
                    } else {
                        $linkKey = $link->student_guardian_key;
                        $profileBefore = $db->getSchemaBuilder()->hasTable('gestion_guardian_contact_profiles') ? $db->table('gestion_guardian_contact_profiles')->where('student_guardian_key', $linkKey)->first() : null;
                        $personFields = ['given_names', 'paternal_surname', 'maternal_surname', 'document_type', 'document_number', 'email', 'phone'];
                        $profileFields = ['declared_nationality', 'address_line', 'education_level', 'occupation', 'work_schedule'];
                        if (isset($contact['original'])) {
                            foreach (array_merge($personFields, ['relationship_label'], $profileFields) as $field) {
                                $current = in_array($field, $personFields, true) ? ($person->{$field} ?? '') : ($field === 'relationship_label' ? ($link->relationship_label ?? '') : ($profileBefore->{$field} ?? ''));
                                if ((string) $current !== ($contact['original'][$field] ?? '')) {
                                    throw ValidationException::withMessages(["guardians.$index" => 'Los datos del apoderado cambiaron. Vuelve a abrir la ficha.']);
                                }
                            }
                        }
                        $before = ['person' => array_intersect_key((array) $person, array_flip([...$personFields, 'first_given_name', 'other_given_names'])), 'relationship_label' => $link->relationship_label, 'profile' => $profileBefore];
                        $personChanges = ['given_names' => trim($contact['given_names']), 'paternal_surname' => $contact['paternal_surname'] ?? null, 'maternal_surname' => $contact['maternal_surname'] ?? null, 'document_type' => $contact['document_type'], 'document_number' => $number, 'email' => $contact['email'] ?? null, 'phone' => $contact['phone'] ?? null, 'updated_at' => now()];
                        if (trim($contact['given_names']) !== $person->given_names) {
                            $personChanges['first_given_name'] = null;
                            $personChanges['other_given_names'] = null;
                        }
                        $db->table('gestion_people')->where('person_key', $person->person_key)->update($personChanges);
                        $db->table('gestion_student_guardians')->where('student_guardian_key', $linkKey)->update(['relationship_label' => $contact['relationship_label'] ?? null]);
                        if ($db->getSchemaBuilder()->hasTable('gestion_guardian_contact_profiles')) {
                            $db->table('gestion_guardian_contact_profiles')->updateOrInsert(['student_guardian_key' => $linkKey], [...($contact['profile'] ?? []), 'updated_at' => now(), 'created_at' => $profileBefore->created_at ?? now()]);
                        }
                    }
                    $affectedGuardianPeople[] = $link ? $person->person_key : $personKey;
                    $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.guardian_details_updated', 'target_type' => 'student', 'target_key' => $studentKey, 'metadata_json' => json_encode(['student_guardian_key' => $linkKey, 'before' => $before], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'ip_address' => $request->ip(), 'occurred_at' => now()]);
                }

                // El titular puede compartir su ficha con hermanos. Sincronizar únicamente
                // vínculos principales vigentes dentro de esta misma base escolar.
                $contacts = $db->table('gestion_student_guardians as link')
                    ->join('gestion_guardians as guardian', 'guardian.guardian_key', '=', 'link.guardian_key')
                    ->join('gestion_people as contact', 'contact.person_key', '=', 'guardian.person_key')
                    ->join('gestion_students as student', 'student.student_key', '=', 'link.student_key')
                    ->join('gestion_people as child', 'child.person_key', '=', 'student.person_key')
                    ->whereIn('contact.person_key', array_unique($affectedGuardianPeople))
                    ->where('link.is_primary_contact', true)->where('link.effective_from', '<=', $today)
                    ->where(function ($query) use ($today): void {
                        $query->whereNull('link.effective_until')->orWhere('link.effective_until', '>', $today);
                    })
                    ->get(['student.student_key', 'child.person_key', 'child.phone as previous_phone', 'contact.phone as contact_phone']);
                foreach ($contacts as $contact) {
                    if ($contact->previous_phone === $contact->contact_phone) {
                        continue;
                    }
                    $db->table('gestion_people')->where('person_key', $contact->person_key)->update(['phone' => $contact->contact_phone, 'updated_at' => now()]);
                    $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.student_phone_synced', 'target_type' => 'student', 'target_key' => $contact->student_key, 'metadata_json' => json_encode(['previous_phone' => $contact->previous_phone], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'ip_address' => $request->ip(), 'occurred_at' => now()]);
                }

                return ['updated' => count($data['guardians']), 'reassigned' => $reassigned];
            });
        });
    }

    private function reassignGuardianRole(ConnectionInterface $db, string $studentKey, object $source, string $personKey, string $flag, string $today): string
    {
        $targetGuardian = $db->table('gestion_guardians')->where('person_key', $personKey)->lockForUpdate()->first();
        $targetGuardianKey = $targetGuardian->guardian_key ?? (string) Str::ulid();
        if (! $targetGuardian) {
            $db->table('gestion_guardians')->insert(['guardian_key' => $targetGuardianKey, 'person_key' => $personKey, 'created_at' => now(), 'updated_at' => now()]);
        }
        $target = $db->table('gestion_student_guardians')->where('student_key', $studentKey)->where('guardian_key', $targetGuardianKey)->where(function ($query) use ($today): void {
            $query->whereNull('effective_until')->orWhere('effective_until', '>', $today);
        })->lockForUpdate()->first();
        if ($target && ($target->effective_from > $today || $target->effective_until !== null || $target->{$flag})) {
            throw ValidationException::withMessages(['guardian' => 'El vínculo de destino cambió. Vuelve a abrir la ficha.']);
        }
        $flagNames = ['is_primary_contact', 'is_alternate_contact', 'is_emergency_contact'];
        $remaining = [];
        foreach ($flagNames as $name) {
            $remaining[$name] = $name === $flag ? false : (bool) $source->{$name};
        }
        $readProfile = function (string $key) use ($db): ?array {
            if (! $db->getSchemaBuilder()->hasTable('gestion_guardian_contact_profiles')) {
                return null;
            }
            $profile = $db->table('gestion_guardian_contact_profiles')->where('student_guardian_key', $key)->first(['declared_nationality', 'address_line', 'education_level', 'occupation', 'work_schedule']);

            return $profile ? (array) $profile : null;
        };
        $advance = function (object $old, array $roles, bool $keep) use ($db, $studentKey, $today, $readProfile): ?string {
            if ($old->effective_from === $today) {
                $db->table('gestion_student_guardians')->where('student_guardian_key', $old->student_guardian_key)->update([...$roles, ...($keep ? [] : ['effective_until' => $today])]);

                return $keep ? $old->student_guardian_key : null;
            }
            $db->table('gestion_student_guardians')->where('student_guardian_key', $old->student_guardian_key)->update(['effective_until' => CarbonImmutable::parse($today)->subDay()->toDateString()]);
            if (! $keep) {
                return null;
            }
            $key = (string) Str::ulid();
            $db->table('gestion_student_guardians')->insert(['student_guardian_key' => $key, 'student_key' => $studentKey, 'guardian_key' => $old->guardian_key, 'relationship_label' => $old->relationship_label, ...$roles, 'effective_from' => $today, 'created_at' => now()]);
            $this->insertGuardianProfile($db, $key, $readProfile($old->student_guardian_key));

            return $key;
        };
        $advance($source, $remaining, in_array(true, $remaining, true));
        if ($target) {
            $roles = [];
            foreach ($flagNames as $name) {
                $roles[$name] = $name === $flag || (bool) $target->{$name};
            }

            return $advance($target, $roles, true);
        }
        $sameDay = $db->table('gestion_student_guardians')->where('student_key', $studentKey)->where('guardian_key', $targetGuardianKey)->where('effective_from', $today)->where('effective_until', $today)->lockForUpdate()->first();
        if ($sameDay && ! $sameDay->is_primary_contact && ! $sameDay->is_alternate_contact && ! $sameDay->is_emergency_contact) {
            $db->table('gestion_student_guardians')->where('student_guardian_key', $sameDay->student_guardian_key)->update([$flag => true, 'effective_until' => null]);

            return $sameDay->student_guardian_key;
        }
        $key = (string) Str::ulid();
        $roles = [];
        foreach ($flagNames as $name) {
            $roles[$name] = $name === $flag;
        }
        $db->table('gestion_student_guardians')->insert(['student_guardian_key' => $key, 'student_key' => $studentKey, 'guardian_key' => $targetGuardianKey, 'relationship_label' => null, ...$roles, 'effective_from' => $today, 'created_at' => now()]);

        return $key;
    }

    public function createAndLinkGuardian(Request $request, School $school, SchoolDatabaseResolver $resolver, string $studentKey): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $studentKey): array {
            if (! Str::isUlid($studentKey)) {
                abort(404);
            }
            $data = $request->validate(array_merge([
                'given_names' => ['required', 'string', 'max:160', 'regex:/\S/u'],
                'paternal_surname' => ['nullable', 'string', 'max:100'],
                'maternal_surname' => ['nullable', 'string', 'max:100'],
                'email' => ['nullable', 'email:rfc', 'max:255'],
                'phone' => ['nullable', 'string', 'max:40'],
                'document_type' => ['required', 'in:rut,ipe,passport,other'],
                'document_number' => ['required', 'string', 'max:30', 'regex:/\S/u'],
                'relationship_label' => ['nullable', 'string', 'max:80'],
                'effective_from' => ['required', 'date_format:Y-m-d'],
                'is_primary_contact' => ['required', 'boolean'],
                'is_alternate_contact' => ['required', 'boolean'],
                'is_emergency_contact' => ['required', 'boolean'],
            ], $this->guardianProfileRules()));
            $this->ensureGuardianProfileTable($db, $data['profile'] ?? null);
            $number = trim($data['document_number']);
            if ($data['document_type'] === 'rut') {
                if (! preg_match('/\A[0-9.kK\-\s]+\z/u', $number)) {
                    throw ValidationException::withMessages(['document_number' => 'Ingresa un RUN válido.']);
                }
                validator(['run' => $number], ['run' => [new ChileanRut]])->validate();
                $compact = strtoupper((string) preg_replace('/[^0-9K]/i', '', $number));
                $number = (ltrim(substr($compact, 0, -1), '0') ?: '0').'-'.substr($compact, -1);
            }

            return $db->transaction(function () use ($db, $request, $studentKey, $data, $number): array {
                $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first();
                $student = $db->table('gestion_students')->where('student_key', $studentKey)->lockForUpdate()->first();
                if (! $student) {
                    abort(404);
                }
                $duplicate = $data['document_type'] === 'rut'
                    ? $db->table('gestion_people')->where('document_type', 'rut')->pluck('document_number')->contains(static fn (?string $stored): bool => ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', (string) $stored)), '0') === ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', $number)), '0'))
                    : $db->table('gestion_people')->where('document_type', $data['document_type'])->where('document_number', $number)->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages(['document_number' => 'Ya existe una persona con este documento. Busca su ficha antes de continuar.']);
                }
                if ($data['is_primary_contact'] && $db->table('gestion_student_guardians')->where('student_key', $studentKey)->where('is_primary_contact', true)->whereNull('effective_until')->exists()) {
                    throw ValidationException::withMessages(['is_primary_contact' => 'El estudiante ya tiene un contacto principal vigente.']);
                }
                $now = now();
                $personKey = (string) Str::ulid();
                $guardianKey = (string) Str::ulid();
                $linkKey = (string) Str::ulid();
                $db->table('gestion_people')->insert(['person_key' => $personKey, 'given_names' => trim($data['given_names']), 'paternal_surname' => $data['paternal_surname'] ?? null, 'maternal_surname' => $data['maternal_surname'] ?? null, 'email' => $data['email'] ?? null, 'phone' => $data['phone'] ?? null, 'document_type' => $data['document_type'], 'document_number' => $number, 'created_at' => $now, 'updated_at' => $now]);
                $db->table('gestion_guardians')->insert(['guardian_key' => $guardianKey, 'person_key' => $personKey, 'created_at' => $now, 'updated_at' => $now]);
                $db->table('gestion_student_guardians')->insert(['student_guardian_key' => $linkKey, 'student_key' => $studentKey, 'guardian_key' => $guardianKey, 'relationship_label' => $data['relationship_label'] ?? null, 'is_primary_contact' => $data['is_primary_contact'], 'is_alternate_contact' => $data['is_alternate_contact'], 'is_emergency_contact' => $data['is_emergency_contact'], 'effective_from' => $data['effective_from'], 'created_at' => $now]);
                $this->insertGuardianProfile($db, $linkKey, $data['profile'] ?? null);
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.guardian_created_and_linked', 'target_type' => 'student', 'target_key' => $studentKey, 'metadata_json' => null, 'ip_address' => $request->ip(), 'occurred_at' => $now]);

                return ['student_guardian_key' => $linkKey, 'person_key' => $personKey];
            });
        }, 201);
    }

    public function linkGuardian(Request $request, School $school, SchoolDatabaseResolver $resolver, string $studentKey): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $studentKey): array {
            $data = $request->validate(array_merge(['person_key' => ['required', 'ulid'], 'relationship_label' => ['nullable', 'string', 'max:80'], 'effective_from' => ['required', 'date_format:Y-m-d'], 'is_primary_contact' => ['required', 'boolean'], 'is_alternate_contact' => ['sometimes', 'boolean'], 'is_emergency_contact' => ['sometimes', 'boolean']], $this->guardianProfileRules()));
            $this->ensureGuardianProfileTable($db, $data['profile'] ?? null);
            if (! Str::isUlid($studentKey)) {
                abort(404);
            }

            return $db->transaction(function () use ($db, $request, $studentKey, $data): array {
                $student = $db->table('gestion_students')->where('student_key', $studentKey)->lockForUpdate()->first();
                $person = $db->table('gestion_people')->where('person_key', $data['person_key'])->lockForUpdate()->first();
                if (! $student || ! $person) {
                    abort(404);
                }
                if ($student->person_key === $person->person_key) {
                    throw ValidationException::withMessages(['person_key' => 'El estudiante no puede ser su propio apoderado.']);
                }
                $guardian = $db->table('gestion_guardians')->where('person_key', $person->person_key)->first();
                $now = now();
                $guardianKey = $guardian->guardian_key ?? (string) Str::ulid();
                if (! $guardian) {
                    $db->table('gestion_guardians')->insert(['guardian_key' => $guardianKey, 'person_key' => $person->person_key, 'created_at' => $now, 'updated_at' => $now]);
                }
                if ($db->table('gestion_student_guardians')->where('student_key', $studentKey)->where('guardian_key', $guardianKey)->whereNull('effective_until')->exists()) {
                    throw ValidationException::withMessages(['person_key' => 'Esta persona ya está vinculada al estudiante.']);
                }
                if ($data['is_primary_contact'] && $db->table('gestion_student_guardians')->where('student_key', $studentKey)->where('is_primary_contact', true)->whereNull('effective_until')->exists()) {
                    throw ValidationException::withMessages(['is_primary_contact' => 'El estudiante ya tiene un contacto principal vigente.']);
                }
                $key = (string) Str::ulid();
                $db->table('gestion_student_guardians')->insert(['student_guardian_key' => $key, 'student_key' => $studentKey, 'guardian_key' => $guardianKey, 'relationship_label' => $data['relationship_label'] ?? null, 'is_primary_contact' => $data['is_primary_contact'], 'is_alternate_contact' => $data['is_alternate_contact'] ?? false, 'is_emergency_contact' => $data['is_emergency_contact'] ?? false, 'effective_from' => $data['effective_from'], 'created_at' => $now]);
                $this->insertGuardianProfile($db, $key, $data['profile'] ?? null);
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.guardian_linked', 'target_type' => 'student', 'target_key' => $studentKey, 'metadata_json' => null, 'ip_address' => $request->ip(), 'occurred_at' => $now]);

                return ['student_guardian_key' => $key];
            });
        }, 201);
    }

    public function changeGuardian(Request $request, School $school, SchoolDatabaseResolver $resolver, string $studentKey, string $guardianLinkKey): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $studentKey, $guardianLinkKey): array {
            $data = $request->validate(array_merge([
                'effective_on' => ['required', 'date_format:Y-m-d'],
                'relationship_label' => ['nullable', 'string', 'max:80'],
                'is_primary_contact' => ['required', 'boolean'],
                'is_alternate_contact' => ['required', 'boolean'],
                'is_emergency_contact' => ['required', 'boolean'],
            ], $this->guardianProfileRules()));
            $this->ensureGuardianProfileTable($db, $data['profile'] ?? null);

            return $this->reviseGuardianLink($db, $request, $studentKey, $guardianLinkKey, $data);
        });
    }

    public function endGuardian(Request $request, School $school, SchoolDatabaseResolver $resolver, string $studentKey, string $guardianLinkKey): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $studentKey, $guardianLinkKey): array {
            $data = $request->validate(['effective_on' => ['required', 'date_format:Y-m-d']]);

            return $this->reviseGuardianLink($db, $request, $studentKey, $guardianLinkKey, $data, true);
        });
    }

    /** @param array<string, mixed> $data */
    private function reviseGuardianLink(ConnectionInterface $db, Request $request, string $studentKey, string $linkKey, array $data, bool $end = false): array
    {
        if (! Str::isUlid($studentKey) || ! Str::isUlid($linkKey)) {
            abort(404);
        }
        $this->validateNotFuture($db, $data['effective_on']);

        return $db->transaction(function () use ($db, $request, $studentKey, $linkKey, $data, $end): array {
            if (! $db->table('gestion_students')->where('student_key', $studentKey)->lockForUpdate()->first(['student_key'])) {
                abort(404);
            }
            $link = $db->table('gestion_student_guardians')->where('student_key', $studentKey)->where('student_guardian_key', $linkKey)->lockForUpdate()->first();
            if (! $link || $link->effective_until !== null) {
                throw ValidationException::withMessages(['guardian' => 'El vínculo no está vigente o ya fue modificado.']);
            }
            if ($data['effective_on'] <= $link->effective_from) {
                throw ValidationException::withMessages(['effective_on' => 'La fecha debe ser posterior al inicio del vínculo.']);
            }
            if (! $end && $data['is_primary_contact'] && $db->table('gestion_student_guardians')->where('student_key', $studentKey)->where('student_guardian_key', '!=', $linkKey)->where('is_primary_contact', true)->whereNull('effective_until')->exists()) {
                throw ValidationException::withMessages(['is_primary_contact' => 'El estudiante ya tiene un contacto principal vigente.']);
            }
            $previousEnd = CarbonImmutable::parse($data['effective_on'])->subDay()->toDateString();
            $db->table('gestion_student_guardians')->where('student_guardian_key', $linkKey)->update(['effective_until' => $previousEnd]);
            $newKey = null;
            if (! $end) {
                $newKey = (string) Str::ulid();
                $db->table('gestion_student_guardians')->insert([
                    'student_guardian_key' => $newKey, 'student_key' => $studentKey, 'guardian_key' => $link->guardian_key,
                    'relationship_label' => $data['relationship_label'] ?? null, 'is_primary_contact' => $data['is_primary_contact'],
                    'is_alternate_contact' => $data['is_alternate_contact'], 'is_emergency_contact' => $data['is_emergency_contact'],
                    'effective_from' => $data['effective_on'], 'created_at' => now(),
                ]);
                $profile = $data['profile'] ?? null;
                if (! array_key_exists('profile', $data) && $db->getSchemaBuilder()->hasTable('gestion_guardian_contact_profiles')) {
                    $prior = $db->table('gestion_guardian_contact_profiles')->where('student_guardian_key', $linkKey)->first(['declared_nationality', 'address_line', 'education_level', 'occupation', 'work_schedule']);
                    $profile = $prior ? (array) $prior : null;
                }
                $this->insertGuardianProfile($db, $newKey, $profile);
            }
            $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => $end ? 'enrollment.guardian_ended' : 'enrollment.guardian_changed', 'target_type' => 'student', 'target_key' => $studentKey, 'metadata_json' => null, 'ip_address' => $request->ip(), 'occurred_at' => now()]);

            return ['student_guardian_key' => $newKey, 'ended_link_key' => $linkKey];
        });
    }

    /** @return array<string, array<int, string>> */
    private function guardianProfileRules(string $prefix = 'profile'): array
    {
        return [
            $prefix => ['sometimes', 'nullable', 'array:declared_nationality,address_line,education_level,occupation,work_schedule'],
            $prefix.'.declared_nationality' => ['nullable', 'string', 'max:100'],
            $prefix.'.address_line' => ['nullable', 'string', 'max:255'],
            $prefix.'.education_level' => ['nullable', 'string', 'max:100'],
            $prefix.'.occupation' => ['nullable', 'string', 'max:160'],
            $prefix.'.work_schedule' => ['nullable', 'string', 'max:100'],
        ];
    }

    private function ensureGuardianProfileTable(ConnectionInterface $db, mixed $profile): void
    {
        if (is_array($profile) && array_filter($profile, static fn ($value): bool => $value !== null && $value !== '') !== [] && ! $db->getSchemaBuilder()->hasTable('gestion_guardian_contact_profiles')) {
            throw ValidationException::withMessages(['profile' => 'La base de Gestión necesita la actualización de datos de apoderados.']);
        }
    }

    /** @param array<string, mixed>|null $profile */
    private function insertGuardianProfile(ConnectionInterface $db, string $linkKey, ?array $profile): void
    {
        if ($profile === null || array_filter($profile, static fn ($value): bool => $value !== null && $value !== '') === []) {
            return;
        }
        $this->ensureGuardianProfileTable($db, $profile);
        $db->table('gestion_guardian_contact_profiles')->insert(['student_guardian_key' => $linkKey, ...$profile, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function attachGuardianProfiles(ConnectionInterface $db, Collection $guardians): void
    {
        if ($guardians->isEmpty() || ! $db->getSchemaBuilder()->hasTable('gestion_guardian_contact_profiles')) {
            return;
        }
        $profiles = $db->table('gestion_guardian_contact_profiles')->whereIn('student_guardian_key', $guardians->pluck('student_guardian_key'))->get(['student_guardian_key', 'declared_nationality', 'address_line', 'education_level', 'occupation', 'work_schedule'])->keyBy('student_guardian_key');
        foreach ($guardians as $guardian) {
            $guardian->profile = $profiles->get($guardian->student_guardian_key);
        }
    }

    public function historicalReports(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, fn (ConnectionInterface $db): array => ['reports' => (new SigeHistoricalReport)->summaries($db)]);
    }

    public function historicalPreview(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $data = $request->validate(['file' => ['required', 'file', 'max:2048']]);
            $parsed = (new SigeHistoricalReport)->parse((string) file_get_contents($data['file']->getRealPath()), (string) $school->rbd, $school->uuid);
            unset($parsed['rows']);
            $parsed['already_imported'] = $db->table('gestion_historical_enrollment_reports')->where('school_year', $parsed['year'])->where('source_system', 'sige')->where('source_sha256', hex2bin($parsed['sha256']))->exists();
            $parsed['existing_year'] = $db->table('gestion_historical_enrollment_reports')->where('school_year', $parsed['year'])->exists();

            return $parsed;
        });
    }

    public function historicalImport(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school): array {
            $data = $request->validate(['file' => ['required', 'file', 'max:2048'], 'sha256' => ['required', 'regex:/^[a-f0-9]{64}$/'], 'accept_duplicates_excluded' => ['sometimes', 'boolean']]);
            $service = new SigeHistoricalReport;
            $parsed = $service->parse((string) file_get_contents($data['file']->getRealPath()), (string) $school->rbd, $school->uuid);
            if (! hash_equals($parsed['sha256'], $data['sha256'])) {
                throw ValidationException::withMessages(['file' => 'El archivo cambió; vuelve a revisarlo.']);
            }
            if ($parsed['duplicate_count'] > 0 && empty($data['accept_duplicates_excluded'])) {
                throw ValidationException::withMessages(['file' => 'Confirma la revisión de los estudiantes repetidos antes de importar.']);
            }
            $service->save($db, $parsed, $request->user()->uuid, $request->ip());

            return ['year' => $parsed['year'], 'total' => $parsed['total']];
        }, 201);
    }

    public function previewImport(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request): array {
            return $this->assessImport($db, $this->validateImport($request));
        });
    }

    public function import(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request): array {
            $data = $this->validateImport($request);
            $options = $request->validate(['enrollment_kind_code' => ['required', 'in:provisional,definitive']]);

            return $db->transaction(function () use ($db, $request, $data, $options): array {
                // Serializes absent identities as well as duplicate source IDs for this school.
                $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first();
                $db->table('gestion_academic_years')->where('academic_year_key', $data['academic_year_key'])->lockForUpdate()->first();
                $assessment = $this->assessImport($db, $data);
                if ($assessment['requires_review'] > 0) {
                    throw ValidationException::withMessages(['rows' => 'El lote cambió o tiene observaciones; vuelve a revisarlo antes de importar.']);
                }
                $sourceIds = array_map(static fn (array $row): string => trim($row['source_id']), $data['rows']);
                if ($db->table('gestion_enrollment_import_items')->where('source_system', $data['source_system'])->where('academic_year_key', $data['academic_year_key'])->whereIn('source_id', $sourceIds)->exists()) {
                    throw ValidationException::withMessages(['rows' => 'Al menos una fila de origen ya fue importada para este año; requiere conciliación.']);
                }
                $courseCounts = [];
                foreach ($data['rows'] as $row) {
                    $courseCounts[$row['course_key']] = ($courseCounts[$row['course_key']] ?? 0) + 1;
                }
                ksort($courseCounts);
                foreach ($courseCounts as $courseKey => $incoming) {
                    $course = $db->table('gestion_courses')->where('course_key', $courseKey)->where('academic_year_key', $data['academic_year_key'])->where('status', 'active')->lockForUpdate()->first();
                    if (! $course) {
                        throw ValidationException::withMessages(['rows' => 'Un curso ya no está disponible; vuelve a revisar el lote.']);
                    }
                    $occupied = $db->table('gestion_enrollments')->where('course_key', $courseKey)->whereIn('status', ['active', 'enrolled'])->count();
                    if ($course->capacity !== null && $occupied + $incoming > $course->capacity) {
                        throw ValidationException::withMessages(['rows' => 'El lote supera los cupos disponibles de un curso.']);
                    }
                }
                $batch = (string) Str::ulid();
                $now = now();
                $guardianPeople = [];
                foreach ($db->table('gestion_people')->where('document_type', 'rut')->whereNotNull('document_number')->cursor(['person_key', 'document_number']) as $existingPerson) {
                    $identity = ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', $existingPerson->document_number)), '0');
                    $guardianPeople[$identity] = $existingPerson->person_key;
                }
                foreach ($data['rows'] as $row) {
                    $person = (string) Str::ulid();
                    $student = (string) Str::ulid();
                    $enrollment = (string) Str::ulid();
                    $number = trim($row['document_number']);
                    if ($row['document_type'] === 'rut') {
                        $compact = strtoupper((string) preg_replace('/[^0-9K]/i', '', $number));
                        $number = (ltrim(substr($compact, 0, -1), '0') ?: '0').'-'.substr($compact, -1);
                    }
                    $db->table('gestion_people')->insert(['person_key' => $person, 'given_names' => trim($row['given_names']), 'paternal_surname' => $row['paternal_surname'] ?? null, 'maternal_surname' => $row['maternal_surname'] ?? null, 'birth_date' => $row['birth_date'] ?? null, 'document_type' => $row['document_type'], 'document_number' => $number, 'created_at' => $now, 'updated_at' => $now]);
                    if (! empty($row['address_line'])) {
                        $db->table('gestion_person_addresses')->insert(['person_address_key' => (string) Str::ulid(), 'person_key' => $person, 'address_type_code' => 'residential', 'address_line' => trim($row['address_line']), 'commune_code' => ! empty($row['commune_code']) ? trim($row['commune_code']) : null, 'region_code' => ! empty($row['region_code']) ? trim($row['region_code']) : null, 'country_code' => $row['country_code'], 'is_primary' => true, 'effective_from' => null, 'created_at' => $now, 'updated_at' => $now]);
                    }
                    $db->table('gestion_students')->insert(['student_key' => $student, 'person_key' => $person, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
                    foreach ($row['guardians'] ?? [] as $contact) {
                        $compactRun = strtoupper((string) preg_replace('/[^0-9K]/i', '', $contact['document_number']));
                        $identity = ltrim($compactRun, '0');
                        $contactPerson = $guardianPeople[$identity] ?? null;
                        if (! $contactPerson) {
                            $contactPerson = (string) Str::ulid();
                            $canonicalRun = (ltrim(substr($compactRun, 0, -1), '0') ?: '0').'-'.substr($compactRun, -1);
                            $db->table('gestion_people')->insert(['person_key' => $contactPerson, 'given_names' => trim($contact['given_names']), 'document_type' => 'rut', 'document_number' => $canonicalRun, 'phone' => $contact['phone'] ?? null, 'created_at' => $now, 'updated_at' => $now]);
                            $guardianPeople[$identity] = $contactPerson;
                        }
                        $guardianKey = $db->table('gestion_guardians')->where('person_key', $contactPerson)->value('guardian_key');
                        if (! $guardianKey) {
                            $guardianKey = (string) Str::ulid();
                            $db->table('gestion_guardians')->insert(['guardian_key' => $guardianKey, 'person_key' => $contactPerson, 'created_at' => $now, 'updated_at' => $now]);
                        }
                        $linkKey = (string) Str::ulid();
                        $db->table('gestion_student_guardians')->insert(['student_guardian_key' => $linkKey, 'student_key' => $student, 'guardian_key' => $guardianKey, 'relationship_label' => $contact['relationship_label'] ?? null, 'is_primary_contact' => $contact['is_primary_contact'], 'is_alternate_contact' => $contact['is_alternate_contact'], 'is_emergency_contact' => $contact['is_emergency_contact'], 'effective_from' => $contact['effective_from'], 'created_at' => $now]);
                        $this->insertGuardianProfile($db, $linkKey, $contact['profile'] ?? null);
                    }
                    $db->table('gestion_enrollments')->insert(['enrollment_key' => $enrollment, 'academic_year_key' => $data['academic_year_key'], 'course_key' => $row['course_key'], 'student_key' => $student, 'enrolled_on' => $row['enrolled_on'], 'started_on' => $row['started_on'], 'enrollment_kind_code' => $options['enrollment_kind_code'], 'status' => 'active', 'recorded_by_platform_user_uuid' => $request->user()->uuid, 'created_at' => $now, 'updated_at' => $now]);
                    if (! empty($row['profile'])) {
                        $db->table('gestion_enrollment_profiles')->insert(['enrollment_key' => $enrollment, ...$row['profile'], 'created_at' => $now, 'updated_at' => $now]);
                    }
                    $db->table('gestion_enrollment_course_periods')->insert(['enrollment_course_period_key' => (string) Str::ulid(), 'enrollment_key' => $enrollment, 'course_key' => $row['course_key'], 'effective_from' => $row['started_on'], 'recorded_by_platform_user_uuid' => $request->user()->uuid, 'recorded_at' => $now]);
                    $db->table('gestion_enrollment_status_events')->insert(['enrollment_status_event_key' => (string) Str::ulid(), 'enrollment_key' => $enrollment, 'status_code' => 'active', 'effective_on' => $row['started_on'], 'recorded_by_platform_user_uuid' => $request->user()->uuid, 'recorded_at' => $now]);
                    $db->table('gestion_enrollment_import_items')->insert(['import_item_key' => (string) Str::ulid(), 'batch_key' => $batch, 'source_system' => $data['source_system'], 'source_id' => trim($row['source_id']), 'academic_year_key' => $data['academic_year_key'], 'enrollment_key' => $enrollment, 'enrollment_date_origin' => $row['enrollment_date_origin'], 'imported_by_platform_user_uuid' => $request->user()->uuid, 'imported_at' => $now]);
                }
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.imported', 'target_type' => 'import_batch', 'target_key' => $batch, 'metadata_json' => json_encode(['rows' => count($data['rows'])], JSON_THROW_ON_ERROR), 'ip_address' => $request->ip(), 'occurred_at' => $now]);

                return ['batch_key' => $batch, 'imported' => count($data['rows'])];
            });
        }, 201);
    }

    /** @return array<string, mixed> */
    private function validateImport(Request $request): array
    {
        $data = $request->validate([
            'academic_year_key' => ['required', 'ulid'],
            'source_system' => ['sometimes', 'required', 'string', 'max:40', 'regex:/\A[a-z0-9][a-z0-9_-]*\z/'],
            'default_enrolled_on' => ['nullable', 'date_format:Y-m-d'],
            'rows' => ['required', 'array', 'min:1', 'max:250'],
            'rows.*' => ['required', 'array:source_id,given_names,paternal_surname,maternal_surname,document_type,document_number,birth_date,address_line,commune_code,region_code,country_code,course_key,enrolled_on,started_on,source_status,guardians,profile'],
        ]);

        $data['source_system'] ??= 'mateo_laravel';
        foreach ($data['rows'] as &$row) {
            $fromFile = isset($row['enrolled_on']) && (! is_string($row['enrolled_on']) || trim($row['enrolled_on']) !== '');
            $row['enrollment_date_origin'] = $fromFile ? 'source_file' : 'common_date';
            if (! $fromFile) {
                $row['enrolled_on'] = $data['default_enrolled_on'] ?? null;
            }
        }
        unset($row);

        return $data;
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function assessImport(ConnectionInterface $db, array $data): array
    {
        if (! $db->getSchemaBuilder()->hasColumn('gestion_enrollment_import_items', 'enrollment_date_origin')) {
            throw ValidationException::withMessages(['source' => 'La base de Gestión necesita la actualización de procedencia de fechas de matrícula.']);
        }
        if (! array_is_list($data['rows'])) {
            throw ValidationException::withMessages(['rows' => 'Las filas deben enviarse como una lista.']);
        }
        $year = $db->table('gestion_academic_years')->where('academic_year_key', $data['academic_year_key'])->first(['academic_year_key', 'year_number', 'status']);
        if (! $year || ! in_array($year->status, ['preparation', 'active'], true)) {
            throw ValidationException::withMessages(['academic_year_key' => 'Selecciona un año escolar disponible del colegio.']);
        }
        $courses = $db->table('gestion_courses')->where('academic_year_key', $year->academic_year_key)->where('status', 'active')->pluck('course_key')->all();
        $normalize = static function (string $type, string $number): string {
            if ($type === 'rut') {
                return ltrim(strtoupper((string) preg_replace('/[^0-9K]/i', '', $number)), '0');
            }

            return mb_strtoupper(trim($number));
        };
        $existing = [];
        $ambiguousDocuments = [];
        foreach ($db->table('gestion_people')->whereNotNull('document_type')->whereNotNull('document_number')->cursor(['person_key', 'document_type', 'document_number', 'given_names', 'paternal_surname', 'maternal_surname', 'phone']) as $person) {
            $identity = $person->document_type.':'.$normalize($person->document_type, $person->document_number);
            if (isset($existing[$identity])) {
                $ambiguousDocuments[$identity] = true;
            }
            $existing[$identity] = $person;
        }
        $sourceIds = [];
        foreach ($data['rows'] as $row) {
            if (isset($row['source_id']) && is_string($row['source_id']) && trim($row['source_id']) !== '') {
                $sourceIds[] = trim($row['source_id']);
            }
        }
        $alreadyImported = array_fill_keys($db->table('gestion_enrollment_import_items')->where('source_system', $data['source_system'])->where('academic_year_key', $year->academic_year_key)->whereIn('source_id', $sourceIds)->pluck('source_id')->all(), true);
        $seen = [];
        $seenSourceIds = [];
        $guardianIdentities = [];
        $studentIdentities = [];
        foreach ($data['rows'] as $item) {
            if (is_string($item['document_type'] ?? null) && is_string($item['document_number'] ?? null) && trim($item['document_number']) !== '') {
                $studentIdentities[$item['document_type'].':'.$normalize($item['document_type'], $item['document_number'])] = true;
            }
        }
        $results = [];
        foreach ($data['rows'] as $index => $row) {
            $errors = [];
            $check = validator($row, [
                'source_id' => ['required', 'string', 'max:80'],
                'given_names' => ['required', 'string', 'max:160', 'regex:/\S/u'],
                'paternal_surname' => ['nullable', 'string', 'max:100'],
                'maternal_surname' => ['nullable', 'string', 'max:100'],
                'document_type' => ['required', 'in:rut,ipe,passport,other'],
                'document_number' => ['required', 'string', 'max:30', 'regex:/\S/u'],
                'birth_date' => ['nullable', 'date_format:Y-m-d'],
                'address_line' => ['nullable', 'string', 'max:255', 'regex:/\S/u'],
                'commune_code' => ['nullable', 'string', 'max:30'],
                'region_code' => ['nullable', 'string', 'max:30'],
                'country_code' => ['nullable', 'required_with:address_line', 'string', 'regex:/\A[A-Z]{2,3}\z/'],
                'course_key' => ['required', 'ulid'],
                'enrolled_on' => ['required', 'date_format:Y-m-d'],
                'started_on' => ['required', 'date_format:Y-m-d'],
                'source_status' => ['required', 'in:active,withdrawn'],
                'profile' => ['nullable', 'array:declared_sex,declared_nationality,declared_commune,previous_school,lives_with,sibling_count,siblings_courses,is_new_student'],
                'profile.declared_sex' => ['nullable', 'string', 'max:30'],
                'profile.declared_nationality' => ['nullable', 'string', 'max:100'],
                'profile.declared_commune' => ['nullable', 'string', 'max:100'],
                'profile.previous_school' => ['nullable', 'string', 'max:160'],
                'profile.lives_with' => ['nullable', 'string', 'max:160'],
                'profile.sibling_count' => ['nullable', 'integer', 'min:0', 'max:65535'],
                'profile.siblings_courses' => ['nullable', 'string', 'max:160'],
                'profile.is_new_student' => ['nullable', 'boolean'],
            ]);
            if ($check->fails()) {
                $errors[] = 'Revisa los campos obligatorios y el formato de fechas.';
            }
            if (! empty($row['profile']) && ! $db->getSchemaBuilder()->hasTable('gestion_enrollment_profiles')) {
                $errors[] = 'La base de Gestión necesita la actualización de ficha de matrícula.';
            }
            if (empty($row['address_line']) && (! empty($row['commune_code']) || ! empty($row['region_code']) || ! empty($row['country_code']))) {
                $errors[] = 'Indica el domicilio para registrar comuna o región.';
            }
            $guardians = $row['guardians'] ?? [];
            $guardianCheck = validator(['guardians' => $guardians], array_merge([
                'guardians' => ['array', 'max:3'],
                'guardians.*' => ['required', 'array:given_names,document_number,phone,relationship_label,effective_from,is_primary_contact,is_alternate_contact,is_emergency_contact,profile'],
                'guardians.*.given_names' => ['required', 'string', 'max:160', 'regex:/\S/u'],
                'guardians.*.document_number' => ['bail', 'required', 'string', 'max:30', 'regex:/\A[0-9.kK\-\s]+\z/u', new ChileanRut],
                'guardians.*.phone' => ['nullable', 'string', 'max:40'],
                'guardians.*.relationship_label' => ['nullable', 'string', 'max:80'],
                'guardians.*.effective_from' => ['required', 'date_format:Y-m-d'],
                'guardians.*.is_primary_contact' => ['required', 'boolean'],
                'guardians.*.is_alternate_contact' => ['required', 'boolean'],
                'guardians.*.is_emergency_contact' => ['required', 'boolean'],
            ], $this->guardianProfileRules('guardians.*.profile')));
            if ($guardianCheck->fails() || ! is_array($guardians) || ! array_is_list($guardians)) {
                $errors[] = 'Revisa los datos y la fecha de vigencia de los contactos.';
            } else {
                $rowGuardians = [];
                $primaryContacts = 0;
                foreach ($guardians as $guardian) {
                    if (! empty($guardian['profile']) && ! $db->getSchemaBuilder()->hasTable('gestion_guardian_contact_profiles')) {
                        $errors[] = 'La base de Gestión necesita la actualización de datos de apoderados.';
                    }
                    $key = 'rut:'.$normalize('rut', $guardian['document_number']);
                    $name = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $guardian['given_names'])));
                    $phone = trim($guardian['phone'] ?? '');
                    if (isset($rowGuardians[$key]) || isset($studentIdentities[$key])) {
                        $errors[] = 'Un contacto está duplicado o coincide con un estudiante del lote.';
                    }
                    $rowGuardians[$key] = true;
                    $primaryContacts += (int) (bool) $guardian['is_primary_contact'];
                    if (isset($guardianIdentities[$key]) && $guardianIdentities[$key] !== [$name, $phone]) {
                        $errors[] = 'Un contacto tiene datos diferentes en el lote; requiere conciliación.';
                    }
                    $guardianIdentities[$key] = [$name, $phone];
                    if (isset($existing[$key])) {
                        $person = $existing[$key];
                        $existingName = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', implode(' ', array_filter([$person->given_names, $person->paternal_surname, $person->maternal_surname])))));
                        if (isset($ambiguousDocuments[$key]) || $existingName !== $name || ($phone !== '' && trim($person->phone ?? '') !== $phone)) {
                            $errors[] = 'Un contacto existente tiene datos diferentes; requiere conciliación.';
                        }
                    }
                    if (! $guardian['is_primary_contact'] && ! $guardian['is_alternate_contact'] && ! $guardian['is_emergency_contact']) {
                        $errors[] = 'Selecciona al menos una función para cada contacto.';
                    }
                }
                if ($primaryContacts > 1) {
                    $errors[] = 'Solo puede haber un contacto principal.';
                }
            }
            if (! in_array($row['course_key'] ?? null, $courses, true)) {
                $errors[] = 'El curso no pertenece al año seleccionado o no está activo.';
            }
            if (isset($row['started_on']) && is_string($row['started_on']) && $row['started_on'] !== '' && substr($row['started_on'], 0, 4) !== (string) $year->year_number) {
                $errors[] = 'El inicio no corresponde al año seleccionado.';
            }
            if (($row['source_status'] ?? null) === 'withdrawn') {
                $errors[] = 'El retiro requiere fecha, motivo y revisión antes de importar.';
            }
            if (isset($row['enrolled_on']) && is_string($row['enrolled_on']) && $row['enrolled_on'] > $this->schoolToday($db)) {
                $errors[] = 'La fecha de matrícula no puede ser futura.';
            }
            if (isset($row['birth_date']) && is_string($row['birth_date']) && $row['birth_date'] > $this->schoolToday($db)) {
                $errors[] = 'La fecha de nacimiento no puede ser futura.';
            }
            if (isset($row['source_id']) && is_string($row['source_id']) && trim($row['source_id']) !== '') {
                $sourceId = trim($row['source_id']);
                if (isset($seenSourceIds[$sourceId])) {
                    $errors[] = 'El identificador de origen aparece más de una vez en el lote.';
                }
                if (isset($alreadyImported[$sourceId])) {
                    $errors[] = 'El identificador de origen ya fue importado para este año.';
                }
                $seenSourceIds[$sourceId] = true;
            }
            $type = $row['document_type'] ?? '';
            $number = $row['document_number'] ?? '';
            if (is_string($type) && is_string($number) && $type !== '' && trim($number) !== '') {
                if ($type === 'rut' && (! preg_match('/\A[0-9.kK\-\s]+\z/u', $number) || validator(['run' => $number], ['run' => [new ChileanRut]])->fails())) {
                    $errors[] = 'El RUN no es válido.';
                }
                $identity = $type.':'.$normalize($type, $number);
                if (isset($seen[$identity])) {
                    $errors[] = 'El documento aparece más de una vez en el lote.';
                }
                if (isset($existing[$identity])) {
                    $errors[] = 'Existe una persona con este documento; requiere conciliación.';
                }
                $seen[$identity] = true;
            }
            $contactSummary = [];
            if (! $guardianCheck->fails() && is_array($guardians) && array_is_list($guardians)) {
                foreach ($guardians as $guardian) {
                    $contactSummary[] = ['given_names' => $guardian['given_names'], 'is_primary_contact' => (bool) $guardian['is_primary_contact'], 'is_alternate_contact' => (bool) $guardian['is_alternate_contact'], 'is_emergency_contact' => (bool) $guardian['is_emergency_contact'], 'effective_from' => $guardian['effective_from']];
                }
            }
            $results[] = ['row' => $index + 1, 'enrollment_date_origin' => $row['enrollment_date_origin'], 'enrolled_on' => $row['enrolled_on'], 'guardians' => $contactSummary, 'issues' => array_values(array_unique($errors))];
        }

        return ['rows' => $results, 'total' => count($results), 'source_date_count' => count(array_filter($results, static fn (array $row): bool => $row['enrollment_date_origin'] === 'source_file')), 'common_date_count' => count(array_filter($results, static fn (array $row): bool => $row['enrollment_date_origin'] === 'common_date' && $row['enrolled_on'] !== null)), 'requires_review' => count(array_filter($results, static fn (array $row): bool => $row['issues'] !== [])), 'writes_performed' => false];
    }

    public function records(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request): array {
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'course_key' => ['nullable', 'ulid'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000']]);
            if (! $db->table('gestion_academic_years')->where('academic_year_key', $data['academic_year_key'])->exists()) {
                throw ValidationException::withMessages(['academic_year_key' => 'Selecciona un año escolar del colegio.']);
            }
            if (! empty($data['course_key']) && ! $db->table('gestion_courses')->where('course_key', $data['course_key'])->where('academic_year_key', $data['academic_year_key'])->exists()) {
                throw ValidationException::withMessages(['course_key' => 'Selecciona un curso del año escolar.']);
            }
            $query = $db->table('gestion_enrollments as enrollment')
                ->join('gestion_students as student', 'student.student_key', '=', 'enrollment.student_key')
                ->join('gestion_people as person', 'person.person_key', '=', 'student.person_key')
                ->join('gestion_courses as course', 'course.course_key', '=', 'enrollment.course_key')
                ->where('enrollment.academic_year_key', $data['academic_year_key']);
            if (! empty($data['course_key'])) {
                $query->where('enrollment.course_key', $data['course_key']);
            }
            $fields = ['enrollment.enrollment_key', 'enrollment.student_key', 'enrollment.course_key', 'enrollment.enrolled_on', 'enrollment.started_on', 'enrollment.status', 'enrollment.enrollment_kind_code', 'person.given_names', 'person.paternal_surname', 'person.maternal_surname', 'person.document_type', 'person.document_number', 'course.name as course_name'];
            if ($db->getSchemaBuilder()->hasTable('gestion_enrollment_profiles')) {
                $query->leftJoin('gestion_enrollment_profiles as profile', 'profile.enrollment_key', '=', 'enrollment.enrollment_key');
                $fields[] = 'profile.declared_sex';
            }
            $summary = null;
            if (! empty($data['course_key']) && (int) ($data['page'] ?? 1) === 1) {
                $summaryFields = ['enrollment.student_key', 'enrollment.status'];
                if ($db->getSchemaBuilder()->hasColumn('gestion_people', 'birth_date')) {
                    $summaryFields[] = 'person.birth_date';
                }
                if ($db->getSchemaBuilder()->hasTable('gestion_enrollment_profiles')) {
                    $summaryFields[] = 'profile.declared_sex';
                }
                $summaryRecords = (clone $query)->get($summaryFields);
                $summary = app(CourseEnrollmentSummary::class)->summarize($summaryRecords, $this->schoolToday($db));
            }
            $rows = $query->orderBy('person.paternal_surname')->orderBy('person.given_names')->orderBy('enrollment.enrollment_key')
                ->paginate(25, $fields);

            return ['records' => $rows, 'course_summary' => $summary];
        }, 200, true);
    }

    public function courseListDocument(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request): array {
            $data = $request->validate(['academic_year_key' => ['required', 'ulid'], 'course_key' => ['required', 'ulid']]);

            return $db->transaction(function () use ($db, $request, $data): array {
                $course = $db->table('gestion_courses as course')
                    ->join('gestion_academic_years as year', 'year.academic_year_key', '=', 'course.academic_year_key')
                    ->join('gestion_establishments as school', 'school.establishment_key', '=', 'year.establishment_key')
                    ->where('course.course_key', $data['course_key'])->where('year.academic_year_key', $data['academic_year_key'])
                    ->first(['course.name as course_name', 'year.year_number', 'school.official_name as school_name', 'school.rbd']);
                if (! $course) {
                    throw ValidationException::withMessages(['course_key' => 'Selecciona un curso del año escolar.']);
                }
                $students = $db->table('gestion_enrollments as enrollment')
                    ->join('gestion_students as student', 'student.student_key', '=', 'enrollment.student_key')
                    ->join('gestion_people as person', 'person.person_key', '=', 'student.person_key')
                    ->where('enrollment.academic_year_key', $data['academic_year_key'])->where('enrollment.course_key', $data['course_key'])
                    ->whereIn('enrollment.status', ['active', 'enrolled'])
                    ->orderBy('person.paternal_surname')->orderBy('person.maternal_surname')->orderBy('person.given_names')->orderBy('enrollment.enrollment_key')
                    ->get(['person.given_names', 'person.paternal_surname', 'person.maternal_surname', 'person.document_type', 'person.document_number']);
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.course_list_prepared', 'target_type' => 'course', 'target_key' => $data['course_key'], 'metadata_json' => json_encode(['academic_year_key' => $data['academic_year_key'], 'count' => $students->count()], JSON_THROW_ON_ERROR), 'ip_address' => $request->ip(), 'occurred_at' => now()]);

                return ['course' => $course, 'students' => $students, 'issued_on' => $this->schoolToday($db)];
            });
        });
    }

    public function show(Request $request, School $school, SchoolDatabaseResolver $resolver, string $enrollmentKey): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($enrollmentKey): array {
            if (! Str::isUlid($enrollmentKey)) {
                abort(404);
            }
            $record = $db->table('gestion_enrollments as enrollment')
                ->join('gestion_students as student', 'student.student_key', '=', 'enrollment.student_key')
                ->join('gestion_people as person', 'person.person_key', '=', 'student.person_key')
                ->join('gestion_courses as course', 'course.course_key', '=', 'enrollment.course_key')
                ->join('gestion_academic_years as year', 'year.academic_year_key', '=', 'enrollment.academic_year_key')
                ->join('gestion_establishments as school', 'school.establishment_key', '=', 'year.establishment_key')
                ->where('enrollment.enrollment_key', $enrollmentKey)->first([
                    'enrollment.enrollment_key', 'enrollment.student_key', 'enrollment.course_key', 'enrollment.enrollment_number',
                    'enrollment.enrolled_on', 'enrollment.started_on', 'enrollment.ended_on', 'enrollment.exit_reason', 'enrollment.status', 'enrollment.enrollment_kind_code',
                    'person.given_names', 'person.first_given_name', 'person.other_given_names', 'person.paternal_surname', 'person.maternal_surname', 'person.document_type', 'person.document_number', 'person.birth_date', 'person.email', 'person.phone',
                    'course.name as course_name', 'year.year_number', 'year.starts_on as year_starts_on', 'year.ends_on as year_ends_on', 'school.official_name as school_name', 'school.rbd',
                ]);
            if (! $record) {
                abort(404);
            }
            $record->enrollment_date_origin = $this->importedEnrollmentDateOrigin($db, $enrollmentKey);
            $today = $this->schoolToday($db);
            $guardians = $db->table('gestion_student_guardians as link')
                ->join('gestion_guardians as guardian', 'guardian.guardian_key', '=', 'link.guardian_key')
                ->join('gestion_people as person', 'person.person_key', '=', 'guardian.person_key')
                ->where('link.student_key', $record->student_key)->where('link.effective_from', '<=', $today)->where(function ($query) use ($today): void {
                    $query->whereNull('link.effective_until')->orWhere('link.effective_until', '>=', $today);
                })
                ->orderByDesc('link.is_primary_contact')->get(['link.student_guardian_key', 'link.relationship_label', 'link.is_primary_contact', 'link.is_alternate_contact', 'link.is_emergency_contact', 'link.effective_from', 'person.given_names', 'person.paternal_surname', 'person.maternal_surname', 'person.document_type', 'person.document_number', 'person.email', 'person.phone']);
            $this->attachGuardianProfiles($db, $guardians);

            $address = $db->table('gestion_person_addresses')->where('person_key', function ($query) use ($record): void {
                $query->select('person_key')->from('gestion_students')->where('student_key', $record->student_key);
            })->where('is_primary', true)->orderByDesc('created_at')->first(['address_line', 'commune_code', 'region_code']);

            $profile = $db->getSchemaBuilder()->hasTable('gestion_enrollment_profiles')
                ? $db->table('gestion_enrollment_profiles')->where('enrollment_key', $enrollmentKey)->first(['declared_sex', 'declared_nationality', 'declared_commune', 'previous_school', 'lives_with', 'sibling_count', 'siblings_courses', 'is_new_student'])
                : null;

            return ['record' => $record, 'guardians' => $guardians, 'address' => $address, 'profile' => $profile];
        }, 200, true);
    }

    public function readHealth(Request $request, School $school, SchoolDatabaseResolver $resolver, string $enrollmentKey): JsonResponse
    {
        $this->authorizeHealth($request, $school);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $enrollmentKey): array {
            $enrollment = $this->healthEnrollment($db, $enrollmentKey);
            $health = $this->healthStore()->read($db, $school->uuid, $enrollment->student_key, $request->user()->uuid, $this->schoolToday($db));
            $reviewed = $health !== null && ($health['reviewed_academic_year_key'] ?? null) === $enrollment->academic_year_key;
            if ($health !== null) {
                unset($health['reviewed_academic_year_key']);
            }

            return ['health' => $health, 'reviewed_for_academic_year' => $reviewed];
        }, 200, true);
    }

    public function saveHealth(Request $request, School $school, SchoolDatabaseResolver $resolver, string $enrollmentKey): JsonResponse
    {
        $this->authorizeHealth($request, $school);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $enrollmentKey): array {
            $data = $request->validate([
                'health' => ['required', 'array:allergies,allergies_status,treatments,treatments_status,medications,medications_status,physical_activity,physical_activity_status,health_insurance,insurer,health_center,food_adjustments,medication_instructions,emergency_instructions,support_need_status,support_notes,pie_reported'],
                'health.allergies' => ['nullable', 'string', 'max:1000'],
                'health.allergies_status' => ['nullable', 'in:yes,no'],
                'health.treatments' => ['nullable', 'string', 'max:1000'],
                'health.treatments_status' => ['nullable', 'in:yes,no'],
                'health.medications' => ['nullable', 'string', 'max:1000'],
                'health.medications_status' => ['nullable', 'in:yes,no'],
                'health.physical_activity' => ['nullable', 'string', 'max:1000'],
                'health.physical_activity_status' => ['nullable', 'in:yes,no'],
                'health.health_insurance' => ['nullable', 'string', 'max:100'],
                'health.insurer' => ['nullable', 'string', 'max:160'],
                'health.health_center' => ['nullable', 'string', 'max:160'],
                'health.food_adjustments' => ['nullable', 'string', 'max:1000'],
                'health.medication_instructions' => ['nullable', 'string', 'max:1000'],
                'health.emergency_instructions' => ['nullable', 'string', 'max:1000'],
                'health.support_need_status' => ['nullable', 'in:yes,no'],
                'health.support_notes' => ['nullable', 'string', 'max:1000'],
                'health.pie_reported' => ['nullable', 'in:yes,no'],
            ]);
            $enrollment = $this->healthEnrollment($db, $enrollmentKey);
            $data['health']['reviewed_academic_year_key'] = $enrollment->academic_year_key;
            $date = $this->schoolToday($db);
            $key = $this->healthStore()->createVersion($db, $school->uuid, $enrollment->student_key, $request->user()->uuid, $date, (string) config('enrollment-health.key_version'), $data['health']);

            return ['health_record_key' => $key];
        }, 201, true);
    }

    public function readPieSupport(Request $request, School $school, SchoolDatabaseResolver $resolver, string $enrollmentKey): JsonResponse
    {
        $grant = $school->status === 'active' && DB::table('school_memberships as membership')->join('school_membership_roles as role', 'role.membership_id', '=', 'membership.id')
            ->where('membership.school_id', $school->id)->where('membership.user_id', $request->user()->id)
            ->where('membership.status', 'active')->whereIn('role.role_key', ['teacher', 'asipro'])->exists();
        $enabled = DB::table('school_modules as installation')->join('platform_modules as module', 'module.id', '=', 'installation.platform_module_id')
            ->where('installation.school_id', $school->id)->where('installation.module_key', 'enrollment')->where('module.module_key', 'enrollment')
            ->whereIn('module.status', ['available', 'experimental'])->where('installation.status', 'enabled')->where('installation.is_enabled', true)->exists();
        abort_unless($grant && $enabled && in_array($school->uuid, config('enrollment-health.enabled_schools', []), true), 403);
        abort_unless(Str::isUlid($enrollmentKey), 404);
        $connection = null;
        try {
            $connection = $resolver->connectionName($school, 'gestion');
            $db = DB::connection($connection);
            $installation = $db->table('gestion_installations')->where('installation_id', 1)->first(['school_uuid']);
            abort_unless($installation && $installation->school_uuid === $school->uuid, 403);
            $support = $db->transaction(function () use ($db, $school, $request, $enrollmentKey): array {
                $today = $this->schoolToday($db);
                $enrollment = $db->table('gestion_enrollments')->where('enrollment_key', $enrollmentKey)
                    ->whereIn('status', ['active', 'enrolled'])->lockForUpdate()->first(['student_key', 'course_key', 'academic_year_key']);
                abort_unless($enrollment, 404);
                $assigned = $db->table('gestion_course_support_assignments as assignment')->join('gestion_staff as staff', 'staff.staff_key', '=', 'assignment.staff_key')
                    ->where('assignment.course_key', $enrollment->course_key)->whereIn('assignment.role_code', ['pie_teacher', 'pie_professional'])
                    ->where('staff.platform_user_uuid', $request->user()->uuid)->where('staff.employment_status', 'active')
                    ->where(fn ($q) => $q->whereNull('staff.hired_on')->orWhere('staff.hired_on', '<=', $today))
                    ->where(fn ($q) => $q->whereNull('staff.ended_on')->orWhere('staff.ended_on', '>=', $today))
                    ->where('assignment.effective_from', '<=', $today)->where(fn ($q) => $q->whereNull('assignment.effective_until')->orWhere('assignment.effective_until', '>=', $today))
                    ->lockForUpdate()->first(['assignment.course_support_assignment_key']);
                $purpose = 'pie';
                if (! $assigned) {
                    $purpose = 'homeroom';
                    $assigned = $db->table('gestion_course_lead_assignments as assignment')->join('gestion_staff as staff', 'staff.staff_key', '=', 'assignment.staff_key')
                        ->where('assignment.course_key', $enrollment->course_key)->where('assignment.role_code', 'homeroom_teacher')
                        ->where('staff.platform_user_uuid', $request->user()->uuid)->where('staff.employment_status', 'active')
                        ->where(fn ($q) => $q->whereNull('staff.hired_on')->orWhere('staff.hired_on', '<=', $today))
                        ->where(fn ($q) => $q->whereNull('staff.ended_on')->orWhere('staff.ended_on', '>=', $today))
                        ->where('assignment.effective_from', '<=', $today)->where(fn ($q) => $q->whereNull('assignment.effective_until')->orWhere('assignment.effective_until', '>=', $today))
                        ->lockForUpdate()->first(['assignment.staff_key']);
                }
                abort_unless($assigned, 403);
                $health = $this->healthStore()->read($db, $school->uuid, $enrollment->student_key, $request->user()->uuid, $today, $purpose) ?? [];

                return [
                    'support' => array_intersect_key($health, array_flip(['support_need_status', 'support_notes', 'pie_reported'])),
                    'reviewed_for_academic_year' => is_string($enrollment->academic_year_key) && ($health['reviewed_academic_year_key'] ?? null) === $enrollment->academic_year_key,
                ];
            });

            return response()->json(['data' => $support])->header('Cache-Control', 'private, no-store');
        } catch (ValidationException|HttpException $exception) {
            throw $exception;
        } catch (Throwable) {
            abort(503, 'No fue posible consultar los antecedentes de apoyo.');
        } finally {
            if ($connection !== null) {
                $resolver->disconnect($connection);
            }
        }
    }

    private function authorizeHealth(Request $request, School $school): void
    {
        $grant = DB::table('school_memberships as membership')->join('school_membership_roles as role', 'role.membership_id', '=', 'membership.id')
            ->where('membership.school_id', $school->id)->where('membership.user_id', $request->user()->id)
            ->where('membership.status', 'active')->whereIn('role.role_key', ['school_admin', 'school_leadership'])->exists();
        abort_unless(in_array($school->uuid, config('enrollment-health.enabled_schools', []), true) && $grant, 403);
    }

    public function readDeclarations(Request $request, School $school, SchoolDatabaseResolver $resolver, string $enrollmentKey): JsonResponse
    {
        $this->authorizeDeclarations($request, $school);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $enrollmentKey): array {
            $student = $this->healthStudent($db, $enrollmentKey);

            return ['declarations' => $this->healthStore('declaration_'.$enrollmentKey)->read($db, $school->uuid, $student, $request->user()->uuid, $this->schoolToday($db))];
        }, 200, true);
    }

    public function saveDeclarations(Request $request, School $school, SchoolDatabaseResolver $resolver, string $enrollmentKey): JsonResponse
    {
        $this->authorizeDeclarations($request, $school);

        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $enrollmentKey): array {
            $data = $request->validate([
                'declarations' => ['required', 'array:image_permission,support_network_data_permission,religion_option,documentation_acknowledged,judicial_restrictions,judicial_restrictions_status,pei_acknowledged,rules_acknowledged,latitude,longitude'],
                'declarations.image_permission' => ['nullable', 'in:yes,no'],
                'declarations.support_network_data_permission' => ['nullable', 'in:yes,no'],
                'declarations.religion_option' => ['nullable', 'in:classes,exemption'],
                'declarations.documentation_acknowledged' => ['nullable', 'in:yes,no'],
                'declarations.judicial_restrictions' => ['nullable', 'string', 'max:1000'],
                'declarations.judicial_restrictions_status' => ['nullable', 'in:yes,no'],
                'declarations.pei_acknowledged' => ['nullable', 'in:yes,no'],
                'declarations.rules_acknowledged' => ['nullable', 'in:yes,no'],
                'declarations.latitude' => ['nullable', 'required_with:declarations.longitude', 'numeric', 'between:-90,90'],
                'declarations.longitude' => ['nullable', 'required_with:declarations.latitude', 'numeric', 'between:-180,180'],
            ]);
            $student = $this->healthStudent($db, $enrollmentKey);
            $key = $this->healthStore('declaration_'.$enrollmentKey)->createVersion($db, $school->uuid, $student, $request->user()->uuid, $this->schoolToday($db), (string) config('enrollment-health.key_version'), $data['declarations']);

            return ['record_key' => $key];
        }, 201, true);
    }

    private function authorizeDeclarations(Request $request, School $school): void
    {
        $grant = DB::table('school_memberships as membership')->join('school_membership_roles as role', 'role.membership_id', '=', 'membership.id')
            ->where('membership.school_id', $school->id)->where('membership.user_id', $request->user()->id)->where('membership.status', 'active')->whereIn('role.role_key', ['school_admin', 'school_leadership'])->exists();
        abort_unless(in_array($school->uuid, config('enrollment-health.declarations_enabled_schools', []), true) && $grant, 403);
    }

    private function healthStudent(ConnectionInterface $db, string $enrollmentKey): string
    {
        abort_unless(Str::isUlid($enrollmentKey), 404);
        $student = $db->table('gestion_enrollments')->where('enrollment_key', $enrollmentKey)->value('student_key');
        abort_unless(is_string($student), 404);

        return $student;
    }

    private function healthEnrollment(ConnectionInterface $db, string $enrollmentKey): object
    {
        abort_unless(Str::isUlid($enrollmentKey), 404);
        $enrollment = $db->table('gestion_enrollments')->where('enrollment_key', $enrollmentKey)->first(['student_key', 'academic_year_key']);
        abort_unless($enrollment && is_string($enrollment->student_key) && is_string($enrollment->academic_year_key), 404);

        return $enrollment;
    }

    private function healthStore(string $type = 'enrollment_health'): HealthRecordStore
    {
        return new HealthRecordStore(new HealthRecordCipher(config('enrollment-health.keys', [])), $type);
    }

    public function preEnrollmentFichaPdf(Request $request, School $school, SchoolDatabaseResolver $resolver): Response
    {
        $data = $request->validate([
            'academic_year_key' => ['required', 'ulid'],
            'course_key' => ['required', 'ulid'],
            'pre_enrollment_key' => ['nullable', 'ulid'],
        ]);
        $includeHealth = in_array($school->uuid, config('enrollment-health.enabled_schools', []), true);
        $includeDeclarations = in_array($school->uuid, config('enrollment-health.declarations_enabled_schools', []), true);
        if ($includeHealth) {
            $this->authorizeHealth($request, $school);
        }
        if ($includeDeclarations) {
            $this->authorizeDeclarations($request, $school);
        }
        $result = $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $school, $data, $includeHealth, $includeDeclarations): array {
            $this->preEnrollmentService($school);

            return $db->transaction(function () use ($db, $request, $school, $data, $includeHealth, $includeDeclarations): array {
                $course = $db->table('gestion_courses as c')->join('gestion_academic_years as y', 'y.academic_year_key', '=', 'c.academic_year_key')
                    ->where('c.course_key', $data['course_key'])->where('y.academic_year_key', $data['academic_year_key'])
                    ->first(['c.name', 'y.year_number']);
                if (! $course) {
                    throw ValidationException::withMessages(['course_key' => 'Selecciona un curso del año escolar.']);
                }
                $query = $db->table('gestion_pre_enrollments')->where('academic_year_key', $data['academic_year_key'])->where('course_key', $data['course_key'])->where('status', '!=', 'not_continuing');
                if (! empty($data['pre_enrollment_key'])) {
                    $query->where('pre_enrollment_key', $data['pre_enrollment_key']);
                }
                $records = $query->orderBy('pre_enrollment_key')->lockForUpdate()->limit(501)->get();
                if ($records->isEmpty()) {
                    abort(404, 'No hay prematrículas disponibles para imprimir.');
                }
                if ($records->count() > 500) {
                    throw ValidationException::withMessages(['course_key' => 'El curso supera el máximo de 500 fichas por impresión.']);
                }
                $cipher = new PreEnrollmentCipher(config('pre-enrollment.keys', []));
                $family = $this->familyPreEnrollment($school);
                $timezone = $db->table('gestion_installations')->where('installation_id', 1)->value('timezone') ?: 'America/Santiago';
                if (! in_array($timezone, timezone_identifiers_list(), true)) {
                    throw ValidationException::withMessages(['school' => 'La zona horaria del colegio no es válida.']);
                }
                $fichas = [];
                foreach ($records as $pre) {
                    $revision = $db->table('gestion_pre_enrollment_revisions')->where('pre_enrollment_key', $pre->pre_enrollment_key)->orderByDesc('revision_number')->first();
                    abort_unless($revision, 404, 'La ficha no está disponible.');
                    $record = $cipher->decrypt($revision->payload_ciphertext, $revision->payload_sha256, $school->uuid, $pre->pre_enrollment_key, (int) $revision->revision_number, $revision->encryption_key_version);
                    $health = $includeHealth ? ($family->readSensitive($db, $school->uuid, $request->user()->uuid, $pre->pre_enrollment_key, 'health', $request->ip(), $data['academic_year_key'])['data'] ?? []) : [];
                    $declarations = $includeDeclarations ? ($family->readSensitive($db, $school->uuid, $request->user()->uuid, $pre->pre_enrollment_key, 'declarations', $request->ip(), $data['academic_year_key'])['data'] ?? []) : [];
                    $currentConfirmed = $db->table('gestion_pre_enrollment_confirmations')->where('pre_enrollment_key', $pre->pre_enrollment_key)->where('revision_number', $revision->revision_number)->exists();
                    $confirmation = $currentConfirmed ? $db->table('gestion_pre_enrollment_confirmations')->where('pre_enrollment_key', $pre->pre_enrollment_key)->where('revision_number', '<=', $revision->revision_number)->orderBy('revision_number')->value('confirmed_at') : null;
                    $profile = is_array($record['profile'] ?? null) ? $record['profile'] : [];
                    $answer = static fn ($value) => match ($value) {
                        'yes' => 'Sí', 'no' => 'No', default => '-'
                    };
                    $fields = [
                        'is_pre_enrollment' => true, 'year_number' => $course->year_number,
                        'fecha_matricula' => $confirmation ? Carbon::parse($confirmation, 'UTC')->setTimezone($timezone)->toDateString() : null,
                        'run_formatted' => $record['document_number'] ?? null, 'nombre_estudiante' => $record['given_names'] ?? null,
                        'apellido_paterno' => $record['paternal_surname'] ?? null, 'apellido_materno' => $record['maternal_surname'] ?? null,
                        'curso' => $course->name, 'fecha_nacimiento' => $record['birth_date'] ?? null,
                        'nacionalidad' => $profile['declared_nationality'] ?? null, 'comuna' => $profile['declared_commune'] ?? null,
                        'vive_con' => $profile['lives_with'] ?? null, 'domicilio' => $record['address_line'] ?? null, 'procedencia' => $profile['previous_school'] ?? null,
                        'alergico' => $health['allergies_status'] ?? null, 'detalle_alergia' => $health['allergies'] ?? null,
                        'tratamiento_medico' => $health['treatments_status'] ?? null, 'detalle_tratamiento' => $health['treatments'] ?? null,
                        'medicamentos' => $health['medications_status'] ?? null, 'detalle_medicamento' => $health['medications'] ?? null,
                        'seguro_salud' => $health['health_insurance'] ?? null, 'centro_salud' => $health['health_center'] ?? null,
                        'autorizacion_religion' => 'Act.: - / Clases: '.match ($declarations['religion_option'] ?? null) {
                            'classes' => 'Sí', 'exemption' => 'Exención', default => '-'
                        },
                        'autorizacion_imagenes' => 'Imágenes: '.$answer($declarations['image_permission'] ?? null), 'inhabilidades_judiciales' => null,
                        'adhesion_reglamentos' => 'PEI: '.$answer($declarations['pei_acknowledged'] ?? null).' / RICE: '.$answer($declarations['rules_acknowledged'] ?? null),
                    ];
                    foreach (['is_primary_contact', 'is_alternate_contact', 'is_emergency_contact'] as $index => $flag) {
                        $guardian = collect($record['guardians'] ?? [])->first(fn ($g) => is_array($g) && ! empty($g[$flag])) ?? [];
                        $guardianProfile = $guardian['profile'] ?? [];
                        $n = $index + 1;
                        $fields['run_apoderado'.$n] = $guardian['document_number'] ?? null;
                        $fields['nombre_apoderado'.$n] = trim(implode(' ', array_filter([$guardian['given_names'] ?? null, $guardian['paternal_surname'] ?? null, $guardian['maternal_surname'] ?? null])));
                        $fields['parentesco_apoderado'.$n] = $guardian['relationship_label'] ?? null;
                        $fields['telefono_apoderado'.$n] = $guardian['phone'] ?? null;
                        $fields['domicilio_apoderado'.$n] = $guardianProfile['address_line'] ?? null;
                        $fields['nivel_estudios_apoderado'.$n] = $guardianProfile['education_level'] ?? null;
                        $fields['profesion_apoderado'.$n] = $guardianProfile['occupation'] ?? null;
                    }
                    $fichas[] = $fields;
                    $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null,
                        'action' => 'pre_enrollment.ficha_prepared', 'target_type' => 'pre_enrollment', 'target_key' => $pre->pre_enrollment_key,
                        'metadata_json' => json_encode(['revision_number' => (int) $revision->revision_number], JSON_THROW_ON_ERROR), 'ip_address' => $request->ip(), 'occurred_at' => now()]);
                }

                return ['fichas' => $fichas];
            });
        })->getData(true)['data'];
        $logo = app(InstitutionalLogoStorage::class)->latest($school);
        $path = $logo && Storage::disk('local')->exists($logo->storage_path) ? Storage::disk('local')->path($logo->storage_path) : null;
        $institution = Schema::hasTable('school_institutional_profiles') ? $school->institutionalProfile()->first(['commune', 'website_url']) : null;
        $pdf = app(EnrollmentFichaPdf::class)->renderMany(array_map(fn ($fields) => (object) $fields, $result['fichas']), (object) [
            'nombre_establecimiento' => $school->name, 'rbd' => $school->rbd, 'commune' => $institution?->commune, 'website_url' => $institution?->website_url,
        ], $path);

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="fichas-prematricula.pdf"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function blankFichaPdf(Request $request, School $school, SchoolDatabaseResolver $resolver): Response
    {
        $data = $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request): array {
            return $db->transaction(function () use ($db, $request): array {
                $establishments = $db->table('gestion_establishments')->where('is_active', true)->lockForUpdate()->get(['establishment_key', 'official_name', 'rbd']);
                if ($establishments->count() > 1) {
                    throw ValidationException::withMessages(['school' => 'La instalación contiene más de un establecimiento activo.']);
                }
                $establishment = $establishments->first();
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.blank_ficha_prepared', 'target_type' => 'establishment', 'target_key' => $establishment?->establishment_key, 'metadata_json' => null, 'ip_address' => $request->ip(), 'occurred_at' => now()]);

                return ['establishment' => $establishment];
            });
        }, 200, true)->getData(true)['data'];
        $establishment = $data['establishment'] ?? [];
        $institution = Schema::hasTable('school_institutional_profiles')
            ? $school->institutionalProfile()->first(['commune', 'website_url']) : null;
        $logo = app(InstitutionalLogoStorage::class)->latest($school);
        $path = $logo && Storage::disk('local')->exists($logo->storage_path)
            ? Storage::disk('local')->path($logo->storage_path) : null;
        $rbd = trim((string) $school->rbd);
        if ($rbd === '') {
            $rbd = trim((string) ($establishment['rbd'] ?? ''));
        }
        $pdf = app(EnrollmentFichaPdf::class)->renderBlank((object) [
            'nombre_establecimiento' => $establishment['official_name'] ?? $school->name,
            'rbd' => $rbd, 'commune' => $institution?->commune, 'website_url' => $institution?->website_url,
        ], $path);

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="ficha-matricula-en-blanco.pdf"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function fichaPdf(Request $request, School $school, SchoolDatabaseResolver $resolver, string $enrollmentKey): Response
    {
        // Reuse the school's existing authorization, installation check and audit.
        $data = $this->document($request, $school, $resolver, $enrollmentKey, 'enrollment')->getData(true)['data'];
        $record = $data['record'];
        $health = [];
        $declarations = [];
        if (in_array($school->uuid, config('enrollment-health.enabled_schools', []), true)) {
            $health = $this->readHealth($request, $school, $resolver, $enrollmentKey)->getData(true)['data']['health'] ?? [];
        }
        if (in_array($school->uuid, config('enrollment-health.declarations_enabled_schools', []), true)) {
            $declarations = $this->readDeclarations($request, $school, $resolver, $enrollmentKey)->getData(true)['data']['declarations'] ?? [];
        }
        $profile = $data['profile'] ?? [];
        $address = $data['address'] ?? [];
        $answer = static fn ($value) => match ($value) {
            'yes' => 'Sí', 'no' => 'No', default => '-'
        };
        $guardianFor = static function (string $flag) use ($data): array {
            foreach ($data['guardians'] as $guardian) {
                if (! empty($guardian[$flag])) {
                    return $guardian;
                }
            }

            return [];
        };
        $fields = [
            'year_number' => $record['year_number'], 'fecha_matricula' => $record['enrolled_on'],
            'run_formatted' => $record['document_number'], 'nombre_estudiante' => $record['given_names'],
            'apellido_paterno' => $record['paternal_surname'], 'apellido_materno' => $record['maternal_surname'],
            'curso' => $record['course_name'], 'fecha_nacimiento' => $record['birth_date'],
            'nacionalidad' => $profile['declared_nationality'] ?? null, 'comuna' => $profile['declared_commune'] ?? null,
            'vive_con' => $profile['lives_with'] ?? null, 'domicilio' => $address['address_line'] ?? null,
            'procedencia' => $profile['previous_school'] ?? null,
            'alergico' => $health['allergies_status'] ?? null, 'detalle_alergia' => $health['allergies'] ?? null,
            'tratamiento_medico' => $health['treatments_status'] ?? null, 'detalle_tratamiento' => $health['treatments'] ?? null,
            'medicamentos' => $health['medications_status'] ?? null, 'detalle_medicamento' => $health['medications'] ?? null,
            'seguro_salud' => $health['health_insurance'] ?? null, 'centro_salud' => $health['health_center'] ?? null,
            'autorizacion_religion' => 'Act.: - / Clases: '.match ($declarations['religion_option'] ?? null) {
                'classes' => 'Sí', 'exemption' => 'Exención', default => '-'
            },
            'autorizacion_imagenes' => 'Imágenes: '.$answer($declarations['image_permission'] ?? null),
            // Protection/restraining orders are not judicial disqualifications.
            'inhabilidades_judiciales' => null,
            'adhesion_reglamentos' => 'PEI: '.$answer($declarations['pei_acknowledged'] ?? null).' / RICE: '.$answer($declarations['rules_acknowledged'] ?? null),
        ];
        foreach (['is_primary_contact', 'is_alternate_contact', 'is_emergency_contact'] as $index => $flag) {
            $g = $guardianFor($flag);
            $n = $index + 1;
            $p = $g['profile'] ?? [];
            $fields['run_apoderado'.$n] = $g['document_number'] ?? null;
            $fields['nombre_apoderado'.$n] = trim(implode(' ', array_filter([$g['given_names'] ?? null, $g['paternal_surname'] ?? null, $g['maternal_surname'] ?? null])));
            $fields['parentesco_apoderado'.$n] = $g['relationship_label'] ?? null;
            $fields['telefono_apoderado'.$n] = $g['phone'] ?? null;
            $fields['domicilio_apoderado'.$n] = $p['address_line'] ?? null;
            $fields['nivel_estudios_apoderado'.$n] = $p['education_level'] ?? null;
            $fields['profesion_apoderado'.$n] = $p['occupation'] ?? null;
        }
        $logo = app(InstitutionalLogoStorage::class)->latest($school);
        $path = $logo && Storage::disk('local')->exists($logo->storage_path)
            ? Storage::disk('local')->path($logo->storage_path) : null;
        $institution = Schema::hasTable('school_institutional_profiles')
            ? $school->institutionalProfile()->first(['commune', 'website_url']) : null;
        $rbd = trim((string) $school->rbd);
        if ($rbd === '') {
            $rbd = trim((string) ($record['rbd'] ?? ''));
        }
        $pdf = app(EnrollmentFichaPdf::class)->render((object) $fields, (object) [
            'nombre_establecimiento' => $record['school_name'], 'rbd' => $rbd,
            'commune' => $institution?->commune, 'website_url' => $institution?->website_url,
        ], $path);

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="ficha-matricula.pdf"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function document(Request $request, School $school, SchoolDatabaseResolver $resolver, string $enrollmentKey, string $type): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $enrollmentKey, $type): array {
            if (! Str::isUlid($enrollmentKey) || ! in_array($type, ['enrollment', 'regular-student'], true)) {
                abort(404);
            }

            return $db->transaction(function () use ($db, $request, $enrollmentKey, $type): array {
                $record = $db->table('gestion_enrollments as enrollment')
                    ->join('gestion_students as student', 'student.student_key', '=', 'enrollment.student_key')
                    ->join('gestion_people as person', 'person.person_key', '=', 'student.person_key')
                    ->join('gestion_courses as course', 'course.course_key', '=', 'enrollment.course_key')
                    ->join('gestion_academic_years as year', 'year.academic_year_key', '=', 'enrollment.academic_year_key')
                    ->join('gestion_establishments as school', 'school.establishment_key', '=', 'year.establishment_key')
                    ->where('enrollment.enrollment_key', $enrollmentKey)->lockForUpdate()->first([
                        'enrollment.enrollment_key', 'enrollment.student_key', 'enrollment.course_key', 'enrollment.enrollment_number', 'enrollment.status', 'enrollment.started_on', 'enrollment.enrolled_on', 'enrollment.enrollment_kind_code',
                        'person.person_key', 'person.given_names', 'person.paternal_surname', 'person.maternal_surname', 'person.document_type', 'person.document_number', 'person.birth_date',
                        'course.name as course_name', 'year.year_number', 'year.starts_on as year_starts_on', 'year.ends_on as year_ends_on', 'school.official_name as school_name', 'school.rbd',
                    ]);
                if (! $record) {
                    abort(404);
                }
                $record->enrollment_date_origin = $this->importedEnrollmentDateOrigin($db, $enrollmentKey);
                $today = $this->schoolToday($db);
                if ($type === 'regular-student') {
                    $hasCurrentCourse = $db->table('gestion_enrollment_course_periods')->where('enrollment_key', $enrollmentKey)->where('course_key', $record->course_key)->where('effective_from', '<=', $today)->where(function ($query) use ($today): void {
                        $query->whereNull('effective_until')->orWhere('effective_until', '>=', $today);
                    })->exists();
                    if (! in_array($record->status, ['active', 'enrolled'], true) || ! $record->enrolled_on || $record->enrolled_on > $today || ! $record->year_starts_on || ! $record->year_ends_on || $record->year_starts_on > $today || $record->year_ends_on < $today || ! $hasCurrentCourse || ! $record->document_number || ! $record->rbd) {
                        throw ValidationException::withMessages(['document' => 'No es posible emitir el certificado: verifica matrícula vigente, fechas del año, identificación y RBD.']);
                    }
                }
                $guardians = $type === 'enrollment' ? $db->table('gestion_student_guardians as link')->join('gestion_guardians as guardian', 'guardian.guardian_key', '=', 'link.guardian_key')->join('gestion_people as person', 'person.person_key', '=', 'guardian.person_key')
                    ->where('link.student_key', $record->student_key)->where('link.effective_from', '<=', $today)->where(function ($query) use ($today): void {
                        $query->whereNull('link.effective_until')->orWhere('link.effective_until', '>=', $today);
                    })->orderByDesc('link.is_primary_contact')->get(['link.student_guardian_key', 'link.relationship_label', 'link.is_primary_contact', 'link.is_alternate_contact', 'link.is_emergency_contact', 'person.given_names', 'person.paternal_surname', 'person.maternal_surname', 'person.document_type', 'person.document_number', 'person.email', 'person.phone']) : collect();
                if ($type === 'enrollment') {
                    $this->attachGuardianProfiles($db, $guardians);
                }
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.document_prepared', 'target_type' => 'enrollment', 'target_key' => $enrollmentKey, 'metadata_json' => json_encode(['document_type' => $type], JSON_THROW_ON_ERROR), 'ip_address' => $request->ip(), 'occurred_at' => now()]);

                $address = $type === 'enrollment' ? $db->table('gestion_person_addresses')->where('person_key', $record->person_key)->where('is_primary', true)->orderByDesc('created_at')->first(['address_line', 'commune_code', 'region_code']) : null;
                $profile = $type === 'enrollment' && $db->getSchemaBuilder()->hasTable('gestion_enrollment_profiles')
                    ? $db->table('gestion_enrollment_profiles')->where('enrollment_key', $enrollmentKey)->first(['declared_sex', 'declared_nationality', 'declared_commune', 'previous_school', 'lives_with', 'sibling_count', 'siblings_courses', 'is_new_student'])
                    : null;

                return ['type' => $type, 'issued_on' => $today, 'record' => $record, 'guardians' => $guardians, 'address' => $address, 'profile' => $profile];
            });
        });
    }

    private function importedEnrollmentDateOrigin(ConnectionInterface $db, string $enrollmentKey): ?string
    {
        if (! $db->getSchemaBuilder()->hasTable('gestion_enrollment_import_items')) {
            return null;
        }
        if (! $db->getSchemaBuilder()->hasColumn('gestion_enrollment_import_items', 'enrollment_date_origin')) {
            return $db->table('gestion_enrollment_import_items')->where('enrollment_key', $enrollmentKey)->exists() ? 'unknown' : null;
        }

        return $db->table('gestion_enrollment_import_items')->where('enrollment_key', $enrollmentKey)->value('enrollment_date_origin');
    }

    public function createForExistingStudent(Request $request, School $school, SchoolDatabaseResolver $resolver): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request): array {
            $data = $request->validate([
                'student_key' => ['required', 'ulid'],
                'academic_year_key' => ['required', 'ulid'],
                'course_key' => ['required', 'ulid'],
                'enrolled_on' => ['required', 'date_format:Y-m-d'],
                'started_on' => ['required', 'date_format:Y-m-d'],
                'enrollment_kind_code' => ['required', 'in:provisional,definitive'],
            ]);
            $this->validateNotFuture($db, $data['enrolled_on']);

            return $db->transaction(function () use ($db, $request, $data): array {
                $year = $db->table('gestion_academic_years')->where('academic_year_key', $data['academic_year_key'])->lockForUpdate()->first();
                if (! $year || ! in_array($year->status, ['preparation', 'active'], true)) {
                    throw ValidationException::withMessages(['academic_year_key' => 'Selecciona un año escolar disponible.']);
                }
                $course = $db->table('gestion_courses')->where('course_key', $data['course_key'])->where('academic_year_key', $data['academic_year_key'])->lockForUpdate()->first();
                if (! $course || $course->status !== 'active') {
                    throw ValidationException::withMessages(['course_key' => 'Selecciona un curso activo del año escolar.']);
                }
                if ($data['started_on'] !== $data['enrolled_on'] && (int) substr($data['started_on'], 0, 4) !== (int) $year->year_number) {
                    throw ValidationException::withMessages(['started_on' => 'El inicio debe pertenecer al año escolar o coincidir con la fecha de matrícula.']);
                }
                if (! $db->table('gestion_students')->where('student_key', $data['student_key'])->where('status', 'active')->exists()) {
                    throw ValidationException::withMessages(['student_key' => 'Selecciona un estudiante existente del colegio.']);
                }
                if ($db->table('gestion_enrollments')->where('student_key', $data['student_key'])->where('academic_year_key', $data['academic_year_key'])->exists()) {
                    throw ValidationException::withMessages(['student_key' => 'El estudiante ya tiene una matrícula en este año; utiliza su ficha para una eventual reincorporación.']);
                }
                $count = $db->table('gestion_enrollments')->where('course_key', $data['course_key'])->whereIn('status', ['active', 'enrolled'])->count();
                if ($course->capacity !== null && $count >= $course->capacity) {
                    throw ValidationException::withMessages(['course_key' => 'El curso no tiene cupos disponibles.']);
                }
                $key = (string) Str::ulid();
                $now = now();
                $db->table('gestion_enrollments')->insert(['enrollment_key' => $key, ...$data, 'status' => 'active', 'recorded_by_platform_user_uuid' => $request->user()->uuid, 'created_at' => $now, 'updated_at' => $now]);
                $db->table('gestion_enrollment_course_periods')->insert(['enrollment_course_period_key' => (string) Str::ulid(), 'enrollment_key' => $key, 'course_key' => $data['course_key'], 'effective_from' => $data['started_on'], 'recorded_by_platform_user_uuid' => $request->user()->uuid, 'recorded_at' => $now]);
                $db->table('gestion_enrollment_status_events')->insert(['enrollment_status_event_key' => (string) Str::ulid(), 'enrollment_key' => $key, 'status_code' => 'active', 'effective_on' => $data['started_on'], 'recorded_by_platform_user_uuid' => $request->user()->uuid, 'recorded_at' => $now]);
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.created', 'target_type' => 'enrollment', 'target_key' => $key, 'metadata_json' => null, 'ip_address' => $request->ip(), 'occurred_at' => $now]);

                return ['enrollment_key' => $key];
            });
        }, 201);
    }

    public function withdraw(Request $request, School $school, SchoolDatabaseResolver $resolver, string $enrollmentKey): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $enrollmentKey): array {
            $data = $request->validate(['effective_on' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:500', 'regex:/\S/u']]);
            $this->validateNotFuture($db, $data['effective_on']);
            if (! Str::isUlid($enrollmentKey)) {
                abort(404);
            }

            return $db->transaction(function () use ($db, $request, $data, $enrollmentKey): array {
                $initial = $db->table('gestion_enrollments')->where('enrollment_key', $enrollmentKey)->first(['academic_year_key']);
                if (! $initial) {
                    abort(404);
                }
                $db->table('gestion_academic_years')->where('academic_year_key', $initial->academic_year_key)->lockForUpdate()->first();
                $enrollment = $db->table('gestion_enrollments')->where('enrollment_key', $enrollmentKey)->lockForUpdate()->first();
                if (! $enrollment || ! in_array($enrollment->status, ['active', 'enrolled'], true)) {
                    throw ValidationException::withMessages(['enrollment' => 'La matrícula no está activa.']);
                }
                if ($data['effective_on'] < $enrollment->started_on) {
                    throw ValidationException::withMessages(['effective_on' => 'La fecha no puede ser anterior al inicio de la matrícula.']);
                }
                $periods = $db->table('gestion_enrollment_course_periods')->where('enrollment_key', $enrollmentKey)->whereNull('effective_until')->lockForUpdate()->get();
                if ($periods->count() !== 1 || $periods->first()->course_key !== $enrollment->course_key || $data['effective_on'] < $periods->first()->effective_from) {
                    throw ValidationException::withMessages(['effective_on' => 'Revisa el historial de curso y la fecha efectiva del retiro.']);
                }
                $now = now();
                $db->table('gestion_enrollments')->where('enrollment_key', $enrollmentKey)->update(['status' => 'withdrawn', 'ended_on' => $data['effective_on'], 'exit_reason' => trim($data['reason']), 'updated_at' => $now]);
                $db->table('gestion_enrollment_course_periods')->where('enrollment_key', $enrollmentKey)->whereNull('effective_until')->update(['effective_until' => $data['effective_on']]);
                $db->table('gestion_enrollment_status_events')->insert(['enrollment_status_event_key' => (string) Str::ulid(), 'enrollment_key' => $enrollmentKey, 'status_code' => 'withdrawn', 'effective_on' => $data['effective_on'], 'observation' => trim($data['reason']), 'recorded_by_platform_user_uuid' => $request->user()->uuid, 'recorded_at' => $now]);
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.withdrawn', 'target_type' => 'enrollment', 'target_key' => $enrollmentKey, 'metadata_json' => null, 'ip_address' => $request->ip(), 'occurred_at' => $now]);

                return ['enrollment_key' => $enrollmentKey, 'status' => 'withdrawn'];
            });
        });
    }

    public function reinstate(Request $request, School $school, SchoolDatabaseResolver $resolver, string $enrollmentKey): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $enrollmentKey): array {
            $data = $request->validate(['effective_on' => ['required', 'date_format:Y-m-d'], 'course_key' => ['required', 'ulid']]);
            $this->validateNotFuture($db, $data['effective_on']);
            if (! Str::isUlid($enrollmentKey)) {
                abort(404);
            }

            return $db->transaction(function () use ($db, $request, $data, $enrollmentKey): array {
                $initial = $db->table('gestion_enrollments')->where('enrollment_key', $enrollmentKey)->first(['academic_year_key']);
                if (! $initial) {
                    abort(404);
                }
                $year = $db->table('gestion_academic_years')->where('academic_year_key', $initial->academic_year_key)->lockForUpdate()->first();
                $enrollment = $db->table('gestion_enrollments')->where('enrollment_key', $enrollmentKey)->lockForUpdate()->first();
                if (! $year || ! in_array($year->status, ['preparation', 'active'], true) || ! $enrollment || $enrollment->status !== 'withdrawn' || ! $enrollment->ended_on) {
                    throw ValidationException::withMessages(['enrollment' => 'Solo se puede reincorporar una matrícula retirada.']);
                }
                if ($db->table('gestion_enrollment_course_periods')->where('enrollment_key', $enrollmentKey)->whereNull('effective_until')->exists()) {
                    throw ValidationException::withMessages(['enrollment' => 'El historial contiene un período de curso abierto; debe revisarse antes de reincorporar.']);
                }
                if ($data['effective_on'] <= $enrollment->ended_on || (int) substr($data['effective_on'], 0, 4) !== (int) $year->year_number) {
                    throw ValidationException::withMessages(['effective_on' => 'La reincorporación debe ser posterior al retiro y pertenecer al mismo año escolar.']);
                }
                $course = $db->table('gestion_courses')->where('course_key', $data['course_key'])->where('academic_year_key', $year->academic_year_key)->lockForUpdate()->first();
                if (! $course || $course->status !== 'active') {
                    throw ValidationException::withMessages(['course_key' => 'Selecciona un curso activo del mismo año.']);
                }
                if ($db->table('gestion_enrollments')->where('student_key', $enrollment->student_key)->where('academic_year_key', $year->academic_year_key)->whereIn('status', ['active', 'enrolled'])->exists()) {
                    throw ValidationException::withMessages(['enrollment' => 'El estudiante ya tiene otra matrícula activa en este año.']);
                }
                $count = $db->table('gestion_enrollments')->where('course_key', $course->course_key)->whereIn('status', ['active', 'enrolled'])->count();
                if ($course->capacity !== null && $count >= $course->capacity) {
                    throw ValidationException::withMessages(['course_key' => 'El curso no tiene cupos disponibles.']);
                }
                $now = now();
                $db->table('gestion_enrollments')->where('enrollment_key', $enrollmentKey)->update(['course_key' => $course->course_key, 'status' => 'active', 'ended_on' => null, 'exit_reason' => null, 'updated_at' => $now]);
                $db->table('gestion_enrollment_course_periods')->insert(['enrollment_course_period_key' => (string) Str::ulid(), 'enrollment_key' => $enrollmentKey, 'course_key' => $course->course_key, 'effective_from' => $data['effective_on'], 'recorded_by_platform_user_uuid' => $request->user()->uuid, 'recorded_at' => $now]);
                $db->table('gestion_enrollment_status_events')->insert(['enrollment_status_event_key' => (string) Str::ulid(), 'enrollment_key' => $enrollmentKey, 'status_code' => 'active', 'effective_on' => $data['effective_on'], 'recorded_by_platform_user_uuid' => $request->user()->uuid, 'recorded_at' => $now]);
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => 'enrollment.reinstated', 'target_type' => 'enrollment', 'target_key' => $enrollmentKey, 'metadata_json' => null, 'ip_address' => $request->ip(), 'occurred_at' => $now]);

                return ['enrollment_key' => $enrollmentKey, 'status' => 'active'];
            });
        });
    }

    public function changeCourse(Request $request, School $school, SchoolDatabaseResolver $resolver, string $enrollmentKey): JsonResponse
    {
        return $this->operate($request, $school, $resolver, function (ConnectionInterface $db) use ($request, $enrollmentKey): array {
            $data = $request->validate(['effective_on' => ['required', 'date_format:Y-m-d'], 'course_key' => ['required', 'ulid']]);
            $this->validateNotFuture($db, $data['effective_on']);
            if (! Str::isUlid($enrollmentKey)) {
                abort(404);
            }

            return $db->transaction(function () use ($db, $request, $data, $enrollmentKey): array {
                $initial = $db->table('gestion_enrollments')->where('enrollment_key', $enrollmentKey)->first(['academic_year_key']);
                if (! $initial) {
                    abort(404);
                }
                $year = $db->table('gestion_academic_years')->where('academic_year_key', $initial->academic_year_key)->lockForUpdate()->first();
                $enrollment = $db->table('gestion_enrollments')->where('enrollment_key', $enrollmentKey)->lockForUpdate()->first();
                if (! $year || ! in_array($year->status, ['preparation', 'active'], true) || ! $enrollment || ! in_array($enrollment->status, ['active', 'enrolled'], true)) {
                    throw ValidationException::withMessages(['enrollment' => 'Selecciona una matrícula activa de un año abierto.']);
                }
                $periods = $db->table('gestion_enrollment_course_periods')->where('enrollment_key', $enrollmentKey)->whereNull('effective_until')->lockForUpdate()->get();
                if ($periods->count() !== 1 || $periods->first()->course_key !== $enrollment->course_key) {
                    throw ValidationException::withMessages(['enrollment' => 'El historial de curso requiere revisión antes de continuar.']);
                }
                $current = $periods->first();
                $initialCorrection = (int) $year->year_number > (int) substr($this->schoolToday($db), 0, 4)
                    && $db->table('gestion_enrollment_course_periods')->where('enrollment_key', $enrollmentKey)->count() === 1;
                if ($data['course_key'] === $enrollment->course_key || (! $initialCorrection && ($data['effective_on'] <= $current->effective_from || (int) substr($data['effective_on'], 0, 4) !== (int) $year->year_number))) {
                    throw ValidationException::withMessages(['effective_on' => 'Selecciona otro curso y una fecha posterior al inicio del curso actual, dentro del año.']);
                }
                $course = $db->table('gestion_courses')->where('course_key', $data['course_key'])->where('academic_year_key', $year->academic_year_key)->lockForUpdate()->first();
                if (! $course || $course->status !== 'active') {
                    throw ValidationException::withMessages(['course_key' => 'Selecciona un curso activo del mismo año.']);
                }
                $count = $db->table('gestion_enrollments')->where('course_key', $course->course_key)->whereIn('status', ['active', 'enrolled'])->count();
                if ($course->capacity !== null && $count >= $course->capacity) {
                    throw ValidationException::withMessages(['course_key' => 'El curso no tiene cupos disponibles.']);
                }
                $now = now();
                if ($initialCorrection) {
                    $db->table('gestion_enrollment_course_periods')->where('enrollment_course_period_key', $current->enrollment_course_period_key)->update(['course_key' => $course->course_key]);
                } else {
                    $db->table('gestion_enrollment_course_periods')->where('enrollment_course_period_key', $current->enrollment_course_period_key)->update(['effective_until' => CarbonImmutable::parse($data['effective_on'])->subDay()->toDateString()]);
                    $db->table('gestion_enrollment_course_periods')->insert(['enrollment_course_period_key' => (string) Str::ulid(), 'enrollment_key' => $enrollmentKey, 'course_key' => $course->course_key, 'effective_from' => $data['effective_on'], 'recorded_by_platform_user_uuid' => $request->user()->uuid, 'recorded_at' => $now]);
                }
                $db->table('gestion_enrollments')->where('enrollment_key', $enrollmentKey)->update(['course_key' => $course->course_key, 'updated_at' => $now]);
                $db->table('gestion_audit_events')->insert(['audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid, 'actor_staff_key' => null, 'action' => $initialCorrection ? 'enrollment.initial_course_corrected' : 'enrollment.course_changed', 'target_type' => 'enrollment', 'target_key' => $enrollmentKey, 'metadata_json' => json_encode(['from_course' => $current->course_key, 'to_course' => $course->course_key, 'effective_on' => $data['effective_on']], JSON_THROW_ON_ERROR), 'ip_address' => $request->ip(), 'occurred_at' => $now]);

                return ['enrollment_key' => $enrollmentKey, 'course_key' => $course->course_key];
            });
        });
    }

    private function validateNameComponents(array $data): void
    {
        if (empty($data['first_given_name']) && empty($data['other_given_names'])) {
            return;
        }
        $first = trim((string) ($data['first_given_name'] ?? ''));
        $other = trim((string) ($data['other_given_names'] ?? ''));
        if ($first === '' || trim($first.' '.$other) !== trim($data['given_names'])) {
            throw ValidationException::withMessages(['first_given_name' => 'El primer nombre y los otros nombres deben coincidir con los nombres completos.']);
        }
    }

    private function schoolToday(ConnectionInterface $db): string
    {
        $timezone = $db->table('gestion_installations')->where('installation_id', 1)->value('timezone') ?: 'America/Santiago';
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            throw ValidationException::withMessages(['school' => 'La zona horaria del colegio no es válida.']);
        }

        return now($timezone)->toDateString();
    }

    private function validateNotFuture(ConnectionInterface $db, string $date): void
    {
        if ($date > $this->schoolToday($db)) {
            throw ValidationException::withMessages(['effective_on' => 'La fecha efectiva no puede ser futura.']);
        }
    }

    private function operate(Request $request, School $school, SchoolDatabaseResolver $resolver, callable $operation, int $status = 200, bool $allowLeadership = false, bool $guardianOnly = false): JsonResponse
    {
        $allowed = $school->status === 'active' && DB::table('school_memberships as membership')
            ->join('school_membership_roles as role', 'role.membership_id', '=', 'membership.id')
            ->where('membership.school_id', $school->id)->where('membership.user_id', $request->user()->id)
            ->where('membership.status', 'active')->whereIn('role.role_key', $guardianOnly ? ['guardian'] : ($allowLeadership ? ['school_admin', 'school_leadership'] : ['school_admin']))->exists();
        $enabled = DB::table('school_modules as installation')
            ->join('platform_modules as module', 'module.id', '=', 'installation.platform_module_id')
            ->where('installation.school_id', $school->id)->where('installation.module_key', 'enrollment')
            ->where('module.module_key', 'enrollment')->whereIn('module.status', ['available', 'experimental'])
            ->where('installation.status', 'enabled')->where('installation.is_enabled', true)->exists();
        abort_unless($allowed && $enabled, 403);

        $connection = null;
        try {
            $connection = $resolver->connectionName($school, 'gestion');
            $db = DB::connection($connection);
            if ($guardianOnly) {
                $installation = $db->table('gestion_installations')->where('installation_id', 1)->first(['school_uuid', 'timezone']);
                abort_unless($installation && is_string($installation->school_uuid) && hash_equals($school->uuid, $installation->school_uuid)
                    && in_array($installation->timezone, timezone_identifiers_list(), true), 403);
                abort_unless((new GuardianSchoolEligibility)->allows($db, $request->user()->uuid, now($installation->timezone)->toDateString()), 403);
            } else {
                $this->ensureInstallation($db, $school, $request);
            }

            return response()->json(['data' => $operation($db)], $status)
                ->header('Cache-Control', 'private, no-store');
        } catch (ValidationException|HttpException $exception) {
            throw $exception;
        } catch (Throwable) {
            abort(503, 'No fue posible acceder a matrícula del colegio.');
        } finally {
            if ($connection !== null) {
                $resolver->disconnect($connection);
            }
        }
    }

    private function ensureInstallation(ConnectionInterface $db, School $school, Request $request): void
    {
        $db->transaction(function () use ($db, $school, $request): void {
            $installation = $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first();
            if ($installation !== null) {
                if ($installation->school_uuid !== $school->uuid) {
                    throw ValidationException::withMessages(['school' => 'La identidad de la base Gestión no coincide con este colegio.']);
                }

                return;
            }
            if ($db->table('gestion_installations')->exists()) {
                throw ValidationException::withMessages(['school' => 'La instalación de Gestión tiene una identidad incompatible.']);
            }
            $configured = DB::table('school_databases')->where('school_id', $school->id)
                ->where('purpose', 'gestion')->where('status', 'ready')->first(['id', 'database_name', 'schema_version']);
            if (! $configured || ! is_string($configured->schema_version)
                || ! $db->table('gestion_schema_versions')->where('version_code', $configured->schema_version)->exists()
                || DB::table('school_databases')->where('id', '!=', $configured->id)->where('database_name', $configured->database_name)->exists()) {
                throw ValidationException::withMessages(['school' => 'No fue posible verificar la vinculación y versión de la base Gestión.']);
            }

            $inserted = $db->table('gestion_installations')->insertOrIgnore([
                'installation_id' => 1, 'school_uuid' => $school->uuid,
                'schema_version' => $configured->schema_version, 'timezone' => 'America/Santiago', 'created_at' => now(),
            ]);
            $identity = $db->table('gestion_installations')->where('installation_id', 1)->lockForUpdate()->first();
            if (! $identity || $identity->school_uuid !== $school->uuid) {
                throw ValidationException::withMessages(['school' => 'La identidad de la base Gestión no coincide con este colegio.']);
            }
            if ($inserted === 1) {
                $db->table('gestion_audit_events')->insert([
                    'audit_event_key' => (string) Str::ulid(), 'actor_platform_user_uuid' => $request->user()->uuid,
                    'actor_staff_key' => null, 'action' => 'gestion.installation_initialized', 'target_type' => 'installation',
                    'target_key' => null, 'metadata_json' => null, 'ip_address' => $request->ip(), 'occurred_at' => now(),
                ]);
            }
        });
    }
}
