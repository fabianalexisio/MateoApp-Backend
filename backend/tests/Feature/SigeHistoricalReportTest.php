<?php

namespace Tests\Feature;

use App\Enrollment\SigeHistoricalReport;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SigeHistoricalReportTest extends TestCase
{
    private function fixture(string $rbd = '12345', string $retirement = '1900-01-01', bool $duplicate = false): string
    {
        $headers = ['Año', 'RBD', 'Cod Tipo Enseñanza', 'Cod Grado', 'Desc Grado', 'Letra Curso', 'Run', 'Dígito Ver.', 'Genero', 'Fecha Nacimiento', 'Fecha Incorporación Curso', 'Fecha Retiro', '%Asistenca', 'Promedio Final'];
        $values = ['2021', $rbd, '10', '4', 'Prekinder', 'A', '12345678', '5', 'F', '2016-01-02', '2021-03-01', $retirement, '90', '0'];
        $row = fn (array $cells): string => '<tr>'.implode('', array_map(fn ($v) => '<td>'.htmlspecialchars($v, ENT_QUOTES, 'UTF-8').'</td>', $cells)).'</tr>';

        return '<html><table>'.$row($headers).$row($values).($duplicate ? $row($values) : '').'</table></html>';
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
    }

    public function test_parses_sige_and_isolates_student_tokens_by_school(): void
    {
        $service = new SigeHistoricalReport;
        $a = $service->parse($this->fixture(), '12345', 'school-a');
        $b = $service->parse($this->fixture(), '12345', 'school-b');
        self::assertSame(2021, $a['year']);
        self::assertSame(1, $a['active']);
        self::assertNull($a['rows'][0]['withdrawn_on']);
        self::assertNull($a['rows'][0]['final_average']);
        self::assertNotSame($a['rows'][0]['student_token'], $b['rows'][0]['student_token']);
        self::assertSame(1, $service->parse($this->fixture(retirement: '2021-04-01'), '12345', 'school-a')['withdrawn']);
    }

    public function test_rejects_a_nomina_from_a_different_school(): void
    {
        $this->expectException(ValidationException::class);
        (new SigeHistoricalReport)->parse($this->fixture('54321'), '12345', 'school-a');
    }

    public function test_identical_duplicate_people_are_counted_once_and_returned_for_review(): void
    {
        $parsed = (new SigeHistoricalReport)->parse($this->fixture(duplicate: true), '12345', 'school-a');

        self::assertSame(1, $parsed['total']);
        self::assertSame(1, $parsed['active']);
        self::assertSame(1, $parsed['duplicate_students']);
        self::assertSame(0, $parsed['conflicting_students']);
        self::assertSame([2, 3], array_column($parsed['duplicate_rows'], 'row'));
        self::assertSame('Run', $parsed['duplicate_headers'][6]);
        self::assertSame('12345678', $parsed['duplicate_rows'][1]['cells'][6]);
    }

    public function test_conflicting_duplicate_people_are_excluded_until_reviewed(): void
    {
        $fixture = $this->fixture(duplicate: true);
        $position = strrpos($fixture, '<td>Prekinder</td>');
        $fixture = substr_replace($fixture, '<td>Kinder</td>', $position, strlen('<td>Prekinder</td>'));
        $parsed = (new SigeHistoricalReport)->parse($fixture, '12345', 'school-a');

        self::assertSame(0, $parsed['total']);
        self::assertSame(1, $parsed['duplicate_students']);
        self::assertSame(1, $parsed['conflicting_students']);
        self::assertSame([2, 3], array_column($parsed['duplicate_rows'], 'row'));
    }

    public function test_import_is_transactional_and_duplicate_file_is_rejected(): void
    {
        config(['database.connections.history_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $schema = Schema::connection('history_test');
        $schema->create('gestion_installations', fn (Blueprint $t) => $t->integer('installation_id')->primary());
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
        $db = DB::connection('history_test');
        $db->table('gestion_installations')->insert(['installation_id' => 1]);
        $service = new SigeHistoricalReport;
        $parsed = $service->parse($this->fixture(), '12345', 'school-a');
        $service->save($db, $parsed, 'actor', null);
        self::assertSame(1, $service->summaries($db)[0]['active']);
        self::assertSame(['type' => '10', 'name' => 'Prekinder A', 'total' => 1, 'active' => 1], $service->summaries($db)[0]['course_breakdown'][0]);
        try {
            $service->save($db, $parsed, 'actor', null);
            self::fail('Duplicate import accepted');
        } catch (ValidationException) {
            self::assertSame(1, $db->table('gestion_historical_enrollment_reports')->count());
            self::assertSame(1, $db->table('gestion_historical_enrollment_rows')->count());
            self::assertSame(1, $db->table('gestion_audit_events')->count());
        }

        $schema->drop('gestion_audit_events');
        $second = $service->parse($this->fixture(retirement: '2021-04-01'), '12345', 'school-a');
        try {
            $service->save($db, $second, 'actor', null);
            self::fail('Import succeeded without audit');
        } catch (QueryException) {
            self::assertSame(1, $db->table('gestion_historical_enrollment_reports')->count());
            self::assertSame(1, $db->table('gestion_historical_enrollment_rows')->count());
        }

        $reportKey = $db->table('gestion_historical_enrollment_reports')->value('report_key');
        $row = $parsed['rows'][0];
        $db->table('gestion_historical_enrollment_rows')->insert([
            ['report_key' => $reportKey, ...array_replace($row, ['source_row_number' => 3, 'student_token' => random_bytes(32), 'education_type_code' => '110'])],
            ['report_key' => $reportKey, ...array_replace($row, ['source_row_number' => 4, 'student_token' => random_bytes(32), 'education_type_code' => '10', 'withdrawn_on' => '2021-04-01'])],
        ]);
        $summary = $service->summaries($db)[0];
        self::assertSame(3, $summary['total']);
        self::assertSame(2, $summary['active']);
        self::assertSame(1, $summary['active_preschool']);
        self::assertSame(1, $summary['active_basic']);
        self::assertSame(1, $summary['withdrawn']);
        self::assertSame(1, $summary['course_breakdown'][0]['active']);
        self::assertSame(2, $summary['course_breakdown'][0]['total']);
    }

    public function test_import_and_version_order_on_isolated_mariadb(): void
    {
        $socket = getenv('SIGE_TEST_MYSQL_SOCKET');
        if (! is_string($socket) || $socket === '') {
            $this->markTestSkipped('Requires an isolated MariaDB test database.');
        }
        config(['database.connections.sige_mariadb_test' => ['driver' => 'mysql', 'unix_socket' => $socket, 'database' => 'mateo_sige_synthetic_test', 'username' => 'root', 'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true]]);
        $schema = Schema::connection('sige_mariadb_test');
        $schema->create('gestion_installations', fn (Blueprint $t) => $t->integer('installation_id')->primary());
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
        $db = DB::connection('sige_mariadb_test');
        $db->table('gestion_installations')->insert(['installation_id' => 1]);
        $service = new SigeHistoricalReport;
        Carbon::setTestNow('2026-12-06 12:00:00');
        try {
            $service->save($db, $service->parse($this->fixture(), '12345', 'school-a'), 'actor', null);
            $service->save($db, $service->parse($this->fixture(retirement: '2021-04-01'), '12345', 'school-a'), 'actor', null);
            $previous = str_replace(['<td>2021</td>', '2021-03-01'], ['<td>2020</td>', '2020-03-01'], $this->fixture());
            $service->save($db, $service->parse($previous, '12345', 'school-a'), 'actor', null);
            self::assertSame(3, $db->table('gestion_historical_enrollment_reports')->count());
            self::assertSame(1, $service->summaries($db)[0]['withdrawn']);
            self::assertSame(0.0, $service->summaries($db)[0]['continuity_percent']);
            self::assertSame(1, $service->summaries($db)[0]['continuity_base']);
            self::assertSame(0, $service->summaries($db)[0]['course_breakdown'][0]['active']);
            self::assertSame(3, $db->table('gestion_audit_events')->count());
        } finally {
            Carbon::setTestNow();
            DB::purge('sige_mariadb_test');
        }
    }
}
