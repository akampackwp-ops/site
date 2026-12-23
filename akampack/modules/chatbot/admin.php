<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/assets.php';
require_once dirname(__DIR__, 2) . '/app/authorization.php';
require_once __DIR__ . '/lib.php';

cms_admin_security_headers();
$actor = cms_require_permission('settings.manage');
chatbot_storage_bootstrap();
chatbot_tables_install();
$pdo = chatbot_db();
$error = '';
$notice = '';
$tab = is_string($_GET['tab'] ?? null) ? (string)$_GET['tab'] : 'settings';
$allowedTabs = ['settings', 'chats', 'access', 'knowledge'];
if (!in_array($tab, $allowedTabs, true) || $tab === 'overview') $tab = 'settings';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!chatbot_csrf_valid($_POST['csrf'] ?? null)) { http_response_code(403); exit('درخواست معتبر نیست.'); }
    try {
        $action = chatbot_input_string($_POST, 'action');
        if ($action === 'save_settings') {
            chatbot_config_save($_POST);
            $notice = 'تنظیمات ذخیره شد.';
            $tab = 'settings';
        } elseif ($action === 'delete_knowledge') {
            $level = chatbot_input_string($_POST, 'knowledge_level');
            $filename = chatbot_input_string($_POST, 'knowledge_file');
            if (!isset(CHATBOT_LEVELS[$level]) || !preg_match('/\\A[a-f0-9]{24}\\.(?:txt|md)\\z/D', $filename)) throw new InvalidArgumentException('شناسه فایل دانش معتبر نیست.');
            $directory = chatbot_root() . '/knowledge/' . strtolower($level);
            clearstatcache(true, $directory);
            $directoryInfo = @lstat($directory);
            if (!is_array($directoryInfo) || (($directoryInfo['mode'] & 0170000) !== 0040000) || is_link($directory)) throw new RuntimeException('پوشه فایل دانش معتبر نیست.');
            $path = $directory . DIRECTORY_SEPARATOR . $filename;
            clearstatcache(true, $path);
            $info = @lstat($path);
            if (!is_array($info) || (($info['mode'] & 0170000) !== 0100000) || is_link($path)) throw new RuntimeException('فایل دانش پیدا نشد یا نوع آن معتبر نیست.');
            $metaPath = $path . '.json';
            clearstatcache(true, $metaPath);
            $metaInfo = @lstat($metaPath);
            if ($metaInfo !== false && (!is_array($metaInfo) || (($metaInfo['mode'] & 0170000) !== 0100000) || is_link($metaPath))) throw new RuntimeException('فایل مجوز دانش معتبر نیست.');
            if (!@unlink($path)) throw new RuntimeException('حذف فایل دانش ناموفق بود.');
            clearstatcache(true, $path);
            if (@lstat($path) !== false) throw new RuntimeException('حذف فایل دانش تأیید نشد.');
            if ($metaInfo !== false) {
                if (!@unlink($metaPath)) throw new RuntimeException('فایل اصلی حذف شد اما پاک‌سازی مجوز فایل دانش ناموفق بود.');
                clearstatcache(true, $metaPath);
                if (@lstat($metaPath) !== false) throw new RuntimeException('پاک‌شدن فایل مجوز دانش تأیید نشد.');
            }
            $notice = 'فایل دانش حذف شد.';
            $tab = 'knowledge';
        } elseif ($action === 'add_knowledge') {
            $level = chatbot_input_string($_POST, 'knowledge_level', 'PUBLIC');
            $file = $_FILES['knowledge_file'] ?? null;
            if (!is_array($file)) throw new InvalidArgumentException('فایل دانش ارسال نشده است.');
            $allowedHashes = $_POST['allowed_hashes'] ?? [];
            if (!is_array($allowedHashes)) throw new InvalidArgumentException('فهرست کدهای مجاز معتبر نیست.');
            foreach ($allowedHashes as $hash) if (!is_string($hash)) throw new InvalidArgumentException('شناسه کد دسترسی معتبر نیست.');
            chatbot_add_knowledge($file, $level, $allowedHashes);
            $notice = 'فایل دانش با موفقیت اضافه شد.';
            $tab = 'knowledge';
        } elseif ($action === 'add_code') {
            $name = trim(chatbot_input_string($_POST, 'full_name'));
            $level = chatbot_input_string($_POST, 'access_level', 'PUBLIC');
            $gender = chatbot_input_string($_POST, 'gender');
            if ($name === '' || mb_strlen($name) > 120 || !isset(CHATBOT_LEVELS[$level]) || $level === 'RESTRICTED' || !in_array($gender, ['', 'M', 'F'], true)) throw new InvalidArgumentException('اطلاعات کد دسترسی معتبر نیست.');
            $code = strtolower(trim(chatbot_input_string($_POST, 'access_code')));
            if ($code === '') $code = bin2hex(random_bytes(8));
            if (!preg_match('/\A[a-z0-9]{8,32}\z/D', $code)) throw new InvalidArgumentException('کد باید ۸ تا ۳۲ نویسه انگلیسی یا عددی باشد.');
            $stmt = $pdo->prepare('INSERT INTO mod_chatbot_access_codes (code_hash, display_code, full_name, access_level, gender, active) VALUES (:hash, :code, :name, :level, :gender, 1)');
            $maskedCode = str_repeat('*', max(0, strlen($code) - 4)) . substr($code, -4);
            $stmt->execute(['hash' => hash_hmac('sha256', $code, cms_rate_limit_secret()), 'code' => $maskedCode, 'name' => $name, 'level' => $level, 'gender' => $gender]);
            $_SESSION['chatbot_new_code'] = $code;
            $notice = 'کد دسترسی ایجاد شد. کد یک‌بار در بالای صفحه نمایش داده می‌شود.';
            $tab = 'access';
        } elseif ($action === 'deactivate_code') {
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || $id < 1) throw new InvalidArgumentException('شناسه کد معتبر نیست.');
            $stmt = $pdo->prepare('UPDATE mod_chatbot_access_codes SET active = 0 WHERE id = :id');
            $stmt->execute(['id' => $id]);
            $notice = 'کد دسترسی غیرفعال شد.';
            $tab = 'access';
        } elseif ($action === 'delete_phone') {
            if (!isset($_POST['phone']) || !is_string($_POST['phone'])) throw new InvalidArgumentException('شماره تماس معتبر نیست.');
            $phone = trim($_POST['phone']);
            if ($phone === '' || mb_strlen($phone) > 40) throw new InvalidArgumentException('شماره تماس معتبر نیست.');
            $stmt = $pdo->prepare('DELETE FROM mod_chatbot_chats WHERE visitor_phone = :phone');
            $stmt->execute(['phone' => $phone]);
            $notice = 'گفتگوهای این شماره حذف شد.';
            $tab = 'chats';
        } elseif ($action === 'delete_all') {
            if (($_POST['confirm_delete'] ?? '') !== '1') throw new InvalidArgumentException('برای حذف همه گفتگوها، تأیید را علامت بزنید.');
            $configLock=chatbot_config_lock();
            try{
                if($pdo->inTransaction())throw new RuntimeException('تراکنش دیگری در حال اجراست؛ پاک‌سازی انجام نشد.');
                $pdo->beginTransaction();
                try{
                    $pdo->exec('DELETE FROM mod_chatbot_chats');
                    $pdo->exec('DELETE FROM mod_chatbot_cache');
                    $config = chatbot_config(); $config['history_version'] = (int)($config['history_version'] ?? 1) + 1;
                    chatbot_config_write($config);
                    if(!$pdo->commit())throw new RuntimeException('ثبت نهایی پاک‌سازی انجام نشد.');
                }catch(Throwable $deleteError){
                    if($pdo->inTransaction())$pdo->rollBack();
                    throw $deleteError;
                }
            }finally{chatbot_config_unlock($configLock);}
            $notice = 'تاریخچه گفتگوها و کش پاک شد.';
            $tab = 'chats';
        } elseif ($action === 'export_csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename=chatbot-conversations-' . gmdate('Y-m-d') . '.csv');
            header('X-Content-Type-Options: nosniff');
            $out = fopen('php://output', 'w');
            if (!is_resource($out)) throw new RuntimeException('ساخت خروجی CSV ممکن نیست.');
            if (fwrite($out, "\xEF\xBB\xBF") !== 3) throw new RuntimeException('نوشتن نشانگر UTF-8 خروجی CSV ناموفق بود.');
            if (fputcsv($out, ['Session', 'Name', 'Phone', 'Email', 'Question', 'Answer', 'Date']) === false) throw new RuntimeException('نوشتن سرستون‌های CSV ناموفق بود.');
            $safeCell = static function (mixed $value): string {
                $text = (string)$value;
                return preg_match('/\\A\\s*[=+@\\-]/u', $text) === 1 ? "'" . $text : $text;
            };
            $lastCreatedAt = null;
            $lastId = 0;
            do {
                if ($lastCreatedAt === null) {
                    $stmt = $pdo->query('SELECT id, session_id, visitor_name, visitor_phone, visitor_email, question, answer, created_at FROM mod_chatbot_chats ORDER BY created_at ASC, id ASC LIMIT 500');
                } else {
                    $stmt = $pdo->prepare('SELECT id, session_id, visitor_name, visitor_phone, visitor_email, question, answer, created_at FROM mod_chatbot_chats WHERE created_at > :created OR (created_at = :created AND id > :id) ORDER BY created_at ASC, id ASC LIMIT 500');
                    $stmt->execute(['created' => $lastCreatedAt, 'id' => $lastId]);
                }
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    if (connection_aborted()) { fclose($out); exit; }
                    if (fputcsv($out, array_map($safeCell, [$row['session_id'], $row['visitor_name'], $row['visitor_phone'], $row['visitor_email'], $row['question'], $row['answer'], $row['created_at']])) === false) throw new RuntimeException('نوشتن ردیف CSV ناموفق بود.');
                    $lastCreatedAt = (string)$row['created_at'];
                    $lastId = (int)$row['id'];
                }
            } while (count($rows) === 500);
            if (!fclose($out)) throw new RuntimeException('بستن خروجی CSV ناموفق بود.');
            exit;
        } else {
            throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
        }
    } catch (Throwable $exception) {
        if (($_POST['action'] ?? null) === 'export_csv') {
            if (isset($out) && is_resource($out)) fclose($out);
            error_log('Chatbot CSV export failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
            exit;
        }
        $error = $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'عملیات انجام نشد. گزارش خطای سرور را بررسی کنید.';
        if (!$exception instanceof InvalidArgumentException) error_log('Chatbot admin operation failed: ' . get_class($exception) . ' / ' . $exception->getMessage());
    }
}

$config = chatbot_config();
$chats = [];
if ($tab === 'chats') {
    $stmt = $pdo->query("SELECT session_id, MIN(id) AS conversation_number, MAX(visitor_name) AS visitor_name, MAX(visitor_phone) AS visitor_phone, MAX(visitor_email) AS visitor_email, MAX(visitor_details) AS visitor_details, COUNT(*) AS message_count, MAX(created_at) AS last_time FROM mod_chatbot_chats GROUP BY session_id ORDER BY last_time DESC LIMIT 300");
    $chats = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
$codes = in_array($tab, ['access', 'knowledge'], true) ? $pdo->query('SELECT id, code_hash, display_code, full_name, access_level, gender, active, created_at FROM mod_chatbot_access_codes ORDER BY active DESC, id DESC')->fetchAll(PDO::FETCH_ASSOC) : [];
$knowledgeFiles = [];
if ($tab === 'knowledge') {
    try {
        foreach (CHATBOT_LEVELS as $level => $rank) {
            $directory = chatbot_root() . '/knowledge/' . strtolower($level);
            clearstatcache(true, $directory);
            $directoryInfo = @lstat($directory);
            if (!is_array($directoryInfo) || (($directoryInfo['mode'] & 0170000) !== 0040000) || is_link($directory)) throw new RuntimeException('پوشه دانش دارای سطح دسترسی معتبر نیست.');
            $files = glob($directory . '/*.txt');
            $mdFiles = glob($directory . '/*.md');
            if ($files === false || $mdFiles === false) throw new RuntimeException('فهرست فایل‌های دانش خوانده نشد.');
            foreach (array_merge($files, $mdFiles) as $file) {
                clearstatcache(true, $file);
                $info = @lstat($file);
                if (!is_array($info) || (($info['mode'] & 0170000) !== 0100000) || is_link($file)) throw new RuntimeException('فهرست دانش شامل فایل غیرعادی یا پیوند نمادین است.');
                $knowledgeFiles[] = ['level' => $level, 'filename' => basename($file), 'size' => (int) $info['size']];
            }
        }
    } catch (Throwable $inventoryError) {
        $error = 'فهرست فایل‌های دانش قابل اعتماد نیست؛ عملیات مدیریت دانش متوقف شد.';
        error_log('Chatbot knowledge inventory failed: ' . get_class($inventoryError));
        $knowledgeFiles = [];
    }
}
$newCode = $_SESSION['chatbot_new_code'] ?? '';
unset($_SESSION['chatbot_new_code']);
$base = CMS_BASE_PATH;
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>چت هوشمند</title>
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/assets/typography.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/style-panel1.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin-common.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/admin.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/admin/assets/settings.css')) ?>">
<link rel="stylesheet" href="<?= cms_escape(cms_asset_url('/modules/chatbot/admin.css?v=chat-settings-layout-20261223-3')) ?>">
<style>

/* Guaranteed layout for the chat settings controls. */
body.chatbot-page .chatbot-panel form:has(>input[name="action"][value="save_settings"]){display:flex!important;flex-direction:column!important;align-items:stretch!important;gap:14px!important}
body.chatbot-page .chatbot-panel form:has(>input[name="action"][value="save_settings"]) .chatbot-enable-switch{display:grid!important;grid-template-columns:18px minmax(0,1fr)!important;grid-template-rows:auto!important;direction:rtl!important;align-items:center!important;justify-content:initial!important;gap:10px!important;width:100%!important;min-height:44px!important;margin:0!important;padding:10px 14px!important;box-sizing:border-box!important}
body.chatbot-page .chatbot-panel form:has(>input[name="action"][value="save_settings"]) .chatbot-enable-title{grid-column:2!important;grid-row:1!important;text-align:right!important}
body.chatbot-page .chatbot-panel form:has(>input[name="action"][value="save_settings"]) .chatbot-enable-switch input{grid-column:1!important;grid-row:1!important;position:static!important;display:block!important;justify-self:center!important;align-self:center!important;width:17px!important;height:17px!important;margin:0!important;opacity:1!important;pointer-events:auto!important;accent-color:#287c78!important}
body.chatbot-page .chatbot-panel form:has(>input[name="action"][value="save_settings"]) .chatbot-switch-track,
body.chatbot-page .chatbot-panel form:has(>input[name="action"][value="save_settings"]) .chatbot-switch-state{display:none!important}
body.chatbot-page .chatbot-panel form:has(>input[name="action"][value="save_settings"])>button[type="submit"]{display:block!important;align-self:flex-start!important;order:10!important;min-width:120px!important;margin:4px 0 0!important}

/* Inline fallback: keep the conversations panel styled even if the module CSS is cached or unavailable. */
.chatbot-page .chatbot-conversations{display:block;width:100%;margin:0 0 18px;overflow:hidden;border:1px solid #e1e9ec;border-radius:14px;background:#fff;box-sizing:border-box}
.chatbot-page .chatbot-conversations-head{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin:0;padding:20px 24px 16px;border-bottom:1px solid #edf1f2;background:#fff;box-sizing:border-box}
.chatbot-page .chatbot-conversations-head h2{margin:0;color:#203e4a;font-size:16px;font-weight:700}
.chatbot-page .chatbot-conversations-head p{margin:7px 0 0;color:#71818a;font-size:11px;line-height:1.9}
.chatbot-page .chatbot-conversation-actions{display:flex;align-items:center;gap:9px;flex-wrap:wrap}
.chatbot-page .chatbot-conversation-actions form{display:flex;align-items:center;gap:9px;margin:0}
.chatbot-page .chatbot-conversation-actions button{min-height:34px;padding:7px 12px;border:1px solid #dce8e7;border-radius:8px;background:#f8fbfb;color:#245f5b;font:inherit;font-size:11px;font-weight:700;cursor:pointer}
.chatbot-page .chatbot-conversation-actions .chatbot-delete-all{display:flex;align-items:center;gap:9px;padding:6px 9px;border:1px solid #f0dfdc;border-radius:8px;background:#fffafa}
.chatbot-page .chatbot-conversation-actions .chatbot-delete-all label{display:flex;align-items:center;gap:7px;color:#8b6661;font-size:10px}
.chatbot-page .chatbot-conversation-actions .chatbot-delete-all button{border-color:#f0d7d3;background:#fff0ee;color:#a52a22}
.chatbot-page .chatbot-conversation-list{display:block;min-height:90px;padding:0 20px;background:#fff}
.chatbot-page .chatbot-conversations-empty{display:block;min-height:90px;padding:30px 16px;border-top:0;background:#fff;color:#71818a;text-align:center;font-size:12px;line-height:1.9;box-sizing:border-box}
@media(max-width:650px){.chatbot-page .chatbot-conversations-head{align-items:flex-start;flex-direction:column;padding:18px}.chatbot-page .chatbot-conversation-actions{width:100%;align-items:flex-start}.chatbot-page .chatbot-conversation-actions .chatbot-delete-all{flex-wrap:wrap}.chatbot-page .chatbot-conversation-list{padding:0 12px}}
</style>
</head>
<body class="chatbot-page">
<?php $adminUser = $actor; $activeSection = 'module-chatbot'; $adminTitle = 'چت هوشمند'; require dirname(__DIR__, 2) . '/admin/layout-start.php'; ?>
<main class="settings-page chatbot-page">
<?php if ($notice !== ''): ?><div class="chat-notice"><?= cms_escape($notice) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="chat-error" role="alert"><?= cms_escape($error) ?></div><?php endif; ?>
<?php if ($newCode !== ''): ?><div class="chat-notice">کد دسترسی جدید؛ آن را ذخیره کنید، بعداً فقط هش آن نگهداری می‌شود: <span class="chat-code"><?= cms_escape($newCode) ?></span></div><?php endif; ?>
<nav class="settings-tabs" aria-label="بخش‌های چت هوشمند">
<?php foreach (['settings'=>'تنظیمات','chats'=>'گفتگوها','access'=>'سطح دسترسی','knowledge'=>'پایگاه دانش'] as $key=>$label): ?>
<a class="settings-tab <?= $tab === $key ? 'is-active' : '' ?>" href="<?= cms_escape($base . '/admin/module.php?module=chatbot&tab=' . $key) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>><?= cms_escape($label) ?></a>
<?php endforeach; ?>
</nav>
<?php if ($tab === 'settings'): ?>
<div class="panel connection-panel chatbot-panel"><h2>تنظیمات چت</h2><form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="save_settings">
<div class="fields"><label>عنوان پنجره چت<input name="title" maxlength="80" value="<?= cms_escape((string)$config['title']) ?>"></label><label>Telegram Bot Token<input name="telegram_token" type="password" autocomplete="new-password" value="" placeholder="<?= !empty($config['telegram_token']) ? 'توکن ثبت شده؛ برای تغییر مقدار جدید وارد کنید' : 'توکن ربات تلگرام' ?>"></label><label>Telegram Chat ID<input name="telegram_chat_id" value="<?= cms_escape((string)$config['telegram_chat_id']) ?>"></label></div>
<label class="chatbot-enable-switch">
<span class="chatbot-enable-title">فعال بودن چت‌بات</span>
<input type="checkbox" name="enabled" value="1" <?= !empty($config['enabled']) ? 'checked' : '' ?>>
<span class="chatbot-switch-track" aria-hidden="true"></span>
<span class="chatbot-switch-state"></span>
</label>
<label class="chatbot-enable-switch">
<span class="chatbot-enable-title">استفاده از کش پرسش‌های پرتکرار</span>
<input type="checkbox" name="cache_enabled" value="1" <?= !empty($config['cache_enabled']) ? 'checked' : '' ?>>
<span class="chatbot-switch-track" aria-hidden="true"></span>
<span class="chatbot-switch-state"></span>
</label>
<button type="submit">ذخیره تنظیمات</button></form></div>
<?php elseif ($tab === 'knowledge'): ?>
<div class="panel connection-panel chatbot-panel">
<h2>افزودن فایل به پایگاه دانش</h2>
<form method="post" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>">
<input type="hidden" name="action" value="add_knowledge">
<div class="fields">
<label>فایل متنی TXT یا MD<input type="file" name="knowledge_file" accept=".txt,.md,text/plain,text/markdown" required></label>
<label>سطح دسترسی<select name="knowledge_level"><?php foreach (CHATBOT_LEVELS as $level=>$rank): ?><option value="<?= cms_escape($level) ?>"><?= cms_escape($level) ?></option><?php endforeach; ?></select></label>
</div>
<fieldset><legend>کدهای مجاز برای فایل محدود</legend>
<?php foreach ($codes as $code): if (!(int) $code['active']) continue; ?>
<label><input type="checkbox" name="allowed_hashes[]" value="<?= cms_escape($code['code_hash']) ?>"> <?= cms_escape($code['full_name']) ?> (<?= cms_escape($code['display_code']) ?>)</label>
<?php endforeach; ?>
</fieldset>
<p><button type="submit">افزودن به پایگاه دانش</button></p>
</form>
</div>
<div class="panel connection-panel chatbot-panel">
<h2>فایل‌های پایگاه دانش</h2>
<table class="chat-table"><thead><tr><th>نام فایل</th><th>سطح دسترسی</th><th>حجم</th><th>عملیات</th></tr></thead><tbody>
<?php foreach ($knowledgeFiles as $knowledgeFile): ?>
<tr><td><?= cms_escape($knowledgeFile['filename']) ?></td><td><?= cms_escape($knowledgeFile['level']) ?></td><td><?= number_format($knowledgeFile['size']) ?> بایت</td><td><form method="post" onsubmit="return confirm('این فایل از پایگاه دانش حذف شود؟')"><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="delete_knowledge"><input type="hidden" name="knowledge_level" value="<?= cms_escape($knowledgeFile['level']) ?>"><input type="hidden" name="knowledge_file" value="<?= cms_escape($knowledgeFile['filename']) ?>"><button type="submit">حذف فایل</button></form></td></tr>
<?php endforeach; ?>
<?php if (!$knowledgeFiles): ?><tr><td colspan="4">فایلی در پایگاه دانش ثبت نشده است.</td></tr><?php endif; ?>
</tbody></table>
</div>
<?php elseif ($tab === 'access'): ?>
<div class="panel connection-panel chatbot-panel"><h2>ایجاد کد دسترسی</h2><form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="add_code"><div class="fields"><label>نام و نام خانوادگی<input name="full_name" maxlength="120" required></label><label>کد دلخواه (اختیاری)<input name="access_code" minlength="8" maxlength="32" pattern="[A-Za-z0-9]{8,32}"></label><label>سطح دسترسی<select name="access_level"><?php foreach (CHATBOT_LEVELS as $level=>$rank): if ($level === 'RESTRICTED') continue; ?><option value="<?= cms_escape($level) ?>"><?= cms_escape($level) ?></option><?php endforeach; ?></select></label><label>عنوان خطاب<select name="gender"><option value="">بدون عنوان</option><option value="M">آقای</option><option value="F">خانم</option></select></label></div><p><button type="submit">ایجاد کد دسترسی</button></p></form></div>
<div class="panel connection-panel chatbot-panel"><h2>کدهای ثبت‌شده</h2><table class="chat-table"><thead><tr><th>نام</th><th>کد</th><th>سطح</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody><?php foreach ($codes as $code): ?><tr><td><?= cms_escape($code['full_name']) ?></td><td><?= cms_escape($code['display_code']) ?></td><td><?= cms_escape($code['access_level']) ?></td><td><?= (int)$code['active'] ? 'فعال' : 'غیرفعال' ?></td><td><?php if ((int)$code['active']): ?><form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="deactivate_code"><input type="hidden" name="id" value="<?= (int)$code['id'] ?>"><button type="submit">غیرفعال‌سازی</button></form><?php endif; ?></td></tr><?php endforeach; ?><?php if (!$codes): ?><tr><td colspan="5">کدی ثبت نشده است.</td></tr><?php endif; ?></tbody></table></div>
<?php elseif ($tab === 'chats'): ?>
<section class="chatbot-conversations">
<div class="chatbot-conversations-head">
<div><h2>گفتگوها</h2><p>فهرست مکالمه‌های ثبت‌شده کاربران</p></div>
<div class="chatbot-conversation-actions">
<form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="export_csv"><button type="submit" class="chatbot-export-button">خروجی CSV</button></form>
<form method="post" class="chatbot-delete-all"><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="delete_all"><label><input type="checkbox" name="confirm_delete" value="1" required> حذف دائمی همه گفتگوها و کش را تأیید می‌کنم</label><button type="submit">حذف همه</button></form>
</div>
</div>
<div class="chatbot-conversation-list">
<?php foreach ($chats as $chat): ?>
<article class="chatbot-github-order">
<span class="chatbot-github-order-icon" aria-hidden="true">☏</span>
<div class="chatbot-github-order-copy">
<strong>مکالمه شماره <?= (int)$chat['conversation_number'] ?></strong>
<small><?= cms_escape(implode(' · ', array_filter([(string)$chat['visitor_name'], (string)$chat['visitor_phone'], (string)$chat['visitor_email']]))) ?: 'بدون اطلاعات تماس' ?></small>
<small><?= (int)$chat['message_count'] ?> پیام · <?= cms_escape($chat['last_time']) ?></small>
</div>
<div class="chatbot-github-order-side">
<a class="chatbot-github-order-view" href="<?= cms_escape($base . '/admin/module.php?module=chatbot&tab=chats&session=' . rawurlencode((string)$chat['session_id'])) ?>">مشاهده گفتگو</a>
<form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="delete_phone"><input type="hidden" name="phone" value="<?= cms_escape($chat['visitor_phone']) ?>"><button type="submit" class="chatbot-github-order-delete">حذف</button></form>
</div>
</article>
<?php endforeach; ?>
<?php if (!$chats): ?><div class="chatbot-conversations-empty">هنوز گفتگویی ثبت نشده است.</div><?php endif; ?>
</div>
</section>
<?php if (isset($_GET['session']) && is_string($_GET['session']) && preg_match('/\\A[a-f0-9]{24,96}\\z/D', $_GET['session']) === 1): $stmt=$pdo->prepare('SELECT visitor_name, visitor_phone, visitor_email, visitor_details, question, answer, created_at FROM mod_chatbot_chats WHERE session_id=:session ORDER BY created_at DESC, id DESC LIMIT 500'); $stmt->execute(['session'=>$_GET['session']]); $messages=array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC)); $contact = $messages[0] ?? []; $contactDetails = json_decode((string)($contact['visitor_details'] ?? '{}'), true); ?>
<section class="panel connection-panel chatbot-panel chatbot-conversation-detail"><div class="chatbot-conversation-detail-head"><h2>متن گفتگو</h2><a href="<?= cms_escape($base . '/admin/module.php?module=chatbot&tab=chats') ?>">بازگشت به گفتگوها</a></div><?php if (!empty($contact['visitor_name']) || !empty($contact['visitor_phone']) || !empty($contact['visitor_email']) || (is_array($contactDetails) && $contactDetails)): ?><div class="panel connection-panel chatbot-panel"><strong>اطلاعات ثبت‌شده کاربر</strong><p><?php foreach (['نام'=>'visitor_name','موبایل'=>'visitor_phone','ایمیل'=>'visitor_email'] as $label=>$field): if (!empty($contact[$field])): ?><span><?= cms_escape($label) ?>: <?= cms_escape($contact[$field]) ?>　</span><?php endif; endforeach; ?><?php if (is_array($contactDetails)): foreach ($contactDetails as $key=>$value): if (!in_array($key,['name','phone','email'],true) && is_string($value) && $value!==''): $detailLabels=['company'=>'شرکت','city'=>'شهر','address'=>'آدرس']; ?><span><?= cms_escape($detailLabels[$key] ?? $key) ?>: <?= cms_escape($value) ?>　</span><?php endif; endforeach; endif; ?></p></div><?php endif; ?><?php foreach ($messages as $message): ?><article class="chatbot-message is-user"><strong>کاربر</strong><p><?= nl2br(cms_escape($message['question'])) ?></p><small><?= cms_escape($message['created_at']) ?></small></article><article class="chatbot-message is-bot"><strong>چت‌بات</strong><p><?= nl2br(cms_escape($message['answer'])) ?></p></article><?php endforeach; ?></section>
<?php endif; ?>
<?php endif; ?>
</main>
</body></html>
