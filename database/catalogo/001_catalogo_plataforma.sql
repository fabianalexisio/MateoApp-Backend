-- MateoApp: catalogo privado de plataforma, esquema inicial vacio.
-- Destino: una BD nueva MariaDB/MySQL seleccionada explicitamente antes de importar.
-- No crea la BD, no cambia de BD y no inserta usuarios ni colegios.
-- Las credenciales de las BD escolares se almacenan cifradas, nunca en texto
-- plano ni en respuestas de API. APP_KEY se mantiene fuera de este esquema.

CREATE TABLE users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid CHAR(36) NOT NULL,
    name VARCHAR(150) NOT NULL,
    email VARCHAR(191) NOT NULL,
    password VARCHAR(255) NOT NULL,
    email_verified_at DATETIME(6) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    remember_token VARCHAR(100) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY users_uuid_unique (uuid),
    UNIQUE KEY users_email_unique (email),
    CONSTRAINT users_status_check CHECK (status IN ('active', 'disabled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE platform_role_assignments (
    user_id BIGINT UNSIGNED NOT NULL,
    role_key VARCHAR(50) NOT NULL,
    granted_by_user_id BIGINT UNSIGNED NULL,
    granted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (user_id, role_key),
    KEY platform_roles_granted_by_index (granted_by_user_id),
    CONSTRAINT platform_roles_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT platform_roles_granter_foreign FOREIGN KEY (granted_by_user_id) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE schools (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    uuid CHAR(36) NOT NULL,
    code VARCHAR(50) NOT NULL,
    slug VARCHAR(120) NOT NULL,
    name VARCHAR(150) NOT NULL,
    country_code CHAR(2) NOT NULL DEFAULT 'CL',
    rbd VARCHAR(20) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'draft',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY schools_uuid_unique (uuid),
    UNIQUE KEY schools_code_unique (code),
    UNIQUE KEY schools_slug_unique (slug),
    KEY schools_country_rbd_index (country_code, rbd),
    KEY schools_status_index (status),
    CONSTRAINT schools_status_check CHECK (status IN ('draft', 'provisioning', 'active', 'suspended', 'archived'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE school_memberships (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'invited',
    joined_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY school_memberships_school_user_unique (school_id, user_id),
    KEY school_memberships_user_status_index (user_id, status),
    CONSTRAINT school_memberships_school_foreign FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE RESTRICT,
    CONSTRAINT school_memberships_user_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT school_memberships_status_check CHECK (status IN ('invited', 'active', 'suspended', 'revoked'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE school_membership_roles (
    membership_id BIGINT UNSIGNED NOT NULL,
    role_key VARCHAR(50) NOT NULL,
    granted_by_user_id BIGINT UNSIGNED NULL,
    granted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (membership_id, role_key),
    KEY school_roles_granted_by_index (granted_by_user_id),
    CONSTRAINT school_roles_membership_foreign FOREIGN KEY (membership_id) REFERENCES school_memberships (id) ON DELETE RESTRICT,
    CONSTRAINT school_roles_granter_foreign FOREIGN KEY (granted_by_user_id) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE school_databases (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_id BIGINT UNSIGNED NOT NULL,
    purpose VARCHAR(20) NOT NULL,
    connection_key VARCHAR(120) NOT NULL,
    database_name VARCHAR(120) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    schema_version VARCHAR(80) NULL,
    last_verified_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY school_databases_school_purpose_unique (school_id, purpose),
    UNIQUE KEY school_databases_connection_key_unique (connection_key),
    CONSTRAINT school_databases_school_foreign FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE RESTRICT,
    CONSTRAINT school_databases_purpose_check CHECK (purpose IN ('gestion', 'lcd')),
    CONSTRAINT school_databases_status_check CHECK (status IN ('pending', 'ready', 'maintenance', 'error'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE school_database_credentials (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_database_id BIGINT UNSIGNED NOT NULL,
    connection_configuration LONGTEXT NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY school_database_credentials_database_unique (school_database_id),
    CONSTRAINT school_database_credentials_database_foreign FOREIGN KEY (school_database_id) REFERENCES school_databases (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE school_modules (
    school_id BIGINT UNSIGNED NOT NULL,
    module_key VARCHAR(50) NOT NULL,
    is_enabled TINYINT(1) NOT NULL DEFAULT 0,
    enabled_at DATETIME(6) NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (school_id, module_key),
    CONSTRAINT school_modules_school_foreign FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE RESTRICT,
    CONSTRAINT school_modules_enabled_check CHECK (is_enabled IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE support_sessions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    school_id BIGINT UNSIGNED NOT NULL,
    access_mode VARCHAR(20) NOT NULL DEFAULT 'read',
    reason VARCHAR(500) NOT NULL,
    started_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    expires_at DATETIME(6) NOT NULL,
    ended_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    KEY support_sessions_school_started_index (school_id, started_at),
    KEY support_sessions_actor_started_index (actor_user_id, started_at),
    CONSTRAINT support_sessions_actor_foreign FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT support_sessions_school_foreign FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE RESTRICT,
    CONSTRAINT support_sessions_mode_check CHECK (access_mode IN ('read', 'write')),
    CONSTRAINT support_sessions_expiry_check CHECK (expires_at > started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_user_id BIGINT UNSIGNED NULL,
    school_id BIGINT UNSIGNED NULL,
    support_session_id BIGINT UNSIGNED NULL,
    action VARCHAR(100) NOT NULL,
    target_type VARCHAR(100) NULL,
    target_id VARCHAR(100) NULL,
    metadata JSON NULL,
    ip_address VARCHAR(45) NULL,
    occurred_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY audit_events_school_time_index (school_id, occurred_at),
    KEY audit_events_actor_time_index (actor_user_id, occurred_at),
    KEY audit_events_action_time_index (action, occurred_at),
    KEY audit_events_support_session_index (support_session_id),
    CONSTRAINT audit_events_actor_foreign FOREIGN KEY (actor_user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT audit_events_school_foreign FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE RESTRICT,
    CONSTRAINT audit_events_support_session_foreign FOREIGN KEY (support_session_id) REFERENCES support_sessions (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
