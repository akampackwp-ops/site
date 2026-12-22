<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/assets.php';
require_once dirname(__DIR__, 2) . '/app/authorization.php';

cms_require_permission('translations.manage');
$moduleState = cms_module_state_read();
if (($moduleState['multilingual']['status'] ?? null) !== 'active') {
    http_response_code(404);
    exit('ماژول چندزبانه فعال نیست.');
}
header('Location: ' . CMS_BASE_PATH . '/admin/settings.php?tab=languages', true, 302);
exit;
