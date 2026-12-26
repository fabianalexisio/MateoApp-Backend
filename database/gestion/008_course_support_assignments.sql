-- Aplicar únicamente a una BD Gestión identificada y con respaldo restaurable.
-- Las jefaturas y asignaciones de asignatura se mantienen en sus tablas existentes.
CREATE TABLE gestion_course_support_assignments (
  course_support_assignment_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  course_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  role_code VARCHAR(40) NOT NULL,
  effective_from DATE NOT NULL,
  effective_until DATE NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (course_support_assignment_key),
  UNIQUE KEY gestion_course_support_period_unique (course_key, staff_key, role_code, effective_from),
  KEY gestion_course_support_staff_index (staff_key),
  CONSTRAINT gestion_course_support_course_foreign FOREIGN KEY (course_key)
    REFERENCES gestion_courses (course_key) ON DELETE RESTRICT,
  CONSTRAINT gestion_course_support_staff_foreign FOREIGN KEY (staff_key)
    REFERENCES gestion_staff (staff_key) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
