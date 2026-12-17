ALTER TABLE site_settings
    ADD COLUMN primary_menu_slug VARCHAR(64) NULL AFTER contact_phone,
    ADD KEY site_settings_primary_menu_slug_index (primary_menu_slug),
    ADD CONSTRAINT site_settings_primary_menu_fk
        FOREIGN KEY (primary_menu_slug) REFERENCES site_menus (slug)
        ON UPDATE CASCADE ON DELETE SET NULL;
