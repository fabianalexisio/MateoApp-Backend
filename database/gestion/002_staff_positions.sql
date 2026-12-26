-- MateoApp: cargos de funcionarios, actualización aditiva de Gestión.
-- Seleccionar y verificar explícitamente la BD Gestión del colegio antes de ejecutar.
-- No ejecutar en Catálogo ni LCD. Requiere la línea base 2026.10.22.2.
-- El nombre de la tabla debe estar libre; no ignorar una tabla preexistente.
-- MySQL 8.0+ / MariaDB 10.5+, InnoDB, utf8mb4.
-- Esta actualización no cambia la versión base ni crea cargos de ejemplo.

CREATE TABLE gestion_staff_positions (
  position_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  staff_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  title VARCHAR(120) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (position_key),
  UNIQUE KEY gestion_staff_positions_staff_title_unique (staff_key, title),
  CONSTRAINT gestion_staff_positions_staff_foreign
    FOREIGN KEY (staff_key) REFERENCES gestion_staff (staff_key)
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
