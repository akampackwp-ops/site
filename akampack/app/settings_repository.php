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
    $language = $input['language'] ?? null;
    if (!is_string($language) || !in_array($language, ['fa', 'en'], true)) {
        throw new InvalidArgumentException('زبان پیش‌فرض معتبر نیست.');
    }
    $timezone = $input['timezone'] ?? null;
    if (!is_string($timezone) || !in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
        throw new InvalidArgumentException('منطقه زمانی معتبر نیست.');
    }
    $email = $input['contact_email'] ?? '';
    if (!is_string($email) || strlen($email) > 254
        || ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
        throw new InvalidArgumentException('ایمیل تماس معتبر نیست.');
    }
    $phone = $cleanText($input['contact_phone'] ?? '', 160, false, 'تلفن تماس');
    if ($phone !== '' && preg_match('/\A[+0-9() .-]{5,40}\z/D', $phone) !== 1) {
        throw new InvalidArgumentException('تلفن تماس فقط می‌تواند شامل رقم و نشانه‌های متداول تلفن باشد.');
    }

    $menuSlug = $input['primary_menu_slug'] ?? '';
    if (!is_string($menuSlug) || ($menuSlug !== '' && preg_match('/\\A[a-z][a-z0-9_-]{2,63}\\z/D', $menuSlug) !== 1)) {
        throw new InvalidArgumentException('فهرست اصلی سایت معتبر نیست.');
    }

    return [
        'site_name' => $name,
        'site_tagline' => $tagline,
        'language' => $language,
        'timezone' => $timezone,
        'contact_email' => $email === '' ? null : $email,
        'contact_phone' => $phone === '' ? null : $phone,
        'primary_menu_slug' => $menuSlug === '' ? null : $menuSlug,
    ];
}

/** Return the singleton site settings with safe defaults before first save. */
function cms_settings_repository_get(PDO $pdo): array
{
    $row = $pdo->query(
        'SELECT site_name, site_tagline, language, timezone, contact_email, contact_phone, primary_menu_slug, footer_html, updated_at
         FROM site_settings WHERE id = 1'
    )->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [
        'site_name' => 'وب‌سایت شما',
        'site_tagline' => '',
        'language' => 'fa',
        'timezone' => 'UTC',
        'contact_email' => null,
        'contact_phone' => null,
        'primary_menu_slug' => null,
        'footer_html' => null,
        'updated_at' => null,
    ];
}

/** Save all settings atomically to the single, fixed settings row. */
function cms_settings_repository_update(PDO $pdo, array $input, int $actorId): array
{
    if ($actorId < 1) {
        throw new InvalidArgumentException('شناسه کاربر معتبر نیست.');
    }
    $settings = cms_settings_validate($input);
    if ($settings['primary_menu_slug'] !== null) {
        $menu = $pdo->prepare("SELECT 1 FROM site_menus WHERE slug = :slug AND status = 'published'");
        $menu->execute(['slug' => $settings['primary_menu_slug']]);
        if ($menu->fetchColumn() === false) {
            throw new InvalidArgumentException('فهرست اصلی باید از میان فهرست‌های منتشرشده انتخاب شود.');
        }
    }
    $statement = $pdo->prepare(
        'INSERT INTO site_settings
            (id, site_name, site_tagline, language, timezone, contact_email, contact_phone, primary_menu_slug, updated_by)
         VALUES (1, :site_name, :site_tagline, :language, :timezone, :contact_email, :contact_phone, :primary_menu_slug, :updated_by)
         ON DUPLICATE KEY UPDATE
            site_name = VALUES(site_name), site_tagline = VALUES(site_tagline),
            language = VALUES(language), timezone = VALUES(timezone),
            contact_email = VALUES(contact_email), contact_phone = VALUES(contact_phone),
            primary_menu_slug = VALUES(primary_menu_slug), updated_by = VALUES(updated_by)'
    );
    $statement->execute($settings + ['updated_by' => $actorId]);
    if (function_exists('cms_multilingual_queue_shared_refresh')) {
        try {
            cms_multilingual_queue_shared_refresh($pdo);
        } catch (Throwable $exception) {
            error_log('Multilingual settings refresh queue failed: ' . $exception->getMessage());
        }
    }
    return cms_settings_repository_get($pdo);
}
