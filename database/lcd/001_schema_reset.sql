-- MateoApp LCD — reinicio destructivo y esquema completo.
-- IMPORTAR SOLO EN LA BD LCD vacía del colegio correcto.
-- Elimina todas las tablas lcd_* listadas abajo y las recrea sin datos.
-- No elimina la BD, el usuario MySQL, el Catálogo ni tablas sin prefijo lcd_.
-- NO usar cuando existan datos que deban conservarse: exportar y probar un
-- respaldo restaurable antes. Requiere MariaDB 10.5+ o MySQL 8.0+.

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS lcd_dual_student_placement_versions;
DROP TABLE IF EXISTS lcd_schema_versions;
DROP TABLE IF EXISTS lcd_dual_tutors;
DROP TABLE IF EXISTS lcd_dual_company_contact_points;
DROP TABLE IF EXISTS lcd_dual_company_locations;
DROP TABLE IF EXISTS lcd_dual_companies;
DROP TABLE IF EXISTS lcd_student_health_record_versions;
DROP TABLE IF EXISTS lcd_enrollment_status_evidence_versions;
DROP TABLE IF EXISTS lcd_person_education_records;
DROP TABLE IF EXISTS lcd_enrollment_status_versions;
DROP TABLE IF EXISTS lcd_course_lead_assignments;
DROP TABLE IF EXISTS lcd_course_education_paths;
DROP TABLE IF EXISTS lcd_establishment_locations;
DROP TABLE IF EXISTS lcd_person_relationships;
DROP TABLE IF EXISTS lcd_person_contact_points;
DROP TABLE IF EXISTS lcd_person_addresses;
DROP TABLE IF EXISTS lcd_person_identifiers;
DROP TABLE IF EXISTS lcd_ede_code_values;
DROP TABLE IF EXISTS lcd_ede_code_sets;
DROP TABLE IF EXISTS lcd_export_runs;
DROP TABLE IF EXISTS lcd_outbox_events;
DROP TABLE IF EXISTS lcd_inbox_events;
DROP TABLE IF EXISTS lcd_audit_events;
DROP TABLE IF EXISTS lcd_signatures;
DROP TABLE IF EXISTS lcd_support_record_versions;
DROP TABLE IF EXISTS lcd_annotation_versions;
DROP TABLE IF EXISTS lcd_grade_versions;
DROP TABLE IF EXISTS lcd_assessment_versions;
DROP TABLE IF EXISTS lcd_class_attendance_versions;
DROP TABLE IF EXISTS lcd_daily_attendance_versions;
DROP TABLE IF EXISTS lcd_class_session_versions;
DROP TABLE IF EXISTS lcd_record_versions;
DROP TABLE IF EXISTS lcd_teaching_assignments;
DROP TABLE IF EXISTS lcd_subjects;
DROP TABLE IF EXISTS lcd_enrollments;
DROP TABLE IF EXISTS lcd_student_guardians;
DROP TABLE IF EXISTS lcd_guardians;
DROP TABLE IF EXISTS lcd_students;
DROP TABLE IF EXISTS lcd_staff;
DROP TABLE IF EXISTS lcd_courses;
DROP TABLE IF EXISTS lcd_people;
DROP TABLE IF EXISTS lcd_academic_years;
DROP TABLE IF EXISTS lcd_establishments;
DROP TABLE IF EXISTS lcd_operation_modes;
DROP TABLE IF EXISTS lcd_installations;

SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE lcd_schema_versions (
  version_code VARCHAR(80) NOT NULL,
  applied_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  applied_via VARCHAR(80) NOT NULL,
  notes VARCHAR(500) NULL,
  PRIMARY KEY (version_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO lcd_schema_versions (version_code, applied_via, notes)
VALUES ('2026.10.22.2', 'schema_reset', 'Baseline LCD EDE/LCD');


-- MateoApp LCD v1 — base vacía por colegio, en modalidad de preparación.
-- Ejecutar únicamente en una BD LCD NUEVA, ya creada y seleccionada.
-- No crea bases, usuarios, datos de ejemplo ni una adopción oficial del LCD.
-- Requiere MySQL 8.0+ o MariaDB 10.5+ con InnoDB y utf8mb4.
--
-- Las claves CHAR(26) son ULID. `school_uuid` debe coincidir con schools.uuid
-- del Catálogo, sin usar llaves foráneas entre bases de datos.

CREATE TABLE lcd_installations (
  installation_id TINYINT UNSIGNED NOT NULL,
  school_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  schema_version VARCHAR(40) NOT NULL,
  timezone VARCHAR(64) NOT NULL DEFAULT 'America/Santiago',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (installation_id),
  UNIQUE KEY lcd_installations_school_uuid_unique (school_uuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_operation_modes (
  operation_mode_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  mode VARCHAR(30) NOT NULL DEFAULT 'preparation',
  official_since DATETIME(6) NULL,
  changed_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  changed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  reason VARCHAR(500) NULL,
  PRIMARY KEY (operation_mode_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_establishments (
  establishment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  rbd VARCHAR(20) NULL,
  official_name VARCHAR(255) NOT NULL,
  commune_code VARCHAR(30) NULL,
  region_code VARCHAR(30) NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (establishment_key),
  UNIQUE KEY lcd_establishments_source_unique (source_key),
  UNIQUE KEY lcd_establishments_rbd_unique (rbd)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_academic_years (
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  establishment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  year_number SMALLINT UNSIGNED NOT NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NOT NULL,
  status VARCHAR(30) NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  PRIMARY KEY (academic_year_key),
  UNIQUE KEY lcd_years_source_unique (source_key),
  UNIQUE KEY lcd_years_establishment_number_unique (establishment_key, year_number),
  CONSTRAINT lcd_years_establishment_foreign
    FOREIGN KEY (establishment_key) REFERENCES lcd_establishments (establishment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_people (
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  document_type VARCHAR(20) NULL,
  document_number VARCHAR(30) NULL,
  given_names VARCHAR(160) NOT NULL,
  paternal_surname VARCHAR(100) NULL,
  maternal_surname VARCHAR(100) NULL,
  birth_date DATE NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (person_key),
  UNIQUE KEY lcd_people_source_unique (source_key),
  KEY lcd_people_document_index (document_type, document_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_students (
  student_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  status VARCHAR(30) NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  PRIMARY KEY (student_key),
  UNIQUE KEY lcd_students_person_unique (person_key),
  UNIQUE KEY lcd_students_source_unique (source_key),
  CONSTRAINT lcd_students_person_foreign
    FOREIGN KEY (person_key) REFERENCES lcd_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_guardians (
  guardian_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  PRIMARY KEY (guardian_key),
  UNIQUE KEY lcd_guardians_person_unique (person_key),
  UNIQUE KEY lcd_guardians_source_unique (source_key),
  CONSTRAINT lcd_guardians_person_foreign
    FOREIGN KEY (person_key) REFERENCES lcd_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_student_guardians (
  student_guardian_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  student_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  guardian_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  relationship_label VARCHAR(80) NULL,
  is_primary_contact TINYINT(1) NOT NULL DEFAULT 0,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  PRIMARY KEY (student_guardian_key),
  UNIQUE KEY lcd_student_guardians_source_unique (source_key),
  UNIQUE KEY lcd_student_guardian_period_unique (student_key, guardian_key, effective_from),
  CONSTRAINT lcd_student_guardians_student_foreign
    FOREIGN KEY (student_key) REFERENCES lcd_students (student_key),
  CONSTRAINT lcd_student_guardians_guardian_foreign
    FOREIGN KEY (guardian_key) REFERENCES lcd_guardians (guardian_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_staff (
  staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  employment_status VARCHAR(30) NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  PRIMARY KEY (staff_key),
  UNIQUE KEY lcd_staff_person_unique (person_key),
  UNIQUE KEY lcd_staff_source_unique (source_key),
  UNIQUE KEY lcd_staff_platform_user_unique (platform_user_uuid),
  CONSTRAINT lcd_staff_person_foreign
    FOREIGN KEY (person_key) REFERENCES lcd_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_courses (
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  name VARCHAR(120) NOT NULL,
  education_level_code VARCHAR(30) NULL,
  grade_code VARCHAR(30) NULL,
  section_code VARCHAR(20) NULL,
  shift_code VARCHAR(30) NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  PRIMARY KEY (course_key),
  UNIQUE KEY lcd_courses_source_unique (source_key),
  KEY lcd_courses_year_name_index (academic_year_key, name),
  CONSTRAINT lcd_courses_year_foreign
    FOREIGN KEY (academic_year_key) REFERENCES lcd_academic_years (academic_year_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_subjects (
  subject_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  establishment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  name VARCHAR(160) NOT NULL,
  education_code VARCHAR(40) NULL,
  assessment_type VARCHAR(30) NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  PRIMARY KEY (subject_key),
  UNIQUE KEY lcd_subjects_source_unique (source_key),
  KEY lcd_subjects_establishment_name_index (establishment_key, name),
  CONSTRAINT lcd_subjects_establishment_foreign
    FOREIGN KEY (establishment_key) REFERENCES lcd_establishments (establishment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_enrollments (
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  student_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_number VARCHAR(50) NULL,
  started_on DATE NOT NULL,
  ended_on DATE NULL,
  status VARCHAR(30) NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  PRIMARY KEY (enrollment_key),
  UNIQUE KEY lcd_enrollments_source_unique (source_key),
  KEY lcd_enrollments_course_status_index (course_key, status),
  CONSTRAINT lcd_enrollments_year_foreign
    FOREIGN KEY (academic_year_key) REFERENCES lcd_academic_years (academic_year_key),
  CONSTRAINT lcd_enrollments_course_foreign
    FOREIGN KEY (course_key) REFERENCES lcd_courses (course_key),
  CONSTRAINT lcd_enrollments_student_foreign
    FOREIGN KEY (student_key) REFERENCES lcd_students (student_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_teaching_assignments (
  teaching_assignment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  subject_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  role_label VARCHAR(60) NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  PRIMARY KEY (teaching_assignment_key),
  UNIQUE KEY lcd_teaching_assignments_source_unique (source_key),
  KEY lcd_teaching_assignments_course_index (course_key),
  KEY lcd_teaching_assignments_staff_index (staff_key),
  CONSTRAINT lcd_teaching_assignments_course_foreign
    FOREIGN KEY (course_key) REFERENCES lcd_courses (course_key),
  CONSTRAINT lcd_teaching_assignments_subject_foreign
    FOREIGN KEY (subject_key) REFERENCES lcd_subjects (subject_key),
  CONSTRAINT lcd_teaching_assignments_staff_foreign
    FOREIGN KEY (staff_key) REFERENCES lcd_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Esta tabla es el historial común e inmutable de hechos LCD. Una corrección
-- agrega una fila con una revisión mayor y enlaza la versión anterior.
CREATE TABLE lcd_record_versions (
  record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  record_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  record_type VARCHAR(80) NOT NULL,
  revision_number BIGINT UNSIGNED NOT NULL,
  supersedes_record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  lifecycle_status VARCHAR(30) NOT NULL DEFAULT 'draft',
  change_reason VARCHAR(500) NULL,
  canonical_payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  recorded_by_staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  recorded_at DATETIME(6) NOT NULL,
  PRIMARY KEY (record_version_key),
  UNIQUE KEY lcd_record_version_revision_unique (record_key, revision_number),
  KEY lcd_record_versions_type_time_index (record_type, recorded_at),
  KEY lcd_record_versions_staff_time_index (recorded_by_staff_key, recorded_at),
  CONSTRAINT lcd_record_versions_previous_foreign
    FOREIGN KEY (supersedes_record_version_key) REFERENCES lcd_record_versions (record_version_key),
  CONSTRAINT lcd_record_versions_staff_foreign
    FOREIGN KEY (recorded_by_staff_key) REFERENCES lcd_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_class_session_versions (
  record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  teaching_assignment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  class_date DATE NOT NULL,
  starts_at TIME NULL,
  ends_at TIME NULL,
  lesson_content TEXT NULL,
  learning_objectives TEXT NULL,
  PRIMARY KEY (record_version_key),
  KEY lcd_class_sessions_assignment_date_index (teaching_assignment_key, class_date),
  CONSTRAINT lcd_class_sessions_version_foreign
    FOREIGN KEY (record_version_key) REFERENCES lcd_record_versions (record_version_key),
  CONSTRAINT lcd_class_sessions_assignment_foreign
    FOREIGN KEY (teaching_assignment_key) REFERENCES lcd_teaching_assignments (teaching_assignment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_daily_attendance_versions (
  record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  attendance_date DATE NOT NULL,
  attendance_status VARCHAR(30) NOT NULL,
  observation VARCHAR(500) NULL,
  PRIMARY KEY (record_version_key),
  KEY lcd_daily_attendance_enrollment_date_index (enrollment_key, attendance_date),
  CONSTRAINT lcd_daily_attendance_version_foreign
    FOREIGN KEY (record_version_key) REFERENCES lcd_record_versions (record_version_key),
  CONSTRAINT lcd_daily_attendance_enrollment_foreign
    FOREIGN KEY (enrollment_key) REFERENCES lcd_enrollments (enrollment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_class_attendance_versions (
  record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  class_session_record_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  attendance_status VARCHAR(30) NOT NULL,
  observation VARCHAR(500) NULL,
  PRIMARY KEY (record_version_key),
  KEY lcd_class_attendance_session_index (class_session_record_key),
  KEY lcd_class_attendance_enrollment_index (enrollment_key),
  CONSTRAINT lcd_class_attendance_version_foreign
    FOREIGN KEY (record_version_key) REFERENCES lcd_record_versions (record_version_key),
  CONSTRAINT lcd_class_attendance_enrollment_foreign
    FOREIGN KEY (enrollment_key) REFERENCES lcd_enrollments (enrollment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_assessment_versions (
  record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  teaching_assignment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  title VARCHAR(200) NOT NULL,
  assessment_date DATE NOT NULL,
  period_code VARCHAR(30) NULL,
  description TEXT NULL,
  PRIMARY KEY (record_version_key),
  KEY lcd_assessments_assignment_date_index (teaching_assignment_key, assessment_date),
  CONSTRAINT lcd_assessments_version_foreign
    FOREIGN KEY (record_version_key) REFERENCES lcd_record_versions (record_version_key),
  CONSTRAINT lcd_assessments_assignment_foreign
    FOREIGN KEY (teaching_assignment_key) REFERENCES lcd_teaching_assignments (teaching_assignment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_grade_versions (
  record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  assessment_record_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  numeric_value DECIMAL(5,2) NULL,
  concept_value VARCHAR(60) NULL,
  PRIMARY KEY (record_version_key),
  KEY lcd_grades_assessment_index (assessment_record_key),
  KEY lcd_grades_enrollment_index (enrollment_key),
  CONSTRAINT lcd_grades_version_foreign
    FOREIGN KEY (record_version_key) REFERENCES lcd_record_versions (record_version_key),
  CONSTRAINT lcd_grades_enrollment_foreign
    FOREIGN KEY (enrollment_key) REFERENCES lcd_enrollments (enrollment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_annotation_versions (
  record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  subject_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  category VARCHAR(30) NOT NULL,
  content TEXT NOT NULL,
  effective_at DATETIME(6) NOT NULL,
  PRIMARY KEY (record_version_key),
  KEY lcd_annotations_enrollment_time_index (enrollment_key, effective_at),
  CONSTRAINT lcd_annotations_version_foreign
    FOREIGN KEY (record_version_key) REFERENCES lcd_record_versions (record_version_key),
  CONSTRAINT lcd_annotations_enrollment_foreign
    FOREIGN KEY (enrollment_key) REFERENCES lcd_enrollments (enrollment_key),
  CONSTRAINT lcd_annotations_subject_foreign
    FOREIGN KEY (subject_key) REFERENCES lcd_subjects (subject_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_support_record_versions (
  record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  class_session_record_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  professional_staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  support_date DATE NOT NULL,
  support_type VARCHAR(80) NOT NULL,
  activity_summary TEXT NOT NULL,
  PRIMARY KEY (record_version_key),
  KEY lcd_support_records_enrollment_date_index (enrollment_key, support_date),
  CONSTRAINT lcd_support_records_version_foreign
    FOREIGN KEY (record_version_key) REFERENCES lcd_record_versions (record_version_key),
  CONSTRAINT lcd_support_records_enrollment_foreign
    FOREIGN KEY (enrollment_key) REFERENCES lcd_enrollments (enrollment_key),
  CONSTRAINT lcd_support_records_staff_foreign
    FOREIGN KEY (professional_staff_key) REFERENCES lcd_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_signatures (
  signature_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  signed_by_staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  verifier_name VARCHAR(100) NOT NULL,
  verification_reference VARCHAR(191) NULL,
  verification_status VARCHAR(30) NOT NULL,
  verified_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (signature_key),
  UNIQUE KEY lcd_signatures_version_staff_unique (record_version_key, signed_by_staff_key),
  KEY lcd_signatures_staff_time_index (signed_by_staff_key, verified_at),
  CONSTRAINT lcd_signatures_version_foreign
    FOREIGN KEY (record_version_key) REFERENCES lcd_record_versions (record_version_key),
  CONSTRAINT lcd_signatures_staff_foreign
    FOREIGN KEY (signed_by_staff_key) REFERENCES lcd_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_audit_events (
  audit_event_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  actor_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  actor_staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  action VARCHAR(100) NOT NULL,
  metadata_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
  previous_event_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  event_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  ip_address VARCHAR(45) NULL,
  occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (audit_event_key),
  KEY lcd_audit_record_time_index (record_version_key, occurred_at),
  KEY lcd_audit_staff_time_index (actor_staff_key, occurred_at),
  CONSTRAINT lcd_audit_events_version_foreign
    FOREIGN KEY (record_version_key) REFERENCES lcd_record_versions (record_version_key),
  CONSTRAINT lcd_audit_events_staff_foreign
    FOREIGN KEY (actor_staff_key) REFERENCES lcd_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_inbox_events (
  event_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  aggregate_type VARCHAR(80) NOT NULL,
  aggregate_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  aggregate_version BIGINT UNSIGNED NOT NULL,
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  received_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  applied_at DATETIME(6) NULL,
  error_message VARCHAR(500) NULL,
  PRIMARY KEY (event_key),
  UNIQUE KEY lcd_inbox_aggregate_version_unique (aggregate_type, aggregate_key, aggregate_version),
  KEY lcd_inbox_pending_index (applied_at, received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_outbox_events (
  event_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  aggregate_type VARCHAR(80) NOT NULL,
  aggregate_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  aggregate_version BIGINT UNSIGNED NOT NULL,
  event_type VARCHAR(80) NOT NULL,
  payload_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  occurred_at DATETIME(6) NOT NULL,
  available_at DATETIME(6) NOT NULL,
  delivered_at DATETIME(6) NULL,
  attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(500) NULL,
  PRIMARY KEY (event_key),
  UNIQUE KEY lcd_outbox_aggregate_version_unique (aggregate_type, aggregate_key, aggregate_version),
  KEY lcd_outbox_pending_index (delivered_at, available_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_export_runs (
  export_run_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  ede_spec_version VARCHAR(80) NOT NULL,
  recipient_code VARCHAR(80) NOT NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'pending',
  artifact_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  validation_result_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
  requested_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  requested_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  finished_at DATETIME(6) NULL,
  PRIMARY KEY (export_run_key),
  KEY lcd_export_runs_year_time_index (academic_year_key, requested_at),
  CONSTRAINT lcd_export_runs_year_foreign
    FOREIGN KEY (academic_year_key) REFERENCES lcd_academic_years (academic_year_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MateoApp LCD — bloque EDE estructural incluido en este archivo único.
-- No ejecutar por separado: el reinicio y núcleo anterior ya se aplicaron.
--
-- Las proyecciones de personas y organización se sincronizarán desde Gestión.
-- Los cambios de estado de matrícula se registran como revisiones LCD, no se
-- sobrescriben, para conservar evidencia histórica del registro oficial.

ALTER TABLE lcd_people
  ADD COLUMN sex_code VARCHAR(30) NULL AFTER birth_date,
  ADD COLUMN nationality_code VARCHAR(30) NULL AFTER sex_code,
  ADD COLUMN tribal_affiliation_code VARCHAR(30) NULL AFTER nationality_code,
  ADD COLUMN highest_education_level_code VARCHAR(30) NULL AFTER tribal_affiliation_code;

CREATE TABLE lcd_ede_code_sets (
  code_set_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  code_set_code VARCHAR(80) NOT NULL,
  ede_spec_version VARCHAR(80) NOT NULL,
  display_name VARCHAR(160) NOT NULL,
  effective_from DATE NULL,
  effective_until DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (code_set_key),
  UNIQUE KEY lcd_ede_code_sets_code_version_unique (code_set_code, ede_spec_version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_ede_code_values (
  code_value_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  code_set_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  code VARCHAR(80) NOT NULL,
  display_name VARCHAR(255) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  effective_from DATE NULL,
  effective_until DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (code_value_key),
  UNIQUE KEY lcd_ede_code_values_set_code_unique (code_set_key, code),
  CONSTRAINT lcd_ede_code_values_set_foreign
    FOREIGN KEY (code_set_key) REFERENCES lcd_ede_code_sets (code_set_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_person_identifiers (
  person_identifier_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identifier_system_code VARCHAR(30) NOT NULL,
  identifier_value VARCHAR(80) NOT NULL,
  country_code VARCHAR(3) NULL,
  is_primary TINYINT(1) NOT NULL DEFAULT 0,
  effective_from DATE NULL,
  effective_until DATE NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (person_identifier_key),
  UNIQUE KEY lcd_person_identifiers_system_value_unique (identifier_system_code, identifier_value),
  UNIQUE KEY lcd_person_identifiers_person_system_unique (person_key, identifier_system_code),
  CONSTRAINT lcd_person_identifiers_person_foreign
    FOREIGN KEY (person_key) REFERENCES lcd_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_person_addresses (
  person_address_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  address_type_code VARCHAR(30) NOT NULL DEFAULT 'residential',
  address_line VARCHAR(255) NOT NULL,
  commune_code VARCHAR(30) NULL,
  region_code VARCHAR(30) NULL,
  country_code VARCHAR(3) NOT NULL DEFAULT 'CL',
  is_primary TINYINT(1) NOT NULL DEFAULT 0,
  effective_from DATE NULL,
  effective_until DATE NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (person_address_key),
  KEY lcd_person_addresses_person_index (person_key, is_primary),
  CONSTRAINT lcd_person_addresses_person_foreign
    FOREIGN KEY (person_key) REFERENCES lcd_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_person_contact_points (
  person_contact_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  contact_type_code VARCHAR(30) NOT NULL,
  contact_value VARCHAR(255) NOT NULL,
  is_primary TINYINT(1) NOT NULL DEFAULT 0,
  is_verified TINYINT(1) NOT NULL DEFAULT 0,
  effective_from DATE NULL,
  effective_until DATE NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (person_contact_key),
  UNIQUE KEY lcd_person_contact_value_unique (person_key, contact_type_code, contact_value),
  KEY lcd_person_contacts_person_index (person_key, is_primary),
  CONSTRAINT lcd_person_contacts_person_foreign
    FOREIGN KEY (person_key) REFERENCES lcd_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_person_relationships (
  person_relationship_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  related_person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  relationship_code VARCHAR(30) NOT NULL,
  is_legal_guardian TINYINT(1) NOT NULL DEFAULT 0,
  is_primary_contact TINYINT(1) NOT NULL DEFAULT 0,
  lives_with_student TINYINT(1) NOT NULL DEFAULT 0,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (person_relationship_key),
  UNIQUE KEY lcd_person_relationship_period_unique (person_key, related_person_key, relationship_code, effective_from),
  KEY lcd_person_relationships_related_index (related_person_key),
  CONSTRAINT lcd_person_relationships_person_foreign
    FOREIGN KEY (person_key) REFERENCES lcd_people (person_key),
  CONSTRAINT lcd_person_relationships_related_foreign
    FOREIGN KEY (related_person_key) REFERENCES lcd_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_establishment_locations (
  establishment_location_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  establishment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  location_type_code VARCHAR(30) NOT NULL DEFAULT 'school_site',
  official_name VARCHAR(255) NULL,
  address_line VARCHAR(255) NOT NULL,
  commune_code VARCHAR(30) NULL,
  region_code VARCHAR(30) NULL,
  country_code VARCHAR(3) NOT NULL DEFAULT 'CL',
  is_primary TINYINT(1) NOT NULL DEFAULT 1,
  effective_from DATE NULL,
  effective_until DATE NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (establishment_location_key),
  KEY lcd_establishment_locations_establishment_index (establishment_key, is_primary),
  CONSTRAINT lcd_establishment_locations_establishment_foreign
    FOREIGN KEY (establishment_key) REFERENCES lcd_establishments (establishment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_course_education_paths (
  course_education_path_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  education_modality_code VARCHAR(30) NULL,
  school_shift_code VARCHAR(30) NULL,
  education_level_code VARCHAR(30) NOT NULL,
  specialty_branch_code VARCHAR(30) NULL,
  economic_sector_code VARCHAR(30) NULL,
  specialty_code VARCHAR(30) NULL,
  course_type_code VARCHAR(30) NULL,
  teaching_code VARCHAR(30) NULL,
  grade_code VARCHAR(30) NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (course_education_path_key),
  UNIQUE KEY lcd_course_education_paths_course_unique (course_key),
  CONSTRAINT lcd_course_education_paths_course_foreign
    FOREIGN KEY (course_key) REFERENCES lcd_courses (course_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_course_lead_assignments (
  course_lead_assignment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  role_code VARCHAR(30) NOT NULL DEFAULT 'homeroom_teacher',
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (course_lead_assignment_key),
  UNIQUE KEY lcd_course_lead_period_unique (course_key, staff_key, role_code, effective_from),
  KEY lcd_course_lead_staff_index (staff_key),
  CONSTRAINT lcd_course_lead_course_foreign
    FOREIGN KEY (course_key) REFERENCES lcd_courses (course_key),
  CONSTRAINT lcd_course_lead_staff_foreign
    FOREIGN KEY (staff_key) REFERENCES lcd_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_enrollment_status_versions (
  record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  status_code VARCHAR(40) NOT NULL,
  effective_on DATE NOT NULL,
  ended_on DATE NULL,
  reason_code VARCHAR(40) NULL,
  observation VARCHAR(1000) NULL,
  resolution_number VARCHAR(100) NULL,
  resolution_issued_on DATE NULL,
  evidence_reference VARCHAR(191) NULL,
  PRIMARY KEY (record_version_key),
  KEY lcd_enrollment_status_versions_enrollment_time_index (enrollment_key, effective_on),
  CONSTRAINT lcd_enrollment_status_versions_record_foreign
    FOREIGN KEY (record_version_key) REFERENCES lcd_record_versions (record_version_key),
  CONSTRAINT lcd_enrollment_status_versions_enrollment_foreign
    FOREIGN KEY (enrollment_key) REFERENCES lcd_enrollments (enrollment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MateoApp LCD v1.2 — cobertura estructural adicional EDE/LCD.
-- Aplicar UNA SOLA VEZ y SOLO después de 001 y 003 en la BD LCD correcta.
-- No contiene INSERT, DROP, datos reales ni secretos. Requiere MariaDB 10.5+.
-- Las proyecciones vienen desde Gestión; los hechos LCD conservan su revisión.

CREATE TABLE lcd_person_education_records (
  person_education_record_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  education_level_code VARCHAR(30) NOT NULL,
  completion_status_code VARCHAR(30) NULL,
  effective_from DATE NULL,
  effective_until DATE NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (person_education_record_key),
  KEY lcd_person_education_person_index (person_key, effective_from),
  CONSTRAINT lcd_person_education_person_foreign
    FOREIGN KEY (person_key) REFERENCES lcd_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_enrollment_status_evidence_versions (
  record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  evidence_kind_code VARCHAR(30) NOT NULL,
  media_type VARCHAR(100) NOT NULL,
  payload_ciphertext LONGBLOB NOT NULL,
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  encryption_key_version VARCHAR(40) NOT NULL,
  captured_on DATE NULL,
  PRIMARY KEY (record_version_key),
  KEY lcd_enrollment_evidence_versions_enrollment_index (enrollment_key),
  CONSTRAINT lcd_enrollment_evidence_versions_record_foreign
    FOREIGN KEY (record_version_key) REFERENCES lcd_record_versions (record_version_key),
  CONSTRAINT lcd_enrollment_evidence_versions_enrollment_foreign
    FOREIGN KEY (enrollment_key) REFERENCES lcd_enrollments (enrollment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_student_health_record_versions (
  record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  student_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  health_record_type_code VARCHAR(40) NOT NULL,
  payload_ciphertext LONGBLOB NOT NULL,
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  encryption_key_version VARCHAR(40) NOT NULL,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  PRIMARY KEY (record_version_key),
  KEY lcd_student_health_versions_student_index (student_key, effective_from),
  CONSTRAINT lcd_student_health_versions_record_foreign
    FOREIGN KEY (record_version_key) REFERENCES lcd_record_versions (record_version_key),
  CONSTRAINT lcd_student_health_versions_student_foreign
    FOREIGN KEY (student_key) REFERENCES lcd_students (student_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_dual_companies (
  dual_company_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  legal_name VARCHAR(255) NOT NULL,
  trade_name VARCHAR(255) NULL,
  tax_identifier VARCHAR(30) NULL,
  is_active TINYINT(1) NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (dual_company_key),
  UNIQUE KEY lcd_dual_companies_source_unique (source_key),
  KEY lcd_dual_companies_tax_identifier_index (tax_identifier)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_dual_company_locations (
  dual_company_location_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  dual_company_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  address_line VARCHAR(255) NOT NULL,
  commune_code VARCHAR(30) NOT NULL,
  region_code VARCHAR(30) NULL,
  country_code VARCHAR(3) NOT NULL DEFAULT 'CL',
  is_primary TINYINT(1) NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (dual_company_location_key),
  UNIQUE KEY lcd_dual_company_locations_source_unique (source_key),
  CONSTRAINT lcd_dual_company_locations_company_foreign
    FOREIGN KEY (dual_company_key) REFERENCES lcd_dual_companies (dual_company_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_dual_company_contact_points (
  dual_company_contact_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  dual_company_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  contact_type_code VARCHAR(30) NOT NULL,
  contact_value VARCHAR(255) NOT NULL,
  is_primary TINYINT(1) NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (dual_company_contact_key),
  UNIQUE KEY lcd_dual_company_contacts_source_unique (source_key),
  CONSTRAINT lcd_dual_company_contacts_company_foreign
    FOREIGN KEY (dual_company_key) REFERENCES lcd_dual_companies (dual_company_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_dual_tutors (
  dual_tutor_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  dual_company_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (dual_tutor_key),
  UNIQUE KEY lcd_dual_tutors_source_unique (source_key),
  CONSTRAINT lcd_dual_tutors_company_foreign
    FOREIGN KEY (dual_company_key) REFERENCES lcd_dual_companies (dual_company_key),
  CONSTRAINT lcd_dual_tutors_person_foreign
    FOREIGN KEY (person_key) REFERENCES lcd_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_dual_student_placement_versions (
  record_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  dual_company_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  dual_tutor_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NULL,
  status_code VARCHAR(30) NOT NULL,
  PRIMARY KEY (record_version_key),
  KEY lcd_dual_placement_versions_enrollment_index (enrollment_key, starts_on),
  CONSTRAINT lcd_dual_placement_versions_record_foreign
    FOREIGN KEY (record_version_key) REFERENCES lcd_record_versions (record_version_key),
  CONSTRAINT lcd_dual_placement_versions_enrollment_foreign
    FOREIGN KEY (enrollment_key) REFERENCES lcd_enrollments (enrollment_key),
  CONSTRAINT lcd_dual_placement_versions_company_foreign
    FOREIGN KEY (dual_company_key) REFERENCES lcd_dual_companies (dual_company_key),
  CONSTRAINT lcd_dual_placement_versions_tutor_foreign
    FOREIGN KEY (dual_tutor_key) REFERENCES lcd_dual_tutors (dual_tutor_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Verificación no destructiva al terminar la importación.
-- Resultado esperado: 45 tablas lcd_*. Solo schema_versions tiene una fila
-- técnica; no hay datos del colegio.
SELECT DATABASE() AS base_seleccionada;
SHOW TABLES;
