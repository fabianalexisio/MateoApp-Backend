-- Solo lectura. Seleccionar primero la BD Gestión del colegio correcto.
-- No ejecuta 010 ni reemplaza el respaldo o la revisión del esquema real.
SELECT DATABASE() AS base_seleccionada;

SELECT required.table_name,
       CASE WHEN actual.table_name IS NULL THEN 'FALTA' ELSE 'OK' END AS estado
FROM (
  SELECT 'gestion_enrollments' AS table_name UNION ALL
  SELECT 'gestion_courses' UNION ALL
  SELECT 'gestion_academic_years' UNION ALL
  SELECT 'gestion_establishment_locations' UNION ALL
  SELECT 'gestion_enrollment_status_events' UNION ALL
  SELECT 'gestion_person_identifiers' UNION ALL
  SELECT 'gestion_students' UNION ALL
  SELECT 'gestion_people'
) AS required
LEFT JOIN information_schema.tables AS actual
  ON actual.table_schema = DATABASE() AND actual.table_name = required.table_name
ORDER BY required.table_name;

-- Todas deben dar cero antes de intentar la actualización.
SELECT table_name, column_name
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND ((table_name = 'gestion_enrollments' AND column_name IN ('enrolled_on', 'enrollment_kind_code', 'recorded_by_platform_user_uuid'))
    OR (table_name = 'gestion_enrollment_status_events' AND column_name = 'recorded_by_platform_user_uuid')
    OR (table_name = 'gestion_people' AND column_name IN ('first_given_name', 'other_given_names')));

SELECT table_name
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name IN ('gestion_course_location_periods', 'gestion_enrollment_course_periods', 'gestion_enrollment_observations', 'gestion_enrollment_register_numbers');

-- Conteos agregados; no muestra nombres ni identificadores de estudiantes.
SELECT COUNT(*) AS total_matriculas,
       COALESCE(SUM(CASE WHEN enrollment_number IS NULL THEN 1 ELSE 0 END), 0) AS sin_numero,
       COALESCE(SUM(CASE WHEN ended_on IS NOT NULL AND (exit_reason IS NULL OR TRIM(exit_reason) = '') THEN 1 ELSE 0 END), 0) AS con_fecha_fin_sin_motivo
FROM gestion_enrollments;

SELECT COUNT(*) AS grupos_estudiante_ano_con_varias_filas
FROM (
  SELECT academic_year_key, student_key
  FROM gestion_enrollments
  GROUP BY academic_year_key, student_key
  HAVING COUNT(*) > 1
) AS groups_found;

SELECT COUNT(*) AS matriculas_con_curso_de_otro_ano
FROM gestion_enrollments AS e
JOIN gestion_courses AS c ON c.course_key = e.course_key
WHERE e.academic_year_key <> c.academic_year_key;
