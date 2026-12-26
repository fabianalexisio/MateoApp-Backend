-- MateoApp: inicios de sesión externos con identidades ya vinculadas.
-- Destino: únicamente la BD Catálogo ya respaldada y seleccionada en phpMyAdmin.
-- Aplicar una sola vez después de 004_identidades_externas.sql.
-- No crea ni selecciona bases de datos, no inserta usuarios, contraseñas,
-- correos, tokens OAuth ni datos de Gestión/LCD.
-- El valor OAuth state no se guarda: Laravel conserva solo su HMAC.

CREATE TABLE IF NOT EXISTS external_identity_login_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid CHAR(36) NOT NULL,
    provider VARCHAR(30) NOT NULL,
    state_hash CHAR(64) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    user_id BIGINT UNSIGNED NULL,
    expires_at DATETIME(6) NOT NULL,
    authenticated_at DATETIME(6) NULL,
    failed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY external_identity_login_attempts_uuid_unique (uuid),
    UNIQUE KEY external_identity_login_attempts_state_hash_unique (state_hash),
    KEY external_identity_login_attempts_provider_status_expiry_index (provider, status, expires_at),
    KEY external_identity_login_attempts_user_status_created_index (user_id, status, created_at),
    CONSTRAINT external_identity_login_attempts_user_foreign
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT external_identity_login_attempts_provider_check
        CHECK (provider IN ('google', 'microsoft')),
    CONSTRAINT external_identity_login_attempts_status_check
        CHECK (status IN ('pending', 'authenticated', 'failed', 'expired')),
    CONSTRAINT external_identity_login_attempts_expiry_check
        CHECK (expires_at > created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
