<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/settings_repository.php';
require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';

cms_admin_security_headers();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('settings.manage');
if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
    cms_security_audit_log('multilingual_shared_translation_csrf_rejected', (string) ($actor['username'] ?? ''));
    http_response_code(403);
    exit('درخواست معتبر نیست؛ صفحه را تازه‌سازی کنید.');
}

$locale = is_string($_POST['locale'] ?? null) ? trim($_POST['locale']) : '';
$batchRaw = is_string($_POST['translations_json'] ?? null) ? trim($_POST['translations_json']) : '';
try {
    $pdo = cms_auth_db();
    if ($batchRaw !== '') {
        if (strlen($batchRaw) > 1_048_576) {
            throw new InvalidArgumentException('حجم بسته ترجمه مشترک از حد مجاز بیشتر است.');
        }
        if (preg_match('/\A\`\`\`(?:json)?\s*(.*?)\s*\`\`\`\z/s', $batchRaw, $fenced) === 1) {
            $batchRaw = trim((string) $fenced[1]);
        }
        try {
            $payload = json_decode($batchRaw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('خروجی ترجمه باید JSON معتبر باشد.');
        }
        if (!is_array($payload) || array_is_list($payload)
            || !is_string($payload['locale'] ?? null)
            || !is_array($payload['translations'] ?? null)
            || !array_is_list($payload['translations'])) {
            throw new InvalidArgumentException('ساختار بسته ترجمه مشترک معتبر نیست.');
        }
        $payloadLocale = trim((string) $payload['locale']);
        if ($locale !== '' && !hash_equals($locale, $payloadLocale)) {
            throw new InvalidArgumentException('زبان انتخاب‌شده با زبان داخل بسته ترجمه یکسان نیست.');
        }
        $locale = $payloadLocale;
        if (!cms_multilingual_locale_is_valid_target($locale)
            || count($payload['translations']) < 1
            || count($payload['translations']) > 500) {
            throw new InvalidArgumentException('زبان یا تعداد موارد بسته ترجمه معتبر نیست.');
        }

        $sourcesByKey = [];
        foreach (cms_multilingual_shared_sources($pdo) as $sourceItem) {
            if (is_array($sourceItem) && is_string($sourceItem['key'] ?? null)
                && is_string($sourceItem['source'] ?? null)) {
                $sourcesByKey[(string) $sourceItem['key']] = (string) $sourceItem['source'];
            }
        }
        $validated = [];
        $seenKeys = [];
        foreach ($payload['translations'] as $item) {
            if (!is_array($item)
                || !is_string($item['component_key'] ?? null)
                || !is_string($item['source_hash'] ?? null)
                || !is_string($item['translation'] ?? null)) {
                throw new InvalidArgumentException('یکی از موارد بسته ترجمه ساختار معتبر ندارد.');
            }
            $componentKey = trim($item['component_key']);
            $sourceHash = strtolower(trim($item['source_hash']));
            $translation = trim($item['translation']);
            if ($componentKey === '' || strlen($componentKey) > 190
                || preg_match('/\A[a-f0-9]{64}\z/D', $sourceHash) !== 1
                || $translation === '' || strlen($translation) > 65535
                || preg_match('//u', $translation) !== 1
                || isset($seenKeys[$componentKey])) {
                throw new InvalidArgumentException('کلید، اثرانگشت یا متن یکی از ترجمه‌های مشترک معتبر نیست.');
            }
            $currentSource = $sourcesByKey[$componentKey] ?? null;
            if (!is_string($currentSource)
                || !hash_equals(hash('sha256', $currentSource), $sourceHash)) {
                throw new DomainException('متن فارسی یکی از مؤلفه‌ها تغییر کرده است؛ دستورکار را تازه‌سازی و دوباره ترجمه کنید.');
            }
            $seenKeys[$componentKey] = true;
            $validated[] = [$componentKey, $currentSource, $translation];
        }

        $pdo->beginTransaction();
        try {
            foreach ($validated as [$componentKey, $currentSource, $translation]) {
                cms_multilingual_shared_translation_approve(
                    $pdo,
                    $locale,
                    (string) $componentKey,
                    (string) $currentSource,
                    (string) $translation
                );
            }
            $pdo->commit();
        } catch (Throwable $batchError) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $batchError;
        }
        cms_security_audit_log(
            'multilingual_shared_translation_batch_approved',
            (string) ($actor['username'] ?? ''),
            null,
            ['locale' => $locale, 'count' => count($validated)]
        );
        header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=languages&shared_saved=1&shared_count=' . count($validated), true, 303);
        exit;
    }

    $componentKey = is_string($_POST['component_key'] ?? null) ? $_POST['component_key'] : '';
    $sourceHash = is_string($_POST['source_hash'] ?? null) ? $_POST['source_hash'] : '';
    $translation = is_string($_POST['translation'] ?? null) ? trim($_POST['translation']) : '';
    if (!cms_multilingual_locale_is_valid_target($locale)
        || preg_match('/\A[a-f0-9]{64}\z/D', $sourceHash) !== 1
        || $translation === '') {
        http_response_code(400);
        exit('اطلاعات ترجمهٔ مشترک معتبر نیست.');
    }

    $currentSource = null;
    foreach (cms_multilingual_shared_sources($pdo) as $item) {
        if (($item['key'] ?? null) === $componentKey) {
            $currentSource = (string) ($item['source'] ?? '');
            break;
        }
    }
    if (!is_string($currentSource)
        || !hash_equals(hash('sha256', $currentSource), $sourceHash)) {
        header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=languages&shared_error=stale', true, 303);
        exit;
    }
    cms_multilingual_shared_translation_approve($pdo, $locale, $componentKey, $currentSource, $translation);
    cms_security_audit_log(
        'multilingual_shared_translation_approved',
        (string) ($actor['username'] ?? ''),
        null,
        ['locale' => $locale, 'component_key' => $componentKey]
    );
    header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=languages&shared_saved=1&shared_count=1', true, 303);
    exit;
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Shared translation save failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
    cms_security_audit_log(
        'multilingual_shared_translation_rejected',
        (string) ($actor['username'] ?? ''),
        null,
        ['locale' => $locale]
    );
    $errorCode = str_contains($exception->getMessage(), 'متن فارسی یکی از مؤلفه‌ها تغییر کرده')
        || str_contains($exception->getMessage(), 'متن فارسی این مؤلفه تغییر کرده')
        ? 'stale' : 'invalid';
    header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=languages&shared_error=' . $errorCode, true, 303);
    exit;
}
