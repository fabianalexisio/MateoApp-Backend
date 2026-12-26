-- Ejecutar en la base Gestión del colegio, antes y después de la migración.
SELECT DATABASE() AS base_seleccionada;
SELECT installation_id, school_uuid, schema_version FROM gestion_installations;
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'gestion_enrollment_import_items'
  AND COLUMN_NAME = 'enrollment_date_origin';
