-- MateoApp: identidad externa central y sus intentos temporales de vinculación.
-- Destino: únicamente la BD Catálogo ya respaldada y seleccionada en phpMyAdmin.
-- Aplicar una sola vez después de 003_correos_transaccionales_y_verificaciones.sql.
-- No crea ni selecciona bases de datos, no inserta usuarios, identidades, correos ni tokens.
-- Los sujetos de proveedor se cifran por Laravel; las huellas HMAC permiten unicidad sin exponerlos.

CREATE TABLE user_auth_identities (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid CHAR(36) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    provider VARCHAR(30) NOT NULL,
    issuer VARCHAR(255) NOT NULL,
    subject_encrypted LONGTEXT NOT NULL,
    subject_fingerprint CHAR(64) NOT NULL,
    linked_at DATETIME(6) NOT NULL,
    last_used_at DATETIME(6) NULL,
    revoked_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY user_auth_identities_uuid_unique (uuid),
    UNIQUE KEY user_auth_identities_provider_issuer_subject_unique (provider, issuer, subject_fingerprint),
    KEY user_auth_identities_user_revoked_index (user_id, revoked_at),
    CONSTRAINT user_auth_identities_user_foreign
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT user_auth_identities_provider_check
        CHECK (provider IN ('google', 'microsoft', 'apple'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_identity_link_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid CHAR(36) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    provider VARCHAR(30) NOT NULL,
    state_hash CHAR(64) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    candidate_issuer VARCHAR(255) NULL,
    candidate_subject_encrypted LONGTEXT NULL,
    candidate_subject_fingerprint CHAR(64) NULL,
    email_verification_challenge_id BIGINT UNSIGNED NULL,
    expires_at DATETIME(6) NOT NULL,
    returned_at DATETIME(6) NULL,
    confirmed_at DATETIME(6) NULL,
    cancelled_at DATETIME(6) NULL,
    failed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY user_identity_link_attempts_uuid_unique (uuid),
    UNIQUE KEY user_identity_link_attempts_state_hash_unique (state_hash),
    KEY user_identity_link_attempts_user_status_created_index (user_id, status, created_at),
    KEY user_identity_link_attempts_provider_status_expiry_index (provider, status, expires_at),
    KEY user_identity_link_attempts_challenge_index (email_verification_challenge_id),
    CONSTRAINT user_identity_link_attempts_user_foreign
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT user_identity_link_attempts_challenge_foreign
        FOREIGN KEY (email_verification_challenge_id) REFERENCES email_verification_challenges (id) ON DELETE SET NULL,
    CONSTRAINT user_identity_link_attempts_provider_check
        CHECK (provider IN ('google', 'microsoft', 'apple')),
    CONSTRAINT user_identity_link_attempts_status_check
        CHECK (status IN ('pending', 'returned', 'confirmed', 'cancelled', 'expired', 'failed')),
    CONSTRAINT user_identity_link_attempts_expiry_check
        CHECK (expires_at > created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
