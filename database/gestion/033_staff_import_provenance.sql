-- Aplicar una sola vez a Gestión después de verificar el colegio y el respaldo.
-- Esta actualización prepara almacenamiento; no importa fichas ni concede acceso.
CREATE TABLE gestion_staff_import_items (
  import_item_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  batch_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_system VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_id VARCHAR(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  imported_by_platform_user_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  imported_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (import_item_key),
  UNIQUE KEY gestion_staff_import_source_unique (source_system, source_id),
  UNIQUE KEY gestion_staff_import_staff_unique (staff_key),
  KEY gestion_staff_import_batch_index (batch_key),
  CONSTRAINT gestion_staff_import_staff_fk FOREIGN KEY (staff_key) REFERENCES gestion_staff (staff_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Roles propuestos por el operador, no asignaciones de acceso.
CREATE TABLE gestion_staff_import_pending_roles (
  import_item_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  role_key VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (import_item_key, role_key),
  CONSTRAINT gestion_staff_import_pending_item_fk FOREIGN KEY (import_item_key)
    REFERENCES gestion_staff_import_items (import_item_key) ON DELETE RESTRICT,
  CONSTRAINT gestion_staff_import_pending_role_check CHECK (role_key IN
    ('school_leadership', 'school_management', 'teacher', 'staff', 'asipro'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
