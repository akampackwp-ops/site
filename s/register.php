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

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
            $companyInput = $_POST['company_name'] ?? null;
            $emailInput = $_POST['email'] ?? null;
            $passwordInput = $_POST['password'] ?? null;
            $passwordConfirmInput = $_POST['password_confirm'] ?? null;
            $companyName = is_string($companyInput) ? trim($companyInput) : '';
            $email = is_string($emailInput) ? mb_strtolower(trim($emailInput), 'UTF-8') : '';
            $password = is_string($passwordInput) ? $passwordInput : '';
            $passwordConfirm = is_string($passwordConfirmInput) ? $passwordConfirmInput : '';

            if (!csrf_is_valid($token)) {
                $error = 'درخواست معتبر نیست؛ صفحه را تازه‌سازی کن.';
            } elseif (!is_string($companyInput) || !is_string($emailInput) || !is_string($passwordInput) || !is_string($passwordConfirmInput)
                || $companyName === '' || mb_strlen($companyName, 'UTF-8') > 120 || !preg_match('//u', $companyName)
                || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
                $error = 'نام شرکت و ایمیل معتبر وارد کن.';
            } elseif (strlen($password) < 10 || strlen($password) > 1024 || strlen($passwordConfirm) > 1024) {
                $error = 'طول رمز عبور باید بین ۱۰ تا ۱۰۲۴ بایت باشد.';
            } elseif ($password !== $passwordConfirm) {
                $error = 'تکرار رمز عبور با رمز اصلی یکسان نیست.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $stmt = $pdo->prepare("INSERT INTO users (name, email, password_hash, role, status) VALUES (:name, :email, :hash, 'user', 'pending')");
                    $stmt->execute(['name' => $companyName, 'email' => $email, 'hash' => password_hash($password, PASSWORD_DEFAULT)]);
                    $userId = (int) $pdo->lastInsertId();
                    if ($userId < 1) throw new RuntimeException('Registration user ID was not created.');
                    $stmt = $pdo->prepare('INSERT INTO business_profiles (user_id, company_name) VALUES (:id, :company_name)');
                    $stmt->execute(['id' => $userId, 'company_name' => $companyName]);
                    $pdo->commit();
                    header('Location: login.php?registered=1');
                    exit;
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    if ((string) $e->getCode() === '23000') {
                        $error = 'این ایمیل قبلاً ثبت شده است.';
                    } else {
                        throw $e;
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[Register] ' . $e->getMessage());
        $error = $error !== '' ? $error : 'ثبت‌نام انجام نشد؛ اتصال دیتابیس را بررسی کن.';
    }
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>ثبت‌نام | Kaveh AI</title>
<link rel="stylesheet" href="assets/css/app.css?v=5">
</head>
<body class="auth-page">
<main class="auth-shell">
  <a class="brand auth-brand" href="register.php">Kaveh AI</a>
  <section class="panel auth-card">
    <div class="auth-eyebrow">شروع کار</div>
    <h1>ساخت حساب کاربری</h1>
    <p>پس از ثبت‌نام، حساب شما برای تأیید مدیر ارسال می‌شود و بعد از تأیید امکان ورود خواهید داشت.</p>
    <?php if ($error !== ''): ?><div class="notice"><?= e($error) ?></div><?php endif; ?>
    <form method="post" autocomplete="on">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <label for="company_name">نام شرکت</label>
      <input id="company_name" name="company_name" required maxlength="120" autocomplete="organization" value="<?= e((string)($_POST['company_name'] ?? '')) ?>">
      <label for="email">ایمیل</label>
      <input id="email" name="email" type="email" required autocomplete="email" value="<?= e((string)($_POST['email'] ?? '')) ?>">
      <label for="password">رمز عبور (حداقل ۱۰ کاراکتر)</label>
      <input id="password" name="password" type="password" required minlength="10" autocomplete="new-password">
      <label for="password_confirm">تکرار رمز عبور</label>
      <input id="password_confirm" name="password_confirm" type="password" required minlength="10" autocomplete="new-password">
      <button class="auth-submit" type="submit">ساخت حساب</button>
    </form>
    <div class="auth-links"><a href="login.php">قبلاً حساب ساخته‌ام</a></div>
  </section>
</main>
<script src="assets/js/fa-localize.js?v=1" defer></script>
</body>
</html>
