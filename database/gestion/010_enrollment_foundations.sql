-- MIGRACIÓN PREPARADA: pendiente de prueba en MariaDB/MySQL aislado y de
-- revisión normativa. No aplicar hasta completar las comprobaciones descritas.
-- Aplicar solo una vez en una BD Gestión previamente identificada y verificada.
-- No modifica LCD, no inventa datos, no crea cuentas y no importa registros.
-- El DDL puede confirmarse por separado. Detenerse si falla una sentencia.

-- Las fechas existentes no se convierten: started_on no necesariamente es la
-- fecha real de matrícula. Las filas anteriores quedan pendientes de conciliar.
ALTER TABLE gestion_enrollments
  ADD COLUMN enrolled_on DATE NULL,
  ADD COLUMN enrollment_kind_code VARCHAR(30) NULL,
  ADD COLUMN recorded_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL;

-- El local se asocia con vigencia al curso; su coherencia con el establecimiento
-- del año y los periodos sin superposición deben validarse en el backend.
CREATE TABLE gestion_course_location_periods (
  course_location_period_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  establishment_location_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (course_location_period_key),
  KEY gestion_course_location_periods_course_index (course_key, effective_from),
  KEY gestion_course_location_periods_location_index (establishment_location_key),
  CONSTRAINT gestion_course_location_periods_course_foreign FOREIGN KEY (course_key) REFERENCES gestion_courses (course_key),
  CONSTRAINT gestion_course_location_periods_location_foreign FOREIGN KEY (establishment_location_key) REFERENCES gestion_establishment_locations (establishment_location_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Traza los cambios de curso sin borrar el periodo anterior. La matrícula
-- conserva course_key como proyección actual; el backend debe actualizar ambos
-- en la misma transacción, validar año, rangos y acceso al colegio.
CREATE TABLE gestion_enrollment_course_periods (
  enrollment_course_period_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  recorded_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (enrollment_course_period_key),
  UNIQUE KEY gestion_enrollment_course_period_start_unique (enrollment_key, effective_from),
  KEY gestion_enrollment_course_period_course_index (course_key, effective_from),
  CONSTRAINT gestion_enrollment_course_period_enrollment_foreign FOREIGN KEY (enrollment_key) REFERENCES gestion_enrollments (enrollment_key),
  CONSTRAINT gestion_enrollment_course_period_course_foreign FOREIGN KEY (course_key) REFERENCES gestion_courses (course_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Observaciones del registro. No se deben usar como repositorio libre de
-- información sensible. Ediciones y anulaciones requieren auditoría posterior.
CREATE TABLE gestion_enrollment_observations (
  enrollment_observation_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  observed_on DATE NOT NULL,
  observation_type_code VARCHAR(40) NOT NULL,
  description VARCHAR(1000) NOT NULL,
  recorded_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (enrollment_observation_key),
  KEY gestion_enrollment_observations_enrollment_index (enrollment_key, observed_on),
  CONSTRAINT gestion_enrollment_observations_enrollment_foreign FOREIGN KEY (enrollment_key) REFERENCES gestion_enrollments (enrollment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Referencia del actor sin exigir que el administrador sea funcionario.
ALTER TABLE gestion_enrollment_status_events
  ADD COLUMN recorded_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL;

-- Nombres estructurados para el mapeo EDE. given_names permanece como nombre
-- completo existente: el backend debe mantener una representación coherente.
ALTER TABLE gestion_people
  ADD COLUMN first_given_name VARCHAR(100) NULL,
  ADD COLUMN other_given_names VARCHAR(160) NULL;

-- Registro del correlativo por año, nivel y modalidad. La asignación debe
-- serializarse en el backend; no se generan números ni se asume cómo se
-- concilian los registros existentes. La versión EDE mapeará el número al
-- identificador de persona, conservando su contexto de año y matrícula.
CREATE TABLE gestion_enrollment_register_numbers (
  enrollment_register_number_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  education_level_code VARCHAR(30) NOT NULL,
  education_modality_code VARCHAR(30) NOT NULL,
  register_number INT UNSIGNED NOT NULL,
  assigned_at DATETIME(6) NOT NULL,
  assigned_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (enrollment_register_number_key),
  UNIQUE KEY gestion_enroll_register_enrollment_unique (enrollment_key),
  UNIQUE KEY gestion_enroll_register_number_unique (academic_year_key, education_level_code, education_modality_code, register_number),
  CONSTRAINT gestion_enroll_register_enrollment_fk FOREIGN KEY (enrollment_key) REFERENCES gestion_enrollments (enrollment_key),
  CONSTRAINT gestion_enroll_register_year_fk FOREIGN KEY (academic_year_key) REFERENCES gestion_academic_years (academic_year_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
