<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\SchoolDatabaseCredential;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\CatalogTestCase;

class SigeHistoricalApiTest extends CatalogTestCase
{
    private function roster(string $rbd, string $retired = '1900-01-01'): string
    {
        $headers = ['Año', 'RBD', 'Cod Tipo Enseñanza', 'Cod Grado', 'Desc Grado', 'Letra Curso', 'Run', 'Dígito Ver.', 'Genero', 'Fecha Nacimiento', 'Fecha Incorporación Curso', 'Fecha Retiro', '%Asistenca', 'Promedio Final'];
        $values = ['2021', $rbd, '10', '4', 'Prekinder', 'A', '12345678', '5', 'F', '2016-01-02', '2021-03-01', $retired, '90', '0'];
        $row = fn (array $cells): string => '<tr>'.implode('', array_map(fn ($v) => '<td>'.htmlspecialchars($v, ENT_QUOTES, 'UTF-8').'</td>', $cells)).'</tr>';

        return '<html><table>'.$row($headers).$row($values).'</table></html>';
    }

    private function schoolDatabase(School $school, string $name): string
    {
        $path = storage_path('framework/testing/'.$name.'.sqlite');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        touch($path);
        config(['database.connections.'.$name => ['driver' => 'sqlite', 'database' => $path, 'prefix' => '']]);
        $schema = Schema::connection($name);
        $schema->create('gestion_installations', fn (Blueprint $t) => [$t->integer('installation_id')->primary(), $t->string('school_uuid')]);
        $schema->create('gestion_historical_enrollment_reports', function (Blueprint $t) {
            $t->string('report_key')->primary();
            $t->integer('school_year');
            $t->string('source_system');
            $t->binary('source_sha256');
            $t->string('identity_key_version');
            $t->integer('record_count');
            $t->string('imported_by_platform_user_uuid');
            $t->timestamp('imported_at');
        });
        $schema->create('gestion_historical_enrollment_rows', function (Blueprint $t) {
            $t->string('report_key');
            $t->integer('source_row_number');
            $t->binary('student_token');
            $t->string('education_type_code');
            $t->string('grade_code');
            $t->string('grade_label');
            $t->string('course_letter');
            $t->string('gender_code')->nullable();
            $t->integer('birth_year')->nullable();
            $t->date('joined_on')->nullable();
            $t->date('withdrawn_on')->nullable();
            $t->decimal('attendance_percent')->nullable();
            $t->decimal('final_average')->nullable();
        });
        $schema->create('gestion_audit_events', function (Blueprint $t) {
            $t->string('audit_event_key');
            $t->string('actor_platform_user_uuid');
            $t->string('actor_staff_key')->nullable();
            $t->string('action');
            $t->string('target_type');
            $t->string('target_key');
            $t->text('metadata_json');
            $t->string('ip_address')->nullable();
            $t->timestamp('occurred_at');
        });
        DB::connection($name)->table('gestion_installations')->insert(['installation_id' => 1, 'school_uuid' => $school->uuid]);
        $id = DB::table('school_databases')->insertGetId(['school_id' => $school->id, 'purpose' => 'gestion', 'connection_key' => $name, 'database_name' => $path, 'status' => 'ready', 'created_at' => now(), 'updated_at' => now()]);
        SchoolDatabaseCredential::create(['school_database_id' => $id, 'connection_configuration' => ['driver' => 'sqlite', 'host' => 'localhost', 'port' => 3306, 'username' => 'test', 'password' => 'test']]);

        return $path;
    }

    public function test_preview_import_versions_and_school_isolation(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        Carbon::setTestNow('2026-12-06 12:00:00');
        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32)), 'school-databases.allowed_drivers' => ['sqlite'], 'school-databases.allowed_hosts' => ['localhost']]);
        $schoolA = School::factory()->create(['status' => 'active', 'rbd' => '12345']);
        $schoolB = School::factory()->create(['status' => 'active', 'rbd' => '54321']);
        $admin = User::factory()->create()->refresh();
        $other = User::factory()->create()->refresh();
        $module = DB::table('platform_modules')->insertGetId(['module_key' => 'enrollment', 'name' => 'Matrícula', 'category' => 'academic', 'description' => 'Prueba', 'current_version' => '1', 'status' => 'available', 'required_permissions' => '[]', 'configuration_schema' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$schoolA, $schoolB] as $school) {
            $membership = DB::table('school_memberships')->insertGetId(['school_id' => $school->id, 'user_id' => $admin->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('school_membership_roles')->insert(['membership_id' => $membership, 'role_key' => 'school_admin', 'granted_at' => now()]);
            DB::table('school_modules')->insert(['school_id' => $school->id, 'module_key' => 'enrollment', 'platform_module_id' => $module, 'is_enabled' => true, 'status' => 'enabled', 'updated_at' => now()]);
        }
        $nameA = 'history_api_a_'.bin2hex(random_bytes(4));
        $nameB = 'history_api_b_'.bin2hex(random_bytes(4));
        $paths = [];
        try {
            $paths[] = $this->schoolDatabase($schoolA, $nameA);
            $paths[] = $this->schoolDatabase($schoolB, $nameB);
            $a = "/api/v1/catalog/schools/{$schoolA->uuid}/enrollment/historical-reports";
            $b = "/api/v1/catalog/schools/{$schoolB->uuid}/enrollment/historical-reports";
            $content = $this->roster('12345');
            $upload = fn (string $bytes) => UploadedFile::fake()->createWithContent('nomina.xls', $bytes);
            $this->actingAs($other)->getJson($a)->assertForbidden();
            $this->actingAs($admin)->post($b.'/preview', ['file' => $upload($content)], ['Accept' => 'application/json'])->assertUnprocessable();
            $preview = $this->post($a.'/preview', ['file' => $upload($content)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.active', 1)->assertJsonPath('data.existing_year', false)->assertJsonMissingPath('data.rows')->json('data');
            $this->post($a, ['file' => $upload($content), 'sha256' => str_repeat('a', 64)], ['Accept' => 'application/json'])->assertUnprocessable();
            $this->post($a, ['file' => $upload($content), 'sha256' => $preview['sha256']], ['Accept' => 'application/json'])->assertCreated();
            $this->getJson($a)->assertOk()->assertJsonPath('data.reports.0.active', 1)->assertJsonPath('data.reports.0.active_preschool', 1)->assertJsonPath('data.reports.0.active_basic', 0)->assertJsonPath('data.reports.0.course_breakdown.0.name', 'Prekinder A')->assertJsonPath('data.reports.0.continuity_percent', null);
            $this->getJson($b)->assertOk()->assertJsonCount(0, 'data.reports');
            $previous = str_replace(['<td>2021</td>', '2021-03-01'], ['<td>2020</td>', '2020-03-01'], $content);
            $previousPreview = $this->post($a.'/preview', ['file' => $upload($previous)], ['Accept' => 'application/json'])->assertOk()->json('data');
            $this->post($a, ['file' => $upload($previous), 'sha256' => $previousPreview['sha256']], ['Accept' => 'application/json'])->assertCreated();
            $this->getJson($a)->assertOk()->assertJsonCount(2, 'data.reports')->assertJsonPath('data.reports.0.annual_retention_percent', 100)->assertJsonPath('data.reports.0.continuity_base', 1)->assertJsonPath('data.reports.0.continuity_retained', 1)->assertJsonPath('data.reports.0.continuity_percent', 100)->assertJsonPath('data.reports.1.continuity_percent', null)->assertJsonMissingPath('data.reports.0.student_token');
            $db = DB::connection($nameA);
            $previousKey = $db->table('gestion_historical_enrollment_reports')->where('school_year', 2020)->value('report_key');
            $currentKey = $db->table('gestion_historical_enrollment_reports')->where('school_year', 2021)->value('report_key');
            $previousRow = (array) $db->table('gestion_historical_enrollment_rows')->where('report_key', $previousKey)->first();
            $currentRow = (array) $db->table('gestion_historical_enrollment_rows')->where('report_key', $currentKey)->first();
            $db->table('gestion_historical_enrollment_rows')->insert(array_replace($previousRow, ['source_row_number' => 3, 'student_token' => random_bytes(32)]));
            $db->table('gestion_historical_enrollment_rows')->insert(array_replace($currentRow, ['source_row_number' => 3, 'student_token' => random_bytes(32)]));
            $this->getJson($a)->assertOk()->assertJsonPath('data.reports.0.active', 2)->assertJsonPath('data.reports.0.continuity_base', 2)->assertJsonPath('data.reports.0.continuity_retained', 1)->assertJsonPath('data.reports.0.continuity_percent', 50);
            $this->post($a.'/preview', ['file' => $upload($content)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.already_imported', true);
            $this->post($a, ['file' => $upload($content), 'sha256' => $preview['sha256']], ['Accept' => 'application/json'])->assertUnprocessable();
            $new = $this->roster('12345', '2021-04-01');
            $next = $this->post($a.'/preview', ['file' => $upload($new)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.existing_year', true)->json('data');
            $this->post($a, ['file' => $upload($new), 'sha256' => $next['sha256']], ['Accept' => 'application/json'])->assertCreated();
            $this->getJson($a)->assertOk()->assertJsonCount(2, 'data.reports')->assertJsonPath('data.reports.0.withdrawn', 1)->assertJsonPath('data.reports.0.active', 0)->assertJsonPath('data.reports.0.active_preschool', 0)->assertJsonPath('data.reports.0.active_basic', 0)->assertJsonPath('data.reports.0.course_breakdown.0.active', 0)->assertJsonPath('data.reports.0.annual_retention_percent', 0)->assertJsonPath('data.reports.0.continuity_percent', 0);
            $future = str_replace(['<td>2021</td>', '2021-03-01'], ['<td>2022</td>', '2022-03-01'], $content);
            $futurePreview = $this->post($a.'/preview', ['file' => $upload($future)], ['Accept' => 'application/json'])->assertOk()->json('data');
            $this->post($a, ['file' => $upload($future), 'sha256' => $futurePreview['sha256']], ['Accept' => 'application/json'])->assertCreated();
            $this->getJson($a)->assertOk()->assertJsonPath('data.reports.0.continuity_base', 0)->assertJsonPath('data.reports.0.continuity_percent', null);
            self::assertSame(4, DB::connection($nameA)->table('gestion_historical_enrollment_reports')->count());
            DB::connection($nameA)->table('gestion_historical_enrollment_reports')->where('school_year', 2020)->update(['identity_key_version' => 'other-version']);
            $this->getJson($a)->assertOk()->assertJsonPath('data.reports.1.continuity_percent', null);
            self::assertSame(0, DB::connection($nameB)->table('gestion_historical_enrollment_reports')->count());
        } finally {
            Carbon::setTestNow();
            foreach ([$schoolA, $schoolB] as $school) {
                DB::purge('school_'.$school->id.'_gestion');
            }
            foreach ([$nameA, $nameB] as $name) {
                DB::purge($name);
            }
            foreach ($paths as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
}
