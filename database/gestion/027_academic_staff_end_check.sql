SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'gestion_academic_years'
  AND COLUMN_NAME IN ('staff_starts_on', 'staff_ends_on');
