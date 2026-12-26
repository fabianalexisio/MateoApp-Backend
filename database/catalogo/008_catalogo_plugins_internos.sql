-- MateoApp: catálogo interno de plugins por colegio.
-- Destino: exclusivamente la BD Catálogo seleccionada y respaldada en phpMyAdmin.
-- No contiene CREATE DATABASE, USE, DROP, credenciales, usuarios ni datos de Gestión/LCD.
-- Es idempotente en MariaDB 11.8+; conserva las filas históricas de school_modules.

CREATE TABLE IF NOT EXISTS platform_modules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    module_key VARCHAR(50) NOT NULL,
    name VARCHAR(150) NOT NULL,
    category VARCHAR(50) NOT NULL,
    description TEXT NOT NULL,
    current_version VARCHAR(50) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'planned',
    required_permissions JSON NOT NULL,
    configuration_schema JSON NOT NULL,
    minimum_platform_version VARCHAR(50) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY platform_modules_module_key_unique (module_key),
    KEY platform_modules_status_category_index (status, category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS platform_module_dependencies (
    platform_module_id BIGINT UNSIGNED NOT NULL,
    required_module_id BIGINT UNSIGNED NOT NULL,
    min_version VARCHAR(50) NULL,
    PRIMARY KEY (platform_module_id, required_module_id),
    CONSTRAINT platform_module_dependencies_module_foreign
        FOREIGN KEY (platform_module_id) REFERENCES platform_modules (id) ON DELETE RESTRICT,
    CONSTRAINT platform_module_dependencies_required_foreign
        FOREIGN KEY (required_module_id) REFERENCES platform_modules (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE school_modules
    ADD COLUMN IF NOT EXISTS platform_module_id BIGINT UNSIGNED NULL AFTER module_key,
    ADD COLUMN IF NOT EXISTS status VARCHAR(20) NOT NULL DEFAULT 'disabled' AFTER is_enabled,
    ADD COLUMN IF NOT EXISTS installed_version VARCHAR(50) NULL AFTER status,
    ADD COLUMN IF NOT EXISTS configuration JSON NULL AFTER installed_version,
    ADD COLUMN IF NOT EXISTS installed_by_user_id BIGINT UNSIGNED NULL AFTER configuration,
    ADD COLUMN IF NOT EXISTS installed_at DATETIME(6) NULL AFTER installed_by_user_id,
    ADD COLUMN IF NOT EXISTS enabled_by_user_id BIGINT UNSIGNED NULL AFTER enabled_at,
    ADD COLUMN IF NOT EXISTS disabled_at DATETIME(6) NULL AFTER enabled_by_user_id,
    ADD COLUMN IF NOT EXISTS disabled_by_user_id BIGINT UNSIGNED NULL AFTER disabled_at;

ALTER TABLE school_modules
    ADD FOREIGN KEY IF NOT EXISTS school_modules_platform_module_foreign
        (platform_module_id) REFERENCES platform_modules (id) ON DELETE RESTRICT,
    ADD FOREIGN KEY IF NOT EXISTS school_modules_installed_by_foreign
        (installed_by_user_id) REFERENCES users (id) ON DELETE RESTRICT,
    ADD FOREIGN KEY IF NOT EXISTS school_modules_enabled_by_foreign
        (enabled_by_user_id) REFERENCES users (id) ON DELETE RESTRICT,
    ADD FOREIGN KEY IF NOT EXISTS school_modules_disabled_by_foreign
        (disabled_by_user_id) REFERENCES users (id) ON DELETE RESTRICT;

CREATE TABLE IF NOT EXISTS module_installation_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    platform_module_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    action VARCHAR(30) NOT NULL,
    previous_version VARCHAR(50) NULL,
    current_version VARCHAR(50) NULL,
    reason VARCHAR(500) NULL,
    metadata JSON NULL,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY module_installation_events_school_time_index (school_id, occurred_at),
    KEY module_installation_events_module_time_index (platform_module_id, occurred_at),
    CONSTRAINT module_installation_events_school_foreign
        FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE RESTRICT,
    CONSTRAINT module_installation_events_module_foreign
        FOREIGN KEY (platform_module_id) REFERENCES platform_modules (id) ON DELETE RESTRICT,
    CONSTRAINT module_installation_events_actor_foreign
        FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO platform_modules (
    module_key, name, category, description, current_version, status,
    required_permissions, configuration_schema
) VALUES
    ('directory', 'Directorio escolar', 'foundation', 'Personas, vínculos y datos mínimos compartidos por otros plugins.', '0.1.0', 'planned', JSON_ARRAY('school.directory.read', 'school.directory.manage'), JSON_OBJECT('type', 'object', 'additionalProperties', FALSE, 'properties', JSON_OBJECT())),
    ('enrollment', 'Matrícula', 'academic', 'Procesos de matrícula, cursos y estados de estudiantes.', '0.1.0', 'planned', JSON_ARRAY('school.enrollment.read', 'school.enrollment.manage'), JSON_OBJECT('type', 'object', 'additionalProperties', FALSE, 'properties', JSON_OBJECT())),
    ('attendance', 'Asistencia', 'academic', 'Registro y consulta de asistencia escolar.', '0.1.0', 'planned', JSON_ARRAY('school.attendance.read', 'school.attendance.manage'), JSON_OBJECT('type', 'object', 'additionalProperties', FALSE, 'properties', JSON_OBJECT())),
    ('learning', 'Aprendizaje', 'academic', 'Planificación, evaluaciones y reportes pedagógicos.', '0.1.0', 'planned', JSON_ARRAY('school.learning.read', 'school.learning.manage'), JSON_OBJECT('type', 'object', 'additionalProperties', FALSE, 'properties', JSON_OBJECT())),
    ('documents', 'Documentos', 'academic', 'Documentos internos y escolares con permisos y trazabilidad.', '0.1.0', 'planned', JSON_ARRAY('school.documents.read', 'school.documents.manage'), JSON_OBJECT('type', 'object', 'additionalProperties', FALSE, 'properties', JSON_OBJECT())),
    ('messaging', 'Mensajes', 'communications', 'Avisos y comunicaciones dirigidas desde el colegio.', '0.1.0', 'planned', JSON_ARRAY('school.messaging.read', 'school.messaging.manage'), JSON_OBJECT('type', 'object', 'additionalProperties', FALSE, 'properties', JSON_OBJECT())),
    ('wellbeing', 'Bienestar', 'wellbeing', 'Seguimiento y acciones de bienestar con controles reforzados.', '0.1.0', 'planned', JSON_ARRAY('school.wellbeing.read', 'school.wellbeing.manage'), JSON_OBJECT('type', 'object', 'additionalProperties', FALSE, 'properties', JSON_OBJECT())),
    ('timeclock', 'Reloj control', 'operations', 'Jornada del personal y dispositivos de control horario.', '0.1.0', 'planned', JSON_ARRAY('school.timeclock.read', 'school.timeclock.manage'), JSON_OBJECT('type', 'object', 'additionalProperties', FALSE, 'properties', JSON_OBJECT())),
    ('school-management', 'Gestión escolar', 'operations', 'Configuración operativa propia de un establecimiento.', '0.1.0', 'planned', JSON_ARRAY('school.management.read', 'school.management.manage'), JSON_OBJECT('type', 'object', 'additionalProperties', FALSE, 'properties', JSON_OBJECT()))
ON DUPLICATE KEY UPDATE module_key = VALUES(module_key);

INSERT INTO platform_module_dependencies (platform_module_id, required_module_id, min_version)
SELECT module.id, required_module.id, NULL
FROM (
    SELECT 'enrollment' AS module_key, 'directory' AS required_module_key
    UNION ALL SELECT 'attendance', 'enrollment'
    UNION ALL SELECT 'learning', 'enrollment'
    UNION ALL SELECT 'documents', 'directory'
    UNION ALL SELECT 'messaging', 'directory'
    UNION ALL SELECT 'wellbeing', 'enrollment'
    UNION ALL SELECT 'timeclock', 'directory'
    UNION ALL SELECT 'school-management', 'directory'
) AS initial_dependencies
INNER JOIN platform_modules AS module ON module.module_key = initial_dependencies.module_key
INNER JOIN platform_modules AS required_module ON required_module.module_key = initial_dependencies.required_module_key
ON DUPLICATE KEY UPDATE min_version = VALUES(min_version);

UPDATE school_modules AS installation
INNER JOIN platform_modules AS module ON module.module_key = installation.module_key
SET installation.platform_module_id = module.id,
    installation.status = CASE WHEN installation.is_enabled = 1 THEN 'enabled' ELSE 'disabled' END,
    installation.installed_version = COALESCE(installation.installed_version, module.current_version),
    installation.installed_at = COALESCE(installation.installed_at, installation.enabled_at, installation.updated_at)
WHERE installation.platform_module_id IS NULL;
