<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/auth.php';

cms_admin_security_headers();
$user = cms_require_login();
header('Location: ' . CMS_BASE_PATH . '/admin/user-edit.php?id=' . (int) $user['id'], true, 303);
exit;
