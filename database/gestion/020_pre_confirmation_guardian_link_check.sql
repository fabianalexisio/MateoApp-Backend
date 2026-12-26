-- Solo lectura; seleccionar antes la base Gestión que se está comprobando.
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'gestion_pre_enrollment_confirmations'
  AND COLUMN_NAME IN ('student_guardian_key', 'pre_guardian_link_key')
ORDER BY ORDINAL_POSITION;

SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME, ORDINAL_POSITION
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'gestion_pre_enrollment_confirmations'
  AND CONSTRAINT_NAME IN ('gestion_pre_confirmation_guardian_fk', 'gestion_pre_confirmation_pre_guardian_fk')
ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION;

SELECT CONSTRAINT_NAME, CONSTRAINT_TYPE
FROM information_schema.TABLE_CONSTRAINTS
WHERE CONSTRAINT_SCHEMA = DATABASE()
  AND TABLE_NAME = 'gestion_pre_enrollment_confirmations'
  AND CONSTRAINT_NAME = 'gestion_pre_confirmation_one_guardian_check';
