-- Ejecutar únicamente en la base del Catálogo, después de respaldarla.
-- No modifica las bases de Gestión ni de LCD.
CREATE TABLE IF NOT EXISTS school_institutional_profiles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    dependency VARCHAR(50) NULL,
    maintainer_name VARCHAR(160) NULL,
    maintainer_type VARCHAR(50) NULL,
    maintainer_rut VARCHAR(16) NULL,
    region_code VARCHAR(32) NULL,
    commune VARCHAR(120) NULL,
    address_line VARCHAR(160) NULL,
    address_number VARCHAR(30) NULL,
    address_complement VARCHAR(160) NULL,
    phone VARCHAR(30) NULL,
    contact_email VARCHAR(254) NULL,
    website_url VARCHAR(2048) NULL,
    created_at TIMESTAMP(6) NULL,
    updated_at TIMESTAMP(6) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY school_institutional_profiles_school_id_unique (school_id),
    KEY school_institutional_profiles_region_code_commune_index (region_code, commune),
    CONSTRAINT school_institutional_profiles_school_id_foreign
        FOREIGN KEY (school_id) REFERENCES schools (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
