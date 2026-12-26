-- Revisiones del apoderado principal importado. Aplicar una vez a Gestión
-- identificada, tras verificar respaldo restaurable. No crea cuentas ni concede acceso.
CREATE TABLE gestion_pre_guardian_reviews (
  pre_enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  revision_number INT UNSIGNED NOT NULL,
  reviewed_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reviewed_at DATETIME(6) NOT NULL,
  PRIMARY KEY (pre_enrollment_key, revision_number),
  CONSTRAINT gestion_pre_guardian_review_revision_fk FOREIGN KEY (pre_enrollment_key, revision_number)
    REFERENCES gestion_pre_enrollment_revisions (pre_enrollment_key, revision_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
