-- Aplicar solo a Gestión identificada y respaldada, después de 024.
-- Una exclusión afecta a una cuenta y un estudiante; no revoca la cuenta.
CREATE TABLE gestion_student_guardian_access (
  student_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  changed_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  changed_at DATETIME(6) NOT NULL,
  PRIMARY KEY (student_key, platform_user_uuid),
  KEY gestion_student_guardian_access_account_idx (platform_user_uuid, status),
  CONSTRAINT gestion_student_guardian_access_student_fk FOREIGN KEY (student_key) REFERENCES gestion_students (student_key),
  CONSTRAINT gestion_student_guardian_access_status_check CHECK (status IN ('blocked', 'allowed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
