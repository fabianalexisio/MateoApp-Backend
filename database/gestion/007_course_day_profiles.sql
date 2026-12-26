-- Aplicar solo a una BD Gestión identificada y con respaldo restaurable.
-- No traduce ni modifica el campo libre de jornada de los cursos existentes.
CREATE TABLE gestion_course_day_profiles (
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  day_type VARCHAR(20) NULL,
  session_code VARCHAR(20) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (course_key),
  CONSTRAINT gestion_course_day_profiles_course_foreign FOREIGN KEY (course_key)
    REFERENCES gestion_courses (course_key) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
