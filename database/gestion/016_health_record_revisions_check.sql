-- Seleccionar primero la base Gestión del colegio que se quiere comprobar.
SELECT DATABASE() AS base_seleccionada;
SELECT installation_id, school_uuid, schema_version FROM gestion_installations;
SELECT COUNT(*) AS tabla_revisiones FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestion_health_record_revisions';
SELECT COUNT(*) AS columnas FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'gestion_health_record_revisions';
SELECT COUNT(*) AS claves_foraneas FROM information_schema.REFERENTIAL_CONSTRAINTS
WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'gestion_health_record_revisions';
