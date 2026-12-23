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
$tab = is_string($_GET['tab'] ?? null) ? (string)$_GET['tab'] : 'overview';
$allowedTabs = ['overview', 'chats', 'knowledge', 'access', 'settings'];
if (!in_array($tab, $allowedTabs, true)) $tab = 'overview';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!chatbot_csrf_valid($_POST['csrf'] ?? null)) { http_response_code(403); exit('درخواست معتبر نیست.'); }
    try {
        $action = chatbot_input_string($_POST, 'action');
        if ($action === 'save_settings') {
            chatbot_config_save($_POST);
            $notice = 'تنظیمات ذخیره شد.';
            $tab = 'settings';
        } elseif ($action === 'upload_knowledge') {
            chatbot_add_knowledge($_FILES['knowledge_file'] ?? [], chatbot_input_string($_POST, 'level', 'PUBLIC'), is_array($_POST['allowed_codes'] ?? null) ? $_POST['allowed_codes'] : []);
            $notice = 'فایل دانش در فضای خصوصی ذخیره شد.';
            $tab = 'knowledge';
        } elseif ($action === 'delete_knowledge') {
            $name = chatbot_input_string($_POST, 'name');
            $level = chatbot_input_string($_POST, 'level');
            if (!isset(CHATBOT_LEVELS[$level]) || preg_match('/\A[a-f0-9]{24}\.txt\z/D', $name) !== 1) throw new InvalidArgumentException('شناسه فایل دانش معتبر نیست.');
            $path = chatbot_root() . '/knowledge/' . strtolower($level) . '/' . $name;
            clearstatcache(true,$path);$fileInfo=@lstat($path);
            if(!is_array($fileInfo)||(($fileInfo['mode']&0170000)!==0100000)||is_link($path))throw new RuntimeException('فایل دانش پیدا نشد.');
            if(!@unlink($path))throw new RuntimeException('حذف فایل دانش انجام نشد.');
            clearstatcache(true,$path);if(@lstat($path)!==false)throw new RuntimeException('حذف فایل دانش تأیید نشد.');
            $metaPath=$path.'.json';clearstatcache(true,$metaPath);$metaInfo=@lstat($metaPath);
            if($metaInfo!==false){
                if(!is_array($metaInfo)||(($metaInfo['mode']&0170000)!==0100000)||is_link($metaPath))throw new RuntimeException('فایل مجوز دانش معتبر نیست؛ فایل اصلی حذف شده است.');
                if(!@unlink($metaPath))throw new RuntimeException('فایل اصلی حذف شد اما پاک‌سازی متادیتا انجام نشد.');
                clearstatcache(true,$metaPath);if(@lstat($metaPath)!==false)throw new RuntimeException('پاک‌سازی متادیتا تأیید نشد.');
            }
            $notice = 'فایل دانش حذف شد.'; $tab = 'knowledge';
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
$openai = cms_openai_config_read();
$stats = $pdo->query('SELECT COUNT(*) AS chats, COUNT(DISTINCT session_id) AS visitors, MAX(created_at) AS latest FROM mod_chatbot_chats')->fetch(PDO::FETCH_ASSOC) ?: [];
$chats = [];
if ($tab === 'chats') {
    $stmt = $pdo->query("SELECT session_id, MIN(id) AS conversation_number, MAX(visitor_name) AS visitor_name, MAX(visitor_phone) AS visitor_phone, MAX(visitor_email) AS visitor_email, MAX(visitor_details) AS visitor_details, COUNT(*) AS message_count, MAX(created_at) AS last_time FROM mod_chatbot_chats GROUP BY session_id ORDER BY last_time DESC LIMIT 300");
    $chats = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
$codes = $tab === 'access' ? $pdo->query('SELECT id, display_code, full_name, access_level, gender, active, created_at FROM mod_chatbot_access_codes ORDER BY active DESC, id DESC')->fetchAll(PDO::FETCH_ASSOC) : [];
$knowledge = [];
if ($tab === 'knowledge') {
    foreach (CHATBOT_LEVELS as $level => $rank) {
        $directory=chatbot_root().'/knowledge/'.strtolower($level);
        clearstatcache(true,$directory);$directoryInfo=@lstat($directory);
        if(!is_array($directoryInfo)||(($directoryInfo['mode']&0170000)!==0040000)||is_link($directory))throw new RuntimeException('پوشه دانش برای نمایش معتبر نیست.');
        $files=glob($directory.'/*.txt');
        if($files===false)throw new RuntimeException('فهرست فایل‌های دانش خوانده نشد.');
        foreach($files as $file){
            clearstatcache(true,$file);$info=@lstat($file);
            if(!is_array($info)||(($info['mode']&0170000)!==0100000)||is_link($file)||!is_int($info['size']??null)||$info['size']<0)throw new RuntimeException('یکی از فایل‌های دانش معتبر نیست.');
            $knowledge[]=['name'=>basename($file),'level'=>$level,'size'=>$info['size']];
        }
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
<style>
.chat-tabs{display:flex;flex-wrap:wrap;gap:8px;margin:18px 0}.chat-tabs a{padding:9px 14px;border:1px solid #d9e0e5;border-radius:8px;text-decoration:none}.chat-tabs a.active{background:#263746;color:#fff}.chat-panel{background:#fff;border:1px solid #e3e8ec;border-radius:12px;padding:20px;margin:14px 0}.chat-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px}.chat-grid label{display:flex;flex-direction:column;gap:7px}.chat-grid input,.chat-grid select{padding:10px;border:1px solid #ccd5dc;border-radius:7px;font:inherit}.chat-table{width:100%;border-collapse:collapse}.chat-table th,.chat-table td{padding:10px;border-bottom:1px solid #e7ecef;text-align:right}.chat-actions{display:flex;gap:8px;flex-wrap:wrap}.chat-notice{padding:12px;background:#edf7ef;border-radius:8px;margin:12px 0}.chat-error{padding:12px;background:#fff0f0;border-radius:8px;margin:12px 0}.chat-code{direction:ltr;display:inline-block;font:700 20px monospace;padding:8px 14px;background:#f2f5f7;border-radius:8px}
</style>
</head>
<body>
<?php $adminUser = $actor; $activeSection = 'module-chatbot'; $adminTitle = 'چت هوشمند'; require dirname(__DIR__, 2) . '/admin/layout-start.php'; ?>
<main>
<?php if ($notice !== ''): ?><div class="chat-notice"><?= cms_escape($notice) ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="chat-error" role="alert"><?= cms_escape($error) ?></div><?php endif; ?>
<?php if ($newCode !== ''): ?><div class="chat-notice">کد دسترسی جدید؛ آن را ذخیره کنید، بعداً فقط هش آن نگهداری می‌شود: <span class="chat-code"><?= cms_escape($newCode) ?></span></div><?php endif; ?>
<nav class="chat-tabs">
<?php foreach (['overview'=>'نمای کلی','chats'=>'گفتگوها','knowledge'=>'پایگاه دانش','access'=>'سطح دسترسی','settings'=>'تنظیمات'] as $key=>$label): ?>
<a class="<?= $tab === $key ? 'active' : '' ?>" href="<?= cms_escape($base . '/admin/module.php?module=chatbot&tab=' . $key) ?>"><?= cms_escape($label) ?></a>
<?php endforeach; ?>
</nav>
<?php if ($tab === 'overview'): ?>
<div class="chat-grid">
<div class="chat-panel"><strong>تعداد پیام‌های ثبت‌شده</strong><h2><?= (int)($stats['chats'] ?? 0) ?></h2></div>
<div class="chat-panel"><strong>مخاطبان ثبت‌شده</strong><h2><?= (int)($stats['visitors'] ?? 0) ?></h2></div>
<div class="chat-panel"><strong>وضعیت چت‌بات</strong><h2><?= !empty($config['enabled']) ? 'فعال' : 'غیرفعال' ?></h2></div>
<div class="chat-panel"><strong>اتصال مرکزی هوش مصنوعی</strong><h2><?= !empty($openai['api_key']) && !empty($openai['tested_at']) ? 'آماده پاسخ‌گویی' : 'نیازمند تنظیم یا تست' ?></h2></div>
</div>
<div class="chat-panel"><h2>اتصال API</h2><p>چت‌بات از کلید و مدل مرکزی ثبت‌شده در تنظیمات سایت استفاده می‌کند و تنظیم یا کلید جداگانه ندارد.</p><p><a href="<?= cms_escape($base . '/admin/settings.php') ?>">رفتن به تنظیمات سایت</a> (بخش اتصال هوش مصنوعی)</p></div>
<?php elseif ($tab === 'settings'): ?>
<div class="chat-panel"><h2>تنظیمات چت</h2><form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="save_settings">
<div class="chat-grid"><label>عنوان پنجره چت<input name="title" maxlength="80" value="<?= cms_escape((string)$config['title']) ?>"></label><label>Telegram Bot Token<input name="telegram_token" type="password" autocomplete="new-password" value="" placeholder="<?= !empty($config['telegram_token']) ? 'توکن ثبت شده؛ برای تغییر مقدار جدید وارد کنید' : 'توکن ربات تلگرام' ?>"></label><label>Telegram Chat ID<input name="telegram_chat_id" value="<?= cms_escape((string)$config['telegram_chat_id']) ?>"></label></div>
<p><label><input type="checkbox" name="enabled" value="1" <?= !empty($config['enabled']) ? 'checked' : '' ?>> فعال بودن چت‌بات در سایت</label></p>
<p><label><input type="checkbox" name="cache_enabled" value="1" <?= !empty($config['cache_enabled']) ? 'checked' : '' ?>> استفاده از کش پرسش‌های پرتکرار</label></p>
<button type="submit">ذخیره تنظیمات</button></form></div>
<?php elseif ($tab === 'knowledge'): ?>
<div class="chat-panel"><h2>افزودن فایل به پایگاه دانش</h2><p>فقط TXT و MD با حجم حداکثر ۱ مگابایت. فایل‌ها در فضای خصوصی سایت ذخیره می‌شوند.</p>
<form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="upload_knowledge">
<div class="chat-grid"><label>سطح دسترسی<select name="level"><?php foreach (CHATBOT_LEVELS as $level=>$rank): ?><option value="<?= cms_escape($level) ?>"><?= cms_escape($level) ?></option><?php endforeach; ?></select></label><label>فایل متنی<input type="file" name="knowledge_file" accept=".txt,.md,text/plain" required></label></div>
<label>کدهای مجاز برای فایل محدود (فقط در سطح RESTRICTED)<select name="allowed_codes[]" multiple size="4"><?php foreach ($pdo->query('SELECT code_hash, full_name, access_level FROM mod_chatbot_access_codes WHERE active = 1 ORDER BY full_name') as $accessCode): ?><option value="<?= cms_escape($accessCode['code_hash']) ?>"><?= cms_escape($accessCode['full_name'] . ' · ' . $accessCode['access_level']) ?></option><?php endforeach; ?></select></label>
<p><button type="submit">بارگذاری فایل دانش</button></p></form></div>
<div class="chat-panel"><h2>فایل‌های دانش ثبت‌شده</h2><table class="chat-table"><thead><tr><th>نام فایل</th><th>سطح</th><th>حجم</th><th>عملیات</th></tr></thead><tbody><?php foreach ($knowledge as $file): ?><tr><td><?= cms_escape($file['name']) ?></td><td><?= cms_escape($file['level']) ?></td><td><?= number_format((int)$file['size']) ?> بایت</td><td><form method="post" ><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="delete_knowledge"><input type="hidden" name="name" value="<?= cms_escape($file['name']) ?>"><input type="hidden" name="level" value="<?= cms_escape($file['level']) ?>"><button type="submit">حذف</button></form></td></tr><?php endforeach; ?><?php if (!$knowledge): ?><tr><td colspan="4">هنوز فایلی بارگذاری نشده است.</td></tr><?php endif; ?></tbody></table></div>
<?php elseif ($tab === 'access'): ?>
<div class="chat-panel"><h2>ایجاد کد دسترسی</h2><form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="add_code"><div class="chat-grid"><label>نام و نام خانوادگی<input name="full_name" maxlength="120" required></label><label>کد دلخواه (اختیاری)<input name="access_code" minlength="8" maxlength="32" pattern="[A-Za-z0-9]{8,32}"></label><label>سطح دسترسی<select name="access_level"><?php foreach (CHATBOT_LEVELS as $level=>$rank): if ($level === 'RESTRICTED') continue; ?><option value="<?= cms_escape($level) ?>"><?= cms_escape($level) ?></option><?php endforeach; ?></select></label><label>عنوان خطاب<select name="gender"><option value="">بدون عنوان</option><option value="M">آقای</option><option value="F">خانم</option></select></label></div><p><button type="submit">ایجاد کد دسترسی</button></p></form></div>
<div class="chat-panel"><h2>کدهای ثبت‌شده</h2><table class="chat-table"><thead><tr><th>نام</th><th>کد</th><th>سطح</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody><?php foreach ($codes as $code): ?><tr><td><?= cms_escape($code['full_name']) ?></td><td><?= cms_escape($code['display_code']) ?></td><td><?= cms_escape($code['access_level']) ?></td><td><?= (int)$code['active'] ? 'فعال' : 'غیرفعال' ?></td><td><?php if ((int)$code['active']): ?><form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="deactivate_code"><input type="hidden" name="id" value="<?= (int)$code['id'] ?>"><button type="submit">غیرفعال‌سازی</button></form><?php endif; ?></td></tr><?php endforeach; ?><?php if (!$codes): ?><tr><td colspan="5">کدی ثبت نشده است.</td></tr><?php endif; ?></tbody></table></div>
<?php elseif ($tab === 'chats'): ?>
<div class="chat-panel"><div class="chat-actions"><form method="post"><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="export_csv"><button type="submit">خروجی CSV</button></form><form method="post" ><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="delete_all"><label><input type="checkbox" name="confirm_delete" value="1" required> حذف دائمی همه گفتگوها و کش را تأیید می‌کنم</label><button type="submit">حذف همه گفتگوها</button></form></div>
<table class="chat-table"><thead><tr><th>شناسه گفتگو</th><th>اطلاعات تماس</th><th>تعداد پیام</th><th>آخرین گفتگو</th><th>عملیات</th></tr></thead><tbody>
<?php foreach ($chats as $chat): ?><tr><td>مکالمه شماره <?= (int)$chat['conversation_number'] ?></td><td><?= cms_escape(implode(' · ', array_filter([(string)$chat['visitor_name'], (string)$chat['visitor_phone'], (string)$chat['visitor_email']]))) ?: 'بدون اطلاعات تماس' ?></td><td><?= (int)$chat['message_count'] ?></td><td><?= cms_escape($chat['last_time']) ?></td><td><a href="<?= cms_escape($base . '/admin/module.php?module=chatbot&tab=chats&session=' . rawurlencode((string)$chat['session_id'])) ?>">مشاهده</a> <form method="post" style="display:inline" ><input type="hidden" name="csrf" value="<?= cms_escape(chatbot_csrf()) ?>"><input type="hidden" name="action" value="delete_phone"><input type="hidden" name="phone" value="<?= cms_escape($chat['visitor_phone']) ?>"><button type="submit">حذف</button></form></td></tr><?php endforeach; ?><?php if (!$chats): ?><tr><td colspan="5">گفتگویی ثبت نشده است.</td></tr><?php endif; ?></tbody></table></div>
<?php if (isset($_GET['session']) && is_string($_GET['session']) && preg_match('/\\A[a-f0-9]{24,96}\\z/D', $_GET['session']) === 1): $stmt=$pdo->prepare('SELECT visitor_name, visitor_phone, visitor_email, visitor_details, question, answer, created_at FROM mod_chatbot_chats WHERE session_id=:session ORDER BY created_at DESC, id DESC LIMIT 500'); $stmt->execute(['session'=>$_GET['session']]); $messages=array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC)); $contact = $messages[0] ?? []; $contactDetails = json_decode((string)($contact['visitor_details'] ?? '{}'), true); ?>
<div class="chat-panel"><h2>متن گفتگو</h2><?php if (!empty($contact['visitor_name']) || !empty($contact['visitor_phone']) || !empty($contact['visitor_email']) || (is_array($contactDetails) && $contactDetails)): ?><div class="chat-panel"><strong>اطلاعات ثبت‌شده کاربر</strong><p><?php foreach (['نام'=>'visitor_name','موبایل'=>'visitor_phone','ایمیل'=>'visitor_email'] as $label=>$field): if (!empty($contact[$field])): ?><span><?= cms_escape($label) ?>: <?= cms_escape($contact[$field]) ?>　</span><?php endif; endforeach; ?><?php if (is_array($contactDetails)): foreach ($contactDetails as $key=>$value): if (!in_array($key,['name','phone','email'],true) && is_string($value) && $value!==''): $detailLabels=['company'=>'شرکت','city'=>'شهر','address'=>'آدرس']; ?><span><?= cms_escape($detailLabels[$key] ?? $key) ?>: <?= cms_escape($value) ?>　</span><?php endif; endforeach; endif; ?></p></div><?php endif; ?><?php foreach ($messages as $message): ?><p><strong>کاربر:</strong> <?= nl2br(cms_escape($message['question'])) ?><br><small><?= cms_escape($message['created_at']) ?></small></p><p><strong>چت‌بات:</strong> <?= nl2br(cms_escape($message['answer'])) ?></p><hr><?php endforeach; ?></div>
<?php endif; ?>
<?php endif; ?>
</main>
</body></html>
