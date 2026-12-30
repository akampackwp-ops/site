-- Normalize menu-slug collations before enforcing the two settings-to-menu
-- foreign keys. This also repairs databases imported from MySQL 8 dumps whose
-- site_settings columns inherited utf8mb4_0900_ai_ci while site_menus.slug
-- retained utf8mb4_unicode_ci.
ALTER TABLE site_settings
    DROP FOREIGN KEY site_settings_primary_menu_fk,
    DROP FOREIGN KEY site_settings_footer_menu_fk;

ALTER TABLE site_menus
    MODIFY slug VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL;

ALTER TABLE site_settings
    MODIFY primary_menu_slug VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
    MODIFY footer_menu_slug VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL;

ALTER TABLE site_settings
    ADD CONSTRAINT site_settings_primary_menu_fk
        FOREIGN KEY (primary_menu_slug) REFERENCES site_menus (slug)
        ON UPDATE CASCADE ON DELETE SET NULL,
    ADD CONSTRAINT site_settings_footer_menu_fk
        FOREIGN KEY (footer_menu_slug) REFERENCES site_menus (slug)
        ON UPDATE CASCADE ON DELETE SET NULL;
