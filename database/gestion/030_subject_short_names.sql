-- Aplicar una vez en cada Gestión identificada y respaldada, después de 006.
-- NULL hace que las interfaces usen el nombre completo.
ALTER TABLE gestion_subjects ADD COLUMN short_name VARCHAR(80) NULL;
