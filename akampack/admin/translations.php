<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/module_manager.php';

cms_admin_security_headers();
cms_require_permission('settings.manage');
$state = cms_module_state_read();
if (($state['multilingual']['status'] ?? '') !== 'active') {
    http_response_code(404);
    exit('ماژول چندزبانه فعال نیست.');
}
header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=languages', true, 303);
exit;
