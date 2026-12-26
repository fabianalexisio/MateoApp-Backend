-- Ejecutar en la base Gestión seleccionada; no modifica datos.
SELECT DATABASE() AS base_seleccionada;
SELECT installation_id, school_uuid, schema_version FROM gestion_installations;
SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
 AND TABLE_NAME IN ('gestion_pre_enrollments','gestion_pre_enrollment_revisions','gestion_guardian_account_links','gestion_pre_enrollment_confirmations','gestion_pre_enrollment_events') ORDER BY TABLE_NAME;
SELECT TABLE_NAME, COUNT(*) AS columnas FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
 AND TABLE_NAME IN ('gestion_pre_enrollments','gestion_pre_enrollment_revisions','gestion_guardian_account_links','gestion_pre_enrollment_confirmations','gestion_pre_enrollment_events') GROUP BY TABLE_NAME ORDER BY TABLE_NAME;
SELECT TABLE_NAME, COUNT(*) AS claves_foraneas FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
 AND TABLE_NAME IN ('gestion_pre_enrollments','gestion_pre_enrollment_revisions','gestion_guardian_account_links','gestion_pre_enrollment_confirmations','gestion_pre_enrollment_events') GROUP BY TABLE_NAME ORDER BY TABLE_NAME;
