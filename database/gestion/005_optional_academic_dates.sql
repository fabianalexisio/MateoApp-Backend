-- Solo en la BD Gestión verificada y respaldada, después de 004.
-- Permite fechas pendientes sin modificar las ya registradas.
ALTER TABLE gestion_academic_years
  MODIFY starts_on DATE NULL,
  MODIFY ends_on DATE NULL;
ALTER TABLE gestion_academic_periods
  MODIFY starts_on DATE NULL,
  MODIFY ends_on DATE NULL;
