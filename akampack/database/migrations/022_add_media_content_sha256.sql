ALTER TABLE media_items
    ADD COLUMN content_sha256 CHAR(64) NULL DEFAULT NULL AFTER stored_name,
    ADD KEY media_items_content_sha256_index (content_sha256);
