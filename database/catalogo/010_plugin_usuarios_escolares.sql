-- Destino: BD Catálogo. Registrar el plugin separado sin habilitarlo.
-- Exige la estructura y el plugin directory instalados por 008.
-- No contiene DROP, credenciales, personas ni datos de colegios.
INSERT INTO platform_modules (
    module_key, name, category, description, current_version, status,
    required_permissions, configuration_schema, created_at, updated_at
) VALUES (
    'school-users', 'Usuarios y accesos', 'foundation',
    'Vínculos de cuentas, roles y acceso de personas al colegio.',
    '0.1.0', 'planned', JSON_ARRAY('school.users.read', 'school.users.manage'),
    JSON_OBJECT('type', 'object', 'additionalProperties', FALSE, 'properties', JSON_OBJECT()),
    CURRENT_TIMESTAMP(6), CURRENT_TIMESTAMP(6)
)
ON DUPLICATE KEY UPDATE module_key = VALUES(module_key);

INSERT INTO platform_module_dependencies (platform_module_id, required_module_id, min_version)
SELECT users.id, directory.id, NULL
FROM platform_modules AS users
JOIN platform_modules AS directory ON directory.module_key = 'directory'
WHERE users.module_key = 'school-users'
ON DUPLICATE KEY UPDATE platform_module_id = VALUES(platform_module_id);
