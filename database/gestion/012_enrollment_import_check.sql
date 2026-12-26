-- Solo lectura: seleccionar la BD Gestión correcta y comprobar el colegio.
SELECT DATABASE() AS base_seleccionada;
SELECT installation_id, school_uuid FROM gestion_installations;
SELECT COUNT(*) AS tabla_procedencia
FROM information_schema.tables
WHERE table_schema = DATABASE() AND table_name = 'gestion_enrollment_import_items';
SELECT index_name, non_unique, seq_in_index, column_name
FROM information_schema.statistics
WHERE table_schema = DATABASE() AND table_name = 'gestion_enrollment_import_items'
ORDER BY index_name, seq_in_index;
