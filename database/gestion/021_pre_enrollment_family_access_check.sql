-- Ejecutar sobre la BD Gestión seleccionada; no cambia datos.
SELECT DATABASE() AS database_name;
SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestion_pre_enrollment_family_access';
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
 FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestion_pre_enrollment_family_access'
 ORDER BY ORDINAL_POSITION;
SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME
 FROM information_schema.KEY_COLUMN_USAGE
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestion_pre_enrollment_family_access';
