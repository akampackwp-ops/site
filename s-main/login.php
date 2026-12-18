<?php
declare(strict_types=1);
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/helpers.php';
require_once __DIR__ . '/app/security.php';
require_once __DIR__ . '/app/auth.php';

$error = '';
if (!$pdo instanceof PDO) {
    $error = 'اتصال دیتابیس برقرار نیست. تنظیمات config/database.php را بررسی کن.';
} else {
    try {
        auth_ensure_schema($pdo);
        $current = auth_current_user($pdo);
        if ($current) auth_redirect_for_user($current);

        if (isset($_GET['registered'])) {
            $error = 'ثبت‌نام با موفقیت انجام شد. حساب شما پس از تأیید مدیر فعال می‌شود.';
        }

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
            $emailInput = $_POST['email'] ?? null;
            $passwordInput = $_POST['password'] ?? null;
            if (!is_string($emailInput) || !is_string($passwordInput)) {
                $email = '';
                $password = '';
                $error = 'ساختار اطلاعات ورود معتبر نیست.';
            } else {
                $email = trim($emailInput);
                $password = $passwordInput;
            }

            if ($error !== '') {
                // Reject malformed form values before authentication or database lookups.
            } elseif (!csrf_is_valid($token)) {
                $error = 'درخواست معتبر نیست؛ صفحه را تازه‌سازی کن.';
            } elseif (strlen($email) > 190 || strlen($password) > 1024) {
                $error = 'طول ایمیل یا رمز عبور بیش از حد مجاز است.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
                $error = 'ایمیل و رمز عبور را درست وارد کن.';
            } elseif (auth_login_is_rate_limited($pdo)) {
                http_response_code(429);
                $error = 'تعداد تلاش‌های ورود بیش از حد مجاز است. ۱۵ دقیقه دیگر دوباره تلاش کن.';
            } elseif (auth_login($pdo, $email, $password)) {
                auth_login_clear_failures($pdo);
                auth_redirect_for_user(auth_current_user($pdo) ?? []);
            } else {
                auth_login_record_failure($pdo);
                $statusStmt = $pdo->prepare('SELECT status FROM users WHERE email = :email LIMIT 1');
                $statusStmt->execute(['email' => mb_strtolower(trim($email), 'UTF-8')]);
                $accountStatus = $statusStmt->fetchColumn();
                $error = $accountStatus === 'pending'
                    ? 'حساب شما در انتظار تأیید مدیر است. پس از تأیید می‌توانید وارد شوید.'
                    : 'ایمیل یا رمز عبور اشتباه است، یا حساب غیرفعال شده.';
            }
        }
    } catch (Throwable $e) {
        error_log('[Login] ' . $e->getMessage());
        $error = 'ورود انجام نشد؛ اتصال دیتابیس را بررسی کن.';
    }
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>ورود | Kaveh AI</title>
<link rel="stylesheet" href="assets/css/app.css?v=8">
</head>
<body class="auth-page">
<main class="auth-shell">
  <a class="brand auth-brand" href="login.php">Kaveh AI</a>
  <section class="panel auth-card">
    <div class="auth-eyebrow">خوش آمدی</div>
    <h1>ورود به حساب کاربری</h1>
    <p>برای ادامه، وارد حساب خودت شو.</p>
    <?php if ($error !== ''): ?><div class="notice"><?= e($error) ?></div><?php endif; ?>
    <form method="post" autocomplete="on">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <label for="email">ایمیل</label>
      <input id="email" name="email" type="email" required autocomplete="username" value="<?= e((string)($_POST['email'] ?? '')) ?>">
      <label for="password">رمز عبور</label>
      <div class="auth-password-field">
        <input id="password" name="password" type="password" required autocomplete="current-password">
        <button class="auth-password-toggle" type="button" aria-label="نمایش رمز عبور" aria-pressed="false">
          <svg class="auth-eye-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
        </button>
      </div>
      <button class="auth-submit" type="submit">ورود</button>
    </form>
    <div class="auth-links"><a href="register.php">ساخت حساب کاربری</a></div>
  </section>
</main>
  <script src="assets/js/fa-localize.js?v=1" defer></script>
  <script>
    (function () {
      const field = document.getElementById('password');
      const toggle = document.querySelector('.auth-password-toggle');
      if (!field || !toggle) return;
      toggle.addEventListener('click', function () {
        const show = field.type === 'password';
        field.type = show ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', show ? 'true' : 'false');
        toggle.setAttribute('aria-label', show ? 'مخفی کردن رمز عبور' : 'نمایش رمز عبور');
        toggle.classList.toggle('is-visible', show);
      });
    })();
  </script>
</body>
</html>
