<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/modules/multilingual/translation_service.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('settings.manage');
header('Cache-Control: no-store, private, max-age=0, must-revalidate');
header('Pragma: no-cache');

$report = ['locales' => [], 'source_total' => 0, 'source_examined' => 0, 'truncated' => false];
$error = '';
try {
    $pdo = cms_auth_db();
    $languages = cms_multilingual_languages($pdo);
    $report['source_total'] = (int) $pdo->query(
        "SELECT COUNT(*) FROM content_items
         WHERE status = 'published' AND content_type IN ('page','article')"
    )->fetchColumn();
    $limit = 2000;
    $report['truncated'] = $report['source_total'] > $limit;
    $sourceRows = $pdo->query(
        "SELECT public_id, content_type, title, slug, source_hash,
                SHA2(CONCAT(COALESCE(title, ''), CHAR(31), COALESCE(slug, ''), CHAR(31), COALESCE(excerpt, '')), 256) AS meta_hash
         FROM content_items
         WHERE status = 'published' AND content_type IN ('page','article')
         ORDER BY public_id LIMIT " . ($limit + 1)
    )->fetchAll(PDO::FETCH_ASSOC);
    if (count($sourceRows) > $limit) $sourceRows = array_slice($sourceRows, 0, $limit);
    $report['source_examined'] = count($sourceRows);

    $entriesQuery = $pdo->prepare(
        'SELECT id, content_type, status, equivalence_verified, source_hash, source_meta_hash, html_path
         FROM mod_multilingual_entries WHERE source_content_id = :source_id AND locale = :locale LIMIT 1'
    );
    $queueQuery = $pdo->prepare(
        "SELECT status, COUNT(*) AS total FROM mod_multilingual_build_queue
         WHERE locale = :locale AND status IN ('pending','processing','failed') GROUP BY status"
    );
    $noticeQuery = $pdo->prepare(
        "SELECT status, COUNT(*) AS total FROM mod_multilingual_translation_notices
         WHERE locale = :locale GROUP BY status"
    );
    $publishedRootPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'published';
    $publishedRoot = realpath($publishedRootPath);
    $publishedRootSafe = $publishedRoot !== false && !is_link($publishedRootPath) && is_dir($publishedRoot);

    foreach ($languages as $language) {
        $locale = (string) ($language['locale'] ?? '');
        // Show only languages selected and enabled in the language settings.
        if ($locale === '' || !empty($language['is_source']) || (int) ($language['is_enabled'] ?? 0) !== 1) continue;
        $counts = [
            'missing' => 0, 'stale' => 0, 'draft' => 0, 'unverified' => 0,
            'published_file_ok' => 0, 'published_file_missing' => 0, 'other' => 0,
            'shared_strings_ok' => false, 'shared_files_ok' => false,
            'shared_strings_issues' => [], 'shared_files_issues' => [],
            'queue_pending' => 0, 'queue_processing' => 0, 'queue_failed' => 0,
            'notices' => [], 'issues' => [],
        ];
        $markIssue = static function (string $key, array $source, string $reason) use (&$counts): void {
            $counts[$key]++;
            if (count($counts['issues']) < 100) {
                $counts['issues'][] = [
                    'title' => (string) ($source['title'] ?? ''),
                    'slug' => (string) ($source['slug'] ?? ''),
                    'id' => (string) ($source['public_id'] ?? ''),
                    'type' => (string) ($source['content_type'] ?? ''),
                    'reason' => $reason,
                ];
            }
        };
        foreach ($sourceRows as $source) {
            $entriesQuery->execute(['source_id' => (string) $source['public_id'], 'locale' => $locale]);
            $entry = $entriesQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($entry)) {
                $markIssue('missing', $source, 'رکورد ترجمه برای این زبان وجود ندارد.');
                continue;
            }
            $status = (string) ($entry['status'] ?? '');
            $fresh = is_string($entry['source_hash'] ?? null)
                && hash_equals((string) $source['source_hash'], (string) $entry['source_hash'])
                && is_string($entry['source_meta_hash'] ?? null)
                && hash_equals((string) $source['meta_hash'], (string) $entry['source_meta_hash']);
            if (!$fresh) {
                $markIssue('stale', $source, 'اثر انگشت محتوا یا اطلاعات صفحه با نسخهٔ فعلی فارسی برابر نیست.');
                continue;
            }
            if ($status === 'draft') {
                $markIssue('draft', $source, 'ترجمه هنوز پیش‌نویس است.');
                continue;
            }
            if ($status !== 'published') {
                $markIssue('other', $source, 'وضعیت رکورد ترجمه منتشرشده نیست.');
                continue;
            }
            if ((int) ($entry['equivalence_verified'] ?? 0) !== 1) {
                $markIssue('unverified', $source, 'تأیید ساختاری ترجمه ثبت نشده است.');
                continue;
            }
            $relative = str_replace('\\', '/', (string) ($entry['html_path'] ?? ''));
            $prefix = 'published/' . $locale . '/';
            if (!$publishedRootSafe || !str_starts_with($relative, $prefix)) {
                $markIssue('published_file_missing', $source, 'فایل مقصد مفقود، نامعتبر یا ناسازگار با زبان و مسیر مورد انتظار است.');
                continue;
            }
            $tail = substr($relative, strlen($prefix));
            if (preg_match('~\A(?:[\p{L}\p{M}\p{N}\x{200C}_-]+/)*index\.html\z~uD', $tail) !== 1
                || (string) ($entry['content_type'] ?? '') !== (string) $source['content_type']
                || ((string) $source['content_type'] === 'article') !== str_starts_with($tail, 'article/')) {
                $markIssue('published_file_missing', $source, 'فایل مقصد مفقود، نامعتبر یا ناسازگار با زبان و مسیر مورد انتظار است.');
                continue;
            }
            $localeRoot = $publishedRoot . DIRECTORY_SEPARATOR . $locale;
            $file = $publishedRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, substr($relative, strlen('published/')));
            $realLocale = realpath($localeRoot);
            $realFile = realpath($file);
            if (is_link($localeRoot) || is_link($file) || $realLocale === false || $realFile === false
                || !cms_multilingual_path_within($realLocale, $publishedRoot)
                || !cms_multilingual_path_within($realFile, $realLocale)
                || !is_file($realFile) || !is_readable($realFile) || filesize($realFile) > 33_554_432) {
                $markIssue('published_file_missing', $source, 'فایل مقصد مفقود، نامعتبر یا ناسازگار با زبان و مسیر مورد انتظار است.');
                continue;
            }
            $html = @file_get_contents($realFile);
            if (!is_string($html) || $html === '' || preg_match('//u', $html) !== 1) {
                $markIssue('published_file_missing', $source, 'فایل مقصد مفقود، نامعتبر یا ناسازگار با زبان و مسیر مورد انتظار است.');
                continue;
            }
            try {
                cms_multilingual_assert_target_html_localized($html, $locale);
            } catch (Throwable) {
                $markIssue('published_file_missing', $source, 'فایل مقصد مفقود، نامعتبر یا ناسازگار با زبان و مسیر مورد انتظار است.');
                continue;
            }
            $direction = cms_multilingual_locale_direction($locale);
            if (preg_match('~<html\\b([^>]*)>~i', $html, $htmlTag) !== 1
                || preg_match('/\\blang\\s*=\\s*(["\\x27])(.*?)\\1/i', (string) $htmlTag[1], $langMatch) !== 1
                || preg_match('/\\bdir\\s*=\\s*(["\\x27])(.*?)\\1/i', (string) $htmlTag[1], $dirMatch) !== 1
                || html_entity_decode((string) $langMatch[2], ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $locale
                || strtolower(html_entity_decode((string) $dirMatch[2], ENT_QUOTES | ENT_HTML5, 'UTF-8')) !== $direction) {
                $markIssue('published_file_missing', $source, 'فایل مقصد مفقود، نامعتبر یا ناسازگار با زبان و مسیر مورد انتظار است.');
                continue;
            }
            $identity = cms_multilingual_html_source_identity($html);
            if ($identity !== null && !hash_equals(strtoupper((string) $source['public_id']), $identity)) {
                $markIssue('published_file_missing', $source, 'فایل مقصد مفقود، نامعتبر یا ناسازگار با زبان و مسیر مورد انتظار است.');
                continue;
            }
            $counts['published_file_ok']++;
        }

        try {
            $sharedSources = cms_multilingual_shared_sources($pdo);
            $sharedRowsQuery = $pdo->prepare(
                'SELECT component_key, source_hash, translation, status
                 FROM mod_multilingual_shared WHERE locale = :locale'
            );
            $sharedRowsQuery->execute(['locale' => $locale]);
            $sharedRows = [];
            foreach ($sharedRowsQuery->fetchAll(PDO::FETCH_ASSOC) as $sharedRow) {
                $sharedRows[(string) $sharedRow['component_key']] = $sharedRow;
            }
            foreach ($sharedSources as $sharedSource) {
                $key = (string) ($sharedSource['key'] ?? '');
                $sourceText = (string) ($sharedSource['source'] ?? '');
                $row = $sharedRows[$key] ?? null;
                $reason = '';
                if (!is_array($row)) {
                    $reason = 'رکورد ترجمه برای این رشته مشترک وجود ندارد.';
                } elseif ((string) ($row['status'] ?? '') !== 'approved') {
                    $reason = 'ترجمه این رشته هنوز تأیید نشده است.';
                } elseif (!is_string($row['source_hash'] ?? null)
                    || !hash_equals(hash('sha256', $sourceText), (string) $row['source_hash'])) {
                    $reason = 'متن مبدأ این رشته پس از ثبت ترجمه تغییر کرده است.';
                } elseif (!is_string($row['translation'] ?? null) || trim((string) $row['translation']) === '') {
                    $reason = 'متن ترجمه خالی است.';
                } elseif (cms_multilingual_translation_is_source_copy($sourceText, (string) $row['translation'], $locale)) {
                    $reason = 'متن مقصد هنوز به زبان مبدأ باقی مانده است.';
                } elseif (!cms_multilingual_translation_preserves_protected_tokens($sourceText, (string) $row['translation'], $locale)) {
                    $reason = 'کدها، جای‌نگهدارها یا بخش‌های محافظت‌شده با مبدأ تطابق ندارند.';
                }
                if ($reason !== '' && count($counts['shared_strings_issues']) < 100) {
                    $counts['shared_strings_issues'][] = ['key' => $key, 'reason' => $reason];
                }
            }
            $counts['shared_strings_ok'] = $counts['shared_strings_issues'] === [];
        } catch (Throwable $sharedError) {
            $counts['shared_strings_issues'][] = [
                'key' => 'shared-translations',
                'reason' => 'بررسی رکوردهای ترجمه مشترک به خطا خورد: ' . get_class($sharedError),
            ];
            error_log('Multilingual read-only shared translation check failed for ' . $locale . ': ' . get_class($sharedError));
        }

        $localeRoot = $publishedRootSafe ? $publishedRoot . DIRECTORY_SEPARATOR . $locale : '';
        $localeSafe = $publishedRootSafe && !is_link($localeRoot) && is_dir($localeRoot);
        $sharedOk = $localeSafe;
        if (!$publishedRootSafe) {
            $counts['shared_files_issues'][] = 'پوشه published در مسیر امن و قابل‌خواندن نیست.';
        } elseif (!$localeSafe) {
            $counts['shared_files_issues'][] = 'پوشه خروجی این زبان وجود ندارد یا مسیر آن معتبر نیست.';
        }
        foreach (['header.html' => 'header', 'footer.html' => 'footer'] as $fileName => $tag) {
            $file = $localeRoot . DIRECTORY_SEPARATOR . '_shared' . DIRECTORY_SEPARATOR . $fileName;
            $real = $localeSafe ? realpath($file) : false;
            if (!$sharedOk || is_link($file) || $real === false || !is_file($real)
                || !is_readable($real) || filesize($real) > 1_048_576
                || !cms_multilingual_path_within($real, $localeRoot)) {
                $sharedOk = false;
                $counts['shared_files_issues'][] = $fileName . ': فایل وجود ندارد، قابل‌خواندن نیست یا مسیر امنی ندارد.';
                continue;
            }
            $html = @file_get_contents($real);
            if (!is_string($html) || $html === '' || preg_match('~<' . $tag . '\\b~i', $html) !== 1) {
                $sharedOk = false;
                $counts['shared_files_issues'][] = $fileName . ': محتوای HTML خالی است یا تگ اصلی ' . $tag . ' وجود ندارد.';
                continue;
            }
            try {
                cms_multilingual_assert_target_html_localized($html, $locale);
            } catch (Throwable) {
                $sharedOk = false;
                $counts['shared_files_issues'][] = $fileName . ': متن فایل از بررسی زبان مقصد عبور نکرد.';
            }
        }
        $counts['shared_files_ok'] = $sharedOk;

        $queueQuery->execute(['locale' => $locale]);
        foreach ($queueQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = match ((string) $row['status']) {
                'pending' => 'queue_pending',
                'processing' => 'queue_processing',
                'failed' => 'queue_failed',
                default => null,
            };
            if ($key !== null) $counts[$key] = (int) $row['total'];
        }
        $noticeQuery->execute(['locale' => $locale]);
        foreach ($noticeQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts['notices'][(string) $row['status']] = (int) $row['total'];
        }
        $report['locales'][] = [
            'locale' => $locale,
            'native_name' => (string) ($language['native_name'] ?? $locale),
            'enabled' => (int) ($language['is_enabled'] ?? 0) === 1,
            'public_ready' => (int) ($language['is_public_ready'] ?? 0) === 1,
            'counts' => $counts,
        ];
    }
} catch (Throwable $exception) {
    $error = 'گزارش کامل نشد: ' . $exception->getMessage();
    error_log('Multilingual integrity report failed: ' . get_class($exception));
}

?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>سلامت ترجمه‌های چندزبانه</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<style>
.translation-report{display:grid;gap:16px}
.translation-report-card{border:1px solid var(--border-color,#ddd);border-radius:7px;padding:16px}
.translation-report-card header{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.translation-report-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:9px;margin:14px 0}
.translation-report-grid span{border:1px solid var(--border-color,#ddd);border-radius:6px;padding:9px}
.translation-report-grid b{display:block;font-size:20px;margin-top:4px}
.translation-report-state{font-size:13px;color:var(--text-muted,#777)}
.translation-report-ok{color:#16834a}.translation-report-warn{color:#b45309}
.translation-report-actions{display:flex;gap:10px;flex-wrap:wrap;margin:14px 0}
.translation-report-actions a{display:inline-block;padding:9px 13px;border:1px solid var(--border-color,#ddd);border-radius:6px;text-decoration:none}
</style>
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'multilingual-integrity'; $adminTitle = 'سلامت ترجمه‌ها'; require __DIR__ . '/layout-start.php'; ?>
<main>
<section class="panel translation-report">
<header><div><h2>گزارش فقط‌خواندنی زبان‌ها و ترجمه‌ها</h2><p>این صفحه فقط دیتابیس و فایل‌های موجود را می‌خواند؛ هیچ سفارش، صف، ترجمه، فایل یا وضعیت انتشار را تغییر نمی‌دهد.</p></div></header>
<div class="translation-report-actions">
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/settings.php?tab=languages') ?>">بازگشت به تنظیمات زبان‌ها</a>
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/multilingual-integrity.php') ?>">اجرای دوبارهٔ بررسی</a>
</div>
<?php if ($error !== ''): ?>
<div class="notice error" role="alert"><?= cms_escape($error) ?></div>
<?php else: ?>
<p class="hint">محتوای مبدأ منتشرشده: <?= (int) $report['source_total'] ?> مورد
<?php if ($report['truncated']): ?> — برای محدودکردن فشار سرور فقط ۲۰۰۰ مورد نخست بررسی شد.<?php endif; ?></p>
<?php if ($report['locales'] === []): ?><p class="empty">زبان مقصدی در جدول زبان‌ها ثبت نشده است.</p><?php endif; ?>
<?php foreach ($report['locales'] as $localeReport): $c = $localeReport['counts']; ?>
<article class="translation-report-card">
<header><div><h3><?= cms_escape($localeReport['native_name']) ?> <code dir="ltr"><?= cms_escape($localeReport['locale']) ?></code></h3><p class="translation-report-state"><?= $localeReport['enabled'] ? 'فعال' : 'غیرفعال' ?> · <?= $localeReport['public_ready'] ? 'آمادهٔ مسیریابی عمومی' : 'هنوز برای مسیریابی عمومی آماده نیست' ?></p></div></header>
<div class="translation-report-grid">
<span>محتوای مبدأ بررسی‌شده<b><?= (int) $report['source_total'] ?></b></span>
<span>رکورد ترجمه موجود در موارد بررسی‌شده<b><?= (int) ($report['source_examined'] - $c['missing']) ?></b></span>
<span>بدون ترجمه<b><?= (int) $c['missing'] ?></b></span>
<span>قدیمی / ناسازگار با مبدأ<b><?= (int) $c['stale'] ?></b></span>
<span>پیش‌نویس<b><?= (int) $c['draft'] ?></b></span>
<span>تأیید ساختاری‌نشده<b><?= (int) $c['unverified'] ?></b></span>
<span>ترجمه منتشرشده و فایل معتبر<b><?= (int) $c['published_file_ok'] ?></b></span>
<span>فایل منتشرشدهٔ مفقود / نامعتبر<b><?= (int) $c['published_file_missing'] ?></b></span>
<span>وضعیت‌های دیگر<b><?= (int) $c['other'] ?></b></span>
<span>صف در انتظار<b><?= (int) $c['queue_pending'] ?></b></span>
<span>صف در حال پردازش<b><?= (int) $c['queue_processing'] ?></b></span>
<span>صف ناموفق<b><?= (int) $c['queue_failed'] ?></b></span>
</div>
<?php if ($c['issues'] !== []): ?>
<h4>موارد نیازمند رسیدگی (حداکثر ۱۰۰ مورد نخست)</h4>
<div class="table-responsive"><table class="admin-table">
<thead><tr><th>محتوا</th><th>نوع</th><th>نامک</th><th>شناسه</th><th>علت</th></tr></thead><tbody>
<?php foreach ($c['issues'] as $issue): ?>
<tr><td><?= cms_escape($issue['title']) ?></td><td><?= $issue['type'] === 'article' ? 'مقاله' : 'برگه' ?></td><td><code dir="ltr"><?= cms_escape($issue['slug']) ?></code></td><td><code dir="ltr"><?= cms_escape($issue['id']) ?></code></td><td><?= cms_escape($issue['reason']) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<p class="<?= $c['shared_strings_ok'] ? 'translation-report-ok' : 'translation-report-warn' ?>">رشته‌های مشترک سربرگ/پابرگ: <?= $c['shared_strings_ok'] ? 'ترجمه‌های تأییدشده موجود است' : 'ناقص یا نیازمند بررسی' ?></p>
<?php if ($c['shared_strings_issues'] !== []): ?><ul class="translation-report-state"><?php foreach ($c['shared_strings_issues'] as $sharedIssue): ?><li><code dir="ltr"><?= cms_escape($sharedIssue['key']) ?></code> — <?= cms_escape($sharedIssue['reason']) ?></li><?php endforeach; ?></ul><?php endif; ?>
<p class="<?= $c['shared_files_ok'] ? 'translation-report-ok' : 'translation-report-warn' ?>">فایل‌های HTML سربرگ و پابرگ: <?= $c['shared_files_ok'] ? 'موجود و از نظر زبان قابل‌قبول' : 'ناقص، مفقود یا نیازمند بررسی' ?></p>
<?php if ($c['shared_files_issues'] !== []): ?><ul class="translation-report-state"><?php foreach ($c['shared_files_issues'] as $sharedFileIssue): ?><li><?= cms_escape($sharedFileIssue) ?></li><?php endforeach; ?></ul><?php endif; ?>
<?php if ($c['notices'] !== []): ?><p class="translation-report-state">اعلان‌های ترجمه:
<?php foreach ($c['notices'] as $noticeStatus => $noticeCount): ?><?= cms_escape($noticeStatus) ?>: <?= (int) $noticeCount ?>؛ <?php endforeach; ?></p><?php else: ?><p class="translation-report-state">اعلان ترجمهٔ ثبت‌شده‌ای وجود ندارد.</p><?php endif; ?>
</article>
<?php endforeach; ?>
<p class="hint">«فایل معتبر» در این گزارش به معنی وجود فایل در مسیر امن و عبور از بررسی زبان مقصد است؛ این گزارش جایگزین بازبینی انسانی ترجمه، لینک‌ها و ظاهر صفحه نیست. برای بررسی رشته‌های مشترک، فقط وضعیت ذخیره‌شده خوانده می‌شود و هیچ بازسازی HTML انجام نمی‌گیرد.</p>
<?php endif; ?>
</section>
</main>
<?php require __DIR__ . '/layout-end.php'; ?>
</body>
</html>
