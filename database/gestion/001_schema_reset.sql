-- MateoApp Gestión — reinicio destructivo y esquema completo.
-- IMPORTAR SOLO EN LA BD Gestión vacía del colegio correcto.
-- Elimina todas las tablas gestion_* listadas abajo y las recrea sin datos.
-- No elimina la BD, el usuario MySQL, el Catálogo ni tablas sin prefijo gestion_.
-- NO usar cuando existan datos que deban conservarse: exportar y probar un
-- respaldo restaurable antes. Requiere MariaDB 10.5+ o MySQL 8.0+.

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS gestion_dual_student_placements;
DROP TABLE IF EXISTS gestion_schema_versions;
DROP TABLE IF EXISTS gestion_dual_tutors;
DROP TABLE IF EXISTS gestion_dual_company_contact_points;
DROP TABLE IF EXISTS gestion_dual_company_locations;
DROP TABLE IF EXISTS gestion_dual_companies;
DROP TABLE IF EXISTS gestion_sensitive_access_events;
DROP TABLE IF EXISTS gestion_student_health_records;
DROP TABLE IF EXISTS gestion_enrollment_status_evidences;
DROP TABLE IF EXISTS gestion_person_education_records;
DROP TABLE IF EXISTS gestion_course_lead_assignments;
DROP TABLE IF EXISTS gestion_course_education_paths;
DROP TABLE IF EXISTS gestion_establishment_locations;
DROP TABLE IF EXISTS gestion_enrollment_status_events;
DROP TABLE IF EXISTS gestion_person_relationships;
DROP TABLE IF EXISTS gestion_person_contact_points;
DROP TABLE IF EXISTS gestion_person_addresses;
DROP TABLE IF EXISTS gestion_person_identifiers;
DROP TABLE IF EXISTS gestion_ede_code_values;
DROP TABLE IF EXISTS gestion_ede_code_sets;
DROP TABLE IF EXISTS gestion_lcd_outbox_events;
DROP TABLE IF EXISTS gestion_message_recipients;
DROP TABLE IF EXISTS gestion_messages;
DROP TABLE IF EXISTS gestion_timeclock_events;
DROP TABLE IF EXISTS gestion_timeclock_devices;
DROP TABLE IF EXISTS gestion_audit_events;
DROP TABLE IF EXISTS gestion_teaching_assignments;
DROP TABLE IF EXISTS gestion_enrollments;
DROP TABLE IF EXISTS gestion_subjects;
DROP TABLE IF EXISTS gestion_courses;
DROP TABLE IF EXISTS gestion_student_guardians;
DROP TABLE IF EXISTS gestion_guardians;
DROP TABLE IF EXISTS gestion_students;
DROP TABLE IF EXISTS gestion_staff;
DROP TABLE IF EXISTS gestion_people;
DROP TABLE IF EXISTS gestion_academic_years;
DROP TABLE IF EXISTS gestion_establishments;
DROP TABLE IF EXISTS gestion_installations;

SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE gestion_schema_versions (
  version_code VARCHAR(80) NOT NULL,
  applied_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  applied_via VARCHAR(80) NOT NULL,
  notes VARCHAR(500) NULL,
  PRIMARY KEY (version_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO gestion_schema_versions (version_code, applied_via, notes)
VALUES ('2026.10.22.2', 'schema_reset', 'Baseline Gestión EDE/LCD');


-- MateoApp Gestión v1 — base vacía por colegio.
-- Ejecutar únicamente en una BD Gestión NUEVA, ya creada y seleccionada.
-- No crea bases, usuarios, datos de ejemplo ni catálogos de personas.
-- Requiere MySQL 8.0+ o MariaDB 10.5+ con InnoDB y utf8mb4.
--
-- Las claves CHAR(26) son ULID generados por la aplicación. `school_uuid`
-- debe coincidir con schools.uuid del Catálogo, pero no lleva FK entre bases.

CREATE TABLE gestion_installations (
  installation_id TINYINT UNSIGNED NOT NULL,
  school_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  schema_version VARCHAR(40) NOT NULL,
  timezone VARCHAR(64) NOT NULL DEFAULT 'America/Santiago',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (installation_id),
  UNIQUE KEY gestion_installations_school_uuid_unique (school_uuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_establishments (
  establishment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  rbd VARCHAR(20) NULL,
  official_name VARCHAR(255) NOT NULL,
  legal_name VARCHAR(255) NULL,
  address_line VARCHAR(255) NULL,
  commune_code VARCHAR(30) NULL,
  region_code VARCHAR(30) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (establishment_key),
  UNIQUE KEY gestion_establishments_rbd_unique (rbd)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_academic_years (
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  establishment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  year_number SMALLINT UNSIGNED NOT NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NOT NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'preparation',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (academic_year_key),
  UNIQUE KEY gestion_year_establishment_number_unique (establishment_key, year_number),
  CONSTRAINT gestion_year_establishment_foreign
    FOREIGN KEY (establishment_key) REFERENCES gestion_establishments (establishment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_people (
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  document_type VARCHAR(20) NULL,
  document_number VARCHAR(30) NULL,
  given_names VARCHAR(160) NOT NULL,
  paternal_surname VARCHAR(100) NULL,
  maternal_surname VARCHAR(100) NULL,
  birth_date DATE NULL,
  email VARCHAR(255) NULL,
  phone VARCHAR(40) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (person_key),
  UNIQUE KEY gestion_people_document_unique (document_type, document_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_staff (
  staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  employment_status VARCHAR(30) NOT NULL DEFAULT 'active',
  hired_on DATE NULL,
  ended_on DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (staff_key),
  UNIQUE KEY gestion_staff_person_unique (person_key),
  UNIQUE KEY gestion_staff_platform_user_unique (platform_user_uuid),
  CONSTRAINT gestion_staff_person_foreign
    FOREIGN KEY (person_key) REFERENCES gestion_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_students (
  student_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  preferred_name VARCHAR(160) NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'active',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (student_key),
  UNIQUE KEY gestion_students_person_unique (person_key),
  CONSTRAINT gestion_students_person_foreign
    FOREIGN KEY (person_key) REFERENCES gestion_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_guardians (
  guardian_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (guardian_key),
  UNIQUE KEY gestion_guardians_person_unique (person_key),
  CONSTRAINT gestion_guardians_person_foreign
    FOREIGN KEY (person_key) REFERENCES gestion_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_student_guardians (
  student_guardian_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  student_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  guardian_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  relationship_label VARCHAR(80) NULL,
  is_primary_contact TINYINT(1) NOT NULL DEFAULT 0,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (student_guardian_key),
  UNIQUE KEY gestion_student_guardian_period_unique (student_key, guardian_key, effective_from),
  KEY gestion_student_guardians_guardian_index (guardian_key),
  CONSTRAINT gestion_student_guardians_student_foreign
    FOREIGN KEY (student_key) REFERENCES gestion_students (student_key),
  CONSTRAINT gestion_student_guardians_guardian_foreign
    FOREIGN KEY (guardian_key) REFERENCES gestion_guardians (guardian_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_courses (
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  name VARCHAR(120) NOT NULL,
  education_level_code VARCHAR(30) NULL,
  grade_code VARCHAR(30) NULL,
  section_code VARCHAR(20) NULL,
  shift_code VARCHAR(30) NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'active',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (course_key),
  UNIQUE KEY gestion_courses_year_name_unique (academic_year_key, name),
  CONSTRAINT gestion_courses_year_foreign
    FOREIGN KEY (academic_year_key) REFERENCES gestion_academic_years (academic_year_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_subjects (
  subject_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  establishment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  name VARCHAR(160) NOT NULL,
  education_code VARCHAR(40) NULL,
  assessment_type VARCHAR(30) NOT NULL DEFAULT 'numeric',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (subject_key),
  UNIQUE KEY gestion_subject_establishment_code_unique (establishment_key, education_code),
  KEY gestion_subjects_establishment_name_index (establishment_key, name),
  CONSTRAINT gestion_subjects_establishment_foreign
    FOREIGN KEY (establishment_key) REFERENCES gestion_establishments (establishment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_enrollments (
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  student_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_number VARCHAR(50) NULL,
  started_on DATE NOT NULL,
  ended_on DATE NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'active',
  exit_reason VARCHAR(500) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (enrollment_key),
  UNIQUE KEY gestion_enrollments_student_period_unique (academic_year_key, student_key, started_on),
  KEY gestion_enrollments_course_status_index (course_key, status),
  CONSTRAINT gestion_enrollments_year_foreign
    FOREIGN KEY (academic_year_key) REFERENCES gestion_academic_years (academic_year_key),
  CONSTRAINT gestion_enrollments_course_foreign
    FOREIGN KEY (course_key) REFERENCES gestion_courses (course_key),
  CONSTRAINT gestion_enrollments_student_foreign
    FOREIGN KEY (student_key) REFERENCES gestion_students (student_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_teaching_assignments (
  teaching_assignment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  subject_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  role_label VARCHAR(60) NOT NULL DEFAULT 'lead',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (teaching_assignment_key),
  UNIQUE KEY gestion_teaching_assignment_period_unique (course_key, subject_key, staff_key, effective_from),
  KEY gestion_teaching_assignments_staff_index (staff_key),
  CONSTRAINT gestion_teaching_assignments_course_foreign
    FOREIGN KEY (course_key) REFERENCES gestion_courses (course_key),
  CONSTRAINT gestion_teaching_assignments_subject_foreign
    FOREIGN KEY (subject_key) REFERENCES gestion_subjects (subject_key),
  CONSTRAINT gestion_teaching_assignments_staff_foreign
    FOREIGN KEY (staff_key) REFERENCES gestion_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_messages (
  message_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_by_staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  subject VARCHAR(200) NOT NULL,
  body TEXT NOT NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'draft',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  sent_at DATETIME(6) NULL,
  PRIMARY KEY (message_key),
  KEY gestion_messages_author_status_index (created_by_staff_key, status),
  CONSTRAINT gestion_messages_author_foreign
    FOREIGN KEY (created_by_staff_key) REFERENCES gestion_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_message_recipients (
  message_recipient_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  message_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  channel VARCHAR(30) NOT NULL,
  delivery_status VARCHAR(30) NOT NULL DEFAULT 'pending',
  delivered_at DATETIME(6) NULL,
  read_at DATETIME(6) NULL,
  PRIMARY KEY (message_recipient_key),
  UNIQUE KEY gestion_message_recipient_channel_unique (message_key, person_key, channel),
  CONSTRAINT gestion_message_recipients_message_foreign
    FOREIGN KEY (message_key) REFERENCES gestion_messages (message_key),
  CONSTRAINT gestion_message_recipients_person_foreign
    FOREIGN KEY (person_key) REFERENCES gestion_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_timeclock_devices (
  timeclock_device_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  external_device_reference VARCHAR(120) NOT NULL,
  display_name VARCHAR(120) NOT NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'active',
  last_seen_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (timeclock_device_key),
  UNIQUE KEY gestion_timeclock_devices_external_unique (external_device_reference)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_timeclock_events (
  timeclock_event_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  timeclock_device_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  external_event_reference VARCHAR(120) NOT NULL,
  occurred_at DATETIME(6) NOT NULL,
  event_type VARCHAR(40) NOT NULL,
  received_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  PRIMARY KEY (timeclock_event_key),
  UNIQUE KEY gestion_timeclock_event_external_unique (external_event_reference),
  KEY gestion_timeclock_events_staff_time_index (staff_key, occurred_at),
  CONSTRAINT gestion_timeclock_events_device_foreign
    FOREIGN KEY (timeclock_device_key) REFERENCES gestion_timeclock_devices (timeclock_device_key),
  CONSTRAINT gestion_timeclock_events_staff_foreign
    FOREIGN KEY (staff_key) REFERENCES gestion_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_lcd_outbox_events (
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
  KEY gestion_lcd_outbox_pending_index (delivered_at, available_at),
  UNIQUE KEY gestion_lcd_outbox_aggregate_version_unique (aggregate_type, aggregate_key, aggregate_version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_audit_events (
  audit_event_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  actor_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  actor_staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  action VARCHAR(100) NOT NULL,
  target_type VARCHAR(100) NOT NULL,
  target_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  metadata_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
  ip_address VARCHAR(45) NULL,
  occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (audit_event_key),
  KEY gestion_audit_target_time_index (target_type, target_key, occurred_at),
  KEY gestion_audit_staff_time_index (actor_staff_key, occurred_at),
  CONSTRAINT gestion_audit_events_staff_foreign
    FOREIGN KEY (actor_staff_key) REFERENCES gestion_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MateoApp Gestión — bloque EDE estructural incluido en este archivo único.
-- No ejecutar por separado: el reinicio y núcleo anterior ya se aplicaron.
--
-- Esta migración conserva los datos maestros en Gestión. LCD recibirá solo las
-- proyecciones necesarias y con historial mediante su migración equivalente.

ALTER TABLE gestion_people
  ADD COLUMN sex_code VARCHAR(30) NULL AFTER birth_date,
  ADD COLUMN nationality_code VARCHAR(30) NULL AFTER sex_code,
  ADD COLUMN tribal_affiliation_code VARCHAR(30) NULL AFTER nationality_code,
  ADD COLUMN highest_education_level_code VARCHAR(30) NULL AFTER tribal_affiliation_code;

CREATE TABLE gestion_ede_code_sets (
  code_set_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  code_set_code VARCHAR(80) NOT NULL,
  ede_spec_version VARCHAR(80) NOT NULL,
  display_name VARCHAR(160) NOT NULL,
  effective_from DATE NULL,
  effective_until DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (code_set_key),
  UNIQUE KEY gestion_ede_code_sets_code_version_unique (code_set_code, ede_spec_version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_ede_code_values (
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
  UNIQUE KEY gestion_ede_code_values_set_code_unique (code_set_key, code),
  CONSTRAINT gestion_ede_code_values_set_foreign
    FOREIGN KEY (code_set_key) REFERENCES gestion_ede_code_sets (code_set_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_person_identifiers (
  person_identifier_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identifier_system_code VARCHAR(30) NOT NULL,
  identifier_value VARCHAR(80) NOT NULL,
  country_code VARCHAR(3) NULL,
  is_primary TINYINT(1) NOT NULL DEFAULT 0,
  effective_from DATE NULL,
  effective_until DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (person_identifier_key),
  UNIQUE KEY gestion_person_identifiers_system_value_unique (identifier_system_code, identifier_value),
  UNIQUE KEY gestion_person_identifiers_person_system_unique (person_key, identifier_system_code),
  CONSTRAINT gestion_person_identifiers_person_foreign
    FOREIGN KEY (person_key) REFERENCES gestion_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_person_addresses (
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
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (person_address_key),
  KEY gestion_person_addresses_person_index (person_key, is_primary),
  CONSTRAINT gestion_person_addresses_person_foreign
    FOREIGN KEY (person_key) REFERENCES gestion_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_person_contact_points (
  person_contact_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  contact_type_code VARCHAR(30) NOT NULL,
  contact_value VARCHAR(255) NOT NULL,
  is_primary TINYINT(1) NOT NULL DEFAULT 0,
  is_verified TINYINT(1) NOT NULL DEFAULT 0,
  effective_from DATE NULL,
  effective_until DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (person_contact_key),
  UNIQUE KEY gestion_person_contact_value_unique (person_key, contact_type_code, contact_value),
  KEY gestion_person_contacts_person_index (person_key, is_primary),
  CONSTRAINT gestion_person_contacts_person_foreign
    FOREIGN KEY (person_key) REFERENCES gestion_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_person_relationships (
  person_relationship_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  related_person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  relationship_code VARCHAR(30) NOT NULL,
  is_legal_guardian TINYINT(1) NOT NULL DEFAULT 0,
  is_primary_contact TINYINT(1) NOT NULL DEFAULT 0,
  lives_with_student TINYINT(1) NOT NULL DEFAULT 0,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (person_relationship_key),
  UNIQUE KEY gestion_person_relationship_period_unique (person_key, related_person_key, relationship_code, effective_from),
  KEY gestion_person_relationships_related_index (related_person_key),
  CONSTRAINT gestion_person_relationships_person_foreign
    FOREIGN KEY (person_key) REFERENCES gestion_people (person_key),
  CONSTRAINT gestion_person_relationships_related_foreign
    FOREIGN KEY (related_person_key) REFERENCES gestion_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_enrollment_status_events (
  enrollment_status_event_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  status_code VARCHAR(40) NOT NULL,
  effective_on DATE NOT NULL,
  ended_on DATE NULL,
  reason_code VARCHAR(40) NULL,
  observation VARCHAR(1000) NULL,
  resolution_number VARCHAR(100) NULL,
  resolution_issued_on DATE NULL,
  evidence_reference VARCHAR(191) NULL,
  recorded_by_staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (enrollment_status_event_key),
  KEY gestion_enrollment_status_events_enrollment_time_index (enrollment_key, effective_on),
  CONSTRAINT gestion_enrollment_status_events_enrollment_foreign
    FOREIGN KEY (enrollment_key) REFERENCES gestion_enrollments (enrollment_key),
  CONSTRAINT gestion_enrollment_status_events_staff_foreign
    FOREIGN KEY (recorded_by_staff_key) REFERENCES gestion_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_establishment_locations (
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
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (establishment_location_key),
  KEY gestion_establishment_locations_establishment_index (establishment_key, is_primary),
  CONSTRAINT gestion_establishment_locations_establishment_foreign
    FOREIGN KEY (establishment_key) REFERENCES gestion_establishments (establishment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_course_education_paths (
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
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (course_education_path_key),
  UNIQUE KEY gestion_course_education_paths_course_unique (course_key),
  CONSTRAINT gestion_course_education_paths_course_foreign
    FOREIGN KEY (course_key) REFERENCES gestion_courses (course_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_course_lead_assignments (
  course_lead_assignment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  role_code VARCHAR(30) NOT NULL DEFAULT 'homeroom_teacher',
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (course_lead_assignment_key),
  UNIQUE KEY gestion_course_lead_period_unique (course_key, staff_key, role_code, effective_from),
  KEY gestion_course_lead_staff_index (staff_key),
  CONSTRAINT gestion_course_lead_course_foreign
    FOREIGN KEY (course_key) REFERENCES gestion_courses (course_key),
  CONSTRAINT gestion_course_lead_staff_foreign
    FOREIGN KEY (staff_key) REFERENCES gestion_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MateoApp Gestión v1.2 — cobertura estructural adicional EDE/LCD.
-- Aplicar UNA SOLA VEZ y SOLO después de 001 y 003 en la BD Gestión correcta.
-- No contiene INSERT, DROP, datos reales ni secretos. Requiere MariaDB 10.5+.
--
-- Cubre las áreas del mapeo público EDE aún no modeladas: nivel educacional de
-- responsables, evidencia de estados de matrícula, salud y modalidad dual.
-- Los cifrados son responsabilidad del backend; no guardar texto clínico plano.

CREATE TABLE gestion_person_education_records (
  person_education_record_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  education_level_code VARCHAR(30) NOT NULL,
  completion_status_code VARCHAR(30) NULL,
  effective_from DATE NULL,
  effective_until DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (person_education_record_key),
  KEY gestion_person_education_person_index (person_key, effective_from),
  CONSTRAINT gestion_person_education_person_foreign
    FOREIGN KEY (person_key) REFERENCES gestion_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_enrollment_status_evidences (
  enrollment_status_evidence_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_status_event_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  evidence_kind_code VARCHAR(30) NOT NULL,
  original_filename VARCHAR(255) NULL,
  media_type VARCHAR(100) NOT NULL,
  payload_ciphertext LONGBLOB NOT NULL,
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  encryption_key_version VARCHAR(40) NOT NULL,
  captured_on DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (enrollment_status_evidence_key),
  KEY gestion_enrollment_evidence_event_index (enrollment_status_event_key),
  CONSTRAINT gestion_enrollment_evidence_event_foreign
    FOREIGN KEY (enrollment_status_event_key)
    REFERENCES gestion_enrollment_status_events (enrollment_status_event_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_student_health_records (
  student_health_record_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  student_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  health_record_type_code VARCHAR(40) NOT NULL,
  payload_ciphertext LONGBLOB NOT NULL,
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  encryption_key_version VARCHAR(40) NOT NULL,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  recorded_by_staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (student_health_record_key),
  KEY gestion_student_health_student_index (student_key, effective_from),
  CONSTRAINT gestion_student_health_student_foreign
    FOREIGN KEY (student_key) REFERENCES gestion_students (student_key),
  CONSTRAINT gestion_student_health_staff_foreign
    FOREIGN KEY (recorded_by_staff_key) REFERENCES gestion_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_sensitive_access_events (
  sensitive_access_event_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  actor_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  resource_type VARCHAR(80) NOT NULL,
  resource_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  action VARCHAR(30) NOT NULL,
  reason VARCHAR(500) NOT NULL,
  ip_address VARCHAR(45) NULL,
  occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (sensitive_access_event_key),
  KEY gestion_sensitive_access_resource_index (resource_type, resource_key, occurred_at),
  KEY gestion_sensitive_access_staff_index (staff_key, occurred_at),
  CONSTRAINT gestion_sensitive_access_staff_foreign
    FOREIGN KEY (staff_key) REFERENCES gestion_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_dual_companies (
  dual_company_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  legal_name VARCHAR(255) NOT NULL,
  trade_name VARCHAR(255) NULL,
  tax_identifier VARCHAR(30) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (dual_company_key),
  UNIQUE KEY gestion_dual_companies_tax_identifier_unique (tax_identifier)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_dual_company_locations (
  dual_company_location_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  dual_company_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  address_line VARCHAR(255) NOT NULL,
  commune_code VARCHAR(30) NOT NULL,
  region_code VARCHAR(30) NULL,
  country_code VARCHAR(3) NOT NULL DEFAULT 'CL',
  is_primary TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (dual_company_location_key),
  KEY gestion_dual_company_locations_company_index (dual_company_key, is_primary),
  CONSTRAINT gestion_dual_company_locations_company_foreign
    FOREIGN KEY (dual_company_key) REFERENCES gestion_dual_companies (dual_company_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_dual_company_contact_points (
  dual_company_contact_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  dual_company_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  contact_type_code VARCHAR(30) NOT NULL,
  contact_value VARCHAR(255) NOT NULL,
  is_primary TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (dual_company_contact_key),
  UNIQUE KEY gestion_dual_company_contact_unique (dual_company_key, contact_type_code, contact_value),
  CONSTRAINT gestion_dual_company_contact_company_foreign
    FOREIGN KEY (dual_company_key) REFERENCES gestion_dual_companies (dual_company_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_dual_tutors (
  dual_tutor_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  dual_company_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  person_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (dual_tutor_key),
  UNIQUE KEY gestion_dual_tutor_period_unique (dual_company_key, person_key, effective_from),
  CONSTRAINT gestion_dual_tutors_company_foreign
    FOREIGN KEY (dual_company_key) REFERENCES gestion_dual_companies (dual_company_key),
  CONSTRAINT gestion_dual_tutors_person_foreign
    FOREIGN KEY (person_key) REFERENCES gestion_people (person_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_dual_student_placements (
  dual_student_placement_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  dual_company_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  dual_tutor_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NULL,
  status_code VARCHAR(30) NOT NULL DEFAULT 'active',
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (dual_student_placement_key),
  KEY gestion_dual_placements_enrollment_index (enrollment_key, starts_on),
  CONSTRAINT gestion_dual_placements_enrollment_foreign
    FOREIGN KEY (enrollment_key) REFERENCES gestion_enrollments (enrollment_key),
  CONSTRAINT gestion_dual_placements_company_foreign
    FOREIGN KEY (dual_company_key) REFERENCES gestion_dual_companies (dual_company_key),
  CONSTRAINT gestion_dual_placements_tutor_foreign
    FOREIGN KEY (dual_tutor_key) REFERENCES gestion_dual_tutors (dual_tutor_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Verificación no destructiva al terminar la importación.
-- Resultado esperado: 38 tablas gestion_*. Solo schema_versions tiene una
-- fila técnica; no hay datos del colegio.
SELECT DATABASE() AS base_seleccionada;
SHOW TABLES;
