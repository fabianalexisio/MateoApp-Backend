-- Ejecutar únicamente en la BD Gestión del colegio verificado, después de un respaldo.
-- No asigna funciones a vínculos anteriores: deben revisarse por el establecimiento.
ALTER TABLE gestion_student_guardians
  ADD COLUMN is_alternate_contact TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN is_emergency_contact TINYINT(1) NOT NULL DEFAULT 0;
