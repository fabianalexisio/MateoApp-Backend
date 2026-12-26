-- Solo lectura: ejecutar después de elegir visualmente la BD Gestión correcta.
-- Confirme DATABASE() y la identidad de la instalación antes de interpretar.
SELECT DATABASE() AS selected_database;
SELECT installation_id, school_uuid, schema_version FROM gestion_installations;

-- Deben aparecer las ocho tablas InnoDB de la actualización 009.
SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN (
    'gestion_schedule_templates',
    'gestion_schedule_template_blocks',
    'gestion_course_schedule_templates',
    'gestion_schedule_versions',
    'gestion_schedule_version_courses',
    'gestion_schedule_activities',
    'gestion_schedule_activity_courses',
    'gestion_schedule_activity_staff'
  )
ORDER BY TABLE_NAME;

-- Las trece claves foráneas previstas deben aparecer en estas ocho tablas.
SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME
FROM information_schema.REFERENTIAL_CONSTRAINTS
WHERE CONSTRAINT_SCHEMA = DATABASE()
  AND TABLE_NAME IN (
    'gestion_schedule_templates',
    'gestion_schedule_template_blocks',
    'gestion_course_schedule_templates',
    'gestion_schedule_versions',
    'gestion_schedule_version_courses',
    'gestion_schedule_activities',
    'gestion_schedule_activity_courses',
    'gestion_schedule_activity_staff'
  )
ORDER BY TABLE_NAME, CONSTRAINT_NAME;
