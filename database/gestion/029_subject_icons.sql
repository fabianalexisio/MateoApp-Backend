-- Aplicar una vez en cada Gestión identificada y respaldada, después de 006.
-- NULL conserva la selección automática basada en el nombre.
ALTER TABLE gestion_subjects ADD COLUMN icon_key VARCHAR(32) NULL;
