ALTER TABLE site_settings
    ADD COLUMN homepage_page_id BIGINT UNSIGNED NULL AFTER site_tagline,
    ADD KEY site_settings_homepage_page_index (homepage_page_id),
    ADD CONSTRAINT site_settings_homepage_page_fk
        FOREIGN KEY (homepage_page_id) REFERENCES content_items(id)
        ON UPDATE RESTRICT ON DELETE SET NULL;

ALTER TABLE site_settings
    ADD COLUMN blog_homepage_page_id BIGINT UNSIGNED NULL AFTER homepage_page_id,
    ADD KEY site_settings_blog_homepage_page_index (blog_homepage_page_id),
    ADD CONSTRAINT site_settings_blog_homepage_page_fk
        FOREIGN KEY (blog_homepage_page_id) REFERENCES content_items(id)
        ON UPDATE RESTRICT ON DELETE SET NULL;
