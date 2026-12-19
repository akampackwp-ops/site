<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/content_repository.php';
require_once __DIR__ . '/lib.php';

/**
 * Import and validate Content Studio deliveries from the shared ChatGPT queue.
 */
function cms_order_chatgpt_import_content_studio(): array
{
    content_studio_storage_bootstrap();
    return content_studio_sync();
}
