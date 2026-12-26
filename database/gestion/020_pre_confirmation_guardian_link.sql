-- Ensayar en una restauración MariaDB aislada antes de aplicar a otro colegio.
-- Solo Gestión identificada y respaldada, después de 017 y la versión de 019
-- que contiene gestion_pre_guardian_link_identity_unique. No selecciona BD.
-- Las confirmaciones existentes conservan su vínculo con student_guardians.
-- Las nuevas pueden referirse a la prematrícula sin crear un estudiante aparte.
ALTER TABLE gestion_pre_enrollment_confirmations
  MODIFY COLUMN student_guardian_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN pre_guardian_link_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER student_guardian_key,
  ADD KEY gestion_pre_confirmation_link_idx (pre_guardian_link_key, pre_enrollment_key, revision_number, guardian_account_link_key),
  ADD CONSTRAINT gestion_pre_confirmation_pre_guardian_fk
    FOREIGN KEY (pre_guardian_link_key, pre_enrollment_key, revision_number, guardian_account_link_key)
    REFERENCES gestion_pre_guardian_links (pre_guardian_link_key, pre_enrollment_key, revision_number, guardian_account_link_key),
  ADD CONSTRAINT gestion_pre_confirmation_one_guardian_check CHECK
    ((student_guardian_key IS NOT NULL AND pre_guardian_link_key IS NULL)
    OR (student_guardian_key IS NULL AND pre_guardian_link_key IS NOT NULL));
