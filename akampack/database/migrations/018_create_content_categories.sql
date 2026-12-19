CREATE TABLE IF NOT EXISTS content_categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(190) NOT NULL,
    slug VARCHAR(190) NOT NULL,
    description TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY content_categories_slug_unique (slug),
    KEY content_categories_name_index (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS content_item_categories (
    content_item_id BIGINT UNSIGNED NOT NULL,
    category_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (content_item_id, category_id),
    KEY content_item_categories_category_index (category_id, content_item_id),
    CONSTRAINT content_item_categories_content_fk
        FOREIGN KEY (content_item_id) REFERENCES content_items (id)
        ON UPDATE RESTRICT ON DELETE CASCADE,
    CONSTRAINT content_item_categories_category_fk
        FOREIGN KEY (category_id) REFERENCES content_categories (id)
        ON UPDATE RESTRICT ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
