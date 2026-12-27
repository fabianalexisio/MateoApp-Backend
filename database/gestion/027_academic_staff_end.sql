-- Aplicar una vez a cada Gestión identificada y respaldada, después de 026.
-- No asigna fechas a años existentes.
ALTER TABLE gestion_academic_years
  ADD COLUMN staff_ends_on DATE NULL AFTER staff_starts_on;
