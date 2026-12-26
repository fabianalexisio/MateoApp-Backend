-- Aplicar una sola vez a Gestión, tras identificar el colegio y respaldar.
-- Esta tabla solo registra procedencia; no importa datos ni asigna folios.
CREATE TABLE gestion_enrollment_import_items (
  import_item_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  batch_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_system VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_id VARCHAR(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  imported_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  imported_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (import_item_key),
  UNIQUE KEY gestion_import_source_year_unique (source_system, source_id, academic_year_key),
  UNIQUE KEY gestion_import_enrollment_unique (enrollment_key),
  KEY gestion_import_batch_index (batch_key),
  CONSTRAINT gestion_import_year_fk FOREIGN KEY (academic_year_key) REFERENCES gestion_academic_years (academic_year_key),
  CONSTRAINT gestion_import_enrollment_fk FOREIGN KEY (enrollment_key) REFERENCES gestion_enrollments (enrollment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
