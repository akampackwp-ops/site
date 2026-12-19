<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';

cms_admin_security_headers();
cms_require_permission('settings.manage');
header('Location: ' . CMS_BASE_PATH . '/admin/settings.php#multilingual', true, 303);
exit;
