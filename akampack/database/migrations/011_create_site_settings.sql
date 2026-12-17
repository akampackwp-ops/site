CREATE TABLE site_settings (
    id TINYINT UNSIGNED NOT NULL,
    site_name VARCHAR(160) NOT NULL,
    site_tagline VARCHAR(240) NOT NULL DEFAULT '',
    language VARCHAR(10) NOT NULL DEFAULT 'fa',
    timezone VARCHAR(64) NOT NULL DEFAULT 'UTC',
    contact_email VARCHAR(254) NULL,
    contact_phone VARCHAR(40) NULL,
    updated_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT site_settings_singleton_check CHECK (id = 1),
    CONSTRAINT site_settings_updated_by_fk FOREIGN KEY (updated_by) REFERENCES users(id) ON UPDATE RESTRICT ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
