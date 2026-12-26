-- Aplicar en Gestión únicamente después de respaldar y verificar el colegio.
CREATE TABLE gestion_health_record_revisions (
  health_revision_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  student_health_record_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  payload_ciphertext LONGBLOB NOT NULL,
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  encryption_key_version VARCHAR(40) NOT NULL,
  replaced_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  replaced_at DATETIME(6) NOT NULL,
  PRIMARY KEY (health_revision_key),
  KEY gestion_health_revision_record_index (student_health_record_key, replaced_at),
  CONSTRAINT gestion_health_revision_record_fk FOREIGN KEY (student_health_record_key) REFERENCES gestion_student_health_records (student_health_record_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
