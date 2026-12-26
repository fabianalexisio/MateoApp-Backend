-- Aplicar una vez en la Gestión verificada de cada colegio, tras respaldo.
-- Valores declarados: no son códigos EDE ni se infieren de la matrícula.
CREATE TABLE gestion_enrollment_profiles (
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  declared_sex VARCHAR(30) NULL,
  declared_nationality VARCHAR(100) NULL,
  declared_commune VARCHAR(100) NULL,
  previous_school VARCHAR(160) NULL,
  lives_with VARCHAR(160) NULL,
  sibling_count SMALLINT UNSIGNED NULL,
  siblings_courses VARCHAR(160) NULL,
  is_new_student TINYINT(1) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (enrollment_key),
  CONSTRAINT gestion_enrollment_profiles_enrollment_fk FOREIGN KEY (enrollment_key) REFERENCES gestion_enrollments (enrollment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
