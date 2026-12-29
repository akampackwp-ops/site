<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';

cms_admin_security_headers();
cms_require_permission('settings.manage');

http_response_code(410);
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
exit('گردش قدیمی سفارش و تبادل JSON ترجمه حذف شده است؛ بازنگری از طریق HTML منتشرشده انجام می‌شود.');
