-- Consulta de solo lectura: seleccionar primero la BD Catálogo correcta.
SELECT DATABASE() AS catalogo_seleccionado;
SELECT module_key, status FROM platform_modules WHERE module_key IN ('documents', 'directory');
SELECT p.module_key AS plugin, r.module_key AS dependencia
FROM platform_module_dependencies d
JOIN platform_modules p ON p.id = d.platform_module_id
JOIN platform_modules r ON r.id = d.required_module_id
WHERE p.module_key = 'documents';
SELECT COUNT(*) AS instalaciones_activas
FROM school_modules WHERE module_key = 'documents' AND is_enabled = 1;
SELECT action, target_id, occurred_at FROM audit_events
WHERE target_type = 'platform_module' AND target_id = 'documents'
ORDER BY occurred_at DESC LIMIT 10;
