ALTER TABLE content_items
    ADD COLUMN seo_keyword VARCHAR(255) NULL AFTER source_hash;
