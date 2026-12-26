-- Inspección de solo lectura: verificar destino, motores, columnas, índices y FK.
SELECT DATABASE() AS database_name;
SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN
 ('gestion_historical_enrollment_reports', 'gestion_historical_enrollment_rows') ORDER BY TABLE_NAME;
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN
 ('gestion_historical_enrollment_reports', 'gestion_historical_enrollment_rows') ORDER BY TABLE_NAME, ORDINAL_POSITION;
SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN
 ('gestion_historical_enrollment_reports', 'gestion_historical_enrollment_rows') ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;
SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
 FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN
 ('gestion_historical_enrollment_reports', 'gestion_historical_enrollment_rows') AND REFERENCED_TABLE_NAME IS NOT NULL;
SELECT TABLE_NAME, CONSTRAINT_NAME, CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN
 ('gestion_historical_enrollment_reports', 'gestion_historical_enrollment_rows') ORDER BY TABLE_NAME, CONSTRAINT_NAME;
