ALTER TABLE site_menu_items
    ADD COLUMN link_type ENUM('static', 'dynamic') NOT NULL DEFAULT 'static' AFTER title,
    ADD COLUMN content_id BIGINT UNSIGNED NULL AFTER url,
    ADD KEY site_menu_items_content_index (content_id),
    ADD CONSTRAINT site_menu_items_content_fk
        FOREIGN KEY (content_id) REFERENCES content_items(id)
        ON UPDATE RESTRICT ON DELETE SET NULL;

ALTER TABLE site_menus
    ADD COLUMN custom_html MEDIUMTEXT NULL AFTER status;

ALTER TABLE site_settings
    ADD COLUMN footer_html MEDIUMTEXT NULL AFTER primary_menu_slug;
