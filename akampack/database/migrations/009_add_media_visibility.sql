ALTER TABLE media_items
    ADD COLUMN visibility ENUM('private', 'public') NOT NULL DEFAULT 'private'
    AFTER alt_text;
