-- Aplicar una vez en cada Gestión identificada, después de 006.
-- Las transiciones registradas a partir de esta actualización permiten
-- consultar el estado de una asignatura por fecha; no reconstruyen cambios anteriores.
CREATE TABLE gestion_course_subject_status_events (
  status_event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  status_event_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_subject_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  changed_on DATE NOT NULL,
  previous_is_active TINYINT(1) NOT NULL,
  is_active TINYINT(1) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (status_event_id),
  UNIQUE KEY gestion_course_subject_status_key_unique (status_event_key),
  KEY gestion_course_subject_status_lookup (course_subject_key, changed_on, status_event_id),
  CONSTRAINT gestion_course_subject_status_link_fk FOREIGN KEY (course_subject_key)
    REFERENCES gestion_course_subjects (course_subject_key) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
