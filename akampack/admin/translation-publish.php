<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
require_once dirname(__DIR__) . '/app/authorization.php';

cms_admin_security_headers();
cms_require_permission('settings.manage');

// Translation publishing is now driven by reviewed HTML artifacts committed to
// GitHub and synchronized by the multilingual worker. The former database-entry
// publish action is intentionally retired; keep this endpoint as a safe tombstone
// so stale bookmarks or old admin clients cannot publish an obsolete JSON delivery.
http_response_code(410);
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
exit('انتشار ترجمه از مسیر HTML مستقیم انجام می‌شود؛ عملیات انتشار قدیمی غیرفعال است.');
