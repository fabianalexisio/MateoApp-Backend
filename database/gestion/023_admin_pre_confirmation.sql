-- Aplicar solo en una base Gestión identificada, después de 020 y con respaldo restaurable.
-- Ensayar primero en una copia de la base y verificar la versión de MariaDB.
ALTER TABLE gestion_pre_enrollment_confirmations
  DROP CONSTRAINT gestion_pre_confirmation_one_guardian_check,
  MODIFY COLUMN guardian_account_link_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD CONSTRAINT gestion_pre_confirmation_origin_check CHECK (
    (guardian_account_link_key IS NULL AND student_guardian_key IS NULL AND pre_guardian_link_key IS NULL)
    OR (guardian_account_link_key IS NOT NULL AND
      ((student_guardian_key IS NOT NULL AND pre_guardian_link_key IS NULL)
       OR (student_guardian_key IS NULL AND pre_guardian_link_key IS NOT NULL)))
  );
