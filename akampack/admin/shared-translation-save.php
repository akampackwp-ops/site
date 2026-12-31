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

$locale = is_string($_POST['locale'] ?? null) ? $_POST['locale'] : '';
$componentKey = is_string($_POST['component_key'] ?? null) ? $_POST['component_key'] : '';
$sourceHash = is_string($_POST['source_hash'] ?? null) ? $_POST['source_hash'] : '';
$translation = is_string($_POST['translation'] ?? null) ? trim($_POST['translation']) : '';
if (!cms_multilingual_locale_is_valid_target($locale)
    || preg_match('/\\A[a-f0-9]{64}\\z/D', $sourceHash) !== 1
    || $translation === '') {
    http_response_code(400);
    exit('اطلاعات ترجمهٔ مشترک معتبر نیست.');
}

try {
    $pdo = cms_auth_db();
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
    header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=languages&shared_saved=1', true, 303);
    exit;
} catch (Throwable $exception) {
    error_log('Shared translation save failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
    cms_security_audit_log(
        'multilingual_shared_translation_rejected',
        (string) ($actor['username'] ?? ''),
        null,
        ['locale' => $locale, 'component_key' => $componentKey]
    );
    header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=languages&shared_error=invalid', true, 303);
    exit;
}
