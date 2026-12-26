-- Solo para la BD Gestión del colegio identificado, con respaldo restaurable.
-- Actualización aditiva: no modifica los años existentes ni inventa períodos.
CREATE TABLE gestion_academic_year_settings (
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  regime_code VARCHAR(20) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (academic_year_key),
  CONSTRAINT gestion_academic_settings_year_foreign FOREIGN KEY (academic_year_key)
    REFERENCES gestion_academic_years (academic_year_key) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gestion_academic_periods (
  academic_period_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  academic_year_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  period_order SMALLINT UNSIGNED NOT NULL,
  name VARCHAR(80) NOT NULL,
  starts_on DATE NOT NULL,
  ends_on DATE NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (academic_period_key),
  UNIQUE KEY gestion_academic_periods_year_order_unique (academic_year_key, period_order),
  CONSTRAINT gestion_academic_periods_year_foreign FOREIGN KEY (academic_year_key)
    REFERENCES gestion_academic_years (academic_year_key) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
