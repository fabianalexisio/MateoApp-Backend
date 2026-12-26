-- Solo lectura: seleccionar previamente la BD LCD correcta.
SELECT DATABASE() AS base_seleccionada;
SELECT expected.table_name, CASE WHEN actual.table_name IS NULL THEN 'FALTA' ELSE 'OK' END AS estado
FROM (
 SELECT 'lcd_people' AS table_name UNION ALL SELECT 'lcd_courses' UNION ALL
 SELECT 'lcd_establishment_locations' UNION ALL SELECT 'lcd_enrollments' UNION ALL
 SELECT 'lcd_academic_years'
) expected LEFT JOIN information_schema.tables actual
 ON actual.table_schema=DATABASE() AND actual.table_name=expected.table_name
ORDER BY expected.table_name;
-- Ambas consultas deben devolver cero filas antes de intentar la migración.
SELECT table_name FROM information_schema.tables
WHERE table_schema=DATABASE() AND table_name IN (
 'lcd_course_location_periods','lcd_enrollment_course_periods',
 'lcd_enrollment_observations','lcd_enrollment_register_numbers');
SELECT table_name, column_name FROM information_schema.columns
WHERE table_schema=DATABASE() AND (
 (table_name='lcd_people' AND column_name IN ('first_given_name','other_given_names')) OR
 (table_name='lcd_enrollments' AND column_name IN ('enrolled_on','enrollment_kind_code')));
