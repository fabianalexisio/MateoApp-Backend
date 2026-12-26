<?php

namespace App;

use App\Models\School;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

final class SchoolDatabaseVerifier
{
    private const BASELINE_VERSION = '2026.10.22.2';

    /** @var array<string, list<string>> */
    private const EXPECTED_TABLES = [
        'gestion' => [
            'gestion_schema_versions', 'gestion_installations', 'gestion_establishments', 'gestion_academic_years',
            'gestion_people', 'gestion_staff', 'gestion_students', 'gestion_guardians', 'gestion_student_guardians',
            'gestion_courses', 'gestion_subjects', 'gestion_enrollments', 'gestion_teaching_assignments',
            'gestion_timeclock_devices', 'gestion_timeclock_events', 'gestion_messages', 'gestion_message_recipients',
            'gestion_lcd_outbox_events', 'gestion_audit_events', 'gestion_ede_code_sets', 'gestion_ede_code_values',
            'gestion_person_identifiers', 'gestion_person_addresses', 'gestion_person_contact_points',
            'gestion_person_relationships', 'gestion_enrollment_status_events', 'gestion_establishment_locations',
            'gestion_course_education_paths', 'gestion_course_lead_assignments', 'gestion_person_education_records',
            'gestion_enrollment_status_evidences', 'gestion_student_health_records', 'gestion_sensitive_access_events',
            'gestion_dual_companies', 'gestion_dual_company_locations', 'gestion_dual_company_contact_points',
            'gestion_dual_tutors', 'gestion_dual_student_placements',
        ],
        'lcd' => [
            'lcd_schema_versions', 'lcd_installations', 'lcd_operation_modes', 'lcd_establishments', 'lcd_academic_years',
            'lcd_people', 'lcd_students', 'lcd_guardians', 'lcd_student_guardians', 'lcd_staff', 'lcd_courses',
            'lcd_subjects', 'lcd_enrollments', 'lcd_teaching_assignments', 'lcd_record_versions',
            'lcd_class_session_versions', 'lcd_daily_attendance_versions', 'lcd_class_attendance_versions',
            'lcd_assessment_versions', 'lcd_grade_versions', 'lcd_annotation_versions', 'lcd_support_record_versions',
            'lcd_signatures', 'lcd_audit_events', 'lcd_inbox_events', 'lcd_outbox_events', 'lcd_export_runs',
            'lcd_ede_code_sets', 'lcd_ede_code_values', 'lcd_person_identifiers', 'lcd_person_addresses',
            'lcd_person_contact_points', 'lcd_person_relationships', 'lcd_establishment_locations',
            'lcd_course_education_paths', 'lcd_course_lead_assignments', 'lcd_enrollment_status_versions',
            'lcd_person_education_records', 'lcd_enrollment_status_evidence_versions', 'lcd_student_health_record_versions',
            'lcd_dual_companies', 'lcd_dual_company_locations', 'lcd_dual_company_contact_points', 'lcd_dual_tutors',
            'lcd_dual_student_placement_versions',
        ],
    ];

    public function __construct(private SchoolDatabaseResolver $resolver) {}

    public function verify(School $school, string $purpose): string
    {
        $connectionName = $this->resolver->connectionName($school, $purpose, allowPending: true);

        try {
            $schoolDatabase = DB::table('school_databases')
                ->where('school_id', $school->id)
                ->where('purpose', $purpose)
                ->first(['database_name']);

            if ($schoolDatabase === null) {
                throw new RuntimeException('El colegio no tiene una BD configurada para este propósito.');
            }

            $connection = DB::connection($connectionName);

            if (! hash_equals($schoolDatabase->database_name, (string) $connection->getDatabaseName())) {
                throw new RuntimeException('La conexión abierta no corresponde a la BD configurada.');
            }

            $schema = Schema::connection($connectionName);
            $missingTables = array_values(array_filter(
                self::EXPECTED_TABLES[$purpose] ?? [],
                fn (string $table): bool => ! $schema->hasTable($table),
            ));

            if ($missingTables !== []) {
                throw new RuntimeException('La BD escolar no tiene el esquema esperado.');
            }

            $versionTable = "{$purpose}_schema_versions";
            $hasBaseline = $connection->table($versionTable)
                ->where('version_code', self::BASELINE_VERSION)
                ->exists();

            if (! $hasBaseline) {
                throw new RuntimeException('La BD escolar no registra la versión base esperada.');
            }

            return self::BASELINE_VERSION;
        } finally {
            $this->resolver->disconnect($connectionName);
        }
    }

    /** @return list<string> */
    public static function expectedTablesFor(string $purpose): array
    {
        return self::EXPECTED_TABLES[$purpose] ?? [];
    }
}
