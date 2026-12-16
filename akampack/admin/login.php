<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/rate_limit.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_auth_start();

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}

if (cms_current_user() !== null) {
    header('Location: ' . CMS_BASE_PATH . '/admin/', true, 302);
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        $rejectedIp = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: 'unknown';
        if (cms_login_ip_rate_limit_status($rejectedIp) === 0) {
            cms_login_ip_rate_limit_fail($rejectedIp);
        }
        cms_security_audit_log('login_csrf_rejected', null, $rejectedIp);
        $error = 'درخواست معتبر نیست. صفحه را تازه‌سازی کنید.';
    } else {
        $usernameInput = $_POST['username'] ?? null;
        $passwordInput = $_POST['password'] ?? null;
        $username = is_string($usernameInput) ? trim($usernameInput) : '';
        $password = is_string($passwordInput) ? $passwordInput : '';
        $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: 'unknown';

        if (is_string($usernameInput) && is_string($passwordInput)
            && $username !== '' && $password !== ''
            && strlen($username) <= 64 && strlen($password) <= 4096) {
            $wait = max(
                cms_login_rate_limit_status($username, $ip),
                cms_login_ip_rate_limit_status($ip)
            );

            if ($wait > 0) {
                cms_security_audit_log('login_rate_limited', $username, $ip);
                $error = 'تلاش‌های ورود بیش از حد بوده است. چند دقیقه دیگر دوباره تلاش کنید.';
            } else {
                $statement = cms_auth_db()->prepare(
                    "SELECT id, password_hash, status FROM users WHERE username = :username LIMIT 1"
                );
                $statement->execute(['username' => $username]);
                $user = $statement->fetch();

                // Verify a dummy hash for unknown or unusable accounts to reduce
                // username/status timing differences in the login response.
                $storedHash = is_array($user) && is_string($user['password_hash'] ?? null)
                    ? $user['password_hash']
                    : '';
                $hashInfo = $storedHash !== '' ? password_get_info($storedHash) : ['algo' => null];
                $usableHash = $storedHash !== '' && ($hashInfo['algo'] ?? null) !== null;
                $hashToVerify = $usableHash
                    ? $storedHash
                    : '$2y$12$LzfRlQAYikgQJDRr2C7D4.rRuWYncKXWrvohagRmflG1vS2pGa76u';
                $passwordMatches = password_verify($password, $hashToVerify);

                if ($user && $user['status'] === 'active' && $usableHash && $passwordMatches) {
                    $rehashConflict = false;
                    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                        $newHash = password_hash($password, PASSWORD_DEFAULT);
                        $rehash = cms_auth_db()->prepare(
                            "UPDATE users
                             SET password_hash = :new_hash
                             WHERE id = :id
                               AND password_hash = :verified_hash
                               AND status = 'active'"
                        );
                        $rehash->execute([
                            'new_hash' => $newHash,
                            'id' => (int) $user['id'],
                            'verified_hash' => $user['password_hash'],
                        ]);
                        // A concurrent password/status change must never be
                        // overwritten by a rehash based on the stale row.
                        $rehashConflict = $rehash->rowCount() !== 1;
                    }

                    if ($rehashConflict) {
                        cms_security_audit_log('login_rehash_conflict', $username, $ip);
                        $error = 'اطلاعات حساب تغییر کرده است. دوباره تلاش کنید.';
                    } elseif (!session_regenerate_id(true)) {
                        // Fail closed: valid credentials alone must not create
                        // an authenticated session if fixation protection fails.
                        cms_auth_clear_session();
                        cms_security_audit_log('login_session_regeneration_failed', $username, $ip);
                        $error = 'ورود در حال حاضر ممکن نیست. دوباره تلاش کنید.';
                    } else {
                        // Do not carry anonymous-session data into the
                        // authenticated context after rotating the session ID.
                        $_SESSION = [];
                        cms_login_rate_limit_clear($username, $ip);
                        $_SESSION['cms_user_id'] = (int) $user['id'];
                        $_SESSION['cms_authenticated_at'] = time();
                        $_SESSION['cms_last_activity'] = time();
                        $_SESSION['cms_session_rotated_at'] = time();
                        unset($_SESSION['cms_csrf']);
                        // Record success only after the new authenticated
                        // session state has been fully initialized in memory.
                        cms_security_audit_log('login_success', $username, $ip);
                        header('Location: ' . CMS_BASE_PATH . '/admin/', true, 303);
                        exit;
                    }
                } else {
                    cms_login_rate_limit_fail($username, $ip);
                    cms_login_ip_rate_limit_fail($ip);
                    cms_security_audit_log('login_failure', $username, $ip);
                    $error = 'نام کاربری یا گذرواژه صحیح نیست.';
                }
            }
        } else {
            // Malformed/oversized POST bodies must not bypass the IP-wide ceiling.
            if (cms_login_ip_rate_limit_status($ip) === 0) {
                cms_login_ip_rate_limit_fail($ip);
            }
            cms_security_audit_log('login_invalid_input', $username !== '' ? $username : null, $ip);
            $error = 'نام کاربری یا گذرواژه صحیح نیست.';
        }
    }
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>ورود مدیر</title>
<style>
*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:#f2f5f7;color:#1c2932;font-family:Tahoma,Arial,sans-serif}.panel{width:min(100%,420px);padding:32px;background:#fff;border:1px solid #dfe6ea;border-radius:16px}h1{margin:0 0 8px;font-size:23px}p{color:#667680;font-size:13px;line-height:1.9}label{display:block;margin:18px 0 7px;font-size:13px}input{width:100%;padding:12px;border:1px solid #ccd6dc;border-radius:8px;font:inherit}button{width:100%;margin-top:22px;padding:12px;border:0;border-radius:8px;background:#183c50;color:#fff;font:inherit;cursor:pointer}.error{padding:10px;border-radius:8px;background:#fff0ef;color:#8b2924}
</style>
</head>
<body>
<main class="panel">
<h1>ورود به مدیریت</h1>
<p>برای ورود، اطلاعات حساب مدیر را وارد کنید.</p>
<?php if ($error !== ''): ?><p class="error"><?= cms_escape($error) ?></p><?php endif; ?>
<form method="post" action="<?= cms_escape(CMS_BASE_PATH . '/admin/login.php') ?>" autocomplete="on">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<label for="username">نام کاربری</label>
<input id="username" name="username" type="text" maxlength="64" autocomplete="username" required autofocus>
<label for="password">گذرواژه</label>
<input id="password" name="password" type="password" autocomplete="current-password" required>
<button type="submit">ورود</button>
</form>
</main>
</body>
</html>
