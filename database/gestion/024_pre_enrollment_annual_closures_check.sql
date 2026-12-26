-- Comprobación de estructura, sin cambiar datos.
SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestion_pre_enrollment_annual_closures';
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestion_pre_enrollment_annual_closures'
ORDER BY ORDINAL_POSITION;
