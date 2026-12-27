-- Ejecutar en la base Gestión identificada, después de aplicar 026.
SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'gestion_academic_years'
  AND COLUMN_NAME = 'staff_starts_on';
