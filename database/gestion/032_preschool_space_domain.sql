-- Aplicar una vez en cada Gestión identificada y respaldada, después de 028.
-- Los espacios anteriores conservan NULL hasta que se revise su ámbito.
ALTER TABLE gestion_subjects ADD COLUMN preschool_domain_code VARCHAR(24) NULL;
