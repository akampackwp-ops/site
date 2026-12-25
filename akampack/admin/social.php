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
cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('content.manage');
if (cms_integration_module_package_present('content_studio')) {
    http_response_code(403);
    exit('صف انتشار شبکه‌های اجتماعی فقط روی سایت آنلاین مقصد فعال است.');
}
$allowedQueryKeys = ['page', 'q', 'status', 'channel'];
foreach (array_keys($_GET) as $queryKey) {
    if (!is_string($queryKey) || !in_array($queryKey, $allowedQueryKeys, true)) {
        http_response_code(400);
        exit('پارامتر درخواست معتبر نیست.');
    }
}
foreach ($_GET as $queryValue) {
    if (!is_string($queryValue)) {
        http_response_code(400);
        exit('مقدار پارامتر درخواست معتبر نیست.');
    }
}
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
$allowedStatuses = ['all','queued','processing','sent','failed','partial_failed','needs_review','cancelled'];
$statusFilter = $_GET['status'] ?? 'all';
$channelFilter = $_GET['channel'] ?? 'all';
$searchFilter = trim($_GET['q'] ?? '');
$pageValue = $_GET['page'] ?? '1';
if (!in_array($statusFilter, $allowedStatuses, true)
    || ($channelFilter !== 'all' && !isset(cms_social_platforms()[$channelFilter]))
    || preg_match('//u', $searchFilter) !== 1 || strlen($searchFilter) > 240
    || preg_match('/[\\x00-\\x1F\\x7F]/', $searchFilter) === 1
    || preg_match('/\\A[1-9][0-9]{0,5}\\z/D', $pageValue) !== 1) {
    http_response_code(400);
    exit('فیلترهای صف سوشال معتبر نیستند.');
}
$statusCounts = array_fill_keys(array_slice($allowedStatuses, 1), 0);
foreach ($queueItems as $queueItem) {
    $queueStatus = (string)($queueItem['status'] ?? '');
    if (isset($statusCounts[$queueStatus])) $statusCounts[$queueStatus]++;
}
$queueItems = array_values(array_filter($queueItems, static function (array $item) use ($statusFilter, $channelFilter, $searchFilter): bool {
    if ($statusFilter !== 'all' && ($item['status'] ?? '') !== $statusFilter) return false;
    $channels = is_array($item['all_channels'] ?? null) ? $item['all_channels'] : (is_array($item['channels'] ?? null) ? $item['channels'] : []);
    if ($channelFilter !== 'all' && !in_array($channelFilter, $channels, true)) return false;
    if ($searchFilter !== '') {
        $text = (string)($item['title'] ?? '') . ' ' . (string)($item['social_title'] ?? '');
        if (function_exists('mb_stripos') ? mb_stripos($text, $searchFilter, 0, 'UTF-8') === false : stripos($text, $searchFilter) === false) return false;
    }
    return true;
}));
$totalFiltered = count($queueItems);
$perPage = 30;
$totalPages = max(1, (int)ceil($totalFiltered / $perPage));
$currentPage = min((int)$pageValue, $totalPages);
$queueItems = array_slice($queueItems, ($currentPage - 1) * $perPage, $perPage);
$pageUrl = static function (int $target) use ($searchFilter, $statusFilter, $channelFilter): string {
    $query = ['page' => $target];
    if ($searchFilter !== '') $query['q'] = $searchFilter;
    if ($statusFilter !== 'all') $query['status'] = $statusFilter;
    if ($channelFilter !== 'all') $query['channel'] = $channelFilter;
    return CMS_BASE_PATH . '/admin/social.php?' . http_build_query($query);
};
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
<title>مدیریت سوشال</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/content.css?v=article-topline-grid-2-20261226')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/social.css?v=social-article-style-2-20261226')) ?>">
</head>
<body class="articles-list pages-list social-list">
<?php $adminUser = $actor; $activeSection = 'social'; $adminTitle = 'سوشال'; require __DIR__ . '/layout-start.php'; ?>
<main class="social-page">
    <header class="social-head">
        <div><p class="eyebrow">مدیریت محتوا</p><h2>صف انتشار سوشال</h2><p>پست‌های شبکه‌های اجتماعی و وضعیت ارسال آن‌ها را مدیریت کن.</p></div>
        <a href="<?= cms_escape(CMS_BASE_PATH . '/admin/settings.php?tab=connections') ?>">مدیریت اتصال‌ها</a>
    </header>
    <?php if ($error !== ''): ?><p class="social-notice is-error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
    <?php if ($notice !== ''): ?><p class="social-notice is-success" role="status"><?= cms_escape($notice) ?></p><?php endif; ?>
    <form id="social-filter-form" class="content-filters social-filter-form" method="get" action="<?= cms_escape(CMS_BASE_PATH . '/admin/social.php') ?>">
        <div class="pages-filter-topline">
            <div class="content-summary" role="status" aria-live="polite">
                <span class="content-summary-item content-summary-total"><span class="content-summary-label">مجموع پست‌ها</span><strong><?= (int)$totalFiltered ?></strong></span>
                <span class="content-summary-divider" aria-hidden="true"></span>
                <span class="content-summary-item content-summary-pagination"><span class="content-summary-label">صفحه جاری</span><strong><?= (int)$currentPage ?><span class="content-summary-of">از</span><?= (int)$totalPages ?></strong></span>
            </div>
            <div class="pages-filter-actions social-summary-actions">
                <div class="social-queue-counts">
                    <span>آماده ارسال <strong><?= (int)$statusCounts['queued'] ?></strong></span>
                    <span>ارسال‌شده <strong><?= (int)$statusCounts['sent'] ?></strong></span>
                    <span>نیازمند بررسی <strong><?= (int)$statusCounts['needs_review'] ?></strong></span>
                </div>
            </div>
        </div>
        <div class="content-bulk-toolbar social-filter-toolbar">
            <div class="pages-filter-controls">
                <label><span class="visually-hidden">جست‌وجو در عنوان پست</span><input type="search" name="q" maxlength="120" value="<?= cms_escape($searchFilter) ?>" placeholder="عنوان پست"></label>
                <label><span class="visually-hidden">شبکه اجتماعی</span><select name="channel"><option value="all">همه شبکه‌ها</option><?php foreach ($platforms as $key => $meta): ?><option value="<?= cms_escape($key) ?>"<?= $channelFilter === $key ? ' selected' : '' ?>><?= cms_escape($meta['label']) ?></option><?php endforeach; ?></select></label>
                <label><span class="visually-hidden">وضعیت</span><select name="status"><?php foreach (['all'=>'همه وضعیت‌ها','queued'=>'آماده ارسال','processing'=>'در حال ارسال','sent'=>'ارسال‌شده','failed'=>'ناموفق','partial_failed'=>'ارسال ناقص','needs_review'=>'نیازمند بررسی','cancelled'=>'لغوشده'] as $key=>$label): ?><option value="<?= cms_escape($key) ?>"<?= $statusFilter === $key ? ' selected' : '' ?>><?= cms_escape($label) ?></option><?php endforeach; ?></select></label>
                <button class="secondary" type="submit">اعمال فیلتر</button>
                <?php if ($searchFilter !== '' || $statusFilter !== 'all' || $channelFilter !== 'all'): ?><a class="clear-filter" href="<?= cms_escape(CMS_BASE_PATH . '/admin/social.php') ?>">پاک‌کردن</a><?php endif; ?>
            </div>
        </div>
    </form>
    <section class="panel social-list-panel">
        <div class="table-wrap">
            <table>
                <thead><tr><th scope="col">عنوان محتوا</th><th scope="col">شبکه مقصد</th><th scope="col">زمان انتشار</th><th scope="col">وضعیت</th><th scope="col">عملیات</th></tr></thead>
                <tbody>
                <?php foreach ($queueItems as $item): ?>
                    <?php
                        $file = (string)($item['_file'] ?? '');
                        $status = (string)($item['status'] ?? 'unknown');
                        $channels = is_array($item['all_channels'] ?? null) ? $item['all_channels'] : (is_array($item['channels'] ?? null) ? $item['channels'] : []);
                        $statusLabels = ['queued'=>'آماده ارسال','processing'=>'در حال ارسال','sent'=>'ارسال‌شده','failed'=>'ناموفق','partial_failed'=>'ارسال ناقص','needs_review'=>'نیازمند بررسی','cancelled'=>'لغوشده'];
                        $channelLabels = [];
                        foreach ($channels as $channel): if (is_string($channel)) $channelLabels[] = (string)($platforms[$channel]['label'] ?? $channel); endforeach;
                        $scheduledAt = '—';
                        try { $date = (new DateTimeImmutable((string)($item['schedule_at'] ?? '')))->setTimezone(new DateTimeZone('Asia/Tehran')); $scheduledAt = class_exists('IntlDateFormatter') ? (string)(new IntlDateFormatter('fa_IR@calendar=persian', IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT, 'Asia/Tehran', IntlDateFormatter::TRADITIONAL, 'yyyy/MM/dd HH:mm'))->format($date) : $date->format('Y/m/d H:i'); } catch (Throwable $ignored) {}
                    ?>
                    <tr>
                        <td><strong><?= cms_escape((string)($item['social_title'] ?? $item['title'] ?? 'پست شبکه اجتماعی')) ?></strong><?php if (!empty($item['last_error'])): ?><div class="social-row-error"><?= cms_escape((string)$item['last_error']) ?></div><?php endif; ?></td>
                        <td><?= cms_escape($channelLabels !== [] ? implode('، ', $channelLabels) : '—') ?></td>
                        <td><?= cms_escape($scheduledAt) ?></td>
                        <td><span class="social-state state-<?= cms_escape($status) ?>"><?= cms_escape($statusLabels[$status] ?? $status) ?></span></td>
                        <td class="social-row-actions">
                            <?php if ($status === 'queued'): ?><form method="post"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="queue_file" value="<?= cms_escape($file) ?>"><button type="submit" class="social-secondary">لغو زمان‌بندی</button></form>
                            <?php elseif (in_array($status, ['failed','partial_failed'], true) && (int)($item['retry_count'] ?? 0) < 3): ?><form method="post"><input type="hidden" name="csrf" value="<?= cms_escape($csrf) ?>"><input type="hidden" name="action" value="retry"><input type="hidden" name="queue_file" value="<?= cms_escape($file) ?>"><button type="submit" class="social-secondary">تلاش مجدد</button></form>
                            <?php elseif (!empty($item['article_url'])): ?><a href="<?= cms_escape((string)$item['article_url']) ?>" target="_blank" rel="noopener noreferrer">مشاهده مقاله</a><?php else: ?>—<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($queueItems === []): ?><tr><td colspan="5" class="social-empty">موردی با این فیلترها پیدا نشد.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($totalPages > 1): ?><nav class="social-pagination" aria-label="صفحه‌بندی"><?php if ($currentPage > 1): ?><a href="<?= cms_escape($pageUrl($currentPage - 1)) ?>">قبلی</a><?php endif; ?><span>صفحه <?= (int)$currentPage ?> از <?= (int)$totalPages ?></span><?php if ($currentPage < $totalPages): ?><a href="<?= cms_escape($pageUrl($currentPage + 1)) ?>">بعدی</a><?php endif; ?></nav><?php endif; ?>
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
