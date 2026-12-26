-- Aplicar una vez en Gestión, con respaldo restaurable y destino verificado.
-- Valores declarados por período de vínculo; no son códigos EDE.
CREATE TABLE gestion_guardian_contact_profiles (
  student_guardian_key CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  declared_nationality VARCHAR(100) NULL,
  address_line VARCHAR(255) NULL,
  education_level VARCHAR(100) NULL,
  occupation VARCHAR(160) NULL,
  work_schedule VARCHAR(100) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (student_guardian_key),
  CONSTRAINT gestion_guardian_profile_link_fk FOREIGN KEY (student_guardian_key) REFERENCES gestion_student_guardians (student_guardian_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
