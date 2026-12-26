-- MateoApp: desafíos centralizados para códigos de verificación enviados por correo.
-- Destino: únicamente la BD Catálogo ya respaldada y seleccionada en phpMyAdmin.
-- No crea ni selecciona bases de datos, no inserta correos, usuarios, códigos ni colegios.
-- Los correos candidatos se guardan cifrados por Laravel; los códigos se guardan solo con hash.
-- Aplicar una sola vez después de 001 y 002. Este archivo falla si la tabla ya existe.

CREATE TABLE email_verification_challenges (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid CHAR(36) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    purpose VARCHAR(50) NOT NULL,
    recipient_email_encrypted LONGTEXT NOT NULL,
    recipient_email_fingerprint CHAR(64) NOT NULL,
    code_hash VARCHAR(255) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    delivery_status VARCHAR(20) NOT NULL DEFAULT 'pending',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 5,
    send_count TINYINT UNSIGNED NOT NULL DEFAULT 1,
    last_sent_at DATETIME(6) NULL,
    expires_at DATETIME(6) NOT NULL,
    verified_at DATETIME(6) NULL,
    cancelled_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY email_verification_challenges_uuid_unique (uuid),
    KEY email_verification_challenges_user_purpose_created_index (user_id, purpose, created_at),
    KEY email_verification_challenges_recipient_fingerprint_index (recipient_email_fingerprint),
    CONSTRAINT email_verification_challenges_user_foreign
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT email_verification_challenges_status_check
        CHECK (status IN ('pending', 'verified', 'expired', 'cancelled')),
    CONSTRAINT email_verification_challenges_delivery_status_check
        CHECK (delivery_status IN ('pending', 'accepted', 'failed')),
    CONSTRAINT email_verification_challenges_attempts_check
        CHECK (attempts <= max_attempts),
    CONSTRAINT email_verification_challenges_expiry_check
        CHECK (expires_at > created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
