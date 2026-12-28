<?php
declare(strict_types=1);

/** Validate the public, non-secret site settings as one coherent record. */
function cms_settings_validate(array $input): array
{
    $cleanText = static function (mixed $value, int $maxBytes, bool $required, string $label): string {
        if (!is_string($value) || preg_match('//u', $value) !== 1
            || strlen(trim($value)) > $maxBytes
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1
            || ($required && trim($value) === '')) {
            throw new InvalidArgumentException($label . ' معتبر نیست.');
        }
        return trim($value);
    };

    $name = $cleanText($input['site_name'] ?? null, 640, true, 'نام سایت');
    $tagline = $cleanText($input['site_tagline'] ?? '', 960, false, 'شعار سایت');
    $contactFormEmail = $cleanText($input['contact_form_email'] ?? '', 254, false, 'ایمیل دریافت فرم تماس');
    if ($contactFormEmail !== '' && filter_var($contactFormEmail, FILTER_VALIDATE_EMAIL) === false) {
        throw new InvalidArgumentException('ایمیل دریافت فرم تماس معتبر نیست.');
    }

    return [
        'site_name' => $name,
        'site_tagline' => $tagline,
        'contact_form_email' => $contactFormEmail !== '' ? $contactFormEmail : null,
        'favicon_media_public_id' => $input['favicon_media_public_id'] ?? '',
    ];
}

/** Detect the optional navigation appearance columns without assuming an upgrade has run. */
function cms_settings_repository_navigation_appearance_ready(PDO $pdo): bool
{
    try {
        $statement = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
               AND COLUMN_NAME IN ('footer_template_key', 'footer_menu_slug')"
        );
        return (int) $statement->fetchColumn() === 2;
    } catch (Throwable $exception) {
        error_log('Optional footer appearance schema check failed: ' . get_class($exception));
        return false;
    }
}


/** Detect whether the per-installation favicon migration has been applied. */
function cms_settings_repository_favicon_ready(PDO $pdo): bool
{
    try {
        $statement = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
               AND COLUMN_NAME = 'favicon_media_public_id'"
        );
        return (int) $statement->fetchColumn() === 1;
    } catch (Throwable $exception) {
        error_log('Optional favicon schema check failed: ' . get_class($exception));
        return false;
    }
}

/** Detect whether the dedicated contact-form recipient setting is available. */
function cms_settings_repository_contact_form_ready(PDO $pdo): bool
{
    try {
        $statement = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_settings'
               AND COLUMN_NAME = 'contact_form_email'"
        );
        return (int) $statement->fetchColumn() === 1;
    } catch (Throwable $exception) {
        error_log('Optional contact form settings schema check failed: ' . get_class($exception));
        return false;
    }
}

/** Return the singleton site settings with safe defaults before first save or schema upgrade. */
function cms_settings_repository_get(PDO $pdo): array
{
    $appearanceReady = cms_settings_repository_navigation_appearance_ready($pdo);
    $faviconReady = cms_settings_repository_favicon_ready($pdo);
    $contactFormReady = cms_settings_repository_contact_form_ready($pdo);
    $columns = 'site_name, site_tagline, language, timezone, contact_email, contact_phone, primary_menu_slug, footer_html, homepage_page_id, blog_homepage_page_id, updated_at';
    if ($contactFormReady) $columns .= ', contact_form_email';
    if ($faviconReady) $columns .= ', favicon_media_public_id';
    if ($appearanceReady) $columns .= ', footer_template_key, footer_menu_slug';
    $row = $pdo->query('SELECT ' . $columns . ' FROM site_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) {
        $row['footer_template_key'] = $appearanceReady ? (string) ($row['footer_template_key'] ?? 'minimal') : 'minimal';
        $row['footer_menu_slug'] = $appearanceReady ? ($row['footer_menu_slug'] ?? null) : null;
        $row['favicon_media_public_id'] = $faviconReady ? ($row['favicon_media_public_id'] ?? null) : null;
        $row['contact_form_email'] = $contactFormReady ? ($row['contact_form_email'] ?? null) : null;
        return $row;
    }
    return [
        'site_name' => 'وب‌سایت شما',
        'site_tagline' => '',
        'language' => 'fa',
        'timezone' => 'UTC',
        'contact_email' => null,
        'contact_form_email' => null,
        'contact_phone' => null,
        'primary_menu_slug' => null,
        'footer_html' => null,
        'footer_template_key' => 'minimal',
        'footer_menu_slug' => null,
        'homepage_page_id' => null,
        'blog_homepage_page_id' => null,
        'favicon_media_public_id' => null,
        'updated_at' => null,
    ];
}

/** Return published pages available for the two public landing-page selectors. */
function cms_settings_repository_published_pages(PDO $pdo): array
{
    $statement = $pdo->query(
        "SELECT id, title, slug FROM content_items
         WHERE content_type = 'page' AND status = 'published'
         ORDER BY title ASC, id ASC LIMIT 500"
    );
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

/** Parse an optional published-page selection and reject articles, drafts and forged IDs. */
function cms_settings_page_selection(PDO $pdo, mixed $value, string $label): ?int
{
    if ($value === null || $value === '') {
        return null;
    }
    if (!is_string($value) || preg_match('/\\A[1-9][0-9]{0,18}\\z/D', $value) !== 1) {
        throw new InvalidArgumentException($label . ' معتبر نیست.');
    }
    $statement = $pdo->prepare(
        "SELECT id FROM content_items
         WHERE id = :id AND content_type = 'page' AND status = 'published' LIMIT 1"
    );
    $statement->execute(['id' => $value]);
    $id = $statement->fetchColumn();
    if ($id === false) {
        throw new InvalidArgumentException('فقط می‌توان برگه منتشرشده را انتخاب کرد: ' . $label);
    }
    return (int) $id;
}

/** Save all settings atomically to the single, fixed settings row. */
function cms_settings_repository_update(PDO $pdo, array $input, int $actorId): array
{
    if ($actorId < 1) {
        throw new InvalidArgumentException('شناسه کاربر معتبر نیست.');
    }
    $settings = cms_settings_validate($input);
    $previousHomepageId = $pdo->query('SELECT homepage_page_id FROM site_settings WHERE id = 1')->fetchColumn();
    $faviconId = $input['favicon_media_public_id'] ?? '';
    if ($faviconId !== '' && (!is_string($faviconId) || preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', $faviconId) !== 1)) {
        throw new InvalidArgumentException('فایکون انتخاب‌شده معتبر نیست.');
    }
    if ($faviconId !== '') {
        $faviconQuery = $pdo->prepare("SELECT public_id FROM media_items WHERE public_id = :public_id AND mime_type IN ('image/png','image/jpeg','image/webp') LIMIT 1");
        $faviconQuery->execute(['public_id' => $faviconId]);
        if ($faviconQuery->fetchColumn() === false) throw new InvalidArgumentException('فایل فایکون در کتابخانه رسانه پیدا نشد.');
    }
    $faviconReady = cms_settings_repository_favicon_ready($pdo);
    $contactFormReady = cms_settings_repository_contact_form_ready($pdo);
    if ($faviconId !== '' && !$faviconReady) {
        throw new InvalidArgumentException('برای فعال‌کردن فایکون، ابتدا مهاجرت پایگاه داده 023_add_site_favicon را اجرا کن.');
    }
    $settings['favicon_media_public_id'] = $faviconId !== '' ? $faviconId : null;
    $settings['homepage_page_id'] = cms_settings_page_selection($pdo, $input['homepage_page_id'] ?? '', 'صفحه اصلی دامنه');
    $settings['blog_homepage_page_id'] = cms_settings_page_selection($pdo, $input['blog_homepage_page_id'] ?? '', 'صفحه اصلی بلاگ');

    $insertColumns = ['id', 'site_name', 'site_tagline', 'homepage_page_id', 'blog_homepage_page_id', 'updated_by'];
    $insertValues = ['1', ':site_name', ':site_tagline', ':homepage_page_id', ':blog_homepage_page_id', ':updated_by'];
    $updateColumns = [
        'site_name = VALUES(site_name)',
        'site_tagline = VALUES(site_tagline)',
        'homepage_page_id = VALUES(homepage_page_id)',
        'blog_homepage_page_id = VALUES(blog_homepage_page_id)',
        'updated_by = VALUES(updated_by)',
    ];
    if ($contactFormReady) {
        $insertColumns[] = 'contact_form_email';
        $insertValues[] = ':contact_form_email';
        $updateColumns[] = 'contact_form_email = VALUES(contact_form_email)';
    }
    if ($faviconReady) {
        $insertColumns[] = 'favicon_media_public_id';
        $insertValues[] = ':favicon_media_public_id';
        $updateColumns[] = 'favicon_media_public_id = VALUES(favicon_media_public_id)';
    }
    $statement = $pdo->prepare(
        'INSERT INTO site_settings (' . implode(', ', $insertColumns) . ')
         VALUES (' . implode(', ', $insertValues) . ')
         ON DUPLICATE KEY UPDATE ' . implode(', ', $updateColumns)
    );
    $executeSettings = $settings;
    if (!$contactFormReady) unset($executeSettings['contact_form_email']);
    if (!$faviconReady) unset($executeSettings['favicon_media_public_id']);
    $statement->execute($executeSettings + ['updated_by' => $actorId]);
    if (function_exists('cms_multilingual_queue_shared_refresh')) {
        try {
            cms_multilingual_queue_shared_refresh($pdo);
            cms_multilingual_build_homepage_map($pdo);
            $homepageIds = array_values(array_unique(array_filter(
                [(int) $previousHomepageId, (int) ($settings['homepage_page_id'] ?? 0)],
                static fn (int $id): bool => $id > 0
            )));
            if ($homepageIds !== [] && function_exists('cms_multilingual_queue_source_changes')) {
                $holders = implode(',', array_fill(0, count($homepageIds), '?'));
                $sourceQuery = $pdo->prepare(
                    "SELECT public_id FROM content_items
                     WHERE id IN ($holders) AND content_type = 'page' AND status = 'published'"
                );
                $sourceQuery->execute($homepageIds);
                $sourceIds = array_values(array_filter($sourceQuery->fetchAll(PDO::FETCH_COLUMN), 'is_string'));
                if ($sourceIds !== []) {
                    cms_multilingual_queue_source_changes($pdo, $sourceIds, 'homepage-selection-changed');
                }
            }
        } catch (Throwable $exception) {
            error_log('Multilingual settings refresh queue failed: ' . $exception->getMessage());
        }
    }
    if (function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo, 'site', 'settings', 'active', $actorId);
    return cms_settings_repository_get($pdo);
}
