<?php
declare(strict_types=1);

require_once APP_ROOT . '/app/auth.php';
require_once APP_ROOT . '/app/tenant_settings.php';
if (!$pdo instanceof PDO) {
    echo '<section class="panel"><h2>تاریخچه مقالات</h2><p class="notice">اتصال به دیتابیس برقرار نیست.</p></section>';
    return;
}

auth_ensure_schema($pdo);
$currentUser = auth_current_user($pdo);
if (!$currentUser || ($currentUser['role'] ?? '') === 'admin') { echo '<section class="panel"><p class="notice">دسترسی مجاز نیست.</p></section>'; return; }
$userId = (int)$currentUser['id'];
tenant_settings_ensure_schema($pdo);

function article_history_h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

try {
    // Ensure the history table exists even before the first visit to publishing.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS content_topic_queue (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            site_key CHAR(64) NOT NULL,
            profile_hash CHAR(64) NOT NULL,
            business_topic VARCHAR(180) NOT NULL,
            article_title VARCHAR(180) NOT NULL,
            title_hash CHAR(64) NOT NULL,
            category VARCHAR(100) NOT NULL DEFAULT 'عمومی',
            search_intent VARCHAR(30) NOT NULL DEFAULT 'informational',
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            post_id BIGINT UNSIGNED NULL,
            last_error TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            published_at DATETIME NULL,
            instagram_url TEXT NULL,
            instagram_status VARCHAR(20) NOT NULL DEFAULT 'pending',
            PRIMARY KEY (id),
            UNIQUE KEY uq_site_title (user_id, site_key, title_hash),
            KEY idx_profile_status (user_id, site_key, profile_hash, status, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $userIdColumn = $pdo->query("SHOW COLUMNS FROM content_topic_queue LIKE 'user_id'")->fetch(PDO::FETCH_ASSOC);
    if (!$userIdColumn) {
        $pdo->exec("ALTER TABLE content_topic_queue ADD COLUMN user_id BIGINT UNSIGNED NOT NULL DEFAULT 0 FIRST");
        $pdo->exec("ALTER TABLE content_topic_queue DROP INDEX uq_site_title, ADD UNIQUE KEY uq_site_title (user_id, site_key, title_hash)");
        $pdo->exec("ALTER TABLE content_topic_queue DROP INDEX idx_profile_status, ADD KEY idx_profile_status (user_id, site_key, profile_hash, status, id)");
    }

    // Add Instagram tracking fields to existing installations.
    $columns = $pdo->query("SHOW COLUMNS FROM content_topic_queue")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('instagram_url', $columns, true)) {
        $pdo->exec("ALTER TABLE content_topic_queue ADD COLUMN instagram_url TEXT NULL");
    }
    if (!in_array('instagram_status', $columns, true)) {
        $pdo->exec("ALTER TABLE content_topic_queue ADD COLUMN instagram_status VARCHAR(20) NOT NULL DEFAULT 'pending'");
    }

    $stmt = $pdo->prepare("SELECT article_title, post_id, published_at, site_key, instagram_url, instagram_status FROM content_topic_queue WHERE user_id = :user_id AND status = 'published' ORDER BY published_at DESC, id DESC LIMIT 200");
    $stmt->execute(['user_id' => $userId]);
    $articles = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Prefer the saved live WordPress URL over the static default config.
    $savedSiteUrl = tenant_setting_get($pdo, $userId, 'wp_site_url');
    $wpConfig = require APP_ROOT . '/modules/wordpress/config.php';
    $siteUrl = rtrim(trim(is_string($savedSiteUrl) && $savedSiteUrl !== '' ? $savedSiteUrl : (string)($wpConfig['site_url'] ?? '')), '/');
    $siteUrlParts = parse_url($siteUrl);
    if (!is_array($siteUrlParts)
        || !in_array(strtolower((string)($siteUrlParts['scheme'] ?? '')), ['http', 'https'], true)
        || trim((string)($siteUrlParts['host'] ?? '')) === ''
        || isset($siteUrlParts['user'])
        || isset($siteUrlParts['pass'])
        || preg_match('/[\\x00-\\x20\\x7f]/', $siteUrl) === 1) {
        $siteUrl = '';
    }
} catch (Throwable $e) {
    error_log('[Article history] ' . $e->getMessage());
    echo '<section class="panel"><h2>تاریخچه مقالات</h2><p class="notice">دریافت تاریخچه مقالات انجام نشد. اتصال دیتابیس و ساختار جدول را بررسی کنید.</p></section>';
    return;
}
?>

<section class="panel article-history-page">
    <div class="article-history-heading"><h2>تاریخچه مقالات منتشرشده</h2><a class="article-history-back" href="index.php?module=wordpress-publishing" aria-label="بازگشت به تنظیمات تولید و انتشار مقاله">بازگشت <span aria-hidden="true">←</span></a></div>
    <p>فهرست مقاله‌هایی که با موفقیت منتشر شده‌اند؛ آخرین انتشارها در ابتدای فهرست نمایش داده می‌شوند.</p>

    <div class="article-history-summary">
        <strong><?php echo app_persian_digits((string) count($articles)); ?></strong>
        <span>مقاله در فهرست اخیر</span>
    </div>

    <?php if (!$articles): ?>
        <p>هنوز مقاله‌ای ثبت نشده است. پس از انتشار موفق مقاله، عنوان آن در این بخش نمایش داده می‌شود.</p>
    <?php else: ?>
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>عنوان مقاله</th>
                        <th>تاریخ انتشار</th>
                        <th>وردپرس</th>
                        <th>اینستاگرام</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($articles as $article): ?>
                        <tr>
                            <td><strong><?php echo article_history_h($article['article_title']); ?></strong></td>
                            <td><?php echo article_history_h(function_exists('app_format_jalali_datetime') ? app_format_jalali_datetime($article['published_at'] ?? null) : ($article['published_at'] ?: '—')); ?></td>
                            <td>
                                <?php if (!empty($article['post_id']) && $siteUrl !== ''): ?>
                                    <a href="<?php echo article_history_h($siteUrl . '/?p=' . (int)$article['post_id']); ?>" target="_blank" rel="noopener noreferrer">مشاهده مقاله</a>
                                <?php else: ?>
                                    <span>—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (($article['instagram_status'] ?? 'pending') === 'published'): ?>
                                    <?php
                                        $instagramUrl = trim((string)($article['instagram_url'] ?? ''));
                                        $instagramParts = parse_url($instagramUrl);
                                        $instagramScheme = is_array($instagramParts) ? strtolower((string)($instagramParts['scheme'] ?? '')) : '';
                                        $instagramHost = is_array($instagramParts) ? strtolower((string)($instagramParts['host'] ?? '')) : '';
                                        $instagramPath = is_array($instagramParts) ? (string)($instagramParts['path'] ?? '') : '';
                                        $instagramPort = is_array($instagramParts) ? ($instagramParts['port'] ?? null) : null;
                                        $validInstagramUrl = is_array($instagramParts)
                                            && $instagramScheme === 'https'
                                            && in_array($instagramHost, ['instagram.com', 'www.instagram.com', 'm.instagram.com'], true)
                                            && !isset($instagramParts['user'])
                                            && !isset($instagramParts['pass'])
                                            && ($instagramPort === null || $instagramPort === 443)
                                            && preg_match('~^/(p|reel|tv)/[^/?#]+/?$~', $instagramPath) === 1;
                                    ?>
                                    <?php if ($validInstagramUrl): ?>
                                        <a href="<?php echo article_history_h($instagramUrl); ?>" target="_blank" rel="noopener noreferrer">مشاهده پست</a>
                                    <?php else: ?>
                                        <span>منتشر شده؛ لینک دریافت نشد</span>
                                    <?php endif; ?>
                                <?php elseif (($article['instagram_status'] ?? 'pending') === 'failed'): ?>
                                    <span>انتشار ناموفق</span>
                                <?php else: ?>
                                    <span>هنوز ارسال نشده</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>


