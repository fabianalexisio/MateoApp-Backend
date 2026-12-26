-- Horarios de clases para una BD Gestión identificada y respaldada.
-- Requiere la línea base y las actualizaciones académicas 003 a 008.
-- Aplicar una sola vez; no usar en Catálogo ni LCD. No contiene datos.
-- El DDL de MariaDB puede quedar aplicado parcialmente ante errores.

CREATE TABLE gestion_schedule_templates (
  schedule_template_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  name VARCHAR(120) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (schedule_template_key),
  UNIQUE KEY gestion_schedule_template_year_name_unique (academic_year_key, name),
  CONSTRAINT gestion_schedule_template_year_fk FOREIGN KEY (academic_year_key)
    REFERENCES gestion_academic_years (academic_year_key) ON DELETE RESTRICT,
  CONSTRAINT gestion_schedule_template_active_check CHECK (is_active IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_schedule_template_blocks (
  schedule_template_block_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  schedule_template_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  weekday TINYINT UNSIGNED NOT NULL,
  block_order SMALLINT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  block_type VARCHAR(20) NOT NULL,
  starts_at TIME NOT NULL,
  ends_at TIME NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (schedule_template_block_key),
  UNIQUE KEY gestion_schedule_block_day_order_unique (schedule_template_key, weekday, block_order),
  KEY gestion_schedule_block_time_index (schedule_template_key, weekday, starts_at, ends_at),
  CONSTRAINT gestion_schedule_block_template_fk FOREIGN KEY (schedule_template_key)
    REFERENCES gestion_schedule_templates (schedule_template_key) ON DELETE RESTRICT,
  CONSTRAINT gestion_schedule_block_weekday_check CHECK (weekday BETWEEN 1 AND 7),
  CONSTRAINT gestion_schedule_block_order_check CHECK (block_order > 0),
  CONSTRAINT gestion_schedule_block_type_check CHECK (block_type IN ('class', 'break', 'meal', 'other')),
  CONSTRAINT gestion_schedule_block_time_check CHECK (starts_at >= '00:00:00' AND ends_at <= '23:59:59' AND starts_at < ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_course_schedule_templates (
  course_schedule_template_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  schedule_template_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (course_schedule_template_key),
  UNIQUE KEY gestion_course_template_from_unique (course_key, effective_from),
  KEY gestion_course_template_template_index (schedule_template_key),
  CONSTRAINT gestion_course_template_course_fk FOREIGN KEY (course_key)
    REFERENCES gestion_courses (course_key) ON DELETE RESTRICT,
  CONSTRAINT gestion_course_template_template_fk FOREIGN KEY (schedule_template_key)
    REFERENCES gestion_schedule_templates (schedule_template_key) ON DELETE RESTRICT,
  CONSTRAINT gestion_course_template_dates_check CHECK (effective_until IS NULL OR effective_until >= effective_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_schedule_versions (
  schedule_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  name VARCHAR(120) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'draft',
  effective_from DATE NULL,
  effective_until DATE NULL,
  revision INT UNSIGNED NOT NULL DEFAULT 1,
  published_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (schedule_version_key),
  KEY gestion_schedule_version_year_dates_index (academic_year_key, status, effective_from, effective_until),
  CONSTRAINT gestion_schedule_version_year_fk FOREIGN KEY (academic_year_key)
    REFERENCES gestion_academic_years (academic_year_key) ON DELETE RESTRICT,
  CONSTRAINT gestion_schedule_version_status_check CHECK (status IN ('draft', 'published', 'archived')),
  CONSTRAINT gestion_schedule_version_dates_check CHECK (effective_until IS NULL OR effective_from IS NULL OR effective_until >= effective_from),
  CONSTRAINT gestion_schedule_version_published_check CHECK (status <> 'published' OR (effective_from IS NOT NULL AND published_at IS NOT NULL)),
  CONSTRAINT gestion_schedule_version_revision_check CHECK (revision > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_schedule_version_courses (
  schedule_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (schedule_version_key, course_key),
  KEY gestion_schedule_version_course_index (course_key, schedule_version_key),
  CONSTRAINT gestion_schedule_vcourse_version_fk FOREIGN KEY (schedule_version_key)
    REFERENCES gestion_schedule_versions (schedule_version_key) ON DELETE RESTRICT,
  CONSTRAINT gestion_schedule_vcourse_course_fk FOREIGN KEY (course_key)
    REFERENCES gestion_courses (course_key) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_schedule_activities (
  schedule_activity_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  schedule_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  subject_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  activity_type VARCHAR(20) NOT NULL DEFAULT 'class',
  title VARCHAR(160) NULL,
  weekday TINYINT UNSIGNED NOT NULL,
  starts_at TIME NOT NULL,
  ends_at TIME NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (schedule_activity_key),
  UNIQUE KEY gestion_schedule_activity_version_unique (schedule_activity_key, schedule_version_key),
  KEY gestion_schedule_activity_time_index (schedule_version_key, weekday, starts_at, ends_at),
  KEY gestion_schedule_activity_subject_index (subject_key),
  CONSTRAINT gestion_schedule_activity_version_fk FOREIGN KEY (schedule_version_key)
    REFERENCES gestion_schedule_versions (schedule_version_key) ON DELETE RESTRICT,
  CONSTRAINT gestion_schedule_activity_subject_fk FOREIGN KEY (subject_key)
    REFERENCES gestion_subjects (subject_key) ON DELETE RESTRICT,
  CONSTRAINT gestion_schedule_activity_weekday_check CHECK (weekday BETWEEN 1 AND 7),
  CONSTRAINT gestion_schedule_activity_type_check CHECK (activity_type IN ('class', 'support', 'other')),
  CONSTRAINT gestion_schedule_activity_time_check CHECK (starts_at >= '00:00:00' AND ends_at <= '23:59:59' AND starts_at < ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_schedule_activity_courses (
  schedule_activity_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  schedule_version_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (schedule_activity_key, course_key),
  KEY gestion_schedule_activity_course_version_index (schedule_version_key, course_key),
  KEY gestion_schedule_activity_course_index (course_key, schedule_activity_key),
  CONSTRAINT gestion_schedule_acourse_activity_fk FOREIGN KEY (schedule_activity_key, schedule_version_key)
    REFERENCES gestion_schedule_activities (schedule_activity_key, schedule_version_key) ON DELETE RESTRICT,
  CONSTRAINT gestion_schedule_acourse_vcourse_fk FOREIGN KEY (schedule_version_key, course_key)
    REFERENCES gestion_schedule_version_courses (schedule_version_key, course_key) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_schedule_activity_staff (
  schedule_activity_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  role_code VARCHAR(40) NOT NULL,
  PRIMARY KEY (schedule_activity_key, staff_key, role_code),
  KEY gestion_schedule_activity_staff_index (staff_key, schedule_activity_key),
  CONSTRAINT gestion_schedule_astaff_activity_fk FOREIGN KEY (schedule_activity_key)
    REFERENCES gestion_schedule_activities (schedule_activity_key) ON DELETE RESTRICT,
  CONSTRAINT gestion_schedule_astaff_staff_fk FOREIGN KEY (staff_key)
    REFERENCES gestion_staff (staff_key) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
