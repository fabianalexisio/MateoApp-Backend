-- Solo lectura: comprobar después de importar 002 en la BD LCD correcta.
SELECT DATABASE() AS base_seleccionada;
SELECT expected.table_name, CASE WHEN actual.table_name IS NULL THEN 'FALTA' ELSE 'OK' END AS estado
FROM (
 SELECT 'lcd_course_location_periods' AS table_name UNION ALL
 SELECT 'lcd_enrollment_course_periods' UNION ALL
 SELECT 'lcd_enrollment_observations' UNION ALL
 SELECT 'lcd_enrollment_register_numbers'
) expected LEFT JOIN information_schema.tables actual
 ON actual.table_schema=DATABASE() AND actual.table_name=expected.table_name
ORDER BY expected.table_name;
SELECT expected.table_name, expected.column_name,
       CASE WHEN actual.column_name IS NULL THEN 'FALTA' ELSE 'OK' END AS estado
FROM (
 SELECT 'lcd_enrollments' AS table_name, 'enrolled_on' AS column_name UNION ALL
 SELECT 'lcd_enrollments','enrollment_kind_code' UNION ALL
 SELECT 'lcd_people','first_given_name' UNION ALL
 SELECT 'lcd_people','other_given_names'
) expected LEFT JOIN information_schema.columns actual
 ON actual.table_schema=DATABASE() AND actual.table_name=expected.table_name AND actual.column_name=expected.column_name
ORDER BY expected.table_name, expected.column_name;
SELECT COUNT(*) AS claves_foraneas_nuevas
FROM information_schema.referential_constraints
WHERE constraint_schema=DATABASE() AND table_name IN (
 'lcd_course_location_periods','lcd_enrollment_course_periods',
 'lcd_enrollment_observations','lcd_enrollment_register_numbers');
