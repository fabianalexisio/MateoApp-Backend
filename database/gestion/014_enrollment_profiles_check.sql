-- Consulta informativa. Ejecutar en la Gestión del colegio antes y después de 014.
SELECT DATABASE() AS base_seleccionada;
SELECT installation_id, school_uuid, schema_version FROM gestion_installations;
SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestion_enrollment_profiles';
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestion_enrollment_profiles' ORDER BY ORDINAL_POSITION;
