-- Prematrícula: aplicar una sola vez, únicamente a una base Gestión identificada,
-- después de las comprobaciones y de un respaldo restaurable. No aplica a LCD.
-- El backend debe autorizar, validar y auditar cada operación; estas tablas no
-- habilitan acceso ni crean matrículas por sí mismas.
CREATE TABLE gestion_pre_enrollments (
  pre_enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  student_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  source_system VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_id VARCHAR(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  source_course_label VARCHAR(120) NULL,
  source_enrolled_on DATE NULL,
  status VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
  formalized_enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  created_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (pre_enrollment_key),
  UNIQUE KEY gestion_pre_source_year_unique (academic_year_key, source_system, source_id),
  UNIQUE KEY gestion_pre_student_year_unique (academic_year_key, student_key),
  UNIQUE KEY gestion_pre_formalized_unique (formalized_enrollment_key),
  KEY gestion_pre_year_course_status_idx (academic_year_key, course_key, status),
  CONSTRAINT gestion_pre_year_fk FOREIGN KEY (academic_year_key) REFERENCES gestion_academic_years (academic_year_key),
  CONSTRAINT gestion_pre_course_fk FOREIGN KEY (course_key) REFERENCES gestion_courses (course_key),
  CONSTRAINT gestion_pre_student_fk FOREIGN KEY (student_key) REFERENCES gestion_students (student_key),
  CONSTRAINT gestion_pre_enrollment_fk FOREIGN KEY (formalized_enrollment_key) REFERENCES gestion_enrollments (enrollment_key),
  CONSTRAINT gestion_pre_status_check CHECK (status IN ('pending','in_review','formalized','not_continuing')),
  CONSTRAINT gestion_pre_formalized_check CHECK ((status = 'formalized' AND formalized_enrollment_key IS NOT NULL) OR (status <> 'formalized' AND formalized_enrollment_key IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Versiones inmutables cifradas y autenticadas de la ficha. El backend debe
-- usar claves fuera de la BD, control de acceso por finalidad y auditoría.
CREATE TABLE gestion_pre_enrollment_revisions (
  pre_enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  revision_number INT UNSIGNED NOT NULL,
  payload_ciphertext LONGBLOB NOT NULL,
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  encryption_key_version VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  recorded_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (pre_enrollment_key, revision_number),
  CONSTRAINT gestion_pre_revision_pre_fk FOREIGN KEY (pre_enrollment_key) REFERENCES gestion_pre_enrollments (pre_enrollment_key),
  CONSTRAINT gestion_pre_revision_number_check CHECK (revision_number > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- El vínculo solo documenta una relación; no concede acceso por sí mismo.
-- La autorización debe comprobar además cuenta, colegio, estado, vigencia y
-- vínculo del apoderado con el estudiante en cada solicitud.
CREATE TABLE gestion_guardian_account_links (
  guardian_account_link_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  guardian_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  status VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  verified_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  verified_at DATETIME(6) NOT NULL,
  revoked_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (guardian_account_link_key),
  UNIQUE KEY gestion_guardian_account_pair_unique (guardian_key, platform_user_uuid),
  KEY gestion_guardian_account_user_idx (platform_user_uuid, status),
  CONSTRAINT gestion_guardian_account_guardian_fk FOREIGN KEY (guardian_key) REFERENCES gestion_guardians (guardian_key),
  CONSTRAINT gestion_guardian_account_status_check CHECK ((status = 'active' AND revoked_at IS NULL) OR (status = 'revoked' AND revoked_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_pre_enrollment_confirmations (
  pre_confirmation_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  pre_enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  revision_number INT UNSIGNED NOT NULL,
  guardian_account_link_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  student_guardian_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  confirmed_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  confirmed_at DATETIME(6) NOT NULL,
  PRIMARY KEY (pre_confirmation_key),
  UNIQUE KEY gestion_pre_confirmation_revision_unique (pre_enrollment_key, revision_number),
  CONSTRAINT gestion_pre_confirmation_revision_fk FOREIGN KEY (pre_enrollment_key, revision_number) REFERENCES gestion_pre_enrollment_revisions (pre_enrollment_key, revision_number),
  CONSTRAINT gestion_pre_confirmation_account_fk FOREIGN KEY (guardian_account_link_key) REFERENCES gestion_guardian_account_links (guardian_account_link_key),
  CONSTRAINT gestion_pre_confirmation_guardian_fk FOREIGN KEY (student_guardian_key) REFERENCES gestion_student_guardians (student_guardian_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_pre_enrollment_events (
  pre_event_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  pre_enrollment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_code VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  actor_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (pre_event_key),
  KEY gestion_pre_event_pre_time_idx (pre_enrollment_key, occurred_at),
  CONSTRAINT gestion_pre_event_pre_fk FOREIGN KEY (pre_enrollment_key) REFERENCES gestion_pre_enrollments (pre_enrollment_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
