-- Aplicar en cada BD Gestión verificada y respaldada. Requiere la línea base.
-- No elimina asignaturas ni asignaciones existentes. Verificar previamente que
-- no existan la columna ni la tabla; el DDL puede quedar parcialmente aplicado.
ALTER TABLE gestion_subjects ADD COLUMN color_hex CHAR(7) NULL;

CREATE TABLE gestion_course_subjects (
  course_subject_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  subject_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (course_subject_key),
  UNIQUE KEY gestion_course_subjects_pair_unique (course_key, subject_key),
  KEY gestion_course_subjects_subject_index (subject_key),
  CONSTRAINT gestion_course_subjects_course_foreign FOREIGN KEY (course_key) REFERENCES gestion_courses (course_key) ON DELETE RESTRICT,
  CONSTRAINT gestion_course_subjects_subject_foreign FOREIGN KEY (subject_key) REFERENCES gestion_subjects (subject_key) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
