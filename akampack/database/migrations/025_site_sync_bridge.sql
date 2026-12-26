CREATE TABLE IF NOT EXISTS site_sync_api_keys (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    key_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    label VARCHAR(120) NOT NULL,
    scopes_json TEXT NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at TIMESTAMP NULL DEFAULT NULL,
    expires_at TIMESTAMP NULL DEFAULT NULL,
    revoked_at TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY site_sync_api_keys_key_id_unique (key_id),
    UNIQUE KEY site_sync_api_keys_key_hash_unique (key_hash),
    KEY site_sync_api_keys_active_index (revoked_at, expires_at),
    CONSTRAINT site_sync_api_keys_created_by_fk
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_sync_changes (
    seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    collection VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    record_id VARCHAR(190) NOT NULL,
    state ENUM('active','deleted') NOT NULL DEFAULT 'active',
    changed_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    actor_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (seq),
    KEY site_sync_changes_collection_seq_index (collection, seq),
    KEY site_sync_changes_record_index (collection, record_id, seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_sync_idempotency (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    api_key_id BIGINT UNSIGNED NOT NULL,
    idempotency_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    response_json MEDIUMTEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY site_sync_idempotency_key_unique (api_key_id, idempotency_key),
    CONSTRAINT site_sync_idempotency_api_key_fk
        FOREIGN KEY (api_key_id) REFERENCES site_sync_api_keys (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO site_sync_changes (collection, record_id, state)
SELECT 'categories', c.slug, 'active' FROM content_categories c
WHERE NOT EXISTS (SELECT 1 FROM site_sync_changes x WHERE x.collection='categories' AND x.record_id=c.slug AND x.state='active')
UNION ALL
SELECT 'content', i.public_id, 'active' FROM content_items i
WHERE NOT EXISTS (SELECT 1 FROM site_sync_changes x WHERE x.collection='content' AND x.record_id=i.public_id AND x.state='active')
UNION ALL
SELECT 'menus', m.slug, 'active' FROM site_menus m
WHERE NOT EXISTS (SELECT 1 FROM site_sync_changes x WHERE x.collection='menus' AND x.record_id=m.slug AND x.state='active')
UNION ALL
SELECT 'media', m.public_id, 'active' FROM media_items m
WHERE NOT EXISTS (SELECT 1 FROM site_sync_changes x WHERE x.collection='media' AND x.record_id=m.public_id AND x.state='active')
UNION ALL
SELECT 'site', 'settings', 'active' FROM site_settings s
WHERE s.id=1 AND NOT EXISTS (SELECT 1 FROM site_sync_changes x WHERE x.collection='site' AND x.record_id='settings' AND x.state='active');
