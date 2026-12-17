ALTER TABLE media_items
    MODIFY COLUMN visibility ENUM('private', 'public') NOT NULL DEFAULT 'public';

UPDATE media_items
SET visibility = 'public'
WHERE visibility = 'private';
