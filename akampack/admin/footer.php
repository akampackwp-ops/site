<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
$actor = cms_require_permission('menus.manage');
$pdo = cms_auth_db();
$error = '';
$success = '';
$footerHtml = '';
$load = $pdo->query('SELECT footer_html FROM site_settings WHERE id = 1')->fetchColumn();
if (is_string($load)) $footerHtml = $load;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
        cms_security_audit_log('footer_builder_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
        http_response_code(403);
        exit('درخواست معتبر نیست.');
    }
    $posted = $_POST['footer_html'] ?? null;
    if (!is_string($posted) || strlen($posted) > 524288) {
        $error = 'کد فوتر باید متن HTML معتبر و حداکثر ۵۱۲ کیلوبایت باشد.';
    } else {
        $footerHtml = $posted;
        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML('<?xml encoding="UTF-8"><div id="footer-root">' . $footerHtml . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            $error = 'ساختار HTML فوتر قابل پردازش نیست.';
        } else {
            $blocked = ['script', 'iframe', 'object', 'embed', 'applet', 'base', 'meta', 'form', 'input', 'button'];
            $remove = [];
            foreach ($dom->getElementsByTagName('*') as $node) {
                if (in_array(strtolower($node->nodeName), $blocked, true)) {
                    $remove[] = $node;
                    continue;
                }
                if (!$node->hasAttributes()) continue;
                $attributes = [];
                foreach ($node->attributes as $attribute) $attributes[] = $attribute;
                foreach ($attributes as $attribute) {
                    $name = strtolower($attribute->name);
                    $value = trim($attribute->value);
                    if (str_starts_with($name, 'on') || in_array($name, ['srcdoc', 'formaction'], true)) {
                        $node->removeAttributeNode($attribute);
                    } elseif (in_array($name, ['href', 'src', 'xlink:href'], true)
                        && preg_match('/\A(?:https:\/\/|mailto:|tel:|\/|#)/i', $value) !== 1) {
                        $node->removeAttributeNode($attribute);
                    } elseif ($name === 'style'
                        && preg_match('/(?:expression\s*\(|javascript:|vbscript:|url\s*\()/i', $value) === 1) {
                        $node->removeAttributeNode($attribute);
                    }
                }
            }
            foreach ($remove as $node) $node->parentNode?->removeChild($node);
            $root = $dom->getElementById('footer-root');
            $clean = '';
            if ($root !== null) {
                foreach ($root->childNodes as $child) $clean .= $dom->saveHTML($child);
            }
            if (strlen($clean) > 524288) {
                $error = 'حجم HTML فوتر از حد مجاز بیشتر است.';
            } else {
                try {
                    $pdo->beginTransaction();
                    if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'menus.manage')) {
                        throw new RuntimeException('Footer permission was revoked.');
                    }
                    $save = $pdo->prepare(
                        "INSERT INTO site_settings (id, site_name, site_tagline, language, timezone, footer_html, updated_by)
                         VALUES (1, 'وب‌سایت شما', '', 'fa', 'UTC', :footer_html, :updated_by)
                         ON DUPLICATE KEY UPDATE footer_html = VALUES(footer_html), updated_by = VALUES(updated_by)"
                    );
                    $save->execute(['footer_html' => $clean, 'updated_by' => (int) $actor['id']]);
                    $pdo->commit();
                    $footerHtml = $clean;
                    cms_security_audit_log('footer_html_updated', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
                    $success = 'ساختار فوتر ذخیره شد.';
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    error_log('CMS footer save failed: ' . $exception->getCode());
                    $error = 'ذخیره فوتر انجام نشد؛ دوباره تلاش کنید.';
                }
            }
        }
    }
}
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>ویرایش فوتر</title>
<link rel="stylesheet" href="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/footer-builder.css') ?>">
<script src="<?= cms_escape(CMS_BASE_PATH . '/admin/assets/footer-builder.js') ?>" defer></script>
</head>
<body class="footer-builder-page">
<header class="footer-topbar">
<a href="<?= cms_escape(CMS_BASE_PATH . '/admin/') ?>">نمای کلی</a>
<div><span>طراحی سایت</span><strong>ویرایش فوتر</strong></div>
<button type="submit" form="footer-form" class="save-footer">ذخیره فوتر</button>
</header>
<main class="footer-workspace">
<div class="footer-intro"><div><p>بخش مشترک سایت</p><h1>سازنده فوتر</h1><span>ساختار فوتر را در حالت دیداری ویرایش کنید یا HTML دلخواه را مستقیماً وارد کنید.</span></div><div class="footer-mode" role="group" aria-label="حالت ویرایش"><button type="button" data-mode="visual" aria-pressed="true">دیداری</button><button type="button" data-mode="code" aria-pressed="false">کد HTML</button></div></div>
<?php if ($error !== ''): ?><p class="footer-message error" role="alert"><?= cms_escape($error) ?></p><?php endif; ?>
<?php if ($success !== ''): ?><p class="footer-message success" role="status"><?= cms_escape($success) ?></p><?php endif; ?>
<form id="footer-form" method="post">
<input type="hidden" name="csrf" value="<?= cms_escape(cms_csrf_token()) ?>">
<textarea name="footer_html" id="footer-html" maxlength="524288" spellcheck="false" dir="ltr"><?= cms_escape($footerHtml) ?></textarea>
<section class="footer-visual"><div class="preview-caption"><strong>پیش‌نمایش فوتر</strong><span>برای ویرایش متن، روی آن دوبار کلیک کنید.</span></div><iframe title="پیش‌نمایش دیداری فوتر" sandbox="allow-same-origin" data-footer-preview></iframe></section>
</form>
</main>
</body>
</html>
