-- Ejecutar solo en Gestión verificada y respaldada, después de 017-023.
CREATE TABLE gestion_pre_enrollment_annual_closures (
  destination_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  closed_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  closed_at DATETIME(6) NOT NULL,
  reopened_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  reopened_at DATETIME(6) NULL,
  PRIMARY KEY (destination_year_key),
  UNIQUE KEY gestion_pre_closure_source_unique (source_year_key),
  CONSTRAINT gestion_pre_closure_destination_fk FOREIGN KEY (destination_year_key) REFERENCES gestion_academic_years (academic_year_key),
  CONSTRAINT gestion_pre_closure_source_fk FOREIGN KEY (source_year_key) REFERENCES gestion_academic_years (academic_year_key),
  CONSTRAINT gestion_pre_closure_status_check CHECK (
    (status = 'closed' AND reopened_by_platform_user_uuid IS NULL AND reopened_at IS NULL)
    OR (status = 'reopened' AND reopened_by_platform_user_uuid IS NOT NULL AND reopened_at IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
