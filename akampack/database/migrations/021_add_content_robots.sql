ALTER TABLE content_items
    ADD COLUMN robots VARCHAR(30) NULL DEFAULT NULL AFTER seo_description;
