ALTER TABLE site_menus
    ADD COLUMN template_key VARCHAR(24) NOT NULL DEFAULT 'classic' AFTER custom_html,
    ADD COLUMN overlay_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER template_key,
    ADD COLUMN sticky_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER overlay_enabled;

ALTER TABLE site_settings
    ADD COLUMN footer_template_key VARCHAR(24) NOT NULL DEFAULT 'minimal' AFTER footer_html,
    ADD COLUMN footer_menu_slug VARCHAR(64) NULL AFTER footer_template_key,
    ADD KEY site_settings_footer_menu_slug_index (footer_menu_slug),
    ADD CONSTRAINT site_settings_footer_menu_fk
        FOREIGN KEY (footer_menu_slug) REFERENCES site_menus (slug)
        ON UPDATE CASCADE ON DELETE SET NULL;
