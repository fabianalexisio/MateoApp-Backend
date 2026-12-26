-- Aplicar solo al Catálogo previamente identificado y respaldado.
INSERT INTO platform_modules (module_key, name, category, description, current_version, status, required_permissions, configuration_schema, created_at, updated_at)
VALUES ('academic-organization', 'Organización académica', 'academic', 'Años escolares y cursos del establecimiento.', '0.1.0', 'available', JSON_ARRAY('school.academic.read', 'school.academic.manage'), JSON_OBJECT('type', 'object', 'additionalProperties', FALSE, 'properties', JSON_OBJECT()), CURRENT_TIMESTAMP(6), CURRENT_TIMESTAMP(6))
ON DUPLICATE KEY UPDATE status = IF(status = 'planned', 'available', status);
