-- Ejecutar una sola vez en el Catálogo confirmado y respaldado.
-- No selecciona base, no modifica logos existentes y no inserta datos.
CREATE TABLE school_institutional_roles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    role_uuid CHAR(36) NOT NULL,
    role_key VARCHAR(80) NOT NULL,
    created_at TIMESTAMP NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY institution_role_uuid_unique (role_uuid),
    UNIQUE KEY institution_role_school_key_unique (school_id, role_key),
    UNIQUE KEY institution_role_school_id_unique (school_id, id),
    CONSTRAINT institution_role_school_fk FOREIGN KEY (school_id) REFERENCES schools (id),
    CONSTRAINT institution_role_creator_fk FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE school_institutional_role_assets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    asset_uuid CHAR(36) NOT NULL,
    kind VARCHAR(20) NOT NULL,
    storage_path VARCHAR(255) NOT NULL,
    content_type VARCHAR(40) NOT NULL,
    byte_size INT UNSIGNED NOT NULL,
    width INT UNSIGNED NOT NULL,
    height INT UNSIGNED NOT NULL,
    sha256 CHAR(64) NOT NULL,
    uploaded_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY institution_asset_uuid_unique (asset_uuid),
    UNIQUE KEY institution_asset_owner_id_unique (school_id, role_id, id),
    KEY institution_asset_lookup (school_id, role_id, kind, id),
    CONSTRAINT institution_asset_role_fk FOREIGN KEY (school_id, role_id)
        REFERENCES school_institutional_roles (school_id, id),
    CONSTRAINT institution_asset_uploader_fk FOREIGN KEY (uploaded_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE school_institutional_role_revisions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    revision_number INT UNSIGNED NOT NULL,
    role_title VARCHAR(150) NOT NULL,
    person_name VARCHAR(200) NULL,
    signature_asset_id BIGINT UNSIGNED NULL,
    stamp_asset_id BIGINT UNSIGNED NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY institution_revision_number_unique (role_id, revision_number),
    CONSTRAINT institution_revision_role_fk FOREIGN KEY (school_id, role_id)
        REFERENCES school_institutional_roles (school_id, id),
    CONSTRAINT institution_revision_signature_fk FOREIGN KEY (school_id, role_id, signature_asset_id)
        REFERENCES school_institutional_role_assets (school_id, role_id, id),
    CONSTRAINT institution_revision_stamp_fk FOREIGN KEY (school_id, role_id, stamp_asset_id)
        REFERENCES school_institutional_role_assets (school_id, role_id, id),
    CONSTRAINT institution_revision_creator_fk FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
