-- Comprobación de estructura en la Gestión seleccionada; no modifica datos.
SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestion_student_guardian_access';
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestion_student_guardian_access'
ORDER BY ORDINAL_POSITION;
