-- Aplicar una vez a cada Gestión identificada y respaldada, después de 006.
-- No modifica ni clasifica las asignaturas existentes como Parvularia.
ALTER TABLE gestion_subjects
  ADD COLUMN curriculum_scope VARCHAR(20) NOT NULL DEFAULT 'general';

CREATE TABLE gestion_preschool_subject_nuclei (
  subject_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  nucleus_code VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (subject_key, nucleus_code),
  CONSTRAINT gestion_preschool_nuclei_subject_foreign
    FOREIGN KEY (subject_key) REFERENCES gestion_subjects (subject_key) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
