<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/module_manager.php';

cms_admin_security_headers();
cms_require_permission('settings.manage');
if ($_GET !== []) {
    http_response_code(400);
    exit('درخواست تنظیم زبان نباید پارامتر نشانی داشته باشد.');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $operation = $_POST['operation'] ?? 'save';
    $allowedFields = match ($operation) {
        'source-robots' => ['csrf', 'operation', 'robots'],
        'toggle' => ['csrf', 'operation', 'locale', 'enabled', 'url_prefix', 'native_name', 'english_name', 'direction', 'robots'],
        'save' => ['csrf', 'operation', 'locale', 'enabled', 'url_prefix', 'native_name', 'english_name', 'direction', 'robots'],
        default => [],
    };
    if ($allowedFields === [] || array_diff(array_keys($_POST), $allowedFields) !== []) {
        http_response_code(400);
        exit('فیلدهای درخواست تنظیم زبان معتبر نیستند.');
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
    http_response_code(403);
    exit('درخواست معتبر نیست.');
}
$state = cms_module_state_read();
if (($state['multilingual']['status'] ?? null) !== 'active') {
    http_response_code(404);
    exit('ماژول چندزبانه فعال نیست.');
}
try {
    $pdo = cms_auth_db();
    if (($_POST['operation'] ?? '') === 'source-robots') {
        $sourceRobotsService = $GLOBALS['cms_module_services']['multilingual.translation.save_source_robots'] ?? null;
        if (!is_callable($sourceRobotsService)) throw new RuntimeException('سرویس تنظیم robots زبان مبدأ در دسترس نیست.');
        $sourceRobotsService($pdo, is_string($_POST['robots'] ?? null) ? $_POST['robots'] : '');
        header('Location: ' . CMS_BASE_PATH . '/admin/translations.php?language_saved=1', true, 303);
        exit;
    }
    $service = $GLOBALS['cms_module_services']['multilingual.translation.save_language'] ?? null;
    if (!is_callable($service)) throw new RuntimeException('سرویس تنظیم زبان در دسترس نیست.');
    $enabled = ($_POST['enabled'] ?? null) === '1';
    if (($_POST['operation'] ?? 'save') === 'toggle') {
        $current = $pdo->prepare(
            'SELECT is_enabled FROM mod_multilingual_languages WHERE locale = :locale AND is_source = 0 LIMIT 1'
        );
        $current->execute(['locale' => $_POST['locale'] ?? null]);
        $currentState = $current->fetchColumn();
        if ($currentState === false) throw new RuntimeException('زبان مقصد پیدا نشد.');
        $enabled = (int) $currentState !== 1;
    } elseif (!in_array($_POST['operation'] ?? 'save', ['save'], true)) {
        throw new InvalidArgumentException('عملیات تنظیم زبان معتبر نیست.');
    }
    $service($pdo, [
        'locale' => $_POST['locale'] ?? null,
        'url_prefix' => $_POST['url_prefix'] ?? null,
        'native_name' => $_POST['native_name'] ?? null,
        'english_name' => $_POST['english_name'] ?? null,
        'direction' => $_POST['direction'] ?? null,
        'robots' => $_POST['robots'] ?? 'index,follow',
        'enabled' => $enabled,
    ]);
    header('Location: ' . CMS_BASE_PATH . '/admin/translations.php?language_saved=1', true, 303);
    exit;
} catch (Throwable $exception) {
    error_log('Multilingual language update failed: ' . $exception->getMessage());
    http_response_code(400);
    echo cms_escape($exception->getMessage());
}
