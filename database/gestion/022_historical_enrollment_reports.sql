-- Aplicar una sola vez en la BD Gestión del colegio verificado, con respaldo
-- restaurable. No aplicar en Catálogo ni LCD. El DDL puede quedar parcial.
-- No almacena el archivo original ni crea matrículas operativas.
CREATE TABLE gestion_historical_enrollment_reports (
  report_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  school_year SMALLINT UNSIGNED NOT NULL,
  source_system VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_sha256 BINARY(32) NOT NULL,
  identity_key_version VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  record_count INT UNSIGNED NOT NULL,
  imported_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  imported_at DATETIME(6) NOT NULL,
  PRIMARY KEY (report_key),
  UNIQUE KEY gestion_historical_report_source_unique (school_year, source_system, source_sha256),
  KEY gestion_historical_report_year_index (school_year, imported_at, report_key),
  CONSTRAINT gestion_historical_report_year_check CHECK (school_year BETWEEN 1900 AND 9999)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_historical_enrollment_rows (
  report_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_row_number INT UNSIGNED NOT NULL,
  student_token BINARY(32) NOT NULL,
  education_type_code VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  grade_code VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  grade_label VARCHAR(120) NOT NULL,
  course_letter VARCHAR(16) NOT NULL,
  gender_code VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  birth_year SMALLINT UNSIGNED DEFAULT NULL,
  joined_on DATE DEFAULT NULL,
  withdrawn_on DATE DEFAULT NULL,
  attendance_percent DECIMAL(5,2) DEFAULT NULL,
  final_average DECIMAL(4,2) DEFAULT NULL,
  PRIMARY KEY (report_key, source_row_number),
  KEY gestion_historical_rows_student_index (student_token, report_key),
  CONSTRAINT gestion_historical_rows_report_fk FOREIGN KEY (report_key)
    REFERENCES gestion_historical_enrollment_reports (report_key),
  CONSTRAINT gestion_historical_rows_number_check CHECK (source_row_number > 0),
  CONSTRAINT gestion_historical_rows_attendance_check CHECK (attendance_percent IS NULL OR attendance_percent BETWEEN 0 AND 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
