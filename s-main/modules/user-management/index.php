<?php
declare(strict_types=1);

if (!$pdo instanceof PDO) {
    echo '<section class="panel"><p class="notice">اتصال دیتابیس برقرار نیست.</p></section>';
    return;
}
require_once APP_ROOT . '/app/auth.php';
require_once APP_ROOT . '/app/tenant_settings.php';
require_once APP_ROOT . '/app/UserDataManager.php';
auth_ensure_schema($pdo);

$message = '';
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!csrf_is_valid($token)) {
        $error = 'درخواست معتبر نیست؛ صفحه را تازه‌سازی کن.';
    } else {
        $action = (string)($_POST['action'] ?? 'update_status');
        if (in_array($action, ['delete_user', 'delete_all_users'], true)) {
            if (($currentUser['role'] ?? '') !== 'admin') {
                $error = 'فقط مدیر سیستم می‌تواند اطلاعات کاربران را حذف کند.';
            } else {
                try {
                    if ($action === 'delete_all_users') {
                        $ids = $pdo->query("SELECT id FROM users WHERE role = 'user' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
                        if (!$ids) {
                            $result = ['deleted_users' => 0, 'file_cleanup_warnings' => []];
                            $message = 'هیچ حساب مشتری برای حذف وجود ندارد.';
                        } else {
                            $result = UserDataManager::deleteCustomers($pdo, array_map('intval', $ids));
                        }
                    } else {
                        $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
                        if (!$userId || $userId < 1) throw new RuntimeException('شناسه کاربر معتبر نیست.');
                        $result = UserDataManager::deleteCustomers($pdo, [(int)$userId]);
                    }
                    if ($result['deleted_users'] > 0) {
                        $message = $result['deleted_users'] . ' حساب مشتری و اطلاعات وابسته آن به‌صورت دائمی حذف شد.';
                    }
                    if (!empty($result['file_cleanup_warnings'])) $error = implode(' ', $result['file_cleanup_warnings']);
                } catch (Throwable $deleteError) {
                    error_log('[User data deletion] ' . $deleteError->getMessage());
                    $error = 'حذف انجام نشد: ' . $deleteError->getMessage();
                }
            }
        } else {
            $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            $status = (string) ($_POST['status'] ?? '');
            if (!$userId || !in_array($status, ['active', 'disabled'], true)) {
                $error = 'اطلاعات درخواست معتبر نیست.';
            } else {
                $stmt = $pdo->prepare("UPDATE users SET status = :status, updated_at = NOW() WHERE id = :id AND role = 'user'");
                $stmt->execute(['status' => $status, 'id' => $userId]);
                $message = $stmt->rowCount()
                    ? ($status === 'active' ? 'حساب کاربر تأیید و فعال شد.' : 'حساب کاربر غیرفعال شد.')
                    : 'تغییری انجام نشد.';
            }
        }
    }
}

$pdo->exec("CREATE TABLE IF NOT EXISTS content_operations (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,user_id BIGINT UNSIGNED NOT NULL,status VARCHAR(24) NOT NULL DEFAULT 'active',topic_count SMALLINT UNSIGNED NOT NULL DEFAULT 5,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(id),UNIQUE KEY uq_content_operations_user(user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$operationColumns=$pdo->query('SHOW COLUMNS FROM content_operations')->fetchAll(PDO::FETCH_COLUMN);
if(!in_array('keyword_tags_activated',$operationColumns,true))$pdo->exec('ALTER TABLE content_operations ADD COLUMN keyword_tags_activated TINYINT(1) NOT NULL DEFAULT 0 AFTER topic_count');
$stmt = $pdo->query("SELECT u.id, COALESCE(NULLIF(bp.company_name, ''), u.name) AS company_name, u.email, u.status, u.created_at,
    (SELECT wps.site_topic FROM wp_publishing_settings wps WHERE wps.user_id = u.id AND wps.site_topic <> '' ORDER BY wps.updated_at DESC LIMIT 1) AS site_topic,
    bp.monthly_article_count,
    CASE WHEN co.status = 'active' AND COALESCE(co.keyword_tags_activated, 0) = 0 THEN 1 ELSE 0 END AS keyword_tags_pending
    FROM users u LEFT JOIN business_profiles bp ON bp.user_id = u.id
    LEFT JOIN content_operations co ON co.user_id = u.id
    WHERE u.role = 'user' ORDER BY u.created_at DESC, u.id DESC");
$users = $stmt->fetchAll();
$pendingKeywordUsers=0;
foreach($users as $userItem)if((int)$userItem['keyword_tags_pending']===1)$pendingKeywordUsers++;
foreach ($users as &$userItem) {
    try {
        $userItem['wp_site_url'] = tenant_setting_get($pdo, (int)$userItem['id'], 'wp_site_url');
    } catch (Throwable $e) {
        error_log('[User management WordPress URL] ' . $e->getMessage());
        $userItem['wp_site_url'] = '';
    }
}
unset($userItem);

?>
<section class="panel">
  <h2>مدیریت کاربران</h2>
  <p>حساب‌های مشتری و مشخصات کسب‌وکار ثبت‌شده در سیستم.</p>

  <?php if ($message !== ''): ?><div class="notice"><?= e($message) ?></div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="notice"><?= e($error) ?></div><?php endif; ?>
  <?php if ($users): ?>
    <form method="post" onsubmit="return confirm('تمام حساب‌های مشتری و اطلاعات وابسته آن‌ها به‌صورت دائمی و بدون نسخه پشتیبان حذف می‌شود. ادامه می‌دهید؟')" style="margin:12px 0">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="delete_all_users">
      <button type="submit" class="button button-danger">حذف تمام کاربران و اطلاعاتشان</button>
    </form>
  <?php endif; ?>
  <?php if (!$users): ?>
    <p>هنوز کاربری ثبت‌نام نکرده است. برای آزمایش، از صفحه ثبت‌نام یک حساب مشتری بساز.</p>
  <?php else: ?>
    <div class="table-wrap"><table class="users-table">
      <thead><tr><th>شرکت</th><th>موضوع سایت</th><th>وضعیت</th><th>تگ</th><th>سئو</th><th>عملیات</th></tr></thead>
      <tbody>
      <?php foreach ($users as $item): ?>
        <tr>
          <td><strong><?= e($item['company_name']) ?></strong><br><small><?= e($item['email']) ?></small></td>
          <td><?= e($item['site_topic'] ?: 'ثبت نشده') ?><br><small><?= e($item['wp_site_url'] ?: 'آدرس وردپرس ثبت نشده') ?></small></td>
          <td>
            <form method="post" style="display:inline-flex;gap:6px;align-items:center">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="user_id" value="<?= (int)$item['id'] ?>">
              <?php if ($item['status'] === 'pending'): ?>
                <span class="status-pill is-pending">در انتظار تأیید</span>
              <?php endif; ?>
              <?php $isUserActive = $item['status'] === 'active'; ?>
              <button type="submit" name="status" value="<?= $isUserActive ? 'disabled' : 'active' ?>" class="user-status-toggle <?= $isUserActive ? 'is-on' : 'is-off' ?>" aria-label="<?= $isUserActive ? 'غیرفعال کردن کاربر' : 'فعال کردن کاربر' ?>" aria-pressed="<?= $isUserActive ? 'true' : 'false' ?>">
                <span class="user-status-toggle-knob"></span><span class="user-status-toggle-label"><?= $isUserActive ? 'ON' : 'OFF' ?></span>
              </button>
            </form>
          </td>
          <td>
            <a data-keyword-user-link="<?= (int)$item['id'] ?>" href="index.php?module=keyword-bank&amp;user_id=<?= (int)$item['id'] ?>">کلمات کلیدی<?php if ((int)$item['keyword_tags_pending'] === 1): ?><span class="nav-notification-badge keyword-user-notification-badge" aria-label="تگ‌ها هنوز فعال نشده‌اند">!</span><?php endif; ?></a>
          </td>
          <td>
           
              <div class="user-seo-action"><a  href="index.php?module=seo-analysis-history&amp;user_id=<?= (int)$item['id'] ?>">تحلیل سئو</a></div>
           
          </td>
          
          
           <td>
            <div class="user-management-actions">
              
              <?php if ($item['status'] === 'active'): ?>
                <a href="index.php?module=content-operations&amp;user_id=<?= (int)$item['id'] ?>">مشاهده عملیات</a>
              <?php endif; ?>
              <form method="post" onsubmit="return confirm('تمام اطلاعات این کاربر به‌صورت دائمی و بدون نسخه پشتیبان حذف شود؟')" style="display:inline">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="delete_user">
                <input type="hidden" name="user_id" value="<?= (int)$item['id'] ?>">
                <button type="submit" class="button button-danger button-small">حذف کاربر</button>
              </form>
            </div>
          </td>
          
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>

