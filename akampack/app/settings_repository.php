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


    return [
        'site_name' => $name,
        'site_tagline' => $tagline,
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
    $statement = $pdo->prepare(
        'INSERT INTO site_settings
            (id, site_name, site_tagline, updated_by)
         VALUES (1, :site_name, :site_tagline, :updated_by)
         ON DUPLICATE KEY UPDATE
            site_name = VALUES(site_name), site_tagline = VALUES(site_tagline),
            updated_by = VALUES(updated_by)'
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
