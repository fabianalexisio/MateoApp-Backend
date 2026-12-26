-- Vínculos explícitos de cuentas ya verificadas con prematrículas.
-- No concede acceso por sí solo: validar también la membresía y la revisión.
CREATE TABLE gestion_pre_guardian_links (
  pre_guardian_link_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  pre_enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  revision_number INT UNSIGNED NOT NULL,
  guardian_account_link_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  status VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  linked_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  linked_at DATETIME(6) NOT NULL,
  revoked_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  revoked_at DATETIME(6) NULL,
  PRIMARY KEY (pre_guardian_link_key),
  UNIQUE KEY gestion_pre_guardian_link_identity_unique (pre_guardian_link_key, pre_enrollment_key, revision_number, guardian_account_link_key),
  KEY gestion_pre_guardian_links_pre_idx (pre_enrollment_key, status),
  KEY gestion_pre_guardian_links_account_idx (guardian_account_link_key, status),
  CONSTRAINT gestion_pre_guardian_links_revision_fk FOREIGN KEY (pre_enrollment_key, revision_number)
    REFERENCES gestion_pre_enrollment_revisions (pre_enrollment_key, revision_number),
  CONSTRAINT gestion_pre_guardian_links_account_fk FOREIGN KEY (guardian_account_link_key)
    REFERENCES gestion_guardian_account_links (guardian_account_link_key),
  CONSTRAINT gestion_pre_guardian_links_status_check CHECK
    ((status = 'active' AND revoked_at IS NULL AND revoked_by_platform_user_uuid IS NULL)
    OR (status = 'revoked' AND revoked_at IS NOT NULL AND revoked_by_platform_user_uuid IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
