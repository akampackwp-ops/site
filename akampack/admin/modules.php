<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/module_manager.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';
$isAjax = cms_admin_is_ajax_request() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

$user = cms_require_login();

// Generic authenticated dispatcher: each module owns its page and assets.
// Module entrypoints enforce their own capability (for example content.manage
// or settings.manage); the module catalog below remains settings-only.
if (in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true) && isset($_GET['module'])) {
    $moduleSlug = $_GET['module'];
    if (!is_string($moduleSlug) || !cms_module_slug_valid($moduleSlug)) {
        http_response_code(404);
        exit('ماژول پیدا نشد.');
    }
    try {
        $moduleManifest = cms_module_manifest($moduleSlug);
        $modulePermission = (string) ($moduleManifest['admin_permission'] ?? 'settings.manage');
        $user = cms_require_permission($modulePermission);
        $route = parse_url((string) ($moduleManifest['admin_url'] ?? ''));
        $routeQuery = [];
        if (is_array($route) && isset($route['query'])) parse_str($route['query'], $routeQuery);
        if (!is_array($route) || ($route['path'] ?? '') !== '/admin/modules.php'
            || ($routeQuery['module'] ?? null) !== $moduleSlug) {
            http_response_code(404);
            exit('مسیر مدیریتی این ماژول تعریف نشده است.');
        }
        $moduleState = cms_module_state_read();
        if (($moduleState[$moduleSlug]['status'] ?? null) !== 'active') {
            http_response_code(404);
            exit('ماژول فعال نیست.');
        }
        $moduleDirectory = cms_module_root() . DIRECTORY_SEPARATOR . $moduleSlug;
        if (isset($_GET['module_asset']) && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            http_response_code(405);
            header('Allow: GET');
            exit;
        }
        $entryName = isset($_GET['module_asset']) ? 'asset.php' : 'admin.php';
        $entryPath = $moduleDirectory . DIRECTORY_SEPARATOR . $entryName;
        if (is_link($moduleDirectory) || is_link($entryPath) || !is_file($entryPath)
            || realpath(dirname($entryPath)) !== realpath($moduleDirectory)) {
            http_response_code(404);
            exit('فایل این بخش در دسترس نیست.');
        }
        // Buffer module output until its entrypoint completes. If it throws after
        // rendering layout-start.php, discard that partial HTML before returning
        // the generic error response so headers can still be sent safely.
        $moduleBufferLevel = ob_get_level();
        ob_start();
        try {
            require $entryPath;
            while (ob_get_level() > $moduleBufferLevel) ob_end_flush();
        } catch (Throwable $moduleException) {
            while (ob_get_level() > $moduleBufferLevel) ob_end_clean();
            throw $moduleException;
        }
        exit;
    } catch (Throwable $exception) {
        $diagnosticId = 'MOD-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        error_log('Module admin dispatch failed [' . $diagnosticId . ']: ' . get_class($exception) . ' / ' . $exception->getMessage() . ' at ' . $exception->getFile() . ':' . $exception->getLine());
        if (!headers_sent()) http_response_code(500);
        exit('بخش درخواستی در دسترس نیست. شناسه خطا: ' . htmlspecialchars($diagnosticId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }
}

$user = cms_require_permission('settings.manage');
$error = '';
$success = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $csrf = $_POST['csrf'] ?? null;
    if (!cms_csrf_valid($csrf)) {
        cms_security_audit_log('module_management_csrf_rejected', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        if ($isAjax) cms_admin_json_response(false, 'نشست امنیتی معتبر نیست؛ صفحه را تازه‌سازی کنید.', 403);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $slug = $_POST['module'] ?? null;
    $action = $_POST['action'] ?? null;
    if (!is_string($slug) || !is_string($action)) {
        if ($isAjax) cms_admin_json_response(false, 'درخواست ماژول معتبر نیست.', 422);
        http_response_code(400);
        exit('درخواست معتبر نیست.');
    }
    try {
        $permissionPdo = cms_auth_db();
        $permissionPdo->beginTransaction();
        try {
            if (!cms_authorization_lock_permission($permissionPdo, (int) $user['id'], 'settings.manage')) {
                throw new RuntimeException('Module-management permission was revoked.');
            }
            $permissionPdo->commit();
        } catch (Throwable $permissionException) {
            if ($permissionPdo->inTransaction()) $permissionPdo->rollBack();
            throw $permissionException;
        }
        if ($action === 'install') {
            cms_module_install($slug);
            cms_security_audit_log('module_installed', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'activate') {
            cms_module_activate($slug);
            cms_security_audit_log('module_activated', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'deactivate') {
            cms_module_deactivate($slug);
            cms_security_audit_log('module_deactivated', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'deactivate_broken') {
            cms_module_force_deactivate($slug);
            cms_security_audit_log('module_emergency_deactivated', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'repair_schema') {
            if ($slug !== 'multilingual') {
                throw new RuntimeException('این عملیات فقط برای ماژول مدیریت چندزبانه تعریف شده است.');
            }
            cms_module_update($slug, true);
            cms_security_audit_log('module_schema_repaired', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } else {
            throw new RuntimeException('عملیات ماژول معتبر نیست.');
        }
        $success = 'عملیات ماژول با موفقیت انجام شد.';
        if ($isAjax) {
            $updatedState = cms_module_state_read();
            $updatedStatus = (string) ($updatedState[$slug]['status'] ?? 'not_installed');
            cms_admin_json_response(true, $success, 200, ['module' => $slug, 'module_status' => $updatedStatus, 'installed' => isset($updatedState[$slug])]);
        }
    } catch (Throwable $exception) {
        cms_security_audit_log('module_lifecycle_failed', (string) $user['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        // Lifecycle exceptions may contain private paths or database details.
        // Keep diagnostics server-side and show only a generic panel message.
        error_log('CMS module lifecycle operation failed (' . get_class($exception) . ').');
        $error = 'عملیات ماژول انجام نشد. گزارش خطای سرور را بررسی کنید.';
        if ($isAjax) cms_admin_json_response(false, $error, $exception instanceof InvalidArgumentException ? 422 : 500);
    }
}
$catalogError = '';
try {
    $catalog = cms_modules_catalog();
} catch (Throwable $exception) {
    error_log('CMS module catalog could not be loaded: ' . get_class($exception));
    $catalog = [];
    $catalogError = 'فهرست وضعیت ماژول‌ها قابل خواندن نیست؛ فایل وضعیت خصوصی ماژول‌ها نیازمند بررسی است.';
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>مدیریت ماژول‌ها</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/modules.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.css')) ?>">
<script src="<?= cms_escape(cms_asset_url('/admin/assets/save-indicator.js')) ?>" defer></script>
<script src="<?= cms_escape(cms_asset_url('/admin/assets/settings-save.js')) ?>" defer></script>
</head>
<body>
<?php $adminUser = $user; $activeSection = 'modules'; $adminTitle = 'ماژول‌ها'; require __DIR__ . '/layout-start.php'; ?>
<main>
<?php if ($success !== ''): ?><div class="empty"><?= cms_escape($success) ?></div><?php endif; ?>
<?php if ($catalogError !== ''): ?><div class="empty" role="alert"><?= cms_escape($catalogError) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="empty"><?= cms_escape($error) ?></div><?php endif; ?>
<div class="modules-list">
<?php foreach ($catalog as $item): $manifest = $item['manifest']; ?>
<?php
$moduleStatus = !empty($item['boot_error']) ? 'error' : (string) $item['status'];
$statusLabels = ['active' => 'فعال', 'inactive' => 'غیرفعال', 'not_installed' => 'نصب‌نشده', 'invalid' => 'نامعتبر', 'error' => 'خطای راه‌اندازی'];
$statusLabel = $statusLabels[$moduleStatus] ?? 'نامشخص';
?>
<article class="module-row">
<span class="module-row-icon" aria-hidden="true">↗</span>
<div class="module-row-copy">
<strong><?= cms_escape((string) $manifest['name']) ?></strong>
<small><span dir="ltr"><?= cms_escape((string) $manifest['slug']) ?></span> · نسخه <?= cms_escape((string) $manifest['version']) ?></small>
<?php if (!empty($item['boot_error'])): ?><p class="module-row-alert" role="alert">ماژول نصب شده اما هنگام راه‌اندازی خطا داشته است. برای جلوگیری از اختلال، می‌توانید آن را غیرفعال کنید؛ جزئیات فنی در گزارش خطای سرور ثبت شده است.</p><?php endif; ?>
<?php if (isset($item['error']) && is_string($item['error']) && $item['error'] !== ''): ?><p class="module-row-alert" role="alert"><?= cms_escape($item['error']) ?></p><?php endif; ?>
</div>
<div class="module-row-side">
<span class="module-row-state <?= cms_escape($moduleStatus) ?>"><?= cms_escape($statusLabel) ?></span>
<div class="module-row-actions">
<?php if ($item['installed'] && $item['status'] === 'active' && is_string($manifest['admin_url'] ?? null) && $manifest['admin_url'] !== ''): ?><a class="module-row-view" href="<?= cms_escape(CMS_BASE_PATH . $manifest['admin_url']) ?>">مدیریت ماژول</a><?php endif; ?>
<?php if ($item['status'] !== 'invalid'): ?>
<form method="post" data-module-lifecycle>
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="module" value="<?= cms_escape((string) $manifest['slug']) ?>">
<?php if (!$item['installed']): ?><button type="submit" name="action" value="install" data-save-indicator>نصب</button>
<?php elseif ($item['status'] === 'active' && !empty($item['boot_error'])): ?><button type="submit" name="action" value="deactivate_broken" data-save-indicator>غیرفعال‌سازی اضطراری</button>
<?php elseif ($item['status'] === 'active'): ?><button type="submit" name="action" value="deactivate" data-save-indicator>غیرفعال‌سازی</button>
<?php else: ?><button type="submit" name="action" value="activate" data-save-indicator>فعال‌سازی</button><?php endif; ?>
<?php if ($item['installed'] && $manifest['slug'] === 'multilingual' && $item['status'] !== 'invalid'): ?><button type="submit" name="action" value="repair_schema" data-save-indicator>بررسی و ترمیم ساختار دیتابیس</button><?php endif; ?>
</form>
<?php elseif ($item['installed'] && ($item['installed_status'] ?? 'active') === 'active'): ?>
<form method="post" data-module-lifecycle onsubmit="return confirm('فقط وضعیت نصب ماژول غیرفعال می‌شود؛ کد چرخه عمر اجرا نخواهد شد و داده‌ها حذف نمی‌شوند. ادامه می‌دهید؟')">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<input type="hidden" name="module" value="<?= cms_escape((string) $manifest['slug']) ?>">
<button type="submit" name="action" value="deactivate_broken" data-save-indicator>غیرفعال‌سازی اضطراری</button>
</form>
<?php endif; ?>
</div>
</div>
</article>
<?php endforeach; ?>
</div>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
