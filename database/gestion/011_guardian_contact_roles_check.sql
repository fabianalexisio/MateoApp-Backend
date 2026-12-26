-- Solo lectura. Seleccionar primero la BD Gestión y verificar su colegio.
SELECT DATABASE() AS base_seleccionada;
SELECT installation_id, school_uuid FROM gestion_installations;
SELECT column_name, column_type, is_nullable, column_default
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND table_name = 'gestion_student_guardians'
  AND column_name IN ('is_primary_contact', 'is_alternate_contact', 'is_emergency_contact')
ORDER BY column_name;
