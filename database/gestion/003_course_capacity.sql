-- Aplicar solo a la BD Gestión previamente identificada y respaldada.
ALTER TABLE gestion_courses ADD COLUMN capacity SMALLINT UNSIGNED NULL;
