<?php
declare(strict_types=1);

$root = __DIR__;
$configFile = $root . '/config.php';
$lockFile = $root . '/installed.lock';

if (is_file($configFile) || is_file($lockFile)) {
    http_response_code(403);
    exit('سامانه مدیریت محتوا is already installed. Remove this installer from the web root.');
}
if (PHP_VERSION_ID < 80500 || !extension_loaded('pdo_mysql')) {
    http_response_code(500);
    exit('سامانه مدیریت محتوا requires PHP 8.5+ and PDO MySQL.');
}

session_start();
if (empty($_SESSION['cms_install_csrf'])) {
    $_SESSION['cms_install_csrf'] = bin2hex(random_bytes(32));
}
$error = '';
$done = false;

function esc(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($_SESSION['cms_install_csrf'], (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('درخواست معتبر نیست؛ صفحه را تازه‌سازی کنید.');
        }
        $host = trim((string)($_POST['db_host'] ?? ''));
        $name = trim((string)($_POST['db_name'] ?? ''));
        $user = trim((string)($_POST['db_user'] ?? ''));
        $pass = (string)($_POST['db_pass'] ?? '');
        $private = trim((string)($_POST['private_path'] ?? ''));
        $admin = trim((string)($_POST['admin_user'] ?? ''));
        $adminPass = (string)($_POST['admin_pass'] ?? '');
        $siteName = trim((string)($_POST['site_name'] ?? ''));

        if ($host === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $name) || $user === '' || $siteName === '') {
            throw new RuntimeException('اطلاعات دیتابیس یا نام سایت معتبر نیست.');
        }
        if (!preg_match('/^[a-zA-Z0-9._-]{4,64}$/', $admin)) {
            throw new RuntimeException('نام کاربری مدیر باید ۴ تا ۶۴ کاراکتر و فقط شامل حروف انگلیسی، عدد، نقطه، خط تیره یا زیرخط باشد.');
        }
        if (strlen($adminPass) < 14) {
            throw new RuntimeException('گذرواژه مدیر باید حداقل ۱۴ کاراکتر باشد.');
        }
        $isUnixAbsolute = str_starts_with($private, DIRECTORY_SEPARATOR);
        $isWindowsAbsolute = (bool)preg_match('/^[A-Za-z]:[\\\\\\/]/', $private);
        if ($private === '' || (!$isUnixAbsolute && !$isWindowsAbsolute)) {
            throw new RuntimeException('مسیر storage باید یک مسیر مطلق معتبر در ویندوز یا لینوکس باشد.');
        }
        $parent = realpath(dirname($private));
        $docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string)$_SERVER['DOCUMENT_ROOT']) : false;
        if ($parent === false) {
            throw new RuntimeException('پوشه والد مسیر خصوصی باید از قبل وجود داشته باشد.');
        }
        if ($docRoot !== false) {
            $normalParent = rtrim(str_replace('\\\\', '/', $parent), '/');
            $normalDocRoot = rtrim(str_replace('\\\\', '/', $docRoot), '/');
            $windows = DIRECTORY_SEPARATOR === '\\\\';
            if ($windows) {
                $normalParent = strtolower($normalParent);
                $normalDocRoot = strtolower($normalDocRoot);
            }
            if ($normalParent === $normalDocRoot || str_starts_with($normalParent . '/', $normalDocRoot . '/')) {
                throw new RuntimeException('مسیر خصوصی باید خارج از document root باشد.');
            }
        }

        if (!is_dir($private) && !mkdir($private, 0700, true)) {
            throw new RuntimeException('ساخت مسیر خصوصی ناموفق بود.');
        }
        foreach (['json/articles','json/pages','media','generated','cache','tmp','backups'] as $dir) {
            $path = $private . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $dir);
            if (!is_dir($path) && !mkdir($path, 0700, true)) {
                throw new RuntimeException('ساخت یکی از پوشه‌های خصوصی ناموفق بود.');
            }
        }

        $pdo = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        if ((int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn() > 0) {
            throw new RuntimeException('دیتابیس خالی نیست؛ برای نصب اولیه یک دیتابیس خالی انتخاب کنید.');
        }

        $tables = [
            "CREATE TABLE users (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, username VARCHAR(64) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active', created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE roles (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, role_key VARCHAR(64) NOT NULL UNIQUE, title VARCHAR(120) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE permissions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, permission_key VARCHAR(120) NOT NULL UNIQUE, title VARCHAR(160) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE user_roles (user_id BIGINT UNSIGNED NOT NULL, role_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(user_id,role_id), FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE, FOREIGN KEY(role_id) REFERENCES roles(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE role_permissions (role_id BIGINT UNSIGNED NOT NULL, permission_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(role_id,permission_id), FOREIGN KEY(role_id) REFERENCES roles(id) ON DELETE CASCADE, FOREIGN KEY(permission_id) REFERENCES permissions(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE content_index (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, content_type VARCHAR(24) NOT NULL, source_id VARCHAR(64) NOT NULL, language CHAR(5) NOT NULL, title VARCHAR(500) NOT NULL, slug VARCHAR(500) NOT NULL, status VARCHAR(20) NOT NULL, seo_title VARCHAR(500) NULL, meta_description VARCHAR(1000) NULL, focus_keyphrase VARCHAR(255) NULL, published_at DATETIME NULL, updated_at DATETIME NOT NULL, UNIQUE KEY uq_content_lang_slug(language,slug), KEY ix_content_listing(content_type,status,language,published_at), KEY ix_content_title(title(191))) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE categories (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, language CHAR(5) NOT NULL, name VARCHAR(190) NOT NULL, slug VARCHAR(190) NOT NULL, UNIQUE KEY uq_category_slug(language,slug), KEY ix_category_name(language,name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE content_categories (content_id BIGINT UNSIGNED NOT NULL, category_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(content_id,category_id), FOREIGN KEY(content_id) REFERENCES content_index(id) ON DELETE CASCADE, FOREIGN KEY(category_id) REFERENCES categories(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE redirects (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, source_path VARCHAR(1000) NOT NULL UNIQUE, target_path VARCHAR(1000) NOT NULL, status_code SMALLINT NOT NULL DEFAULT 301, active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL, KEY ix_redirect_active(active)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE media (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, file_name VARCHAR(255) NOT NULL, relative_path VARCHAR(1000) NOT NULL UNIQUE, mime_type VARCHAR(120) NOT NULL, alt_text VARCHAR(500) NOT NULL DEFAULT '', file_size BIGINT UNSIGNED NOT NULL, sha256 CHAR(64) NOT NULL, created_at DATETIME NOT NULL, KEY ix_media_hash(sha256)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE api_tokens (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, label VARCHAR(120) NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, scopes JSON NOT NULL, expires_at DATETIME NULL, revoked_at DATETIME NULL, created_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE audit_logs (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, actor_user_id BIGINT UNSIGNED NULL, event_key VARCHAR(120) NOT NULL, context_json JSON NULL, created_at DATETIME NOT NULL, KEY ix_audit_date(created_at), KEY ix_audit_event(event_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE jobs (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, job_type VARCHAR(100) NOT NULL, payload JSON NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'queued', attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0, available_at DATETIME NOT NULL, locked_at DATETIME NULL, created_at DATETIME NOT NULL, KEY ix_jobs_queue(status,available_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        ];
        foreach ($tables as $sql) { $pdo->exec($sql); }

        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO roles(role_key,title) VALUES('super_admin','مدیر اصلی')")->execute();
        $pdo->prepare("INSERT INTO users(username,password_hash,created_at) VALUES(?,?,NOW())")->execute([$admin, password_hash($adminPass, PASSWORD_DEFAULT)]);
        $uid = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO user_roles(user_id,role_id) VALUES ({$uid},1)");
        $pdo->commit();

        $config = "<?php\nreturn " . var_export([
            'site_name' => $siteName,
            'private_path' => $private,
            'db' => ['host'=>$host,'name'=>$name,'user'=>$user,'password'=>$pass],
        ], true) . ";\n";
        $tempConfig = $configFile . '.tmp';
        if (file_put_contents($tempConfig, $config, LOCK_EX) === false || !rename($tempConfig, $configFile)) {
            throw new RuntimeException('ذخیره تنظیمات نصب ناموفق بود.');
        }
        file_put_contents($lockFile, "installed\n", LOCK_EX);
        $done = true;
        session_destroy();
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) { $pdo->rollBack(); }
        $error = $e->getMessage();
    }
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>نصب سامانه مدیریت محتوا</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f3f6f8;color:#18232c;font-family:Tahoma,Arial,sans-serif;line-height:1.8}.wrap{max-width:760px;margin:40px auto;padding:24px}.panel{background:#fff;border:1px solid #e1e7eb;border-radius:18px;padding:28px}.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}label{display:block;font-size:13px;margin:8px 0 4px}input{width:100%;padding:12px;border:1px solid #d5dee4;border-radius:9px;font:inherit}button{margin-top:20px;padding:12px 24px;border:0;border-radius:9px;background:#183c50;color:#fff;font:inherit;cursor:pointer}.error{background:#fff0ef;padding:12px;border-radius:8px;color:#8b2924}.ok{background:#edf8f1;padding:12px;border-radius:8px;color:#17633b}.hint{font-size:12px;color:#687781}.full{grid-column:1/-1}@media(max-width:600px){.grid{grid-template-columns:1fr}.wrap{padding:12px;margin:12px auto}.panel{padding:18px}}
</style></head>
<body><main class="wrap"><section class="panel"><h1>راه‌اندازی سامانه مدیریت محتوا</h1>
<?php if ($done): ?><p class="ok">نصب اولیه انجام شد. اکنون install.php را از هاست حذف کنید. داشبورد در مرحله بعد توسعه داده می‌شود.</p>
<?php else: ?>
<p class="hint">از دیتابیس خالی استفاده کنید. مسیر ذخیره خصوصی باید خارج از public_html باشد.</p>
<?php if ($error !== ''): ?><p class="error"><?=esc($error)?></p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['cms_install_csrf'])?>">
<div class="grid">
<div><label>نام سایت</label><input name="site_name" required></div>
<div><label>مسیر مطلق storage خصوصی</label><input name="private_path" placeholder="/home/account/cms-private" required></div>
<div><label>DB Host</label><input name="db_host" value="localhost" required></div>
<div><label>DB Name</label><input name="db_name" required></div>
<div><label>DB User</label><input name="db_user" required></div>
<div><label>DB Password</label><input name="db_pass" type="password"></div>
<div><label>نام کاربری مدیر اصلی</label><input name="admin_user" required></div>
<div><label>گذرواژه مدیر (حداقل ۱۴ کاراکتر)</label><input name="admin_pass" type="password" minlength="14" required></div>
</div><button type="submit">ساخت نصب مستقل</button></form>
<?php endif; ?></section></main></body></html>
