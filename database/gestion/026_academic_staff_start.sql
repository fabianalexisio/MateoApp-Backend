-- Aplicar únicamente a la base Gestión del colegio identificada y respaldada.
-- No asigna fechas a años existentes; NULL significa que aún no se informó.
ALTER TABLE gestion_academic_years
  ADD COLUMN staff_starts_on DATE NULL AFTER starts_on;
