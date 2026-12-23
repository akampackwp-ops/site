<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/admin_ajax.php';
require_once dirname(__DIR__) . '/app/security_audit.php';
require_once dirname(__DIR__) . '/app/social.php';
require_once dirname(__DIR__) . '/app/social_queue.php';
require_once dirname(__DIR__) . '/app/integrations.php';
try { cms_modules_sync(); } catch (Throwable $exception) { error_log('Social destination module check failed: ' . get_class($exception)); }
if (cms_integration_module_package_present('content_studio')) {
    http_response_code(404);
    exit('صف انتشار شبکه‌های اجتماعی فقط روی سایت آنلاین مقصد در دسترس است.');
}

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('content.manage');
$error = '';
$notice = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $file = is_string($_POST['queue_file'] ?? null) ? $_POST['queue_file'] : '';
    try {
        if ($action === 'cancel') {
            $result = cms_social_queue_cancel($file);
            $notice = 'زمان‌بندی پست لغو شد.';
            cms_security_audit_log('social_queue_cancelled', (string)$actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'retry') {
            $result = cms_social_queue_retry($file);
            $notice = 'شبکه‌های ناموفق برای تلاش مجدد در صف قرار گرفتند.';
            cms_security_audit_log('social_queue_retried', (string)$actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        } elseif ($action === 'save_schedule') {
            cms_social_schedule_save($_POST);
            $notice = 'تنظیمات زمان‌بندی شبکه‌های اجتماعی ذخیره شد.';
        } else {
            throw new InvalidArgumentException('عملیات صف معتبر نیست.');
        }
    } catch (Throwable $exception) {
        $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'عملیات صف انجام نشد.';
        error_log('Social queue administration failed: ' . get_class($exception));
    }
}
try {
    $queueItems = cms_social_queue_items();
} catch (Throwable $exception) {
    $queueItems = [];
    $error = $error !== '' ? $error : 'خواندن صف شبکه‌های اجتماعی ناموفق بود.';
    error_log('Social queue listing failed: ' . get_class($exception));
}
$platforms = cms_social_platforms();
try { cms_social_storage_bootstrap(); $scheduleSettings = cms_social_schedule_read(); }
catch (Throwable $exception) { $scheduleSettings = ['enabled' => false, 'start_date' => date('Y-m-d'), 'timezone' => 'Asia/Tehran', 'times' => ['09:00','13:00','18:00']]; }
$csrf = cms_csrf_token();
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>شبکه‌های اجتماعی</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/social.css')) ?>">
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'social'; $adminTitle = 'شبکه‌های اجتماعی'; require __DIR__ . '/layout-start.php'; ?>
<main class="social-page">
    <header class="social-head">
        <div><p class="eyebrow">انتشار در مقصد</p><h2>صف ارسال شبکه‌های اجتماعی</h2><p>صف، اعتبارنامه‌ها و اجرای ارسال متعلق به هسته سایت هستند و به نصب بودن Content Studio وابسته نیستند.</p></div>
        <a href="<?= cms_escape(CMS_BASE_PATH . '/admin/settings.php?tab=connections') ?>">مدیریت اتصال‌ها</a>
    </header>
    <?php if ($error !== ''): ?><p class="social-notice is-error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
    <?php if ($notice !== ''): ?><p class="social-notice is-success" role="status"><?= cms_escape($notice) ?></p><?php endif; ?>
    <section class="social-queue-panel">
        <div class="social-queue-heading"><div><strong>پست‌های زمان‌بندی‌شده</strong><small><?= count($queueItems) ?> مورد در صف و تاریخچه</small></div><span>Worker مستقل هسته</span></div>
        <?php if ($queueItems === []): ?>
            <p class="social-empty">هنوز پستی در صف شبکه‌های اجتماعی وجود ندارد.</p>
        <?php else: ?>
            <div class="social-queue-list">
            <?php foreach ($queueItems as $item): ?>
                <?php
                    $file = (string)($item['_file'] ?? '');
                    $status = (string)($item['status'] ?? 'unknown');
                    $channels = is_array($item['all_channels'] ?? null) ? $item['all_channels'] : (is_array($item['channels'] ?? null) ? $item['channels'] : []);
                    $statusLabels = ['queued'=>'در انتظار ارسال','processing'=>'در حال ارسال','sent'=>'ارسال‌شده','failed'=>'ناموفق','partial_failed'=>'ارسال ناقص','needs_review'=>'نیازمند بررسی','cancelled'=>'لغوشده'];
                ?>
                <article class="social-queue-row">
                    <div class="social-queue-copy">
                        <strong><?= cms_escape((string)($item['title'] ?? 'پست شبکه اجتماعی')) ?></strong>
                        <small><?= cms_escape((string)($item['schedule_at'] ?? '')) ?></small>
                        <div class="social-channels"><?php foreach ($channels as $channel): if (!is_string($channel)) continue; ?><span><?= cms_escape((string)($platforms[$channel]['label'] ?? $channel)) ?></span><?php endforeach; ?></div>
                        <?php if (is_string($item['last_error'] ?? null) && $item['last_error'] !== ''): ?><p class="social-queue-error"><?= cms_escape($item['last_error']) ?></p><?php endif; ?>
                    </div>
                    <div class="social-queue-side">
                        <span class="social-state state-<?= cms_escape($status) ?>"><?= cms_escape($statusLabels[$status] ?? $status) ?></span>
                        <?php if ($status === 'queued'): ?>
                        <form method="post"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="queue_file" value="<?= cms_escape($file) ?>"><button type="submit" class="social-secondary">لغو زمان‌بندی</button></form>
                        <?php elseif (in_array($status, ['failed','partial_failed'], true) && (int)($item['retry_count'] ?? 0) < 3): ?>
                        <form method="post"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="retry"><input type="hidden" name="queue_file" value="<?= cms_escape($file) ?>"><button type="submit" class="social-secondary">تلاش مجدد شبکه‌های ناموفق</button></form>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
    <section class="social-queue-panel social-schedule-panel">
        <div class="social-queue-heading"><div><strong>زمان‌بندی انتشار</strong><small>برنامه ارسال متعلق به هسته سایت است.</small></div><span><?= !empty($scheduleSettings['enabled']) ? 'فعال' : 'غیرفعال' ?></span></div>
        <form method="post" class="social-schedule-form">
            <input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="save_schedule">
            <label class="social-schedule-toggle"><input type="checkbox" name="enabled" value="1" <?= !empty($scheduleSettings['enabled']) ? 'checked' : '' ?>> فعال‌سازی زمان‌بندی خودکار</label>
            <div class="social-schedule-fields">
                <label>تاریخ شروع<input type="date" name="start_date" value="<?= cms_escape((string)($scheduleSettings['start_date'] ?? date('Y-m-d'))) ?>" required></label>
                <label>منطقه زمانی<input name="timezone" dir="ltr" value="<?= cms_escape((string)($scheduleSettings['timezone'] ?? 'Asia/Tehran')) ?>" required></label>
                <label class="social-schedule-times">ساعت‌های ارسال روزانه<input name="times" dir="ltr" value="<?= cms_escape(implode(', ', is_array($scheduleSettings['times'] ?? null) ? $scheduleSettings['times'] : [])) ?>" placeholder="09:00, 13:00, 18:00"></label>
            </div>
            <footer><span class="hint">برای فعال‌سازی، بین ۱ تا ۱۲ ساعت با قالب 09:30 وارد کن.</span><button type="submit">ذخیره زمان‌بندی</button></footer>
        </form>
    </section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
