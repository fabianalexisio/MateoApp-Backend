-- MateoApp: perfil de avatar central de cada usuario.
-- Destino: únicamente la BD Catálogo ya respaldada y seleccionada en phpMyAdmin.
-- Aplicar una sola vez después de 005_acceso_externo.sql.
-- No crea ni selecciona bases, no inserta usuarios ni toca Gestión/LCD.
-- La imagen, si existe, continúa privada en el almacenamiento de Laravel;
-- esta tabla conserva sólo la referencia autorizada a su metadato.
-- MariaDB no permite usar una columna de clave foránea dentro de CHECK;
-- Laravel valida de forma obligatoria kind, preset, propiedad y finalidad.

CREATE TABLE IF NOT EXISTS user_avatar_profiles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    kind VARCHAR(20) NOT NULL DEFAULT 'preset',
    preset_key VARCHAR(64) NULL,
    console_asset_id BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY user_avatar_profiles_user_id_unique (user_id),
    UNIQUE KEY user_avatar_profiles_console_asset_id_unique (console_asset_id),
    CONSTRAINT user_avatar_profiles_user_foreign
        FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT user_avatar_profiles_console_asset_foreign
        FOREIGN KEY (console_asset_id) REFERENCES user_console_assets (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
