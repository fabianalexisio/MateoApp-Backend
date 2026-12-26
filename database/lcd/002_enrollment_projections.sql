-- MIGRACIÓN PREPARADA: pendiente de prueba en MariaDB/MySQL aislado y de
-- revisión del contrato de sincronización y mapeo EDE. No aplicar todavía.
-- Solo para la BD LCD identificada del colegio; no modifica Gestión ni catálogo.
-- DDL puede confirmarse por separado. Detenerse si falla una sentencia.
ALTER TABLE lcd_people
  ADD COLUMN first_given_name VARCHAR(100) NULL,
  ADD COLUMN other_given_names VARCHAR(160) NULL;

ALTER TABLE lcd_enrollments
  ADD COLUMN enrolled_on DATE NULL,
  ADD COLUMN enrollment_kind_code VARCHAR(30) NULL;

-- Proyecciones sincronizadas desde Gestión. No son hechos oficiales editables
-- ni sustituyen el control de versiones y firmas para registros LCD.
CREATE TABLE lcd_course_location_periods (
  course_location_period_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  establishment_location_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  PRIMARY KEY (course_location_period_key),
  UNIQUE KEY lcd_course_location_source_unique (source_key),
  KEY lcd_course_location_periods_course_index (course_key, effective_from),
  CONSTRAINT lcd_course_location_periods_course_fk FOREIGN KEY (course_key) REFERENCES lcd_courses (course_key),
  CONSTRAINT lcd_course_location_periods_location_fk FOREIGN KEY (establishment_location_key) REFERENCES lcd_establishment_locations (establishment_location_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_enrollment_course_periods (
  enrollment_course_period_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  PRIMARY KEY (enrollment_course_period_key),
  UNIQUE KEY lcd_enrollment_course_source_unique (source_key),
  KEY lcd_enrollment_course_period_enrollment_index (enrollment_key, effective_from),
  CONSTRAINT lcd_enrollment_course_period_enrollment_fk FOREIGN KEY (enrollment_key) REFERENCES lcd_enrollments (enrollment_key),
  CONSTRAINT lcd_enrollment_course_period_course_fk FOREIGN KEY (course_key) REFERENCES lcd_courses (course_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_enrollment_observations (
  enrollment_observation_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  observed_on DATE NOT NULL,
  observation_type_code VARCHAR(40) NOT NULL,
  description VARCHAR(1000) NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  PRIMARY KEY (enrollment_observation_key),
  UNIQUE KEY lcd_enrollment_observation_source_unique (source_key),
  KEY lcd_enrollment_observations_enrollment_index (enrollment_key, observed_on),
  CONSTRAINT lcd_enrollment_observations_enrollment_fk FOREIGN KEY (enrollment_key) REFERENCES lcd_enrollments (enrollment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lcd_enrollment_register_numbers (
  enrollment_register_number_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  education_level_code VARCHAR(30) NOT NULL,
  education_modality_code VARCHAR(30) NOT NULL,
  register_number INT UNSIGNED NOT NULL,
  source_version BIGINT UNSIGNED NOT NULL,
  synchronized_at DATETIME(6) NOT NULL,
  PRIMARY KEY (enrollment_register_number_key),
  UNIQUE KEY lcd_enroll_register_source_unique (source_key),
  UNIQUE KEY lcd_enroll_register_enrollment_unique (enrollment_key),
  UNIQUE KEY lcd_enroll_register_number_unique (academic_year_key, education_level_code, education_modality_code, register_number),
  CONSTRAINT lcd_enroll_register_enrollment_fk FOREIGN KEY (enrollment_key) REFERENCES lcd_enrollments (enrollment_key),
  CONSTRAINT lcd_enroll_register_year_fk FOREIGN KEY (academic_year_key) REFERENCES lcd_academic_years (academic_year_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
