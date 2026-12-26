ALTER TABLE site_settings
    ADD COLUMN default_article_category_id BIGINT UNSIGNED NULL AFTER blog_homepage_page_id,
    ADD KEY site_settings_default_article_category_index (default_article_category_id),
    ADD CONSTRAINT site_settings_default_article_category_fk
        FOREIGN KEY (default_article_category_id) REFERENCES content_categories (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT;
