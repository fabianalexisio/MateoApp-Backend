-- Aplicar únicamente a una BD Gestión identificada y respaldada, después de
-- 017-020. La ausencia de una fila equivale a acceso familiar desactivado.
CREATE TABLE gestion_pre_enrollment_family_access (
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  is_enabled TINYINT(1) NOT NULL DEFAULT 0,
  updated_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  updated_at DATETIME(6) NOT NULL,
  PRIMARY KEY (academic_year_key),
  CONSTRAINT gestion_pre_family_access_year_fk FOREIGN KEY (academic_year_key)
    REFERENCES gestion_academic_years (academic_year_key),
  CONSTRAINT gestion_pre_family_access_enabled_check CHECK (is_enabled IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
