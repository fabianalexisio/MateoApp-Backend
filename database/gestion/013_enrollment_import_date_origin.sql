-- Aplicar una vez en la Gestión verificada de cada colegio, después de 012.
-- Los registros anteriores no permiten deducir la procedencia de la fecha.
ALTER TABLE gestion_enrollment_import_items
  ADD COLUMN enrollment_date_origin VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'unknown';
