<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SchoolDatabaseCredential;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\CatalogTestCase;

class AcademicOrganizationTest extends CatalogTestCase
{
    public function test_course_team_shows_assignments_on_requested_date_without_crossing_schools(): void
    {
        $this->travelTo(now('America/Santiago')->setDate(2027, 3, 1)->startOfDay());
        $school = School::factory()->create(['status' => 'active']);
        $other = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $outsider = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $this->prepareAcademicSchool($other, $outsider);
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $otherBase = "/api/v1/catalog/schools/{$other->uuid}/academic-organization";
        $year = $this->actingAs($admin)->postJson("$base/years", ['year_number' => 2027])->assertCreated()->json('data.academic_year_key');
        $course = $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => '1 A'])->assertCreated()->json('data.course_key');
        $subject = $this->postJson("$base/subjects", ['name' => 'Arte', 'assessment_type' => 'numeric', 'is_active' => true])->assertCreated()->json('data.subject_key');
        $link = "$base/courses/$course/subjects/$subject";
        $this->putJson($link, ['is_active' => true])->assertOk();
        $staff = (string) Str::ulid();
        $replacement = (string) Str::ulid();
        foreach ([$staff, $replacement] as $key) {
            $person = (string) Str::ulid();
            DB::connection($db)->table('gestion_people')->insert(['person_key' => $person, 'given_names' => 'Funcionario']);
            DB::connection($db)->table('gestion_staff')->insert(['staff_key' => $key, 'person_key' => $person, 'employment_status' => 'active']);
        }
        $this->putJson("$base/courses/$course/homeroom", ['staff_key' => $staff, 'effective_from' => '2027-03-01'])->assertOk();
        $this->putJson("$link/teacher", ['staff_key' => $staff, 'effective_from' => '2027-03-01'])->assertOk();
        $this->postJson("$link/replacements", ['staff_key' => $replacement, 'effective_from' => '2027-04-01', 'effective_until' => '2027-04-30'])->assertCreated();
        $this->postJson("$base/teams", ['course_key' => $course, 'staff_key' => $replacement, 'role_code' => 'pie_professional', 'effective_from' => '2027-04-01', 'effective_until' => '2027-04-30'])->assertCreated();
        $path = "$base/courses/$course/team";
        $this->actingAs($outsider)->getJson("$path?on=2027-04-10")->assertForbidden();
        $this->getJson("$otherBase/courses/$course/team?on=2027-04-10")->assertNotFound();
        $this->actingAs($admin)->getJson("$path?on=invalid")->assertUnprocessable();
        $this->getJson("$path?on=2028-01-01")->assertUnprocessable();
        $this->getJson("$path?on=2027-04-10")->assertOk()->assertJsonPath('data.on', '2027-04-10')
            ->assertJsonCount(1, 'data.leads')->assertJsonCount(1, 'data.support')->assertJsonCount(1, 'data.subjects')
            ->assertJsonCount(2, 'data.teaching')->assertJsonCount(2, 'data.staff');
        $this->getJson("$path?on=2027-05-01")->assertOk()->assertJsonCount(0, 'data.support')->assertJsonCount(1, 'data.teaching');
        $this->travelTo(now('America/Santiago')->setDate(2027, 5, 1)->startOfDay());
        $this->putJson($link, ['is_active' => false])->assertOk();
        $this->getJson("$path?on=2027-04-10")->assertOk()->assertJsonCount(1, 'data.subjects')->assertJsonCount(2, 'data.teaching');
        $this->getJson("$path?on=2027-05-02")->assertOk()->assertJsonCount(0, 'data.subjects')->assertJsonCount(0, 'data.teaching');
        $this->travelTo(now('America/Santiago')->setDate(2026, 12, 31)->startOfDay());
        $this->getJson($path)->assertOk()->assertJsonPath('data.on', '2027-01-01');
        Schema::connection($db)->drop('gestion_course_subject_status_events');
        Schema::connection($db)->drop('gestion_course_support_assignments');
        $this->getJson("$path?on=2027-04-10")->assertOk()->assertJsonPath('data.subject_history_ready', false)->assertJsonPath('data.support_ready', false)
            ->assertJsonCount(1, 'data.leads')->assertJsonCount(0, 'data.teaching')->assertJsonCount(0, 'data.support');
    }

    public function test_homeroom_teacher_management_preserves_history_and_school_boundaries(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $other = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $outsider = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $otherDb = $this->prepareAcademicSchool($other, $outsider);
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $otherBase = "/api/v1/catalog/schools/{$other->uuid}/academic-organization";
        $year = $this->actingAs($admin)->postJson("$base/years", ['year_number' => 2027, 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-20'])->assertCreated()->json('data.academic_year_key');
        $course = $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => '1 A'])->assertCreated()->json('data.course_key');
        $staff = (string) Str::ulid();
        $next = (string) Str::ulid();
        $inactive = (string) Str::ulid();
        $otherStaff = (string) Str::ulid();
        DB::connection($otherDb)->table('gestion_staff')->insert(['staff_key' => $otherStaff, 'person_key' => (string) Str::ulid(), 'employment_status' => 'active']);
        foreach ([$staff => 'active', $next => 'active', $inactive => 'inactive'] as $key => $status) {
            $person = (string) Str::ulid();
            DB::connection($db)->table('gestion_people')->insert(['person_key' => $person, 'given_names' => 'Funcionario']);
            DB::connection($db)->table('gestion_staff')->insert(['staff_key' => $key, 'person_key' => $person, 'employment_status' => $status]);
        }
        $path = "$base/courses/$course/homeroom";
        $this->actingAs($outsider)->putJson($path, ['staff_key' => $staff, 'effective_from' => '2027-03-01'])->assertForbidden();
        $this->actingAs($admin)->putJson("$otherBase/courses/$course/homeroom", ['staff_key' => $staff, 'effective_from' => '2027-03-01'])->assertForbidden();
        $this->actingAs($outsider)->putJson("$otherBase/courses/$course/homeroom", ['staff_key' => $staff, 'effective_from' => '2027-03-01'])->assertNotFound();
        $this->actingAs($admin)->putJson($path, ['staff_key' => $inactive, 'effective_from' => '2027-03-01'])->assertUnprocessable();
        $this->putJson($path, ['staff_key' => $otherStaff, 'effective_from' => '2027-03-01'])->assertUnprocessable();
        $this->putJson($path, ['staff_key' => (string) Str::ulid(), 'effective_from' => '2027-03-01'])->assertUnprocessable();
        $this->putJson($path, ['staff_key' => $staff, 'effective_from' => '2027-02-28'])->assertUnprocessable();
        $first = $this->putJson($path, ['staff_key' => $staff, 'effective_from' => '2027-03-01'])->assertOk()->json('data.course_lead_assignment_key');
        $this->putJson($path, ['staff_key' => $staff, 'effective_from' => '2027-03-01'])->assertOk()->assertJsonPath('data.course_lead_assignment_key', $first);
        $this->putJson($path, ['staff_key' => $next, 'effective_from' => '2027-03-01'])->assertUnprocessable();
        $this->putJson("$base/years/$year", ['year_number' => 2027, 'starts_on' => '2027-03-02', 'ends_on' => '2027-12-20'])->assertUnprocessable();
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->putJson($path, ['staff_key' => $next, 'effective_from' => '2027-05-01'])->assertStatus(503);
        self::assertNull(DB::connection($db)->table('gestion_course_lead_assignments')->where('course_lead_assignment_key', $first)->value('effective_until'));
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $second = $this->putJson($path, ['staff_key' => $next, 'effective_from' => '2027-05-01'])->assertOk()->json('data.course_lead_assignment_key');
        self::assertSame('2027-04-30', DB::connection($db)->table('gestion_course_lead_assignments')->where('course_lead_assignment_key', $first)->value('effective_until'));
        $this->putJson($path, ['staff_key' => null, 'effective_from' => '2027-06-01'])->assertOk()->assertJsonPath('data.course_lead_assignment_key', null);
        self::assertSame('2027-05-31', DB::connection($db)->table('gestion_course_lead_assignments')->where('course_lead_assignment_key', $second)->value('effective_until'));
        $this->getJson("$base/teams")->assertOk()->assertJsonCount(2, 'data.leads')->assertJsonPath('data.leads.0.course_lead_assignment_key', $first);
        self::assertSame(3, DB::connection($db)->table('gestion_audit_events')->where('action', 'academic.homeroom_teacher_changed')->count());
        self::assertSame(0, DB::connection($otherDb)->table('gestion_course_lead_assignments')->count());
        DB::connection($db)->table('gestion_course_lead_assignments')->insert(['course_lead_assignment_key' => (string) Str::ulid(), 'course_key' => $course, 'staff_key' => $staff, 'role_code' => 'homeroom_teacher', 'effective_from' => '2027-09-01']);
        $this->putJson($path, ['staff_key' => $next, 'effective_from' => '2027-07-01'])->assertUnprocessable();
        DB::connection($db)->table('gestion_course_lead_assignments')->insert(['course_lead_assignment_key' => (string) Str::ulid(), 'course_key' => $course, 'staff_key' => $next, 'role_code' => 'homeroom_teacher', 'effective_from' => '2027-07-01']);
        $this->putJson($path, ['staff_key' => null, 'effective_from' => '2027-10-01'])->assertUnprocessable();
    }

    public function test_course_subject_teacher_and_replacement_preserve_history_and_are_scoped(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $outsider = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $year = $this->actingAs($admin)->postJson("$base/years", ['year_number' => 2027, 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-20'])->assertCreated()->json('data.academic_year_key');
        $course = $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => '1 A'])->assertCreated()->json('data.course_key');
        $subject = $this->postJson("$base/subjects", ['name' => 'Tecnología', 'assessment_type' => 'numeric', 'is_active' => true])->assertCreated()->json('data.subject_key');
        $link = "$base/courses/$course/subjects/$subject";
        $this->putJson($link, ['is_active' => true])->assertOk();
        $lead = (string) Str::ulid();
        $substitute = (string) Str::ulid();
        foreach ([$lead, $substitute] as $staff) {
            DB::connection($db)->table('gestion_staff')->insert(['staff_key' => $staff, 'person_key' => (string) Str::ulid(), 'employment_status' => 'active']);
        }
        $this->actingAs($outsider)->putJson("$link/teacher", ['staff_key' => $lead, 'effective_from' => '2027-03-01'])->assertForbidden();
        $this->actingAs($admin)->putJson("$link/teacher", ['staff_key' => (string) Str::ulid(), 'effective_from' => '2027-03-01'])->assertUnprocessable();
        $this->putJson("$link/teacher", ['staff_key' => $lead, 'effective_from' => '2027-02-28'])->assertUnprocessable();
        Schema::connection($db)->rename('gestion_course_subject_status_events', 'gestion_course_subject_status_events_saved');
        $this->getJson($base)->assertOk()->assertJsonPath('data.subject_status_history_ready', false);
        $this->putJson("$link/teacher", ['staff_key' => $lead, 'effective_from' => '2027-03-01'])->assertUnprocessable();
        Schema::connection($db)->rename('gestion_course_subject_status_events_saved', 'gestion_course_subject_status_events');
        $this->putJson("$link/teacher", ['staff_key' => $lead, 'effective_from' => '2027-03-01'])->assertOk();
        $replacement = ['staff_key' => $substitute, 'effective_from' => '2027-04-01', 'effective_until' => '2027-04-30'];
        $this->postJson("$link/replacements", $replacement)->assertCreated();
        $this->putJson("$base/years/$year", ['year_number' => 2027, 'starts_on' => '2027-03-02', 'ends_on' => '2027-12-20'])->assertUnprocessable();
        $this->putJson("$base/years/$year", ['year_number' => 2027, 'starts_on' => '2027-03-01', 'ends_on' => '2027-04-15'])->assertUnprocessable();
        $this->postJson("$link/replacements", $replacement)->assertUnprocessable();
        $this->putJson("$link/teacher", ['staff_key' => $substitute, 'effective_from' => '2027-04-10'])->assertUnprocessable();
        $this->putJson($link, ['is_active' => false])->assertOk();
        $this->putJson($link, ['is_active' => true])->assertOk();
        self::assertSame(2, DB::connection($db)->table('gestion_teaching_assignments')->where('course_key', $course)->where('subject_key', $subject)->count());
        $this->putJson("$link/teacher", ['staff_key' => $substitute, 'effective_from' => '2027-05-01'])->assertOk();
        self::assertSame('2027-04-30', DB::connection($db)->table('gestion_teaching_assignments')->where('staff_key', $lead)->value('effective_until'));
        self::assertSame(3, DB::connection($db)->table('gestion_teaching_assignments')->count());
        $nextYear = $this->postJson("$base/years", ['year_number' => 2028])->assertCreated()->json('data.academic_year_key');
        $nextCourse = $this->postJson("$base/courses", ['academic_year_key' => $nextYear, 'name' => '1 A'])->assertCreated()->json('data.course_key');
        $copy = "$base/years/$nextYear/course-subject-copy";
        $parameters = ['source_year_key' => $year, 'source_on' => '2027-04-15', 'target_from' => '2028-03-01', 'mappings' => [['source_course_key' => $course, 'target_course_key' => $nextCourse]]];
        $preview = $this->postJson($copy, $parameters)->assertOk()->assertJsonPath('data.applied', false)->assertJsonPath('data.courses.0.subjects.0.staff_key', $lead)->json('data.preview_hash');
        self::assertSame(0, DB::connection($db)->table('gestion_course_subjects')->where('course_key', $nextCourse)->count());
        $this->postJson($copy, [...$parameters, 'preview_hash' => str_repeat('0', 64)])->assertStatus(409);
        $this->postJson($copy, [...$parameters, 'preview_hash' => $preview])->assertOk()->assertJsonPath('data.applied', true);
        self::assertSame($lead, DB::connection($db)->table('gestion_teaching_assignments')->where('course_key', $nextCourse)->where('role_label', 'lead')->value('staff_key'));
        self::assertSame(0, DB::connection($db)->table('gestion_teaching_assignments')->where('course_key', $nextCourse)->where('role_label', 'replacement')->count());
        $this->postJson($copy, [...$parameters, 'preview_hash' => $preview])->assertStatus(409);
    }

    public function test_schedule_read_is_authorized_scoped_to_course_and_detects_missing_tables(): void
    {
        $this->travelTo(now('America/Santiago')->setDate(2026, 11, 25)->startOfDay());
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $outsider = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $year = $this->actingAs($admin)->postJson("$base/years", ['year_number' => 2027])->assertCreated()->json('data.academic_year_key');
        $course = $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => '1 A'])->assertCreated()->json('data.course_key');
        $otherCourse = $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => '1 B'])->assertCreated()->json('data.course_key');
        $otherSchool = School::factory()->create(['status' => 'active']);
        $otherAdmin = User::factory()->create()->refresh();
        $this->prepareAcademicSchool($otherSchool, $otherAdmin);
        $otherBase = "/api/v1/catalog/schools/{$otherSchool->uuid}/academic-organization";
        $this->actingAs($otherAdmin)->getJson("$base/courses/$course/schedule")->assertForbidden();
        $this->getJson("$otherBase/courses/$course/schedule")->assertNotFound();
        $this->actingAs($admin)->getJson("$base/courses/$course/schedule")->assertOk()->assertJsonPath('data.ready', false);
        foreach (['gestion_schedule_templates', 'gestion_schedule_template_blocks', 'gestion_course_schedule_templates', 'gestion_schedule_versions', 'gestion_schedule_version_courses', 'gestion_schedule_activities', 'gestion_schedule_activity_courses', 'gestion_schedule_activity_staff'] as $table) {
            Schema::connection($db)->create($table, function (Blueprint $t) use ($table): void {
                if ($table === 'gestion_schedule_templates') {
                    $t->string('schedule_template_key');
                    $t->string('academic_year_key');
                    $t->string('name');
                    $t->boolean('is_active')->nullable();
                    $t->timestamps();
                }
                if ($table === 'gestion_schedule_template_blocks') {
                    $t->string('schedule_template_key');
                    $t->integer('weekday');
                    $t->integer('block_order');
                    $t->string('schedule_template_block_key')->nullable();
                    $t->string('name')->nullable();
                    $t->string('block_type')->nullable();
                    $t->string('starts_at')->nullable();
                    $t->string('ends_at')->nullable();
                    $t->timestamps();
                }
                if ($table === 'gestion_schedule_versions') {
                    $t->string('schedule_version_key');
                    $t->string('academic_year_key');
                    $t->string('name')->nullable();
                    $t->string('status')->nullable();
                    $t->date('effective_from')->nullable();
                    $t->date('effective_until')->nullable();
                    $t->integer('revision')->nullable();
                    $t->timestamp('published_at')->nullable();
                    $t->timestamps();
                }
                if ($table === 'gestion_schedule_version_courses') {
                    $t->string('schedule_version_key');
                    $t->string('course_key');
                }
                if ($table === 'gestion_schedule_activities') {
                    $t->string('schedule_activity_key');
                    $t->string('schedule_version_key');
                    $t->integer('weekday');
                    $t->string('starts_at');
                    $t->string('subject_key')->nullable();
                    $t->string('activity_type')->nullable();
                    $t->string('title')->nullable();
                    $t->string('ends_at')->nullable();
                    $t->timestamps();
                }
                if ($table === 'gestion_schedule_activity_courses') {
                    $t->string('schedule_activity_key');
                    $t->string('schedule_version_key');
                    $t->string('course_key');
                }
                if ($table === 'gestion_schedule_activity_staff') {
                    $t->string('schedule_activity_key');
                    $t->string('staff_key');
                }
                if ($table === 'gestion_course_schedule_templates') {
                    $t->string('course_key');
                    $t->string('course_schedule_template_key')->nullable();
                    $t->string('schedule_template_key')->nullable();
                    $t->date('effective_from')->nullable();
                    $t->date('effective_until')->nullable();
                    $t->timestamps();
                }
            });
        }
        $template = ['academic_year_key' => $year, 'name' => 'Mañana', 'blocks' => [
            ['weekday' => 1, 'name' => 'Primero', 'block_type' => 'class', 'starts_at' => '08:00', 'ends_at' => '08:45'],
            ['weekday' => 1, 'name' => 'Recreo', 'block_type' => 'break', 'starts_at' => '08:45', 'ends_at' => '09:00'],
            ['weekday' => 2, 'name' => 'Primero', 'block_type' => 'class', 'starts_at' => '08:00', 'ends_at' => '08:45'],
        ]];
        $templateKey = $this->postJson("$base/schedule-templates", $template)->assertCreated()->json('data.schedule_template_key');
        $this->postJson("$base/schedule-templates", $template)->assertUnprocessable();
        $bad = $template;
        $bad['name'] = 'Inválido';
        $bad['blocks'][1]['starts_at'] = '08:30';
        $this->postJson("$base/schedule-templates", $bad)->assertUnprocessable();
        self::assertSame(3, DB::connection($db)->table('gestion_schedule_template_blocks')->count());
        $key = (string) Str::ulid();
        DB::connection($db)->table('gestion_schedule_versions')->insert(['schedule_version_key' => $key, 'academic_year_key' => $year]);
        DB::connection($db)->table('gestion_schedule_version_courses')->insert(['schedule_version_key' => $key, 'course_key' => $course]);
        DB::connection($db)->table('gestion_schedule_activities')->insert(['schedule_activity_key' => 'activity', 'schedule_version_key' => $key, 'weekday' => 1, 'starts_at' => '08:00']);
        DB::connection($db)->table('gestion_schedule_activity_courses')->insert(['schedule_activity_key' => 'activity', 'schedule_version_key' => $key, 'course_key' => $course]);
        $this->getJson("$base/courses/$course/schedule")->assertOk()->assertJsonPath('data.ready', true)->assertJsonCount(1, 'data.activities');
        $this->getJson("$base/courses/$otherCourse/schedule")->assertOk()->assertJsonCount(0, 'data.activities');
        $draft = $this->postJson("$base/courses/$course/schedule-drafts", ['name' => 'Horario 2027'])->assertCreated()->json('data.schedule_version_key');
        self::assertSame('draft', DB::connection($db)->table('gestion_schedule_versions')->where('schedule_version_key', $draft)->value('status'));
        $subject = $this->postJson("$base/subjects", ['name' => 'Matemática', 'assessment_type' => 'numeric', 'is_active' => true])->assertCreated()->json('data.subject_key');
        $this->putJson("$base/courses/$course/subjects/$subject", ['is_active' => true])->assertOk();
        $activityPath = "$base/courses/$course/schedule-drafts/$draft/activities";
        $activity = ['revision' => 1, 'subject_key' => $subject, 'weekday' => 1, 'starts_at' => '08:00', 'ends_at' => '08:45'];
        $activityKey = $this->postJson($activityPath, $activity)->assertCreated()->assertJsonPath('data.revision', 2)->json('data.schedule_activity_key');
        $teacher = (string) Str::ulid();
        $replacementTeacher = (string) Str::ulid();
        foreach ([$teacher, $replacementTeacher] as $staff) {
            DB::connection($db)->table('gestion_staff')->insert(['staff_key' => $staff, 'person_key' => (string) Str::ulid(), 'employment_status' => 'active']);
        }
        $subjectPath = "$base/courses/$course/subjects/$subject";
        $this->putJson("$subjectPath/teacher", ['staff_key' => $teacher, 'effective_from' => '2027-03-01'])->assertOk();
        $this->postJson("$subjectPath/replacements", ['staff_key' => $replacementTeacher, 'effective_from' => '2027-04-01', 'effective_until' => '2027-04-30'])->assertCreated();
        $this->getJson("$base/courses/$course/schedule?on=2027-03-15")->assertOk()->assertJsonPath('data.subject_teachers.0.staff_key', $teacher);
        $this->getJson("$base/courses/$course/schedule?on=2027-04-15")->assertOk()->assertJsonPath('data.subject_teachers.0.staff_key', $replacementTeacher);
        $this->getJson("$base/courses/$course/schedule?on=2027-05-15")->assertOk()->assertJsonPath('data.subject_teachers.0.staff_key', $teacher);
        $this->postJson($activityPath, $activity)->assertStatus(409);
        $this->postJson($activityPath, [...$activity, 'revision' => 2, 'starts_at' => '08:30', 'ends_at' => '09:15'])->assertUnprocessable();
        $secondKey = $this->postJson($activityPath, [...$activity, 'revision' => 2, 'starts_at' => '08:45', 'ends_at' => '09:30'])->assertCreated()->json('data.schedule_activity_key');
        self::assertSame(3, DB::connection($db)->table('gestion_schedule_versions')->where('schedule_version_key', $draft)->value('revision'));
        $swapPath = "$base/courses/$course/schedule-drafts/$draft/swap";
        $this->postJson($swapPath, ['revision' => 3, 'first' => $activityKey, 'second' => $secondKey])->assertOk()->assertJsonPath('data.revision', 4);
        self::assertSame('08:45:00', DB::connection($db)->table('gestion_schedule_activities')->where('schedule_activity_key', $activityKey)->value('starts_at'));
        $this->postJson($swapPath, ['revision' => 3, 'first' => $activityKey, 'second' => $secondKey])->assertStatus(409);
        $this->postJson($swapPath, ['revision' => 4, 'first' => $activityKey, 'second' => $secondKey])->assertOk()->assertJsonPath('data.revision', 5);
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->postJson($swapPath, ['revision' => 5, 'first' => $activityKey, 'second' => $secondKey])->assertStatus(503);
        self::assertSame('08:00:00', DB::connection($db)->table('gestion_schedule_activities')->where('schedule_activity_key', $activityKey)->value('starts_at'));
        self::assertSame(5, DB::connection($db)->table('gestion_schedule_versions')->where('schedule_version_key', $draft)->value('revision'));
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');

        $this->putJson("$activityPath/$activityKey", [...$activity, 'revision' => 5, 'weekday' => 2])->assertOk()->assertJsonPath('data.revision', 6);
        self::assertSame(2, DB::connection($db)->table('gestion_schedule_activities')->where('schedule_activity_key', $activityKey)->value('weekday'));
        $this->putJson("$activityPath/$activityKey", [...$activity, 'revision' => 5, 'weekday' => 3])->assertStatus(409);
        $this->deleteJson("$activityPath/$secondKey", ['revision' => 6])->assertOk()->assertJsonPath('data.revision', 7);
        $this->deleteJson("$activityPath/$activityKey", ['revision' => 6])->assertStatus(409);

        self::assertSame(1, DB::connection($db)->table('gestion_audit_events')->where('action', 'academic.schedule_draft_created')->count());
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->postJson("$base/courses/$course/schedule-drafts", ['name' => 'Otro'])->assertStatus(503);
        self::assertSame(2, DB::connection($db)->table('gestion_schedule_versions')->count());
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $publish = "$base/courses/$course/schedule-drafts/$draft/publish";
        $this->postJson($publish, ['revision' => 3, 'schedule_template_key' => $templateKey, 'effective_from' => '2027-03-01'])->assertStatus(409);
        $this->postJson($publish, ['revision' => 7, 'schedule_template_key' => $templateKey, 'effective_from' => '2028-03-01'])->assertUnprocessable();
        $this->postJson($publish, ['revision' => 7, 'schedule_template_key' => $templateKey, 'effective_from' => '2027-03-01', 'effective_until' => '2027-12-31'])->assertOk()->assertJsonPath('data.revision', 8);
        self::assertSame('published', DB::connection($db)->table('gestion_schedule_versions')->where('schedule_version_key', $draft)->value('status'));
        $this->putJson("$base/courses/$otherCourse/subjects/$subject", ['is_active' => true])->assertOk();
        $otherVersion = (string) Str::ulid();
        $otherActivity = (string) Str::ulid();
        DB::connection($db)->table('gestion_schedule_versions')->insert(['schedule_version_key' => $otherVersion, 'academic_year_key' => $year, 'status' => 'published', 'effective_from' => '2027-03-01', 'effective_until' => '2027-12-31']);
        DB::connection($db)->table('gestion_schedule_activities')->insert(['schedule_activity_key' => $otherActivity, 'schedule_version_key' => $otherVersion, 'subject_key' => $subject, 'activity_type' => 'class', 'weekday' => 2, 'starts_at' => '08:00:00', 'ends_at' => '08:45:00']);
        DB::connection($db)->table('gestion_schedule_activity_courses')->insert(['schedule_activity_key' => $otherActivity, 'schedule_version_key' => $otherVersion, 'course_key' => $otherCourse]);
        $this->putJson("$base/courses/$otherCourse/subjects/$subject/teacher", ['staff_key' => $teacher, 'effective_from' => '2027-04-01'])->assertOk()->assertJsonPath('data.conflicts_checked', true)->assertJsonPath('data.schedule_conflicts.0.date', '2027-05-04')->assertJsonPath('data.schedule_conflicts.0.other_course_key', $course);
        $this->getJson("$base/courses/$course/schedule")->assertOk()->assertJsonCount(1, 'data.template_assignments')->assertJsonPath('data.template_assignments.0.schedule_template_key', $templateKey);
        $this->getJson("$base/courses/$otherCourse/schedule")->assertOk()->assertJsonCount(0, 'data.template_assignments');
        $this->putJson("$activityPath/$activityKey", [...$activity, 'revision' => 8])->assertUnprocessable();
        $copyPath = "$base/courses/$course/schedules/$draft/copy";
        $this->postJson($copyPath, ['name' => 'Copia', 'revision' => 5])->assertStatus(409);
        $copy = $this->postJson($copyPath, ['name' => 'Copia', 'revision' => 8])->assertCreated()->json('data.schedule_version_key');
        self::assertSame('draft', DB::connection($db)->table('gestion_schedule_versions')->where('schedule_version_key', $copy)->value('status'));
        self::assertSame(1, DB::connection($db)->table('gestion_schedule_activities')->where('schedule_version_key', $copy)->count());

        $secondDraft = $this->postJson("$base/courses/$course/schedule-drafts", ['name' => 'Siguiente'])->assertCreated()->json('data.schedule_version_key');
        $secondPath = "$base/courses/$course/schedule-drafts/$secondDraft";
        $this->postJson("$secondPath/activities", $activity)->assertCreated();
        $this->postJson("$secondPath/publish", ['revision' => 2, 'schedule_template_key' => $templateKey, 'effective_from' => '2027-06-01'])->assertUnprocessable();
        $endPath = "$base/courses/$course/schedules/$draft/end";
        $this->postJson($endPath, ['revision' => 5, 'effective_until' => '2027-05-31'])->assertStatus(409);
        $this->postJson($endPath, ['revision' => 8, 'effective_until' => '2026-12-31'])->assertUnprocessable();
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->postJson($endPath, ['revision' => 8, 'effective_until' => '2027-05-31'])->assertStatus(503);
        self::assertSame('2027-12-31', DB::connection($db)->table('gestion_schedule_versions')->where('schedule_version_key', $draft)->value('effective_until'));
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $this->postJson($endPath, ['revision' => 8, 'effective_until' => '2027-05-31'])->assertOk()->assertJsonPath('data.revision', 9);
        self::assertSame('2027-05-31', DB::connection($db)->table('gestion_course_schedule_templates')->where('course_key', $course)->value('effective_until'));
        $this->postJson("$secondPath/publish", ['revision' => 2, 'schedule_template_key' => $templateKey, 'effective_from' => '2027-06-01'])->assertOk();
        $personKey = (string) Str::ulid();
        $staffKey = (string) Str::ulid();
        DB::connection($db)->table('gestion_people')->insert(['person_key' => $personKey, 'given_names' => 'Docente']);
        DB::connection($db)->table('gestion_staff')->insert(['staff_key' => $staffKey, 'person_key' => $personKey, 'employment_status' => 'active']);
        DB::connection($db)->table('gestion_schedule_activity_staff')->insert(['schedule_activity_key' => $activityKey, 'staff_key' => $staffKey]);
        $this->putJson("$base/courses/$otherCourse/subjects/$subject", ['is_active' => true])->assertOk();
        $otherDraft = $this->postJson("$base/courses/$otherCourse/schedule-drafts", ['name' => 'Otro curso'])->assertCreated()->json('data.schedule_version_key');
        $otherPath = "$base/courses/$otherCourse/schedule-drafts/$otherDraft";
        $otherActivity = $this->postJson("$otherPath/activities", [...$activity, 'weekday' => 2])->assertCreated()->json('data.schedule_activity_key');
        DB::connection($db)->table('gestion_schedule_activity_staff')->insert(['schedule_activity_key' => $otherActivity, 'staff_key' => $staffKey]);
        $this->postJson("$otherPath/publish", ['revision' => 2, 'schedule_template_key' => $templateKey, 'effective_from' => '2027-03-01', 'effective_until' => '2027-05-31'])->assertUnprocessable();
        $thirdCourse = $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => '1 C'])->assertCreated()->json('data.course_key');
        $this->putJson("$base/courses/$thirdCourse/subjects/$subject", ['is_active' => true])->assertOk();
        $thirdDraft = $this->postJson("$base/courses/$thirdCourse/schedule-drafts", ['name' => 'Tercer curso'])->assertCreated()->json('data.schedule_version_key');
        $thirdPath = "$base/courses/$thirdCourse/schedule-drafts/$thirdDraft";
        $thirdActivity = $this->postJson("$thirdPath/activities", [...$activity, 'weekday' => 2])->assertCreated()->json('data.schedule_activity_key');
        DB::connection($db)->table('gestion_schedule_activity_staff')->insert(['schedule_activity_key' => $thirdActivity, 'staff_key' => $staffKey]);
        $thirdPublish = ['revision' => 2, 'schedule_template_key' => $templateKey, 'effective_from' => '2027-03-01', 'effective_until' => '2027-05-31'];
        $this->postJson("$thirdPath/publish", $thirdPublish)->assertUnprocessable();
        $this->postJson("$thirdPath/publish", [...$thirdPublish, 'accept_conflicts' => true])->assertOk()->assertJsonPath('data.manual_conflict', true);
        $fourthCourse = $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => '1 D'])->assertCreated()->json('data.course_key');
        $fourthSubject = "$base/courses/$fourthCourse/subjects/$subject";
        $this->putJson($fourthSubject, ['is_active' => true])->assertOk();
        $this->putJson("$fourthSubject/teacher", ['staff_key' => $teacher, 'effective_from' => '2027-05-01'])->assertOk();
        $fourthDraft = $this->postJson("$base/courses/$fourthCourse/schedule-drafts", ['name' => 'Cuarto curso'])->assertCreated()->json('data.schedule_version_key');
        $fourthPath = "$base/courses/$fourthCourse/schedule-drafts/$fourthDraft";
        $this->postJson("$fourthPath/activities", [...$activity, 'weekday' => 2])->assertCreated();
        $fourthPublish = ['revision' => 2, 'schedule_template_key' => $templateKey, 'effective_from' => '2027-05-01', 'effective_until' => '2027-05-31'];
        $this->postJson("$fourthPath/publish", $fourthPublish)->assertUnprocessable();
        self::assertSame('draft', DB::connection($db)->table('gestion_schedule_versions')->where('schedule_version_key', $fourthDraft)->value('status'));
        $this->postJson("$fourthPath/publish", [...$fourthPublish, 'accept_conflicts' => true])->assertOk()->assertJsonPath('data.conflicts_checked', true)->assertJsonPath('data.schedule_conflicts.0.staff_key', $teacher);

        $this->travelTo(now('America/Santiago')->setDate(2027, 5, 3)->startOfDay());
        $this->putJson($subjectPath, ['is_active' => false])->assertOk();
        $this->getJson("$base/courses/$course/schedule?on=2027-04-15")->assertOk()->assertJsonPath('data.subject_teachers.0.staff_key', $replacementTeacher);
        $this->getJson("$base/courses/$course/schedule?on=2027-05-15")->assertOk()->assertJsonCount(0, 'data.subject_teachers');
        $this->travelTo(now('America/Santiago')->setDate(2027, 6, 1)->startOfDay());
        $this->putJson($subjectPath, ['is_active' => true])->assertOk();
        $this->getJson("$base/courses/$course/schedule?on=2027-05-15")->assertOk()->assertJsonCount(0, 'data.subject_teachers');
        $this->getJson("$base/courses/$course/schedule?on=2027-06-15")->assertOk()->assertJsonPath('data.subject_teachers.0.staff_key', $teacher);
        $this->putJson($subjectPath, ['is_active' => false])->assertOk();
        $this->putJson($subjectPath, ['is_active' => true])->assertOk();
        $this->getJson("$base/courses/$course/schedule?on=2027-06-15")->assertOk()->assertJsonPath('data.subject_teachers.0.staff_key', $teacher);

        $this->actingAs($outsider)->getJson("$base/courses/$course/schedule")->assertForbidden();
        $this->postJson("$base/courses/$course/schedule-drafts", ['name' => 'Prohibido'])->assertForbidden();
    }

    public function test_support_assignments_are_scoped_to_school_audited_and_do_not_overlap(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $other = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $outsider = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $otherDb = $this->prepareAcademicSchool($other, $outsider);
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $year = $this->actingAs($admin)->postJson("$base/years", ['year_number' => 2027])->assertCreated()->json('data.academic_year_key');
        $course = $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => '1 A'])->assertCreated()->json('data.course_key');
        $person = (string) Str::ulid();
        $staff = (string) Str::ulid();
        DB::connection($db)->table('gestion_people')->insert(['person_key' => $person, 'given_names' => 'Docente', 'paternal_surname' => 'Prueba']);
        DB::connection($db)->table('gestion_staff')->insert(['staff_key' => $staff, 'person_key' => $person, 'employment_status' => 'active']);
        $data = ['course_key' => $course, 'staff_key' => $staff, 'role_code' => 'pie_teacher', 'effective_from' => '2027-03-01', 'effective_until' => null];
        $key = $this->postJson("$base/teams", $data)->assertCreated()->json('data.course_support_assignment_key');
        $this->postJson("$base/teams", [...$data, 'effective_from' => '2027-05-01'])->assertUnprocessable();
        $this->putJson("$base/teams/$key", [...$data, 'effective_until' => '2027-06-30'])->assertOk();
        $this->postJson("$base/teams", [...$data, 'effective_from' => '2027-07-01'])->assertCreated();
        DB::connection($db)->table('gestion_course_lead_assignments')->insert(['course_key' => $course, 'staff_key' => $staff, 'role_code' => 'homeroom_teacher', 'effective_from' => '2027-03-01']);
        DB::connection($db)->table('gestion_teaching_assignments')->insert(['course_key' => $course, 'staff_key' => $staff, 'subject_key' => (string) Str::ulid(), 'role_label' => 'lead', 'effective_from' => '2027-03-01']);
        $this->getJson("$base/teams")->assertOk()->assertJsonCount(2, 'data.support')->assertJsonCount(1, 'data.staff')->assertJsonCount(1, 'data.leads')->assertJsonCount(1, 'data.teaching');
        $this->postJson("$base/teams", [...$data, 'effective_from' => '2028-01-01'])->assertUnprocessable();
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->postJson("$base/teams", [...$data, 'role_code' => 'support'])->assertStatus(503);
        self::assertSame(2, DB::connection($db)->table('gestion_course_support_assignments')->count());
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $this->actingAs($outsider)->getJson("$base/teams")->assertForbidden();
        $otherBase = "/api/v1/catalog/schools/{$other->uuid}/academic-organization";
        $this->postJson("$otherBase/teams", $data)->assertNotFound();
        self::assertSame(0, DB::connection($otherDb)->table('gestion_course_support_assignments')->count());
        self::assertSame(3, DB::connection($db)->table('gestion_audit_events')->whereIn('action', ['academic.support_created', 'academic.support_updated'])->count());
    }

    public function test_teams_report_missing_migration_without_breaking_academic_index(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        Schema::connection($db)->drop('gestion_course_support_assignments');
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $this->actingAs($admin)->getJson("$base/teams")->assertOk()->assertJsonPath('data.ready', false);
        $this->getJson($base)->assertOk();
    }

    public function test_courses_can_have_different_day_types_and_preserve_existing_values(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $otherSchool = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $otherAdmin = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $otherDb = $this->prepareAcademicSchool($otherSchool, $otherAdmin);
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $year = $this->actingAs($admin)->postJson("$base/years", ['year_number' => 2027])->assertCreated()->json('data.academic_year_key');
        $course = ['academic_year_key' => $year, 'name' => '1° A', 'shift_code' => 'Texto previo', 'day_type' => 'half_day', 'session_code' => 'morning'];
        $key = $this->postJson("$base/courses", $course)->assertCreated()->json('data.course_key');
        $this->actingAs($otherAdmin)->putJson("$base/courses/$key", $course)->assertForbidden();
        $otherBase = "/api/v1/catalog/schools/{$otherSchool->uuid}/academic-organization";
        $otherYear = $this->postJson("$otherBase/years", ['year_number' => 2027])->assertCreated()->json('data.academic_year_key');
        $this->putJson("$otherBase/courses/$key", [...$course, 'academic_year_key' => $otherYear])->assertNotFound();
        self::assertSame(0, DB::connection($otherDb)->table('gestion_course_day_profiles')->count());
        $this->actingAs($admin);
        $this->postJson("$base/courses", [...$course, 'name' => '1° B', 'day_type' => 'full_day', 'session_code' => 'mixed'])->assertCreated();
        $this->getJson($base)->assertOk()->assertJsonPath('data.course_days_ready', true)->assertJsonCount(2, 'data.course_days');
        $this->putJson("$base/courses/$key", ['academic_year_key' => $year, 'name' => '1° A editado'])->assertOk();
        $profile = DB::connection($db)->table('gestion_course_day_profiles')->where('course_key', $key)->first();
        self::assertSame('half_day', $profile->day_type);
        self::assertSame('morning', $profile->session_code);
        self::assertSame('Texto previo', DB::connection($db)->table('gestion_courses')->where('course_key', $key)->value('shift_code'));
        $this->putJson("$base/courses/$key", ['academic_year_key' => $year, 'name' => '1° A editado', 'day_type' => 'full_day'])->assertOk();
        $profile = DB::connection($db)->table('gestion_course_day_profiles')->where('course_key', $key)->first();
        self::assertSame('full_day', $profile->day_type);
        self::assertSame('morning', $profile->session_code);
        $this->putJson("$base/courses/$key", [...$course, 'day_type' => 'invalid'])->assertUnprocessable();
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->putJson("$base/courses/$key", [...$course, 'day_type' => 'half_day'])->assertStatus(503);
        self::assertSame('full_day', DB::connection($db)->table('gestion_course_day_profiles')->where('course_key', $key)->value('day_type'));
    }

    public function test_missing_course_day_migration_preserves_course_operations(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        Schema::connection($db)->drop('gestion_course_day_profiles');
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $this->actingAs($admin)->getJson($base)->assertOk()->assertJsonPath('data.course_days_ready', false);
        $year = $this->postJson("$base/years", ['year_number' => 2027])->assertCreated()->json('data.academic_year_key');
        $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => '1° A', 'day_type' => 'half_day'])->assertUnprocessable();
        $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => '1° A'])->assertCreated();
    }

    public function test_school_without_subject_migration_can_still_use_years_and_courses(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        Schema::connection($db)->drop('gestion_course_subjects');
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $this->actingAs($admin)->getJson($base)->assertOk()->assertJsonPath('data.subjects_ready', false);
        $year = $this->postJson("$base/years", ['year_number' => 2027])->assertCreated()->json('data.academic_year_key');
        $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => '1° A'])->assertCreated();
        $this->postJson("$base/subjects", ['name' => 'Tecnología', 'assessment_type' => 'numeric', 'is_active' => true])->assertUnprocessable();
    }

    public function test_preschool_spaces_require_the_migration_and_remain_scoped_to_the_school(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $other = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $outsider = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $this->prepareAcademicSchool($other, $outsider);
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $space = ['name' => 'Taller propio', 'curriculum_scope' => 'preschool', 'assessment_type' => 'none', 'is_active' => true, 'nuclei' => ['artistic_languages', 'body_movement']];

        $this->actingAs($admin)->getJson($base)->assertOk()->assertJsonPath('data.preschool_curriculum_ready', false)->assertJsonCount(8, 'data.preschool_nuclei');
        $this->postJson("$base/subjects", $space)->assertUnprocessable();
        Schema::connection($db)->table('gestion_subjects', fn (Blueprint $t) => $t->string('curriculum_scope')->default('general'));
        Schema::connection($db)->table('gestion_subjects', fn (Blueprint $t) => $t->string('short_name', 80)->nullable());
        Schema::connection($db)->create('gestion_preschool_subject_nuclei', function (Blueprint $t): void {
            $t->string('subject_key');
            $t->string('nucleus_code');
            $t->boolean('is_active');
            $t->timestamp('updated_at')->nullable();
            $t->primary(['subject_key', 'nucleus_code']);
        });
        $this->actingAs($outsider)->postJson("$base/subjects", $space)->assertForbidden();
        $this->actingAs($admin)->postJson("$base/subjects", [...$space, 'nuclei' => ['not_a_nucleus']])->assertUnprocessable();
        $this->postJson("$base/subjects", [...$space, 'assessment_type' => 'numeric'])->assertUnprocessable();
        $subject = $this->postJson("$base/subjects", [...$space, 'short_name' => 'Taller'])->assertCreated()->json('data.subject_key');
        $this->getJson($base)->assertOk()->assertJsonPath('data.preschool_curriculum_ready', true)->assertJsonPath('data.subjects.0.short_name', 'Taller')->assertJsonCount(2, 'data.preschool_subject_nuclei');
        $this->putJson("$base/subjects/$subject", [...$space, 'nuclei' => ['verbal_language']])->assertOk();
        self::assertSame('Taller', DB::connection($db)->table('gestion_subjects')->where('subject_key', $subject)->value('short_name'));
        self::assertSame(1, DB::connection($db)->table('gestion_preschool_subject_nuclei')->where('subject_key', $subject)->where('is_active', true)->count());
        $this->putJson("$base/subjects/$subject", [...$space, 'curriculum_scope' => 'general', 'assessment_type' => 'numeric'])->assertUnprocessable();

        $year = $this->postJson("$base/years", ['year_number' => 2027])->assertCreated()->json('data.academic_year_key');
        $preschool = $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => 'NT1', 'education_level_code' => 'parvularia'])->assertCreated()->json('data.course_key');
        $primary = $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => '1 A', 'education_level_code' => 'basica'])->assertCreated()->json('data.course_key');
        $this->putJson("$base/courses/$primary/subjects/$subject", ['is_active' => true])->assertUnprocessable();
        $this->putJson("$base/courses/$preschool/subjects/$subject", ['is_active' => true])->assertOk();
        $this->putJson("$base/courses/$preschool", ['academic_year_key' => $year, 'name' => 'NT1', 'education_level_code' => 'basica'])->assertUnprocessable();
        $otherBase = "/api/v1/catalog/schools/{$other->uuid}/academic-organization";
        $this->actingAs($outsider)->getJson($otherBase)->assertOk()->assertJsonCount(0, 'data.subjects');
        $this->putJson("$otherBase/courses/$preschool/subjects/$subject", ['is_active' => true])->assertNotFound();
    }

    public function test_preschool_space_domain_and_initial_course_are_saved_together(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        Schema::connection($db)->table('gestion_subjects', fn (Blueprint $t) => $t->string('curriculum_scope')->default('general'));
        Schema::connection($db)->create('gestion_preschool_subject_nuclei', function (Blueprint $t): void {
            $t->string('subject_key');
            $t->string('nucleus_code');
            $t->boolean('is_active');
            $t->timestamp('updated_at')->nullable();
            $t->primary(['subject_key', 'nucleus_code']);
        });
        $this->actingAs($admin);
        $year = $this->postJson("$base/years", ['year_number' => 2027])->assertCreated()->json('data.academic_year_key');
        $course = $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => 'Kínder', 'education_level_code' => 'parvularia'])->assertCreated()->json('data.course_key');
        $primary = $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => '1 Básico', 'education_level_code' => 'basica'])->assertCreated()->json('data.course_key');
        $space = ['name' => 'Taller', 'curriculum_scope' => 'preschool', 'assessment_type' => 'none', 'is_active' => true, 'preschool_domain_code' => 'communication', 'course_key' => $course];
        $this->getJson($base)->assertJsonPath('data.preschool_domain_ready', false);
        $this->getJson($base)->assertJsonPath('data.preschool_play_icons_ready', false);
        $this->postJson("$base/subjects", $space)->assertUnprocessable();
        Schema::connection($db)->table('gestion_subjects', function (Blueprint $t): void {
            $t->string('preschool_domain_code', 24)->nullable();
            $t->string('icon_key', 32)->nullable();
        });
        $this->postJson("$base/subjects", [...$space, 'preschool_domain_code' => 'invalid'])->assertUnprocessable();
        $this->postJson("$base/subjects", [...$space, 'course_key' => $primary])->assertUnprocessable();
        $otherSchool = School::factory()->create(['status' => 'active']);
        $otherAdmin = User::factory()->create()->refresh();
        $this->prepareAcademicSchool($otherSchool, $otherAdmin);
        $otherBase = "/api/v1/catalog/schools/{$otherSchool->uuid}/academic-organization";
        $otherYear = $this->actingAs($otherAdmin)->postJson("$otherBase/years", ['year_number' => 2027])->assertCreated()->json('data.academic_year_key');
        $otherCourse = $this->postJson("$otherBase/courses", ['academic_year_key' => $otherYear, 'name' => 'Kínder', 'education_level_code' => 'parvularia'])->assertCreated()->json('data.course_key');
        $this->actingAs($admin)->postJson("$base/subjects", [...$space, 'course_key' => $otherCourse])->assertNotFound();
        self::assertSame(0, DB::connection($db)->table('gestion_subjects')->count());
        $key = $this->postJson("$base/subjects", $space)->assertCreated()->json('data.subject_key');
        $this->getJson($base)->assertOk()->assertJsonPath('data.preschool_domain_ready', true)->assertJsonPath('data.subjects.0.preschool_domain_code', 'communication');
        self::assertTrue(DB::connection($db)->table('gestion_course_subjects')->where('course_key', $course)->where('subject_key', $key)->where('is_active', true)->exists());
        $this->getJson($base)->assertJsonPath('data.preschool_play_icons_ready', true);
        foreach (['preschool_puzzle', 'preschool_blocks', 'preschool_games', 'preschool_ball', 'preschool_cookie', 'preschool_nature', 'preschool_animals'] as $icon) {
            $this->putJson("$base/subjects/$key", ['name' => 'Taller', 'curriculum_scope' => 'preschool', 'assessment_type' => 'none', 'is_active' => true, 'icon_key' => $icon])->assertOk();
            self::assertSame($icon, DB::connection($db)->table('gestion_subjects')->where('subject_key', $key)->value('icon_key'));
        }
        $this->putJson("$base/subjects/$key", ['name' => 'Taller', 'assessment_type' => 'none', 'is_active' => true, 'icon_key' => 'preschool_unknown'])->assertUnprocessable();
        self::assertSame(0, DB::connection($db)->table('gestion_preschool_subject_nuclei')->count());
        $this->putJson("$base/subjects/$key", ['name' => 'Taller', 'curriculum_scope' => 'preschool', 'assessment_type' => 'none', 'is_active' => true])->assertOk();
        self::assertSame('communication', DB::connection($db)->table('gestion_subjects')->where('subject_key', $key)->value('preschool_domain_code'));
        $legacy = $this->postJson("$base/subjects", ['name' => 'Espacio anterior', 'curriculum_scope' => 'preschool', 'assessment_type' => 'none', 'is_active' => true, 'nuclei' => ['artistic_languages']])->assertCreated()->json('data.subject_key');
        $this->putJson("$base/subjects/$legacy", ['name' => 'Espacio anterior', 'curriculum_scope' => 'preschool', 'assessment_type' => 'none', 'is_active' => true, 'preschool_domain_code' => 'communication'])->assertOk();
        self::assertTrue(DB::connection($db)->table('gestion_preschool_subject_nuclei')->where('subject_key', $legacy)->where('nucleus_code', 'artistic_languages')->where('is_active', true)->exists());
        $this->postJson("$base/subjects", ['name' => 'General', 'assessment_type' => 'numeric', 'is_active' => true, 'preschool_domain_code' => 'personal'])->assertUnprocessable();
    }

    public function test_subjects_can_be_managed_and_linked_to_courses_without_a_teacher(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $other = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $outsider = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $otherDb = $this->prepareAcademicSchool($other, $outsider);
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $subject = ['name' => 'Tecnología', 'education_code' => null, 'assessment_type' => 'numeric', 'color_hex' => '#229d91', 'is_active' => true];
        $this->actingAs($outsider)->postJson("$base/subjects", $subject)->assertForbidden();
        $key = $this->actingAs($admin)->postJson("$base/subjects", $subject)->assertCreated()->json('data.subject_key');
        $this->postJson("$base/subjects", [...$subject, 'name' => 'tecnología'])->assertUnprocessable();
        $this->postJson("$base/subjects", [...$subject, 'color_hex' => 'invalid'])->assertUnprocessable();
        $this->getJson($base)->assertOk()->assertJsonPath('data.subjects.0.color_hex', '#229D91');
        $year = $this->postJson("$base/years", ['year_number' => 2027])->assertCreated()->json('data.academic_year_key');
        $course = $this->postJson("$base/courses", ['academic_year_key' => $year, 'name' => '1° A'])->assertCreated()->json('data.course_key');
        $link = "$base/courses/$course/subjects/$key";
        $otherBase = "/api/v1/catalog/schools/{$other->uuid}/academic-organization";
        $otherKey = $this->actingAs($outsider)->postJson("$otherBase/subjects", [...$subject, 'name' => 'Otra asignatura'])->assertCreated()->json('data.subject_key');
        $this->actingAs($admin)->putJson("$base/courses/$course/subjects/$otherKey", ['is_active' => true])->assertNotFound();
        $this->putJson($link, ['is_active' => true])->assertOk();
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->putJson("$base/subjects/$key", [...$subject, 'name' => 'Nombre modificado'])->assertStatus(503);
        self::assertSame('Tecnología', DB::connection($db)->table('gestion_subjects')->where('subject_key', $key)->value('name'));
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $this->putJson("$base/subjects/$key", [...$subject, 'is_active' => false])->assertUnprocessable();
        self::assertSame(1, DB::connection($db)->table('gestion_course_subjects')->count());
        $this->putJson($link, ['is_active' => true])->assertOk();
        self::assertSame(1, DB::connection($db)->table('gestion_course_subjects')->count());
        DB::connection($db)->table('gestion_teaching_assignments')->insert(['course_key' => $course, 'subject_key' => $key, 'effective_until' => null]);
        $this->putJson($link, ['is_active' => false])->assertOk();
        self::assertSame(1, DB::connection($db)->table('gestion_teaching_assignments')->where('course_key', $course)->where('subject_key', $key)->count());
        $this->putJson($link, ['is_active' => true])->assertOk();
        self::assertSame(1, DB::connection($db)->table('gestion_teaching_assignments')->where('course_key', $course)->where('subject_key', $key)->count());
        DB::connection($db)->table('gestion_teaching_assignments')->delete();
        $this->putJson($link, ['is_active' => false])->assertOk();
        DB::connection($db)->table('gestion_teaching_assignments')->insert(['course_key' => $course, 'subject_key' => $key, 'effective_until' => null]);
        $this->putJson("$base/subjects/$key", [...$subject, 'is_active' => false])->assertUnprocessable();
        DB::connection($db)->table('gestion_teaching_assignments')->delete();
        $this->putJson("$base/subjects/$key", [...$subject, 'is_active' => false])->assertOk();
        $this->putJson($link, ['is_active' => true])->assertUnprocessable();
        $this->actingAs($outsider)->getJson($base)->assertForbidden();
        self::assertSame(1, DB::connection($otherDb)->table('gestion_subjects')->count());
        self::assertSame(0, DB::connection($otherDb)->table('gestion_course_subjects')->count());
    }

    public function test_subject_icon_is_optional_validated_and_preserved_when_omitted(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $subject = ['name' => 'Taller', 'assessment_type' => 'numeric', 'is_active' => true];
        $this->actingAs($admin)->getJson($base)->assertOk()->assertJsonPath('data.subject_icons_ready', false);
        $this->postJson("$base/subjects", [...$subject, 'icon_key' => 'nursing'])->assertUnprocessable();
        Schema::connection($db)->table('gestion_subjects', fn (Blueprint $table) => $table->string('icon_key', 32)->nullable());
        $this->postJson("$base/subjects", [...$subject, 'icon_key' => 'invalid'])->assertUnprocessable();
        $key = $this->postJson("$base/subjects", [...$subject, 'icon_key' => 'nursing'])->assertCreated()->json('data.subject_key');
        $this->getJson($base)->assertOk()->assertJsonPath('data.subject_icons_ready', true)->assertJsonPath('data.subjects.0.icon_key', 'nursing');
        $this->putJson("$base/subjects/$key", $subject)->assertOk();
        self::assertSame('nursing', DB::connection($db)->table('gestion_subjects')->where('subject_key', $key)->value('icon_key'));
        $this->putJson("$base/subjects/$key", [...$subject, 'icon_key' => null])->assertOk();
        self::assertNull(DB::connection($db)->table('gestion_subjects')->where('subject_key', $key)->value('icon_key'));
    }

    public function test_subject_short_name_is_optional_validated_and_scoped_to_the_school(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $subject = ['name' => 'Historia, Geografía y Ciencias Sociales', 'assessment_type' => 'numeric', 'is_active' => true];
        $this->actingAs($admin)->getJson($base)->assertOk()->assertJsonPath('data.subject_short_names_ready', false);
        $this->postJson("$base/subjects", [...$subject, 'short_name' => 'Historia'])->assertUnprocessable();
        Schema::connection($db)->table('gestion_subjects', fn (Blueprint $table) => $table->string('short_name', 80)->nullable());
        $this->postJson("$base/subjects", [...$subject, 'short_name' => str_repeat('x', 81)])->assertUnprocessable();
        $key = $this->postJson("$base/subjects", [...$subject, 'short_name' => '  Historia y Cs. Sociales  '])->assertCreated()->json('data.subject_key');
        $this->getJson($base)->assertOk()->assertJsonPath('data.subject_short_names_ready', true)
            ->assertJsonPath('data.subjects.0.name', $subject['name'])->assertJsonPath('data.subjects.0.short_name', 'Historia y Cs. Sociales');
        $this->putJson("$base/subjects/$key", $subject)->assertOk();
        self::assertSame('Historia y Cs. Sociales', DB::connection($db)->table('gestion_subjects')->where('subject_key', $key)->value('short_name'));
        $this->putJson("$base/subjects/$key", [...$subject, 'short_name' => null])->assertOk();
        self::assertNull(DB::connection($db)->table('gestion_subjects')->where('subject_key', $key)->value('short_name'));
        $outsider = User::factory()->create()->refresh();
        $this->actingAs($outsider)->putJson("$base/subjects/$key", [...$subject, 'short_name' => 'Ajeno'])->assertForbidden();
    }

    public function test_year_and_periods_can_be_prepared_without_dates_and_completed_later(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $periods = [['name' => 'Semestre 1'], ['name' => 'Semestre 2']];
        $payload = ['year_number' => 2027, 'starts_on' => null, 'ends_on' => null, 'regime' => 'semester', 'periods' => $periods];
        $key = $this->actingAs($admin)->postJson("$base/years", $payload)->assertCreated()->json('data.academic_year_key');
        self::assertNull(DB::connection($db)->table('gestion_academic_years')->where('academic_year_key', $key)->value('starts_on'));
        self::assertSame(2, DB::connection($db)->table('gestion_academic_periods')->whereNull('starts_on')->whereNull('ends_on')->count());
        $periods[0]['starts_on'] = '2027-03-01';
        $periods[0]['ends_on'] = '2027-07-15';
        $periods[1]['starts_on'] = '2027-07-16';
        $this->putJson("$base/years/$key", [...$payload, 'starts_on' => '2027-03-01', 'periods' => $periods])->assertOk();
        $periods[1]['starts_on'] = '2027-07-01';
        $this->putJson("$base/years/$key", [...$payload, 'periods' => $periods])->assertUnprocessable();
        $periods[1]['starts_on'] = '2028-01-01';
        $this->putJson("$base/years/$key", [...$payload, 'periods' => $periods])->assertUnprocessable();
    }

    public function test_periods_are_validated_saved_and_preserved_for_legacy_updates(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $year = ['year_number' => 2027, 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-31'];
        $periods = [
            ['name' => 'Primer semestre', 'starts_on' => '2027-03-01', 'ends_on' => '2027-07-15'],
            ['name' => 'Segundo semestre', 'starts_on' => '2027-07-16', 'ends_on' => '2027-12-20'],
        ];
        $this->actingAs($admin)->postJson("$base/years", [...$year, 'regime' => 'trimester', 'periods' => $periods])->assertUnprocessable();
        $overlap = $periods;
        $overlap[1]['starts_on'] = '2027-07-15';
        $this->postJson("$base/years", [...$year, 'regime' => 'semester', 'periods' => $overlap])->assertUnprocessable();
        $outside = $periods;
        $outside[1]['ends_on'] = '2028-01-01';
        $this->postJson("$base/years", [...$year, 'regime' => 'semester', 'periods' => $outside])->assertUnprocessable();
        $key = $this->postJson("$base/years", [...$year, 'regime' => 'semester', 'periods' => $periods])->assertCreated()->json('data.academic_year_key');
        $this->getJson($base)->assertOk()->assertJsonPath('data.year_settings.0.regime_code', 'semester')->assertJsonCount(2, 'data.periods');
        $firstKey = DB::connection($db)->table('gestion_academic_periods')->where('period_order', 1)->value('academic_period_key');
        $this->putJson("$base/years/$key", [...$year, 'ends_on' => '2027-12-01'])->assertUnprocessable();
        $this->putJson("$base/years/$key", $year)->assertOk();
        self::assertSame(2, DB::connection($db)->table('gestion_academic_periods')->count());
        $periods[0]['name'] = 'Semestre inicial';
        $this->putJson("$base/years/$key", [...$year, 'regime' => 'semester', 'periods' => $periods])->assertOk();
        self::assertSame($firstKey, DB::connection($db)->table('gestion_academic_periods')->where('period_order', 1)->value('academic_period_key'));
        $this->putJson("$base/years/$key", [...$year, 'regime' => 'custom', 'periods' => [$periods[0]]])->assertOk();
        self::assertSame(1, DB::connection($db)->table('gestion_academic_periods')->count());
    }

    public function test_empty_installation_is_initialized_only_when_creating_a_year_with_verified_schema(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        DB::connection($db)->table('gestion_installations')->delete();
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $year = ['year_number' => 2027, 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-31'];
        $this->actingAs($admin)->getJson($base)->assertOk();
        self::assertSame(0, DB::connection($db)->table('gestion_installations')->count());
        DB::connection($db)->table('gestion_schema_versions')->delete();
        $this->postJson("$base/years", $year)->assertUnprocessable();
        self::assertSame(0, DB::connection($db)->table('gestion_installations')->count());
        DB::connection($db)->table('gestion_schema_versions')->insert(['version_code' => '2026.10.22.2']);
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->postJson("$base/years", $year)->assertStatus(503);
        self::assertSame(0, DB::connection($db)->table('gestion_installations')->count());
        self::assertSame(0, DB::connection($db)->table('gestion_academic_years')->count());
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $this->postJson("$base/years", $year)->assertCreated();
        self::assertSame($school->uuid, DB::connection($db)->table('gestion_installations')->value('school_uuid'));
        self::assertSame('2026.10.22.2', DB::connection($db)->table('gestion_installations')->value('schema_version'));
    }

    public function test_year_and_course_creation_are_isolated_and_validate_duplicates(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $otherSchool = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $otherAdmin = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $otherDb = $this->prepareAcademicSchool($otherSchool, $otherAdmin);
        $base = "/api/v1/catalog/schools/{$school->uuid}/academic-organization";
        $year = ['year_number' => 2027, 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-31'];
        $this->actingAs($otherAdmin)->postJson("$base/years", $year)->assertForbidden();
        $this->actingAs($admin)->postJson("$base/years", [...$year, 'starts_on' => '2026-12-01'])->assertUnprocessable();
        $key = $this->postJson("$base/years", $year)->assertCreated()->json('data.academic_year_key');
        $this->postJson("$base/years", $year)->assertUnprocessable();
        $course = ['academic_year_key' => $key, 'name' => '1° Básico A', 'education_level_code' => 'basica', 'grade_code' => '1', 'section_code' => 'A', 'capacity' => 35];
        $courseKey = $this->postJson("$base/courses", $course)->assertCreated()->json('data.course_key');
        $this->postJson("$base/courses", $course)->assertUnprocessable();
        $this->putJson("$base/courses/$courseKey", [...$course, 'capacity' => 36])->assertOk();
        $this->getJson($base)->assertOk()->assertJsonPath('data.years.0.year_number', 2027)->assertJsonPath('data.courses.0.capacity', 36);
        self::assertSame(0, DB::connection($otherDb)->table('gestion_courses')->count());
        self::assertSame(3, DB::connection($db)->table('gestion_audit_events')->count());
        $this->actingAs($otherAdmin)->getJson($base)->assertForbidden();
        $this->actingAs($admin);
        DB::connection($db)->table('gestion_installations')->update(['school_uuid' => $otherSchool->uuid]);
        $this->getJson($base)->assertUnprocessable();
        $this->postJson("$base/years", [...$year, 'year_number' => 2028, 'starts_on' => '2028-03-01', 'ends_on' => '2028-12-31'])->assertUnprocessable();
        self::assertSame(1, DB::connection($db)->table('gestion_academic_years')->count());
    }

    public function test_enrollment_setup_requires_enabled_module_and_school_admin_and_verified_database(): void
    {
        $school = School::factory()->create(['status' => 'active']);
        $otherSchool = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $outsider = User::factory()->create()->refresh();
        $connection = $this->prepareAcademicSchool($school, $admin);
        $this->prepareAcademicSchool($otherSchool, $outsider);
        $path = "/api/v1/catalog/schools/{$school->uuid}/enrollment";

        $this->actingAs($admin)->getJson($path)->assertForbidden();
        $module = DB::table('platform_modules')->where('module_key', 'enrollment')->value('id');
        if (! $module) {
            $module = DB::table('platform_modules')->insertGetId(['module_key' => 'enrollment', 'name' => 'Matrícula', 'category' => 'academic', 'description' => 'Prueba', 'current_version' => '0.1.0', 'status' => 'available', 'required_permissions' => '[]', 'configuration_schema' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('school_modules')->insert(['school_id' => $school->id, 'module_key' => 'enrollment', 'platform_module_id' => $module, 'is_enabled' => true, 'status' => 'enabled', 'updated_at' => now()]);
        $this->actingAs($outsider)->getJson($path)->assertForbidden();
        DB::connection($connection)->table('gestion_installations')->delete();
        DB::connection($connection)->table('gestion_schema_versions')->delete();
        $this->actingAs($admin)->getJson($path)->assertUnprocessable();
        self::assertSame(0, DB::connection($connection)->table('gestion_installations')->count());
        DB::connection($connection)->table('gestion_schema_versions')->insert(['version_code' => '2026.10.22.2']);
        Schema::connection($connection)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->getJson($path)->assertStatus(503);
        self::assertSame(0, DB::connection($connection)->table('gestion_installations')->count());
        Schema::connection($connection)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $this->actingAs($admin)->getJson($path)->assertOk()->assertJsonCount(0, 'data.years')->assertJsonCount(0, 'data.courses')->assertHeader('Cache-Control', 'no-store, private');
        self::assertSame($school->uuid, DB::connection($connection)->table('gestion_installations')->value('school_uuid'));
        self::assertSame(1, DB::connection($connection)->table('gestion_audit_events')->where('action', 'gestion.installation_initialized')->count());
        $this->getJson($path)->assertOk();
        self::assertSame(1, DB::connection($connection)->table('gestion_audit_events')->where('action', 'gestion.installation_initialized')->count());
        $yearKey = (string) Str::ulid();
        $courseKey = (string) Str::ulid();
        DB::connection($connection)->table('gestion_academic_years')->insert(['academic_year_key' => $yearKey, 'establishment_key' => (string) Str::ulid(), 'year_number' => 2027, 'status' => 'preparation']);
        DB::connection($connection)->table('gestion_courses')->insert(['course_key' => $courseKey, 'academic_year_key' => $yearKey, 'name' => '1 A', 'capacity' => 30, 'status' => 'active']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.years.0.year_number', 2027)->assertJsonPath('data.courses.0.course_key', $courseKey)->assertJsonPath('data.courses.0.capacity', 30)->assertJsonCount(0, 'data.year_overview');
        $studentKey = (string) Str::ulid();
        DB::connection($connection)->table('gestion_enrollments')->insert([
            ['academic_year_key' => $yearKey, 'course_key' => $courseKey, 'student_key' => $studentKey, 'status' => 'withdrawn'],
            ['academic_year_key' => $yearKey, 'course_key' => $courseKey, 'student_key' => $studentKey, 'status' => 'active'],
            ['academic_year_key' => $yearKey, 'course_key' => $courseKey, 'student_key' => (string) Str::ulid(), 'status' => 'withdrawn'],
        ]);
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data.year_overview')->assertJsonPath('data.year_overview.0.active_students', 1)->assertJsonPath('data.year_overview.0.withdrawn_students', 1)->assertJsonPath('data.overview.0.active_students', 1);
        Schema::connection($connection)->table('gestion_enrollments', fn (Blueprint $table) => $table->string('enrollment_key')->nullable());
        Schema::connection($connection)->create('gestion_enrollment_profiles', function (Blueprint $table): void {
            $table->string('enrollment_key')->primary();
            $table->string('declared_sex')->nullable();
        });
        $enrollmentKey = (string) Str::ulid();
        DB::connection($connection)->table('gestion_enrollments')->where('student_key', $studentKey)->where('status', 'active')->update(['enrollment_key' => $enrollmentKey]);
        DB::connection($connection)->table('gestion_enrollment_profiles')->insert(['enrollment_key' => $enrollmentKey, 'declared_sex' => 'F']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.year_overview.0.female_students', 1)->assertJsonPath('data.year_overview.0.male_students', 0)->assertJsonPath('data.year_overview.0.other_students', 0);
        $otherEnrollment = (string) Str::ulid();
        $otherStudentKey = (string) Str::ulid();
        DB::connection($connection)->table('gestion_enrollments')->insert(['academic_year_key' => $yearKey, 'course_key' => $courseKey, 'student_key' => $otherStudentKey, 'status' => 'active', 'enrollment_key' => $otherEnrollment]);
        DB::connection($connection)->table('gestion_enrollment_profiles')->insert(['enrollment_key' => $otherEnrollment, 'declared_sex' => 'X']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.year_overview.0.active_students', 2)->assertJsonPath('data.year_overview.0.other_students', 1);
        Schema::connection($connection)->create('gestion_guardians', function (Blueprint $table): void {
            $table->string('guardian_key')->primary();
            $table->string('person_key');
        });
        Schema::connection($connection)->create('gestion_student_guardians', function (Blueprint $table): void {
            $table->string('student_guardian_key')->nullable();
            $table->string('student_key');
            $table->string('guardian_key');
            $table->boolean('is_primary_contact');
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->string('relationship_label')->nullable();
        });
        $db = DB::connection($connection);
        $db->table('gestion_guardians')->insert([
            ['guardian_key' => 'guardian-a', 'person_key' => 'person-a'],
            ['guardian_key' => 'guardian-a-duplicate', 'person_key' => 'person-a'],
            ['guardian_key' => 'guardian-b', 'person_key' => 'person-b'],
        ]);
        $db->table('gestion_student_guardians')->insert([
            ['student_key' => $studentKey, 'guardian_key' => 'guardian-a', 'is_primary_contact' => true, 'effective_from' => '2020-01-01', 'effective_until' => null],
            ['student_key' => $otherStudentKey, 'guardian_key' => 'guardian-a-duplicate', 'is_primary_contact' => true, 'effective_from' => '2020-01-01', 'effective_until' => null],
            ['student_key' => $studentKey, 'guardian_key' => 'guardian-b', 'is_primary_contact' => false, 'effective_from' => '2020-01-01', 'effective_until' => null],
            ['student_key' => $otherStudentKey, 'guardian_key' => 'guardian-b', 'is_primary_contact' => true, 'effective_from' => '2020-01-01', 'effective_until' => '2020-12-31'],
        ]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.year_overview.0.primary_guardians', 1);
        $db->table('gestion_student_guardians')->where('guardian_key', 'guardian-a')->update(['relationship_label' => 'Madre']);
        $db->table('gestion_student_guardians')->where('guardian_key', 'guardian-a-duplicate')->update(['relationship_label' => 'Madre']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.year_overview.0.guardians_mother', 1)->assertJsonPath('data.year_overview.0.guardians_father', 0);
        Schema::connection($connection)->create('gestion_guardian_contact_profiles', function (Blueprint $table): void {
            $table->string('student_guardian_key')->primary();
            $table->string('education_level')->nullable();
        });
        $db->table('gestion_student_guardians')->where('guardian_key', 'guardian-a')->update(['student_guardian_key' => 'link-a']);
        $db->table('gestion_student_guardians')->where('guardian_key', 'guardian-a-duplicate')->update(['student_guardian_key' => 'link-b']);
        $db->table('gestion_guardian_contact_profiles')->insert([
            ['student_guardian_key' => 'link-a', 'education_level' => 'Media Completa'],
            ['student_guardian_key' => 'link-b', 'education_level' => 'Media Incompleta'],
        ]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.year_overview.0.guardian_education_secondary', 1);
        $db->table('gestion_guardian_contact_profiles')->where('student_guardian_key', 'link-b')->update(['education_level' => 'Básica Completa']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.year_overview.0.guardian_education_unknown', 1)->assertJsonPath('data.year_overview.0.guardian_education_secondary', 0);
        DB::table('school_modules')->where('school_id', $school->id)->where('module_key', 'enrollment')->update(['is_enabled' => false]);
        $this->getJson($path)->assertForbidden();
        DB::table('school_modules')->where('school_id', $school->id)->where('module_key', 'enrollment')->update(['is_enabled' => true]);
        DB::connection($connection)->table('gestion_installations')->update(['school_uuid' => $otherSchool->uuid]);
        $this->getJson($path)->assertUnprocessable();
    }

    public function test_existing_student_enrollment_enforces_year_capacity_and_rolls_back_on_audit_failure(): void
    {
        $this->travelTo(now('America/Santiago')->setDate(2026, 11, 25)->setTime(12, 0));
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $outsider = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $module = DB::table('platform_modules')->insertGetId(['module_key' => 'enrollment', 'name' => 'Matrícula', 'category' => 'academic', 'description' => 'Prueba', 'current_version' => '0.1.0', 'status' => 'available', 'required_permissions' => '[]', 'configuration_schema' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_modules')->insert(['school_id' => $school->id, 'module_key' => 'enrollment', 'platform_module_id' => $module, 'is_enabled' => true, 'status' => 'enabled', 'updated_at' => now()]);
        Schema::connection($db)->drop('gestion_enrollments');
        Schema::connection($db)->create('gestion_enrollments', function (Blueprint $t): void {
            $t->string('enrollment_key')->primary();
            $t->string('student_key');
            $t->string('academic_year_key');
            $t->string('course_key');
            $t->date('enrolled_on');
            $t->date('started_on');
            $t->string('enrollment_number')->nullable();
            $t->date('ended_on')->nullable();
            $t->string('exit_reason')->nullable();
            $t->string('enrollment_kind_code');
            $t->string('recorded_by_platform_user_uuid');
            $t->string('status');
            $t->timestamps();
        });
        Schema::connection($db)->create('gestion_students', function (Blueprint $t): void {
            $t->string('student_key')->primary();
            $t->string('person_key');
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::connection($db)->create('gestion_guardians', function (Blueprint $t): void {
            $t->string('guardian_key')->primary();
            $t->string('person_key')->unique();
            $t->timestamps();
        });
        Schema::connection($db)->create('gestion_student_guardians', function (Blueprint $t): void {
            $t->string('student_guardian_key')->primary();
            $t->string('student_key');
            $t->string('guardian_key');
            $t->string('relationship_label')->nullable();
            $t->boolean('is_primary_contact');
            $t->boolean('is_alternate_contact')->default(false);
            $t->boolean('is_emergency_contact')->default(false);
            $t->date('effective_from');
            $t->date('effective_until')->nullable();
            $t->timestamp('created_at');
        });
        Schema::connection($db)->create('gestion_guardian_contact_profiles', function (Blueprint $t): void {
            $t->string('student_guardian_key')->primary();
            $t->string('declared_nationality')->nullable();
            $t->string('address_line')->nullable();
            $t->string('education_level')->nullable();
            $t->string('occupation')->nullable();
            $t->string('work_schedule')->nullable();
            $t->timestamps();
        });
        Schema::connection($db)->table('gestion_people', function (Blueprint $t): void {
            $t->string('first_given_name')->nullable();
            $t->string('other_given_names')->nullable();
            $t->string('document_type')->nullable();
            $t->string('document_number')->nullable();
            $t->date('birth_date')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->timestamps();
        });
        Schema::connection($db)->create('gestion_person_addresses', function (Blueprint $t): void {
            $t->string('person_address_key')->primary();
            $t->string('person_key');
            $t->string('address_type_code');
            $t->string('address_line');
            $t->string('commune_code')->nullable();
            $t->string('region_code')->nullable();
            $t->string('country_code');
            $t->boolean('is_primary');
            $t->date('effective_from')->nullable();
            $t->date('effective_until')->nullable();
            $t->timestamps();
        });
        Schema::connection($db)->table('gestion_establishments', function (Blueprint $t): void {
            $t->string('rbd')->nullable();
        });
        Schema::connection($db)->create('gestion_enrollment_course_periods', function (Blueprint $t): void {
            $t->string('enrollment_course_period_key')->primary();
            $t->string('enrollment_key');
            $t->string('course_key');
            $t->date('effective_from');
            $t->date('effective_until')->nullable();
            $t->string('recorded_by_platform_user_uuid');
            $t->timestamp('recorded_at');
        });
        Schema::connection($db)->create('gestion_enrollment_status_events', function (Blueprint $t): void {
            $t->string('enrollment_status_event_key')->primary();
            $t->string('enrollment_key');
            $t->string('status_code');
            $t->date('effective_on');
            $t->string('observation')->nullable();
            $t->string('recorded_by_platform_user_uuid');
            $t->timestamp('recorded_at');
        });
        Schema::connection($db)->create('gestion_enrollment_import_items', function (Blueprint $t): void {
            $t->string('import_item_key')->primary();
            $t->string('batch_key');
            $t->string('source_system');
            $t->string('source_id');
            $t->string('academic_year_key');
            $t->string('enrollment_key')->unique();
            $t->string('enrollment_date_origin')->default('unknown');
            $t->string('imported_by_platform_user_uuid');
            $t->timestamp('imported_at');
            $t->unique(['source_system', 'source_id', 'academic_year_key']);
        });
        Schema::connection($db)->create('gestion_enrollment_profiles', function (Blueprint $t): void {
            $t->string('enrollment_key')->primary();
            $t->string('declared_sex')->nullable();
            $t->string('declared_nationality')->nullable();
            $t->string('declared_commune')->nullable();
            $t->string('previous_school')->nullable();
            $t->string('lives_with')->nullable();
            $t->integer('sibling_count')->nullable();
            $t->string('siblings_courses')->nullable();
            $t->boolean('is_new_student')->nullable();
            $t->timestamps();
        });
        $year = (string) Str::ulid();
        $course = (string) Str::ulid();
        $student = (string) Str::ulid();
        $other = (string) Str::ulid();
        $person = (string) Str::ulid();
        $establishment = (string) Str::ulid();
        DB::connection($db)->table('gestion_establishments')->insert(['establishment_key' => $establishment, 'official_name' => 'Colegio de prueba', 'is_active' => true]);
        DB::connection($db)->table('gestion_academic_years')->insert(['academic_year_key' => $year, 'establishment_key' => $establishment, 'year_number' => 2027, 'status' => 'preparation']);
        DB::connection($db)->table('gestion_courses')->insert(['course_key' => $course, 'academic_year_key' => $year, 'name' => '1 A', 'status' => 'active', 'capacity' => 1]);
        DB::connection($db)->table('gestion_people')->insert(['person_key' => $person, 'given_names' => 'Estudiante de prueba']);
        DB::connection($db)->table('gestion_students')->insert([['student_key' => $student, 'person_key' => $person, 'status' => 'active'], ['student_key' => $other, 'person_key' => (string) Str::ulid(), 'status' => 'active']]);
        $payload = ['student_key' => $student, 'academic_year_key' => $year, 'course_key' => $course, 'enrolled_on' => '2026-11-25', 'started_on' => '2027-03-01', 'enrollment_kind_code' => 'provisional'];
        $url = "/api/v1/catalog/schools/{$school->uuid}/enrollment";
        $previewRow = ['source_id' => 'legacy-1', 'given_names' => 'Persona sintética', 'document_type' => 'passport', 'document_number' => 'TEST-IMPORT-1', 'course_key' => $course, 'enrolled_on' => '2026-11-25', 'started_on' => '2027-03-01', 'source_status' => 'active'];
        $preview = ['academic_year_key' => $year, 'rows' => [$previewRow, $previewRow]];
        $this->actingAs($outsider)->postJson($url.'/import/preview', $preview)->assertForbidden();
        $this->actingAs($admin)->postJson($url.'/import/preview', $preview)->assertOk()->assertJsonPath('data.total', 2)->assertJsonPath('data.requires_review', 1)->assertJsonPath('data.writes_performed', false);
        $templateRow = [...$previewRow, 'paternal_surname' => '', 'maternal_surname' => '', 'birth_date' => '', 'address_line' => '', 'country_code' => '', 'enrolled_on' => ''];
        $this->postJson($url.'/import/preview', ['academic_year_key' => $year, 'default_enrolled_on' => '2026-11-25', 'rows' => [$templateRow]])->assertOk()->assertJsonPath('data.requires_review', 0)->assertJsonPath('data.common_date_count', 1);
        $this->postJson($url.'/import/preview', ['academic_year_key' => $year, 'rows' => [[...$previewRow, 'health' => 'no permitido']]])->assertUnprocessable();
        $this->postJson($url.'/import/preview', ['academic_year_key' => $year, 'rows' => [[...$previewRow, 'source_status' => 'withdrawn']]])->assertJsonPath('data.requires_review', 1);
        $this->postJson($url.'/import/preview', ['academic_year_key' => $year, 'rows' => [[...$previewRow, 'started_on' => ['invalid']]]])->assertOk()->assertJsonPath('data.requires_review', 1);
        self::assertSame(0, DB::connection($db)->table('gestion_enrollments')->count());
        $this->actingAs($outsider)->postJson($url, $payload)->assertForbidden();
        $this->actingAs($admin)->postJson($url.'/students', ['given_names' => 'Nombre distinto', 'first_given_name' => 'Nueva', 'other_given_names' => 'persona'])->assertUnprocessable();
        $newStudent = $this->postJson($url.'/students', ['given_names' => 'Nueva persona', 'first_given_name' => 'Nueva', 'other_given_names' => 'persona', 'document_type' => 'rut', 'document_number' => '12.345.678-5'])->assertCreated()->json('data.student_key');
        $existingPreview = ['academic_year_key' => $year, 'rows' => [[...$previewRow, 'document_type' => 'rut', 'document_number' => '12.345.678-5']]];
        $this->postJson($url.'/import/preview', $existingPreview)->assertOk()->assertJsonPath('data.requires_review', 1)->assertJsonFragment(['Existe una persona con este documento; requiere conciliación.']);
        $invalidPreview = ['academic_year_key' => $year, 'rows' => [[...$previewRow, 'document_type' => 'rut', 'document_number' => '12.345.678-0', 'course_key' => (string) Str::ulid(), 'started_on' => '2026-03-01']]];
        $this->postJson($url.'/import/preview', $invalidPreview)->assertOk()->assertJsonPath('data.requires_review', 1)->assertJsonCount(3, 'data.rows.0.issues');
        $this->getJson($url.'/students?search=12.345.678-5')->assertOk()->assertJsonPath('data.students.0.student_key', $newStudent);
        $this->postJson($url.'/students', ['given_names' => 'Duplicada', 'document_type' => 'rut', 'document_number' => '12345678-5'])->assertUnprocessable();
        $this->postJson($url.'/students', ['given_names' => 'Inválida', 'document_type' => 'rut', 'document_number' => '12345678-0'])->assertUnprocessable();
        $guardianPerson = $this->postJson($url.'/people', ['given_names' => 'Apoderado', 'document_type' => 'passport', 'document_number' => 'TEST-01'])->assertCreated()->json('data.person_key');
        $this->getJson($url.'/people?document_type=passport&document_number=TEST-01')->assertOk()->assertJsonPath('data.people.0.person_key', $guardianPerson);
        $existingStudent = $this->postJson($url.'/students/attach', ['person_key' => $person])->assertCreated()->json('data.student_key');
        self::assertSame($student, $existingStudent);
        $this->postJson($url.'/students/attach', ['person_key' => (string) Str::ulid()])->assertNotFound();
        $anotherGuardian = (string) Str::ulid();
        DB::connection($db)->table('gestion_people')->insert(['person_key' => $anotherGuardian, 'given_names' => 'Otra persona']);
        $guardianUrl = $url.'/students/'.$student.'/guardians';
        $guardian = ['person_key' => $guardianPerson, 'relationship_label' => 'Tutor', 'effective_from' => '2026-11-25', 'is_primary_contact' => true, 'is_alternate_contact' => true, 'is_emergency_contact' => true, 'profile' => ['declared_nationality' => 'Declarada', 'occupation' => 'Profesión sintética']];
        $this->postJson($guardianUrl, $guardian)->assertCreated();
        $newContact = ['given_names' => 'Contacto nuevo', 'document_type' => 'passport', 'document_number' => 'GUARDIAN-NEW', 'effective_from' => '2026-11-25', 'is_primary_contact' => true, 'is_alternate_contact' => false, 'is_emergency_contact' => true];
        $this->postJson($guardianUrl.'/new-person', $newContact)->assertUnprocessable();
        self::assertFalse(DB::connection($db)->table('gestion_people')->where('document_number', 'GUARDIAN-NEW')->exists());
        $this->postJson($guardianUrl, $guardian)->assertUnprocessable();
        $this->postJson($guardianUrl, [...$guardian, 'person_key' => $anotherGuardian])->assertUnprocessable();
        self::assertSame(1, DB::connection($db)->table('gestion_guardians')->count());
        self::assertSame(1, DB::connection($db)->table('gestion_student_guardians')->count());
        $directLink = DB::connection($db)->table('gestion_student_guardians')->value('student_guardian_key');
        $directDetails = ['guardians' => [[
            'link_key' => $directLink, 'role' => 'primary', 'given_names' => 'Apoderado', 'document_type' => 'passport',
            'document_number' => 'TEST-01', 'original_document' => 'TEST-01', 'email' => 'tutor@example.test',
            'phone' => '555123', 'relationship_label' => 'Tutor', 'profile' => ['declared_nationality' => 'Declarada', 'occupation' => 'Profesión sintética'],
            'original' => ['given_names' => 'Apoderado', 'paternal_surname' => '', 'maternal_surname' => '', 'document_type' => 'passport', 'document_number' => 'TEST-01', 'email' => '', 'phone' => '', 'relationship_label' => 'Tutor', 'declared_nationality' => 'Declarada', 'address_line' => '', 'education_level' => '', 'occupation' => 'Profesión sintética', 'work_schedule' => ''],
        ]]];
        $detailsUrl = $url.'/students/'.$student.'/guardian-details';
        $this->actingAs($outsider)->putJson($detailsUrl, $directDetails)->assertForbidden();
        $this->actingAs($admin)->putJson($detailsUrl, ['guardians' => [[...$directDetails['guardians'][0], 'original_document' => 'STALE']]])->assertUnprocessable();
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->putJson($detailsUrl, $directDetails)->assertStatus(503);
        self::assertNull(DB::connection($db)->table('gestion_people')->where('person_key', $guardianPerson)->value('email'));
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $siblingLink = (string) Str::ulid();
        $otherPerson = DB::connection($db)->table('gestion_students')->where('student_key', $other)->value('person_key');
        DB::connection($db)->table('gestion_people')->insert(['person_key' => $otherPerson, 'given_names' => 'Hermano de prueba']);
        DB::connection($db)->table('gestion_student_guardians')->insert(['student_guardian_key' => $siblingLink, 'student_key' => $other, 'guardian_key' => DB::connection($db)->table('gestion_student_guardians')->where('student_guardian_key', $directLink)->value('guardian_key'), 'is_primary_contact' => true, 'is_alternate_contact' => false, 'is_emergency_contact' => false, 'effective_from' => '2026-11-25', 'created_at' => now()]);
        $this->putJson($detailsUrl, $directDetails)->assertOk()->assertJsonPath('data.updated', 1);
        self::assertSame('tutor@example.test', DB::connection($db)->table('gestion_people')->where('person_key', $guardianPerson)->value('email'));
        self::assertSame('555123', DB::connection($db)->table('gestion_people')->where('person_key', $person)->value('phone'));
        self::assertSame(1, DB::connection($db)->table('gestion_audit_events')->where('action', 'enrollment.student_phone_synced')->where('target_key', $student)->count());
        self::assertSame('555123', DB::connection($db)->table('gestion_people')->where('person_key', $otherPerson)->value('phone'));
        DB::connection($db)->table('gestion_student_guardians')->where('student_guardian_key', $siblingLink)->delete();
        $this->putJson($detailsUrl, $directDetails)->assertUnprocessable();
        self::assertSame('tutor@example.test', DB::connection($db)->table('gestion_people')->where('person_key', $guardianPerson)->value('email'));
        self::assertSame(1, DB::connection($db)->table('gestion_audit_events')->where('action', 'enrollment.guardian_details_updated')->count());
        $guardianAudit = json_decode(DB::connection($db)->table('gestion_audit_events')->where('action', 'enrollment.guardian_details_updated')->value('metadata_json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Apoderado', $guardianAudit['before']['person']['given_names']);
        self::assertNull($guardianAudit['before']['person']['email']);
        $newDirect = ['role' => 'primary', 'given_names' => 'Contacto nuevo', 'document_type' => 'rut', 'document_number' => '19.988.776-9', 'email' => 'nuevo@example.test', 'profile' => ['occupation' => 'Docente']];
        $otherDetailsUrl = $url.'/students/'.$other.'/guardian-details';
        $this->putJson($otherDetailsUrl, ['guardians' => [[...$newDirect, 'document_number' => 'abc19988776-9']]])->assertUnprocessable();
        $this->putJson($otherDetailsUrl, ['guardians' => [$newDirect, [...$newDirect, 'role' => 'alternate']]])->assertUnprocessable();
        self::assertFalse(DB::connection($db)->table('gestion_people')->where('document_number', '19988776-9')->exists());
        $this->putJson($otherDetailsUrl, ['guardians' => [$newDirect]])->assertOk()->assertJsonPath('data.updated', 1);
        $addedPerson = DB::connection($db)->table('gestion_people')->where('document_number', '19988776-9')->first();
        self::assertSame('nuevo@example.test', $addedPerson->email);
        self::assertSame(1, DB::connection($db)->table('gestion_student_guardians')->where('student_key', $other)->where('is_primary_contact', true)->count());
        $emergency = ['role' => 'emergency', 'given_names' => 'Contacto anterior', 'document_type' => 'rut', 'document_number' => '19.888.776-5', 'email' => 'anterior@example.test', 'profile' => ['occupation' => 'Oficio anterior']];
        $this->putJson($otherDetailsUrl, ['guardians' => [$emergency]])->assertOk();
        $previousPerson = DB::connection($db)->table('gestion_people')->where('document_number', '19888776-5')->first();
        $previousGuardian = DB::connection($db)->table('gestion_guardians')->where('person_key', $previousPerson->person_key)->first();
        $previousLink = DB::connection($db)->table('gestion_student_guardians')->where('student_key', $other)->where('guardian_key', $previousGuardian->guardian_key)->first();
        $reassignment = [...$emergency, 'link_key' => $previousLink->student_guardian_key, 'document_number' => '19.988.776-9', 'original_document' => '19888776-5', 'phone' => '666222', 'original' => ['given_names' => 'Contacto anterior', 'paternal_surname' => '', 'maternal_surname' => '', 'document_type' => 'rut', 'document_number' => '19888776-5', 'email' => 'anterior@example.test', 'phone' => '', 'relationship_label' => '', 'declared_nationality' => '', 'address_line' => '', 'education_level' => '', 'occupation' => 'Oficio anterior', 'work_schedule' => '']];
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->putJson($otherDetailsUrl, ['guardians' => [$reassignment]])->assertStatus(503);
        self::assertTrue((bool) DB::connection($db)->table('gestion_student_guardians')->where('student_guardian_key', $previousLink->student_guardian_key)->value('is_emergency_contact'));
        self::assertNull(DB::connection($db)->table('gestion_people')->where('person_key', $addedPerson->person_key)->value('phone'));
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $this->putJson($otherDetailsUrl, ['guardians' => [$reassignment]])->assertOk()->assertJsonPath('data.reassigned', 1);
        $primaryGuardian = DB::connection($db)->table('gestion_guardians')->where('person_key', $addedPerson->person_key)->first();
        $primaryLink = DB::connection($db)->table('gestion_student_guardians')->where('student_key', $other)->where('guardian_key', $primaryGuardian->guardian_key)->whereNull('effective_until')->first();
        self::assertTrue((bool) $primaryLink->is_primary_contact);
        self::assertTrue((bool) $primaryLink->is_emergency_contact);
        self::assertSame('Contacto nuevo', DB::connection($db)->table('gestion_people')->where('person_key', $addedPerson->person_key)->value('given_names'));
        self::assertSame('666222', DB::connection($db)->table('gestion_people')->where('person_key', $addedPerson->person_key)->value('phone'));
        self::assertSame('anterior@example.test', DB::connection($db)->table('gestion_people')->where('person_key', $previousPerson->person_key)->value('email'));
        self::assertSame(1, DB::connection($db)->table('gestion_audit_events')->where('action', 'enrollment.guardian_role_reassigned')->count());
        $this->putJson($otherDetailsUrl, ['guardians' => [$reassignment]])->assertUnprocessable();
        $reverse = ['role' => 'emergency', 'link_key' => $primaryLink->student_guardian_key, 'given_names' => 'Contacto nuevo', 'document_type' => 'rut', 'document_number' => '19.888.776-5', 'original_document' => '19988776-9', 'email' => 'nuevo@example.test', 'phone' => '666222', 'profile' => ['occupation' => 'Docente'], 'original' => ['given_names' => 'Contacto nuevo', 'paternal_surname' => '', 'maternal_surname' => '', 'document_type' => 'rut', 'document_number' => '19988776-9', 'email' => 'nuevo@example.test', 'phone' => '666222', 'relationship_label' => '', 'declared_nationality' => '', 'address_line' => '', 'education_level' => '', 'occupation' => 'Docente', 'work_schedule' => '']];
        $this->putJson($otherDetailsUrl, ['guardians' => [$reverse]])->assertOk()->assertJsonPath('data.reassigned', 1);
        $primaryAfter = DB::connection($db)->table('gestion_student_guardians')->where('student_guardian_key', $primaryLink->student_guardian_key)->first();
        self::assertTrue((bool) $primaryAfter->is_primary_contact);
        self::assertFalse((bool) $primaryAfter->is_emergency_contact);
        $emergencyAfter = DB::connection($db)->table('gestion_student_guardians')->where('student_guardian_key', $previousLink->student_guardian_key)->first();
        self::assertTrue((bool) $emergencyAfter->is_emergency_contact);
        self::assertNull($emergencyAfter->effective_until);
        $this->travelTo(now('America/Santiago')->setDate(2026, 11, 26)->setTime(12, 0));
        $this->putJson($otherDetailsUrl, ['guardians' => [$reassignment]])->assertOk()->assertJsonPath('data.reassigned', 1);
        self::assertSame('2026-11-25', DB::connection($db)->table('gestion_student_guardians')->where('student_guardian_key', $previousLink->student_guardian_key)->value('effective_until'));
        self::assertSame('2026-11-25', DB::connection($db)->table('gestion_student_guardians')->where('student_guardian_key', $primaryLink->student_guardian_key)->value('effective_until'));
        $nextDayLink = DB::connection($db)->table('gestion_student_guardians')->where('student_key', $other)->where('guardian_key', $primaryGuardian->guardian_key)->whereNull('effective_until')->first();
        self::assertTrue((bool) $nextDayLink->is_primary_contact && (bool) $nextDayLink->is_emergency_contact);
        self::assertSame('Docente', DB::connection($db)->table('gestion_guardian_contact_profiles')->where('student_guardian_key', $nextDayLink->student_guardian_key)->value('occupation'));
        $this->travelTo(now('America/Santiago')->setDate(2026, 11, 27)->setTime(12, 0));
        $this->putJson($otherDetailsUrl, ['guardians' => [[...$reverse, 'link_key' => $nextDayLink->student_guardian_key]]])->assertOk()->assertJsonPath('data.reassigned', 1);
        self::assertSame('2026-11-26', DB::connection($db)->table('gestion_student_guardians')->where('student_guardian_key', $nextDayLink->student_guardian_key)->value('effective_until'));
        $remainingPrimary = DB::connection($db)->table('gestion_student_guardians')->where('student_key', $other)->where('guardian_key', $primaryGuardian->guardian_key)->whereNull('effective_until')->first();
        self::assertTrue((bool) $remainingPrimary->is_primary_contact);
        self::assertFalse((bool) $remainingPrimary->is_emergency_contact);
        self::assertSame('Docente', DB::connection($db)->table('gestion_guardian_contact_profiles')->where('student_guardian_key', $remainingPrimary->student_guardian_key)->value('occupation'));
        self::assertTrue((bool) DB::connection($db)->table('gestion_student_guardians')->where('student_key', $other)->where('guardian_key', $previousGuardian->guardian_key)->whereNull('effective_until')->value('is_emergency_contact'));
        $this->travelTo(now('America/Santiago')->setDate(2026, 11, 25)->setTime(12, 0));
        $this->actingAs($admin)->postJson($url, [...$payload, 'started_on' => '2026-03-01'])->assertUnprocessable();
        $this->postJson($url, [...$payload, 'enrolled_on' => '2099-01-01'])->assertUnprocessable();
        $studentUrl = $url.'/students/'.$student;
        $this->putJson($studentUrl, ['given_names' => 'Nombre actualizado', 'birth_date' => '2099-01-01'])->assertUnprocessable();
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->putJson($studentUrl, ['given_names' => 'Cambio no guardado'])->assertStatus(503);
        self::assertSame('Estudiante de prueba', DB::connection($db)->table('gestion_people')->where('person_key', $person)->value('given_names'));
        $this->postJson($url, $payload)->assertStatus(503);
        self::assertSame(0, DB::connection($db)->table('gestion_enrollments')->count());
        self::assertSame(0, DB::connection($db)->table('gestion_enrollment_course_periods')->count());
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $this->putJson($studentUrl, ['given_names' => 'Estudiante de prueba', 'address' => ['line' => 'Calle de prueba 123', 'commune_code' => 'TEST']])->assertOk();
        $this->putJson($studentUrl, ['given_names' => 'Estudiante de prueba', 'address' => ['line' => 'Calle de prueba 123', 'commune_code' => 'TEST']])->assertOk();
        self::assertSame(1, DB::connection($db)->table('gestion_person_addresses')->count());
        $this->putJson($studentUrl, ['given_names' => 'Estudiante de prueba', 'address' => ['line' => 'Calle de prueba 456', 'commune_code' => 'TEST']])->assertOk();
        self::assertSame(2, DB::connection($db)->table('gestion_person_addresses')->count());
        self::assertSame(1, DB::connection($db)->table('gestion_person_addresses')->where('is_primary', true)->count());
        $enrollmentKey = $this->postJson($url, $payload)->assertCreated()->json('data.enrollment_key');
        $futureCourse = (string) Str::ulid();
        DB::connection($db)->table('gestion_courses')->insert(['course_key' => $futureCourse, 'academic_year_key' => $year, 'name' => '1 futuro', 'status' => 'active', 'capacity' => 1]);
        $changeFuture = $url.'/records/'.$enrollmentKey.'/change-course';
        $this->actingAs($outsider)->postJson($changeFuture, ['effective_on' => '2026-11-25', 'course_key' => $futureCourse])->assertForbidden();
        $this->actingAs($admin)->postJson($changeFuture, ['effective_on' => '2026-11-25', 'course_key' => $futureCourse])->assertOk();
        self::assertSame('2027-03-01', DB::connection($db)->table('gestion_enrollment_course_periods')->value('effective_from'));
        self::assertSame(1, DB::connection($db)->table('gestion_enrollment_course_periods')->count());
        self::assertSame(1, DB::connection($db)->table('gestion_audit_events')->where('action', 'enrollment.initial_course_corrected')->count());
        $this->postJson($changeFuture, ['effective_on' => '2026-11-25', 'course_key' => $course])->assertOk();
        $this->getJson($url.'/records?academic_year_key='.$year)->assertOk()->assertJsonPath('data.records.total', 1)->assertJsonPath('data.records.data.0.given_names', 'Estudiante de prueba');
        $this->getJson($url.'/records/'.$enrollmentKey)->assertOk()->assertJsonPath('data.record.school_name', 'Colegio de prueba')->assertJsonPath('data.address.address_line', 'Calle de prueba 456')->assertJsonCount(1, 'data.guardians')->assertJsonPath('data.guardians.0.is_alternate_contact', 1)->assertJsonPath('data.guardians.0.is_emergency_contact', 1)->assertJsonPath('data.guardians.0.profile.occupation', 'Profesión sintética');
        $documents = $url.'/records/'.$enrollmentKey.'/documents/';
        $courseDocument = ['academic_year_key' => $year, 'course_key' => $course];
        $this->actingAs($outsider)->postJson($url.'/documents/course-list', $courseDocument)->assertForbidden();
        $this->actingAs($admin)->postJson($url.'/documents/course-list', [...$courseDocument, 'course_key' => (string) Str::ulid()])->assertUnprocessable();
        $this->postJson($url.'/documents/course-list', $courseDocument)->assertOk()->assertJsonPath('data.course.course_name', '1 A')->assertJsonCount(1, 'data.students');
        $this->postJson($documents.'enrollment')->assertOk()->assertJsonPath('data.type', 'enrollment')->assertJsonPath('data.guardians.0.profile.occupation', 'Profesión sintética');
        $this->postJson($documents.'regular-student')->assertUnprocessable();
        $this->getJson($url.'/records?academic_year_key='.$year.'&course_key='.(string) Str::ulid())->assertUnprocessable();
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->postJson($url, [...$payload, 'student_key' => $other])->assertUnprocessable();
        self::assertSame(1, DB::connection($db)->table('gestion_enrollments')->count());
        self::assertSame(1, DB::connection($db)->table('gestion_enrollment_status_events')->count());
        DB::connection($db)->table('gestion_establishments')->where('establishment_key', $establishment)->update(['rbd' => '12345']);
        DB::connection($db)->table('gestion_people')->where('person_key', $person)->update(['document_type' => 'ipe', 'document_number' => 'TEST-123']);
        DB::connection($db)->table('gestion_academic_years')->where('academic_year_key', $year)->update(['starts_on' => '2027-03-01', 'ends_on' => '2027-12-20']);
        $this->travelTo(now('America/Santiago')->setDate(2026, 11, 25)->setTime(12, 0));
        $this->postJson($documents.'regular-student')->assertUnprocessable();
        $this->travelTo(now('America/Santiago')->setDate(2027, 4, 1)->setTime(12, 0));
        $this->postJson($documents.'regular-student')->assertOk()->assertJsonPath('data.record.document_number', 'TEST-123')->assertJsonCount(0, 'data.guardians')->assertJsonPath('data.address', null);
        $link = DB::connection($db)->table('gestion_student_guardians')->value('student_guardian_key');
        $guardianChange = $guardianUrl.'/'.$link.'/change';
        $guardianUpdate = ['effective_on' => '2027-04-01', 'relationship_label' => 'Tutor', 'is_primary_contact' => true, 'is_alternate_contact' => false, 'is_emergency_contact' => true];
        $this->actingAs($outsider)->postJson($guardianChange, $guardianUpdate)->assertForbidden();
        $this->actingAs($admin);
        $this->postJson($guardianChange, [...$guardianUpdate, 'effective_on' => '2027-04-02'])->assertUnprocessable();
        $newLink = $this->postJson($guardianChange, $guardianUpdate)->assertOk()->json('data.student_guardian_key');
        self::assertSame('Profesión sintética', DB::connection($db)->table('gestion_guardian_contact_profiles')->where('student_guardian_key', $newLink)->value('occupation'));
        $this->postJson($guardianChange, $guardianUpdate)->assertUnprocessable();
        self::assertSame('2027-03-31', DB::connection($db)->table('gestion_student_guardians')->where('student_guardian_key', $link)->value('effective_until'));
        $this->getJson($url.'/records/'.$enrollmentKey)->assertJsonPath('data.guardians.0.is_alternate_contact', 0)->assertJsonPath('data.guardians.0.is_emergency_contact', 1);
        $withdraw = $url.'/records/'.$enrollmentKey.'/withdraw';
        $this->postJson($withdraw, ['effective_on' => '2027-02-01', 'reason' => 'Cambio de colegio'])->assertUnprocessable();
        $this->postJson($withdraw, ['effective_on' => '2027-04-02', 'reason' => 'Cambio de colegio'])->assertUnprocessable();
        $this->postJson($withdraw, ['effective_on' => '2027-04-01', 'reason' => 'Cambio de colegio'])->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->postJson($documents.'regular-student')->assertUnprocessable();
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->postJson($withdraw, ['effective_on' => '2027-04-01', 'reason' => 'Cambio de colegio'])->assertUnprocessable();
        self::assertSame('2027-04-01', DB::connection($db)->table('gestion_enrollment_course_periods')->value('effective_until'));
        self::assertSame(2, DB::connection($db)->table('gestion_enrollment_status_events')->count());
        $this->travelTo(now('America/Santiago')->setDate(2027, 4, 2)->setTime(12, 0));
        $this->postJson($guardianUrl.'/'.$newLink.'/end', ['effective_on' => '2027-04-02'])->assertOk();
        $this->getJson($url.'/records/'.$enrollmentKey)->assertJsonCount(0, 'data.guardians');
        $reinstate = $url.'/records/'.$enrollmentKey.'/reinstate';
        $this->postJson($reinstate, ['effective_on' => '2027-04-01', 'course_key' => $course])->assertUnprocessable();
        $this->postJson($reinstate, ['effective_on' => '2027-04-02', 'course_key' => $course])->assertOk()->assertJsonPath('data.status', 'active');
        $this->postJson($reinstate, ['effective_on' => '2027-04-02', 'course_key' => $course])->assertUnprocessable();
        self::assertSame(2, DB::connection($db)->table('gestion_enrollment_course_periods')->count());
        self::assertSame(3, DB::connection($db)->table('gestion_enrollment_status_events')->count());
        $nextCourse = (string) Str::ulid();
        DB::connection($db)->table('gestion_courses')->insert(['course_key' => $nextCourse, 'academic_year_key' => $year, 'name' => '1 B', 'status' => 'active', 'capacity' => 1]);
        $this->travelTo(now('America/Santiago')->setDate(2027, 4, 3)->setTime(12, 0));
        $change = $url.'/records/'.$enrollmentKey.'/change-course';
        $this->postJson($change, ['effective_on' => '2027-04-02', 'course_key' => $nextCourse])->assertUnprocessable();
        $this->postJson($change, ['effective_on' => '2027-04-03', 'course_key' => $nextCourse])->assertOk()->assertJsonPath('data.course_key', $nextCourse);
        self::assertSame($nextCourse, DB::connection($db)->table('gestion_enrollments')->value('course_key'));
        self::assertSame('2027-04-02', DB::connection($db)->table('gestion_enrollment_course_periods')->where('effective_from', '2027-04-02')->value('effective_until'));
        self::assertSame(3, DB::connection($db)->table('gestion_enrollment_course_periods')->count());
        $this->postJson($withdraw, ['effective_on' => '2027-04-02', 'reason' => 'Cambio'])->assertUnprocessable();
        self::assertNull(DB::connection($db)->table('gestion_enrollment_course_periods')->where('effective_from', '2027-04-03')->value('effective_until'));
        $importCourse = (string) Str::ulid();
        DB::connection($db)->table('gestion_courses')->insert(['course_key' => $importCourse, 'academic_year_key' => $year, 'name' => '1 C', 'status' => 'active', 'capacity' => 1]);
        $importRow = [...$previewRow, 'course_key' => $importCourse];
        $importPayload = ['academic_year_key' => $year, 'enrollment_kind_code' => 'definitive', 'rows' => [$importRow]];
        $this->actingAs($outsider)->postJson($url.'/import', $importPayload)->assertForbidden();
        $this->actingAs($admin);
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->postJson($url.'/import', $importPayload)->assertStatus(503);
        self::assertSame(0, DB::connection($db)->table('gestion_enrollment_import_items')->count());
        self::assertSame(0, DB::connection($db)->table('gestion_enrollments')->where('course_key', $importCourse)->count());
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $this->postJson($url.'/import', $importPayload)->assertCreated()->assertJsonPath('data.imported', 1);
        $this->postJson($url.'/import', $importPayload)->assertUnprocessable();
        $this->postJson($url.'/import/preview', ['academic_year_key' => $year, 'rows' => [[...$importRow, 'document_number' => 'TEST-IMPORT-DIFFERENT']]])->assertOk()->assertJsonPath('data.requires_review', 1);
        $this->postJson($url.'/import', [...$importPayload, 'rows' => [[...$importRow, 'document_number' => 'TEST-IMPORT-DIFFERENT']]])->assertUnprocessable()->assertJsonValidationErrors('rows');
        $this->postJson($url.'/import', [...$importPayload, 'rows' => [[...$importRow, 'source_id' => 'legacy-2', 'document_number' => 'TEST-IMPORT-2']]])->assertUnprocessable();
        self::assertSame(1, DB::connection($db)->table('gestion_enrollment_import_items')->count());
        $otherCourse = (string) Str::ulid();
        DB::connection($db)->table('gestion_courses')->insert(['course_key' => $otherCourse, 'academic_year_key' => $year, 'name' => '1 D', 'status' => 'active', 'capacity' => 2]);
        $otherRow = [...$importRow, 'course_key' => $otherCourse, 'document_number' => 'TEST-IMPORT-OTHER'];
        $otherPayload = ['academic_year_key' => $year, 'source_system' => 'otro_sistema', 'enrollment_kind_code' => 'definitive', 'rows' => [$otherRow]];
        $this->postJson($url.'/import/preview', $otherPayload)->assertOk()->assertJsonPath('data.requires_review', 0);
        $this->postJson($url.'/import', $otherPayload)->assertCreated();
        self::assertSame(1, DB::connection($db)->table('gestion_enrollment_import_items')->where('source_system', 'otro_sistema')->count());
        $this->postJson($url.'/import/preview', [...$otherPayload, 'rows' => [[...$otherRow, 'document_number' => 'TEST-IMPORT-NEW']]])->assertOk()->assertJsonPath('data.requires_review', 1);
        $this->postJson($url.'/import/preview', [...$otherPayload, 'source_system' => 'Otro sistema!'])->assertUnprocessable()->assertJsonValidationErrors('source_system');
        $mixedCourse = (string) Str::ulid();
        DB::connection($db)->table('gestion_courses')->insert(['course_key' => $mixedCourse, 'academic_year_key' => $year, 'name' => '1 E', 'status' => 'active', 'capacity' => 4]);
        $mixedRows = [
            [...$importRow, 'course_key' => $mixedCourse, 'source_id' => 'mixed-1', 'document_number' => 'MIXED-1', 'enrolled_on' => '2026-11-01', 'address_line' => 'Calle Ejemplo 123', 'country_code' => 'CL', 'profile' => ['declared_commune' => 'Comuna de prueba', 'sibling_count' => 0, 'is_new_student' => false]],
            [...$importRow, 'course_key' => $mixedCourse, 'source_id' => 'mixed-2', 'document_number' => 'MIXED-2', 'enrolled_on' => ''],
        ];
        $mixed = ['academic_year_key' => $year, 'source_system' => 'otro_sistema', 'default_enrolled_on' => '2026-11-02', 'enrollment_kind_code' => 'definitive', 'rows' => $mixedRows];
        $missingCountry = [...$mixedRows[0], 'country_code' => null];
        $this->postJson($url.'/import/preview', [...$mixed, 'rows' => [$missingCountry]])->assertOk()->assertJsonPath('data.requires_review', 1);
        $this->postJson($url.'/import', [...$mixed, 'rows' => [$missingCountry]])->assertUnprocessable();
        $this->postJson($url.'/import/preview', $mixed)->assertOk()->assertJsonPath('data.source_date_count', 1)->assertJsonPath('data.common_date_count', 1)->assertJsonPath('data.rows.0.enrolled_on', '2026-11-01')->assertJsonPath('data.rows.1.enrolled_on', '2026-11-02');
        $this->postJson($url.'/import', $mixed)->assertCreated()->assertJsonPath('data.imported', 2);
        self::assertSame(1, DB::connection($db)->table('gestion_person_addresses')->where('address_line', 'Calle Ejemplo 123')->where('country_code', 'CL')->count());
        self::assertSame(1, DB::connection($db)->table('gestion_enrollment_profiles')->where('declared_commune', 'Comuna de prueba')->where('sibling_count', 0)->where('is_new_student', false)->count());
        $origins = DB::connection($db)->table('gestion_enrollment_import_items')->whereIn('source_id', ['mixed-1', 'mixed-2'])->pluck('enrollment_date_origin', 'source_id');
        self::assertSame('source_file', $origins['mixed-1']);
        self::assertSame('common_date', $origins['mixed-2']);
        $missing = [...$mixed, 'default_enrolled_on' => null, 'rows' => [[...$mixedRows[1], 'source_id' => 'missing-date', 'document_number' => 'MISSING-DATE']]];
        $this->postJson($url.'/import/preview', $missing)->assertOk()->assertJsonPath('data.requires_review', 1);
        $this->postJson($url.'/import', $missing)->assertUnprocessable();
        $guardianCourse = (string) Str::ulid();
        DB::connection($db)->table('gestion_courses')->insert(['course_key' => $guardianCourse, 'academic_year_key' => $year, 'name' => '1 F', 'status' => 'active', 'capacity' => 4]);
        $contact = ['given_names' => 'Contacto Sintético', 'document_number' => '11.111.111-1', 'phone' => '555123', 'relationship_label' => 'Madre', 'effective_from' => '2026-11-20', 'is_primary_contact' => true, 'is_alternate_contact' => false, 'is_emergency_contact' => true, 'profile' => ['education_level' => 'Media', 'work_schedule' => 'Completa']];
        $contactRows = [
            [...$importRow, 'course_key' => $guardianCourse, 'source_id' => 'contact-1', 'document_number' => 'CONTACT-1', 'guardians' => [$contact]],
            [...$importRow, 'course_key' => $guardianCourse, 'source_id' => 'contact-2', 'document_number' => 'CONTACT-2', 'guardians' => [$contact]],
        ];
        $contactBatch = [...$importPayload, 'source_system' => 'test_contacts', 'rows' => $contactRows];
        $contactWithoutDate = [...$contactRows[0], 'guardians' => [[...$contact, 'effective_from' => '']]];
        $this->postJson($url.'/import/preview', [...$contactBatch, 'rows' => [$contactWithoutDate]])->assertOk()->assertJsonPath('data.requires_review', 1);
        $this->postJson($url.'/import', [...$contactBatch, 'rows' => [$contactWithoutDate]])->assertUnprocessable();
        $this->postJson($url.'/import/preview', $contactBatch)->assertOk()->assertJsonPath('data.requires_review', 0);
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->postJson($url.'/import', $contactBatch)->assertStatus(503);
        self::assertFalse(DB::connection($db)->table('gestion_people')->where('document_number', '11111111-1')->exists());
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $this->postJson($url.'/import', $contactBatch)->assertCreated()->assertJsonPath('data.imported', 2);
        $contactPerson = DB::connection($db)->table('gestion_people')->where('document_number', '11111111-1')->value('person_key');
        $contactGuardian = DB::connection($db)->table('gestion_guardians')->where('person_key', $contactPerson)->value('guardian_key');
        self::assertSame(2, DB::connection($db)->table('gestion_student_guardians')->where('guardian_key', $contactGuardian)->where('is_primary_contact', true)->where('is_emergency_contact', true)->count());
        self::assertSame(2, DB::connection($db)->table('gestion_guardian_contact_profiles')->where('education_level', 'Media')->count());
        $badContact = [...$contact, 'given_names' => 'Otra persona'];
        $contactConflict = [...$contactRows[0], 'source_id' => 'contact-3', 'document_number' => 'CONTACT-3', 'guardians' => [$badContact]];
        $this->postJson($url.'/import/preview', [...$contactBatch, 'rows' => [$contactConflict]])->assertOk()->assertJsonPath('data.requires_review', 1);
        $this->postJson($url.'/import', [...$contactBatch, 'rows' => [$contactConflict]])->assertUnprocessable();
        $newContact['is_primary_contact'] = false;
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->postJson($guardianUrl.'/new-person', $newContact)->assertStatus(503);
        self::assertFalse(DB::connection($db)->table('gestion_people')->where('document_number', 'GUARDIAN-NEW')->exists());
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $createdContact = $this->postJson($guardianUrl.'/new-person', $newContact)->assertCreated()->json('data.person_key');
        self::assertTrue(DB::connection($db)->table('gestion_guardians')->where('person_key', $createdContact)->exists());
        $this->postJson($guardianUrl.'/new-person', $newContact)->assertUnprocessable();
        $registerCourse = (string) Str::ulid();
        DB::connection($db)->table('gestion_courses')->insert(['course_key' => $registerCourse, 'academic_year_key' => $year, 'name' => '1 G', 'status' => 'active', 'capacity' => 1]);
        $register = ['given_names' => 'Nueva Estudiante', 'first_given_name' => 'Nueva', 'other_given_names' => 'Estudiante', 'document_type' => 'passport', 'document_number' => 'REGISTER-1', 'address' => ['line' => 'Pasaje 100'], 'profile' => ['declared_sex' => 'F', 'declared_nationality' => 'Chilena', 'sibling_count' => 0, 'is_new_student' => false], 'academic_year_key' => $year, 'course_key' => $registerCourse, 'enrolled_on' => '2026-11-25', 'started_on' => '2027-03-01', 'enrollment_kind_code' => 'definitive'];
        $this->actingAs($outsider)->postJson($url.'/register', $register)->assertForbidden();
        $this->actingAs($admin)->postJson($url.'/register', [...$register, 'enrolled_on' => '2099-01-01'])->assertUnprocessable();
        Schema::connection($db)->rename('gestion_audit_events', 'gestion_audit_events_saved');
        $this->postJson($url.'/register', $register)->assertStatus(503);
        self::assertFalse(DB::connection($db)->table('gestion_people')->where('document_number', 'REGISTER-1')->exists());
        Schema::connection($db)->rename('gestion_audit_events_saved', 'gestion_audit_events');
        $contacts = [
            ['role' => 'primary', 'given_names' => 'Titular sintético', 'document_number' => '18.765.432-7', 'email' => 'apoderado@example.test', 'relationship_label' => 'Madre', 'profile' => ['occupation' => 'Docente']],
            ['role' => 'alternate', 'given_names' => 'Suplente sintético', 'document_number' => '16.324.587-6'],
            ['role' => 'emergency', 'given_names' => 'Emergencia sintética', 'document_number' => '17.235.698-2'],
        ];
        $duplicateContacts = [$contacts[0], [...$contacts[1], 'document_number' => '18765432-7']];
        $this->postJson($url.'/register', [...$register, 'guardians' => $duplicateContacts])->assertUnprocessable();
        self::assertFalse(DB::connection($db)->table('gestion_people')->where('document_number', 'REGISTER-1')->exists());
        self::assertFalse(DB::connection($db)->table('gestion_people')->where('document_number', '18765432-7')->exists());
        $foreignCourse = (string) Str::ulid();
        DB::connection($db)->table('gestion_courses')->insert(['course_key' => $foreignCourse, 'academic_year_key' => $year, 'name' => 'Extranjeros', 'status' => 'active', 'capacity' => 3]);
        $foreign = [...$register, 'document_number' => 'FOREIGN-STUDENT-1', 'course_key' => $foreignCourse, 'guardians' => [
            ['role' => 'primary', 'given_names' => 'Titular extranjero', 'document_type' => 'passport', 'document_number' => 'P-ABC123'],
            ['role' => 'alternate', 'given_names' => 'Suplente extranjero', 'document_type' => 'ipe', 'document_number' => 'IPE12345'],
        ]];
        $this->postJson($url.'/register', [...$foreign, 'guardians' => [[...$foreign['guardians'][0], 'document_type' => 'rut', 'document_number' => 'ABC123']]])->assertUnprocessable();
        $this->postJson($url.'/register', $foreign)->assertCreated();
        self::assertSame(1, DB::connection($db)->table('gestion_people')->where('document_type', 'passport')->where('document_number', 'P-ABC123')->count());
        self::assertSame(1, DB::connection($db)->table('gestion_people')->where('document_type', 'ipe')->where('document_number', 'IPE12345')->count());
        $foreignSibling = [...$foreign, 'document_number' => 'FOREIGN-STUDENT-2', 'guardians' => [[...$foreign['guardians'][0], 'document_number' => 'p-abc123']]];
        $this->postJson($url.'/register', $foreignSibling)->assertCreated();
        self::assertSame(1, DB::connection($db)->table('gestion_people')->where('document_type', 'passport')->where('document_number', 'P-ABC123')->count());
        $registered = $this->postJson($url.'/register', [...$register, 'guardians' => $contacts])->assertCreated()->json('data');
        $existingPerson = DB::connection($db)->table('gestion_people')->where('document_number', '18765432-7')->first();
        self::assertSame('apoderado@example.test', $existingPerson->email);
        $existingGuardian = DB::connection($db)->table('gestion_guardians')->where('person_key', $existingPerson->person_key)->first();
        $siblingsCourse = (string) Str::ulid();
        DB::connection($db)->table('gestion_courses')->insert(['course_key' => $siblingsCourse, 'academic_year_key' => $year, 'name' => '1 hermanos', 'status' => 'active', 'capacity' => 2]);
        $secondGuardian = [...$contacts[0], 'given_names' => 'Nombre no sobrescrito', 'document_number' => '18.765.432-7', 'phone' => '555000'];
        $sibling = $this->postJson($url.'/register', [...$register, 'document_number' => 'REGISTER-SIBLING', 'course_key' => $siblingsCourse, 'guardians' => [$secondGuardian]])->assertCreated()->json('data');
        self::assertSame(1, DB::connection($db)->table('gestion_people')->where('document_number', '18765432-7')->count());
        self::assertSame(1, DB::connection($db)->table('gestion_guardians')->where('person_key', $existingPerson->person_key)->count());
        self::assertSame($existingGuardian->guardian_key, DB::connection($db)->table('gestion_student_guardians')->where('student_key', $sibling['student_key'])->value('guardian_key'));
        self::assertSame('Titular sintético', DB::connection($db)->table('gestion_people')->where('person_key', $existingPerson->person_key)->value('given_names'));
        self::assertNull(DB::connection($db)->table('gestion_people')->where('person_key', $existingPerson->person_key)->value('phone'));
        $ambiguousPerson = (string) Str::ulid();
        DB::connection($db)->table('gestion_people')->insert(['person_key' => $ambiguousPerson, 'given_names' => 'Duplicado sintético', 'document_type' => 'rut', 'document_number' => '18.765.432-7', 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson($url.'/register', [...$register, 'document_number' => 'REGISTER-AMBIGUOUS', 'course_key' => $siblingsCourse, 'guardians' => [$secondGuardian]])->assertUnprocessable();
        self::assertFalse(DB::connection($db)->table('gestion_people')->where('document_number', 'REGISTER-AMBIGUOUS')->exists());
        DB::connection($db)->table('gestion_people')->where('person_key', $ambiguousPerson)->delete();
        $staffPerson = (string) Str::ulid();
        DB::connection($db)->table('gestion_people')->insert(['person_key' => $staffPerson, 'given_names' => 'Administrador sintético', 'document_type' => 'rut', 'document_number' => '15432789-4', 'created_at' => now(), 'updated_at' => now()]);
        DB::connection($db)->table('gestion_staff')->insert(['staff_key' => (string) Str::ulid(), 'person_key' => $staffPerson, 'employment_status' => 'active']);
        $rolesBefore = DB::table('school_membership_roles')->count();
        $adminGuardian = ['role' => 'primary', 'given_names' => 'Administrador sintético', 'document_number' => '15.432.789-4'];
        $adminStudent = $this->postJson($url.'/register', [...$register, 'document_number' => 'REGISTER-ADMIN', 'course_key' => $siblingsCourse, 'guardians' => [$adminGuardian]])->assertCreated()->json('data');
        $staffGuardian = DB::connection($db)->table('gestion_guardians')->where('person_key', $staffPerson)->value('guardian_key');
        self::assertNotNull($staffGuardian);
        self::assertSame($staffGuardian, DB::connection($db)->table('gestion_student_guardians')->where('student_key', $adminStudent['student_key'])->where('is_primary_contact', true)->value('guardian_key'));
        self::assertSame($rolesBefore, DB::table('school_membership_roles')->count());
        $emergencyCourse = (string) Str::ulid();
        DB::connection($db)->table('gestion_courses')->insert(['course_key' => $emergencyCourse, 'academic_year_key' => $year, 'name' => '1 emergencia', 'status' => 'active', 'capacity' => 1]);
        $emergencyAdmin = [...$adminGuardian, 'role' => 'emergency'];
        $emergencyStudent = $this->postJson($url.'/register', [...$register, 'document_number' => 'REGISTER-ADMIN-EMERGENCY', 'course_key' => $emergencyCourse, 'guardians' => [$contacts[0], $emergencyAdmin]])->assertCreated()->json('data');
        $emergencyLink = DB::connection($db)->table('gestion_student_guardians')->where('student_key', $emergencyStudent['student_key'])->where('guardian_key', $staffGuardian)->first();
        self::assertNotNull($emergencyLink);
        self::assertSame(1, (int) $emergencyLink->is_emergency_contact);
        self::assertSame(0, (int) $emergencyLink->is_primary_contact);
        self::assertSame($existingGuardian->guardian_key, DB::connection($db)->table('gestion_student_guardians')->where('student_key', $emergencyStudent['student_key'])->where('is_primary_contact', true)->value('guardian_key'));
        self::assertSame($rolesBefore, DB::table('school_membership_roles')->count());
        Schema::create('school_institutional_logos', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('school_id');
            $t->string('storage_path');
        });
        if (! Schema::hasTable('school_institutional_profiles')) {
            Schema::create('school_institutional_profiles', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('school_id');
                $t->string('commune')->nullable();
                $t->string('website_url')->nullable();
            });
        }
        DB::table('school_institutional_profiles')->updateOrInsert(['school_id' => $school->id], ['website_url' => 'https://www.ejemplo.cl']);
        $fichaUrl = $url.'/records/'.$registered['enrollment_key'].'/ficha.pdf';
        $this->actingAs($outsider)->post($fichaUrl)->assertForbidden();
        $school->update(['rbd' => '98765-4']);
        $ficha = $this->actingAs($admin)->post($fichaUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', $ficha->getContent());
        $pdfContents = static function (string $pdf): string {
            preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);

            return implode('', array_map(static fn ($stream) => @gzuncompress($stream) ?: '', $streams[1]));
        };
        self::assertStringContainsString('RBD 98765-4', $pdfContents($ficha->getContent()));
        $blankUrl = $url.'/documents/blank-ficha.pdf';
        $this->actingAs($outsider)->post($blankUrl)->assertForbidden();
        $blank = $this->actingAs($admin)->post($blankUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
        self::assertStringStartsWith('%PDF-', $blank->getContent());
        self::assertStringContainsString('/Count 1', $blank->getContent());
        $blankText = $pdfContents($blank->getContent());
        self::assertStringContainsString('RBD 98765-4', $blankText);
        self::assertStringContainsString('Fecha de Matr', $blankText);
        self::assertStringContainsString('____________________', $blankText);
        self::assertStringContainsString('APODERADO SUPLENTE', $blankText);
        self::assertStringContainsString('APODERADO EMERGENCIA', $blankText);
        self::assertStringNotContainsString('No se ha registrado apoderado', $blankText);
        self::assertStringNotContainsString('Nueva Estudiante', $blankText);
        self::assertSame(1, DB::connection($db)->table('gestion_audit_events')->where('action', 'enrollment.blank_ficha_prepared')->count());
        DB::connection($db)->table('gestion_establishments')->where('establishment_key', $establishment)->update(['is_active' => false]);
        $withoutEstablishment = $this->post($blankUrl)->assertOk();
        self::assertStringContainsString('RBD 98765-4', $pdfContents($withoutEstablishment->getContent()));
        DB::connection($db)->table('gestion_establishments')->where('establishment_key', $establishment)->update(['is_active' => true]);
        $school->update(['rbd' => null]);
        $fallbackPdf = $this->post($fichaUrl)->assertOk();
        self::assertStringContainsString('RBD 12345', $pdfContents($fallbackPdf->getContent()));
        DB::connection($db)->table('gestion_establishments')->where('establishment_key', $establishment)->update(['rbd' => null]);
        $missingRbdPdf = $this->post($fichaUrl)->assertOk();
        self::assertStringContainsString('RBD -', $pdfContents($missingRbdPdf->getContent()));
        DB::connection($db)->table('gestion_establishments')->where('establishment_key', $establishment)->update(['rbd' => '12345']);
        Storage::fake('local');
        $logo = imagecreatetruecolor(12, 12);
        ob_start();
        imagewebp($logo);
        $logoBytes = ob_get_clean();
        Storage::disk('local')->put('logo.webp', $logoBytes);
        DB::table('school_institutional_logos')->insert(['school_id' => $school->id, 'storage_path' => 'logo.webp']);
        $this->post($fichaUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->post($blankUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $links = DB::connection($db)->table('gestion_student_guardians')->where('student_key', $registered['student_key'])->get();
        self::assertCount(3, $links);
        self::assertSame(1, $links->where('is_primary_contact', 1)->count());
        self::assertSame(1, $links->where('is_alternate_contact', 1)->count());
        self::assertSame(1, $links->where('is_emergency_contact', 1)->count());
        self::assertSame('2026-11-25', $links->first()->effective_from);
        self::assertSame('Docente', DB::connection($db)->table('gestion_guardian_contact_profiles')->where('student_guardian_key', $links->firstWhere('is_primary_contact', 1)->student_guardian_key)->value('occupation'));
        $this->getJson($url.'/records?academic_year_key='.$year.'&course_key='.$registerCourse)->assertOk()->assertJsonPath('data.records.data.0.document_type', 'passport')->assertJsonPath('data.records.data.0.document_number', 'REGISTER-1')->assertJsonPath('data.records.data.0.declared_sex', 'F');
        self::assertSame('2026-11-25', DB::connection($db)->table('gestion_enrollments')->where('enrollment_key', $registered['enrollment_key'])->value('enrolled_on'));
        self::assertSame('Pasaje 100', DB::connection($db)->table('gestion_person_addresses')->where('person_key', $registered['person_key'])->value('address_line'));
        $this->getJson($url.'/records/'.$registered['enrollment_key'])->assertOk()->assertJsonPath('data.profile.declared_nationality', 'Chilena')->assertJsonPath('data.profile.sibling_count', 0);
        $this->postJson($url.'/records/'.$registered['enrollment_key'].'/documents/enrollment')->assertOk()->assertJsonPath('data.profile.declared_nationality', 'Chilena');
        $this->putJson($url.'/students/'.$registered['student_key'], ['given_names' => 'Nueva Estudiante', 'enrollment_key' => $registered['enrollment_key'], 'profile' => ['declared_nationality' => 'Peruana']])->assertOk();
        self::assertSame('Peruana', DB::connection($db)->table('gestion_enrollment_profiles')->where('enrollment_key', $registered['enrollment_key'])->value('declared_nationality'));
        $this->putJson($url.'/students/'.$registered['student_key'], ['given_names' => 'No guardar', 'enrollment_key' => (string) Str::ulid(), 'profile' => ['declared_nationality' => 'Otra']])->assertUnprocessable();
        self::assertSame('Nueva Estudiante', DB::connection($db)->table('gestion_people')->where('person_key', $registered['person_key'])->value('given_names'));
        $this->postJson($url.'/register', $register)->assertUnprocessable();
        $this->postJson($url.'/register', [...$register, 'document_number' => 'REGISTER-2'])->assertUnprocessable();
        self::assertFalse(DB::connection($db)->table('gestion_people')->where('document_number', 'REGISTER-2')->exists());
        $sensitiveCourse = (string) Str::ulid();
        DB::connection($db)->table('gestion_courses')->insert(['course_key' => $sensitiveCourse, 'academic_year_key' => $year, 'name' => '1 datos', 'status' => 'active', 'capacity' => 1]);
        Schema::connection($db)->create('gestion_student_health_records', function (Blueprint $t): void {
            $t->string('student_health_record_key')->primary();
            $t->string('student_key');
            $t->string('health_record_type_code');
            $t->binary('payload_ciphertext');
            $t->string('payload_sha256');
            $t->string('encryption_key_version');
            $t->date('effective_from');
            $t->date('effective_until')->nullable();
            $t->string('recorded_by_staff_key')->nullable();
            $t->timestamps();
        });
        Schema::connection($db)->create('gestion_sensitive_access_events', function (Blueprint $t): void {
            $t->string('sensitive_access_event_key')->primary();
            $t->string('actor_platform_user_uuid');
            $t->string('staff_key')->nullable();
            $t->string('resource_type');
            $t->string('resource_key');
            $t->string('action');
            $t->string('reason');
            $t->string('ip_address')->nullable();
            $t->timestamp('occurred_at');
        });
        $sensitive = [...$register, 'document_number' => 'REGISTER-SENSITIVE', 'course_key' => $sensitiveCourse, 'started_on' => '2026-11-25', 'health' => ['allergies' => 'alergia sintética'], 'declarations' => ['judicial_restrictions_status' => 'no', 'pei_acknowledged' => 'yes', 'rules_acknowledged' => 'yes']];
        $this->postJson($url.'/register', $sensitive)->assertForbidden();
        self::assertFalse(DB::connection($db)->table('gestion_people')->where('document_number', 'REGISTER-SENSITIVE')->exists());
        config(['enrollment-health.enabled_schools' => [$school->uuid], 'enrollment-health.declarations_enabled_schools' => [$school->uuid], 'enrollment-health.key_version' => 'v1', 'enrollment-health.keys.v1' => base64_encode(random_bytes(32))]);
        Schema::connection($db)->rename('gestion_sensitive_access_events', 'gestion_sensitive_access_events_saved');
        $this->postJson($url.'/register', $sensitive)->assertStatus(503);
        self::assertFalse(DB::connection($db)->table('gestion_people')->where('document_number', 'REGISTER-SENSITIVE')->exists());
        self::assertSame(0, DB::connection($db)->table('gestion_student_health_records')->count());
        Schema::connection($db)->rename('gestion_sensitive_access_events_saved', 'gestion_sensitive_access_events');
        $sensitiveRecord = $this->postJson($url.'/register', $sensitive)->assertCreated()->json('data.enrollment_key');
        $sensitivePdf = $this->post($url.'/records/'.$sensitiveRecord.'/ficha.pdf')->assertOk();
        self::assertStringStartsWith('%PDF-', $sensitivePdf->getContent());
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $sensitivePdf->getContent(), $streams);
        $pdfText = implode('', array_map(static fn ($stream) => @gzuncompress($stream) ?: '', $streams[1]));
        self::assertStringContainsString('6. AUTORIZACIONES', $pdfText);
        self::assertStringContainsString('Uso de Informaci', $pdfText);
        self::assertStringContainsString('PEI: S', $pdfText);
        self::assertStringContainsString('RICE: S', $pdfText);
        self::assertStringContainsString('www.ejemplo.cl', $pdfText);
        self::assertStringNotContainsString('No registra', $pdfText);
        $this->postJson($url.'/records/'.$sensitiveRecord.'/health/read')->assertOk()->assertJsonPath('data.health.allergies', 'alergia sintética');
        $this->postJson($url.'/records/'.$sensitiveRecord.'/declarations/read')->assertOk()->assertJsonPath('data.declarations.pei_acknowledged', 'yes')->assertJsonPath('data.declarations.rules_acknowledged', 'yes');
        self::assertSame(2, DB::connection($db)->table('gestion_sensitive_access_events')->where('action', 'write')->count());
        self::assertStringNotContainsString('alergia sintética', DB::connection($db)->table('gestion_student_health_records')->where('health_record_type_code', 'enrollment_health')->value('payload_ciphertext'));
        $createdWithAddress = $this->postJson($url.'/students', ['given_names' => 'Alumno sintético', 'email' => 'alumno@example.test', 'phone' => '555123456', 'address' => ['line' => 'Pasaje Prueba 100']])->assertCreated()->json('data.person_key');
        self::assertSame('alumno@example.test', DB::connection($db)->table('gestion_people')->where('person_key', $createdWithAddress)->value('email'));
        self::assertSame('Pasaje Prueba 100', DB::connection($db)->table('gestion_person_addresses')->where('person_key', $createdWithAddress)->value('address_line'));
        $this->postJson($url.'/students', ['given_names' => 'Alumno inválido', 'address' => ['line' => '']])->assertUnprocessable();
    }

    public function test_health_requires_independent_grant_school_enablement_and_audits_access(): void
    {
        $this->travelTo(now('America/Santiago')->setDate(2026, 11, 25)->setTime(12, 0));
        $school = School::factory()->create(['status' => 'active']);
        $admin = User::factory()->create()->refresh();
        $outsider = User::factory()->create()->refresh();
        $db = $this->prepareAcademicSchool($school, $admin);
        $module = DB::table('platform_modules')->insertGetId(['module_key' => 'enrollment', 'name' => 'Matrícula', 'category' => 'academic', 'description' => 'Prueba', 'current_version' => '0.1.0', 'status' => 'available', 'required_permissions' => '[]', 'configuration_schema' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_modules')->insert(['school_id' => $school->id, 'module_key' => 'enrollment', 'platform_module_id' => $module, 'is_enabled' => true, 'status' => 'enabled', 'updated_at' => now()]);
        Schema::connection($db)->drop('gestion_enrollments');
        Schema::connection($db)->create('gestion_enrollments', function (Blueprint $t): void {
            $t->string('enrollment_key')->primary();
            $t->string('student_key');
            $t->string('course_key');
            $t->string('academic_year_key');
            $t->string('status');
        });
        Schema::connection($db)->table('gestion_staff', function (Blueprint $t): void {
            $t->string('platform_user_uuid')->nullable();
            $t->date('hired_on')->nullable();
            $t->date('ended_on')->nullable();
        });
        Schema::connection($db)->create('gestion_students', function (Blueprint $t): void {
            $t->string('student_key')->primary();
        });
        Schema::connection($db)->create('gestion_student_health_records', function (Blueprint $t): void {
            $t->string('student_health_record_key')->primary();
            $t->string('student_key');
            $t->string('health_record_type_code');
            $t->binary('payload_ciphertext');
            $t->string('payload_sha256');
            $t->string('encryption_key_version');
            $t->date('effective_from');
            $t->date('effective_until')->nullable();
            $t->string('recorded_by_staff_key')->nullable();
            $t->timestamps();
        });
        Schema::connection($db)->create('gestion_sensitive_access_events', function (Blueprint $t): void {
            $t->string('sensitive_access_event_key')->primary();
            $t->string('actor_platform_user_uuid');
            $t->string('staff_key')->nullable();
            $t->string('resource_type');
            $t->string('resource_key');
            $t->string('action');
            $t->string('reason');
            $t->string('ip_address')->nullable();
            $t->timestamp('occurred_at');
        });
        Schema::connection($db)->create('gestion_health_record_revisions', function (Blueprint $t): void {
            $t->string('health_revision_key')->primary();
            $t->string('student_health_record_key');
            $t->binary('payload_ciphertext');
            $t->string('payload_sha256');
            $t->string('encryption_key_version');
            $t->string('replaced_by_platform_user_uuid');
            $t->timestamp('replaced_at');
        });
        $student = (string) Str::ulid();
        $record = (string) Str::ulid();
        $course = (string) Str::ulid();
        $year = (string) Str::ulid();
        DB::connection($db)->table('gestion_students')->insert(['student_key' => $student]);
        DB::connection($db)->table('gestion_enrollments')->insert(['enrollment_key' => $record, 'student_key' => $student, 'course_key' => $course, 'academic_year_key' => $year, 'status' => 'enrolled']);
        $url = "/api/v1/catalog/schools/{$school->uuid}/enrollment/records/$record/health";
        config(['enrollment-health.enabled_schools' => [], 'enrollment-health.key_version' => 'v1', 'enrollment-health.keys' => ['v1' => base64_encode(random_bytes(32))]]);
        $this->actingAs($admin)->postJson($url.'/read')->assertForbidden();
        config(['enrollment-health.enabled_schools' => [$school->uuid]]);
        $this->postJson($url.'/read')->assertOk()->assertJsonPath('data.reviewed_for_academic_year', false);
        $membership = DB::table('school_memberships')->where('school_id', $school->id)->where('user_id', $admin->id)->value('id');
        DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'health_records', 'granted_at' => now()]);
        $this->actingAs($outsider)->postJson($url.'/read')->assertForbidden();
        $this->actingAs($admin)->postJson($url.'/read')->assertOk()->assertJsonPath('data.health', null)->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson($url, ['health' => ['allergies_status' => 'desconocido']])->assertUnprocessable();
        $this->postJson($url, ['health' => ['allergies' => 'dato sintético', 'allergies_status' => 'yes', 'medications_status' => null, 'food_adjustments' => 'ajuste sintético', 'support_need_status' => 'yes', 'pie_reported' => 'no', 'support_notes' => 'apoyo sintético']])->assertCreated();
        $this->postJson($url.'/read')->assertOk()->assertJsonPath('data.reviewed_for_academic_year', true)->assertJsonPath('data.health.allergies', 'dato sintético')->assertJsonPath('data.health.allergies_status', 'yes')->assertJsonPath('data.health.medications_status', null)->assertJsonPath('data.health.pie_reported', 'no')->assertJsonPath('data.health.support_notes', 'apoyo sintético')->assertJsonMissingPath('data.health.reviewed_academic_year_key');
        self::assertStringNotContainsString('dato sintético', DB::connection($db)->table('gestion_student_health_records')->value('payload_ciphertext'));
        self::assertSame(4, DB::connection($db)->table('gestion_sensitive_access_events')->count());
        $pieUrl = "/api/v1/catalog/schools/{$school->uuid}/enrollment/records/$record/pie-support/read";
        $this->actingAs($outsider)->postJson($pieUrl)->assertForbidden();
        $pieMembership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $outsider->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_membership_roles')->insert(['membership_id' => $pieMembership, 'role_key' => 'teacher', 'granted_at' => now()]);
        $staff = (string) Str::ulid();
        DB::connection($db)->table('gestion_staff')->insert(['staff_key' => $staff, 'person_key' => (string) Str::ulid(), 'platform_user_uuid' => $outsider->uuid, 'employment_status' => 'active']);
        $this->postJson($pieUrl)->assertForbidden();
        DB::connection($db)->table('gestion_course_support_assignments')->insert(['course_support_assignment_key' => (string) Str::ulid(), 'course_key' => $course, 'staff_key' => $staff, 'role_code' => 'pie_teacher', 'effective_from' => '2026-11-25']);
        $this->postJson($pieUrl)->assertOk()->assertJsonPath('data.reviewed_for_academic_year', true)->assertJsonPath('data.support.support_notes', 'apoyo sintético')->assertJsonMissingPath('data.support.allergies')->assertJsonMissingPath('data.support.food_adjustments');
        self::assertSame(1, DB::connection($db)->table('gestion_sensitive_access_events')->where('actor_platform_user_uuid', $outsider->uuid)->where('reason', 'Apoyo educativo PIE autorizado')->count());
        DB::connection($db)->table('gestion_installations')->where('installation_id', 1)->update(['school_uuid' => (string) Str::uuid()]);
        $this->postJson($pieUrl)->assertForbidden();
        DB::connection($db)->table('gestion_installations')->where('installation_id', 1)->update(['school_uuid' => $school->uuid]);
        $this->postJson($url.'/read')->assertForbidden();
        DB::connection($db)->table('gestion_staff')->where('staff_key', $staff)->update(['employment_status' => 'inactive']);
        $this->postJson($pieUrl)->assertForbidden();
        DB::connection($db)->table('gestion_staff')->where('staff_key', $staff)->update(['employment_status' => 'active']);
        DB::connection($db)->table('gestion_enrollments')->where('enrollment_key', $record)->update(['status' => 'withdrawn']);
        $this->postJson($pieUrl)->assertNotFound();
        DB::connection($db)->table('gestion_enrollments')->where('enrollment_key', $record)->update(['status' => 'enrolled']);
        DB::connection($db)->table('gestion_course_support_assignments')->update(['effective_until' => '2026-11-24']);
        $this->postJson($pieUrl)->assertForbidden();
        DB::connection($db)->table('gestion_course_lead_assignments')->insert(['course_key' => $course, 'staff_key' => $staff, 'role_code' => 'homeroom_teacher', 'effective_from' => '2026-11-25']);
        $this->postJson($pieUrl)->assertOk()->assertJsonPath('data.support.support_notes', 'apoyo sintético')->assertJsonMissingPath('data.support.medications');
        self::assertSame(1, DB::connection($db)->table('gestion_sensitive_access_events')->where('actor_platform_user_uuid', $outsider->uuid)->where('reason', 'Apoyo educativo de jefatura autorizado')->count());
        DB::connection($db)->table('gestion_course_lead_assignments')->update(['effective_until' => '2026-11-24']);
        $this->postJson($pieUrl)->assertForbidden();
        $this->actingAs($admin);
        $this->postJson($url, ['health' => ['allergies' => 'corrección']])->assertCreated();
        self::assertSame(1, DB::connection($db)->table('gestion_health_record_revisions')->count());
        $declarationsUrl = "/api/v1/catalog/schools/{$school->uuid}/enrollment/records/$record/declarations";
        config(['enrollment-health.declarations_enabled_schools' => [$school->uuid]]);
        $this->postJson($declarationsUrl.'/read')->assertOk()->assertJsonPath('data.declarations', null);
        DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'enrollment_declarations', 'granted_at' => now()]);
        $this->postJson($declarationsUrl, ['declarations' => ['latitude' => '-37.5']])->assertUnprocessable();
        $this->postJson($declarationsUrl, ['declarations' => ['latitude' => '-91', 'longitude' => '-72']])->assertUnprocessable();
        $this->postJson($declarationsUrl, ['declarations' => ['image_permission' => 'yes', 'religion_option' => 'exemption', 'judicial_restrictions' => 'texto sintético', 'latitude' => '-37.5', 'longitude' => '-72.3']])->assertCreated();
        $this->postJson($declarationsUrl.'/read')->assertOk()->assertJsonMissingPath('data.declarations.support_network_data_permission');
        $this->postJson($declarationsUrl, ['declarations' => ['support_network_data_permission' => 'invalid']])->assertUnprocessable();
        $this->postJson($declarationsUrl, ['declarations' => ['image_permission' => 'yes', 'support_network_data_permission' => 'no', 'religion_option' => 'exemption', 'judicial_restrictions' => 'texto sintético', 'latitude' => '-37.5', 'longitude' => '-72.3']])->assertCreated();
        $this->postJson($declarationsUrl.'/read')->assertOk()->assertJsonPath('data.declarations.image_permission', 'yes')->assertJsonPath('data.declarations.support_network_data_permission', 'no');
        $this->postJson($declarationsUrl.'/read')->assertOk()->assertJsonPath('data.declarations.religion_option', 'exemption')->assertJsonPath('data.declarations.latitude', '-37.5')->assertJsonMissingPath('data.declarations.allergies');
        $otherRecord = (string) Str::ulid();
        DB::connection($db)->table('gestion_enrollments')->insert(['enrollment_key' => $otherRecord, 'student_key' => $student, 'course_key' => $course, 'academic_year_key' => (string) Str::ulid(), 'status' => 'enrolled']);
        $this->postJson("/api/v1/catalog/schools/{$school->uuid}/enrollment/records/$otherRecord/declarations/read")->assertOk()->assertJsonPath('data.declarations', null);
        $this->postJson("/api/v1/catalog/schools/{$school->uuid}/enrollment/records/$otherRecord/health/read")->assertOk()->assertJsonPath('data.reviewed_for_academic_year', false)->assertJsonPath('data.health.allergies', 'corrección');
        $this->actingAs($outsider)->postJson($declarationsUrl.'/read')->assertForbidden();
        $leader = User::factory()->create()->refresh();
        $leaderMembership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $leader->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_membership_roles')->insert(['membership_id' => $leaderMembership, 'role_key' => 'school_leadership', 'granted_at' => now()]);
        $this->actingAs($leader)->postJson($url.'/read')->assertOk()->assertJsonPath('data.health.allergies', 'corrección');
        $this->postJson($declarationsUrl.'/read')->assertOk();
        DB::table('school_memberships')->where('id', $leaderMembership)->update(['status' => 'inactive']);
        $this->postJson($url.'/read')->assertForbidden();
        $this->actingAs($admin);
        DB::table('school_modules')->where('school_id', $school->id)->where('module_key', 'enrollment')->update(['is_enabled' => false]);
        $this->postJson($url.'/read')->assertForbidden();
    }

    private function prepareAcademicSchool(School $school, User $admin): string
    {
        $file = tempnam(storage_path('framework'), 'academic-');
        $this->beforeApplicationDestroyed(fn () => @unlink($file));
        $connection = 'academic_fixture_'.$school->id;
        config(['school-databases.allowed_drivers' => ['sqlite'], "database.connections.$connection" => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']]);
        Schema::connection($connection)->create('gestion_installations', function (Blueprint $t): void {
            $t->integer('installation_id')->primary();
            $t->string('school_uuid');
            $t->string('schema_version')->nullable();
            $t->string('timezone')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        DB::connection($connection)->table('gestion_installations')->insert(['installation_id' => 1, 'school_uuid' => $school->uuid]);
        Schema::connection($connection)->create('gestion_schema_versions', function (Blueprint $t): void {
            $t->string('version_code')->primary();
        });
        DB::connection($connection)->table('gestion_schema_versions')->insert(['version_code' => '2026.10.22.2']);
        Schema::connection($connection)->create('gestion_establishments', function (Blueprint $t): void {
            $t->string('establishment_key')->primary();
            $t->string('official_name');
            $t->boolean('is_active');
            $t->timestamps();
        });
        Schema::connection($connection)->create('gestion_academic_years', function (Blueprint $t): void {
            $t->string('academic_year_key')->primary();
            $t->string('establishment_key');
            $t->integer('year_number');
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->string('status');
            $t->timestamps();
            $t->unique(['establishment_key', 'year_number']);
        });
        Schema::connection($connection)->create('gestion_academic_year_settings', function (Blueprint $t): void {
            $t->string('academic_year_key')->primary();
            $t->string('regime_code');
            $t->timestamps();
        });
        Schema::connection($connection)->create('gestion_academic_periods', function (Blueprint $t): void {
            $t->string('academic_period_key')->primary();
            $t->string('academic_year_key');
            $t->integer('period_order');
            $t->string('name');
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->timestamps();
            $t->unique(['academic_year_key', 'period_order']);
        });
        Schema::connection($connection)->create('gestion_courses', function (Blueprint $t): void {
            $t->string('course_key')->primary();
            $t->string('academic_year_key');
            $t->string('name');
            $t->string('education_level_code')->nullable();
            $t->string('grade_code')->nullable();
            $t->string('section_code')->nullable();
            $t->string('shift_code')->nullable();
            $t->integer('capacity')->nullable();
            $t->string('status');
            $t->timestamps();
            $t->unique(['academic_year_key', 'name']);
        });
        Schema::connection($connection)->create('gestion_course_day_profiles', function (Blueprint $t): void {
            $t->string('course_key')->primary();
            $t->string('day_type')->nullable();
            $t->string('session_code')->nullable();
            $t->timestamps();
        });
        Schema::connection($connection)->create('gestion_enrollments', function (Blueprint $t): void {
            $t->string('course_key');
            $t->string('academic_year_key')->nullable();
            $t->string('student_key')->nullable();
            $t->string('status');
        });
        Schema::connection($connection)->create('gestion_subjects', function (Blueprint $t): void {
            $t->string('subject_key')->primary();
            $t->string('establishment_key');
            $t->string('name');
            $t->string('education_code')->nullable();
            $t->string('assessment_type');
            $t->string('color_hex')->nullable();
            $t->boolean('is_active');
            $t->timestamps();
        });
        Schema::connection($connection)->create('gestion_course_subjects', function (Blueprint $t): void {
            $t->string('course_subject_key')->primary();
            $t->string('course_key');
            $t->string('subject_key');
            $t->boolean('is_active');
            $t->timestamps();
            $t->unique(['course_key', 'subject_key']);
        });
        Schema::connection($connection)->create('gestion_course_subject_status_events', function (Blueprint $t): void {
            $t->bigIncrements('status_event_id');
            $t->string('status_event_key')->unique();
            $t->string('course_subject_key');
            $t->date('changed_on');
            $t->boolean('previous_is_active');
            $t->boolean('is_active');
            $t->timestamp('created_at');
        });
        Schema::connection($connection)->create('gestion_teaching_assignments', function (Blueprint $t): void {
            $t->string('teaching_assignment_key')->nullable();
            $t->string('course_key');
            $t->string('subject_key');
            $t->string('staff_key')->nullable();
            $t->string('role_label')->nullable();
            $t->date('effective_from')->nullable();
            $t->date('effective_until')->nullable();
            $t->timestamps();
        });
        Schema::connection($connection)->create('gestion_people', function (Blueprint $t): void {
            $t->string('person_key')->primary();
            $t->string('given_names');
            $t->string('paternal_surname')->nullable();
            $t->string('maternal_surname')->nullable();
        });
        Schema::connection($connection)->create('gestion_staff', function (Blueprint $t): void {
            $t->string('staff_key')->primary();
            $t->string('person_key');
            $t->string('employment_status');
        });
        Schema::connection($connection)->create('gestion_course_support_assignments', function (Blueprint $t): void {
            $t->string('course_support_assignment_key')->primary();
            $t->string('course_key');
            $t->string('staff_key');
            $t->string('role_code');
            $t->date('effective_from');
            $t->date('effective_until')->nullable();
            $t->timestamps();
        });
        Schema::connection($connection)->create('gestion_course_lead_assignments', function (Blueprint $t): void {
            $t->string('course_lead_assignment_key')->nullable()->unique();
            $t->string('course_key');
            $t->string('staff_key');
            $t->string('role_code');
            $t->date('effective_from');
            $t->date('effective_until')->nullable();
            $t->timestamps();
        });
        Schema::connection($connection)->create('gestion_audit_events', function (Blueprint $t): void {
            $t->string('audit_event_key')->primary();
            $t->string('actor_platform_user_uuid');
            $t->string('actor_staff_key')->nullable();
            $t->string('action');
            $t->string('target_type');
            $t->string('target_key')->nullable();
            $t->text('metadata_json')->nullable();
            $t->string('ip_address')->nullable();
            $t->timestamp('occurred_at');
        });
        $id = DB::table('school_databases')->insertGetId(['school_id' => $school->id, 'purpose' => 'gestion', 'connection_key' => $connection, 'database_name' => $file, 'status' => 'ready', 'schema_version' => '2026.10.22.2', 'created_at' => now(), 'updated_at' => now()]);
        SchoolDatabaseCredential::query()->create(['school_database_id' => $id, 'connection_configuration' => ['driver' => 'sqlite', 'host' => 'localhost', 'port' => 3306, 'username' => 'test', 'password' => 'test']]);
        $membership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $admin->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'school_admin', 'granted_at' => now()]);
        $module = DB::table('platform_modules')->where('module_key', 'academic-organization')->value('id');
        if (! $module) {
            $module = DB::table('platform_modules')->insertGetId(['module_key' => 'academic-organization', 'name' => 'Organización académica', 'category' => 'academic', 'description' => 'Prueba', 'current_version' => '0.1.0', 'status' => 'available', 'required_permissions' => '[]', 'configuration_schema' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('school_modules')->insert(['school_id' => $school->id, 'module_key' => 'academic-organization', 'platform_module_id' => $module, 'is_enabled' => true, 'status' => 'enabled', 'updated_at' => now()]);

        return $connection;
    }
}
