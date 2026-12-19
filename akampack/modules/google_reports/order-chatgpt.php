<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

/**
 * Import and validate ChatGPT deliveries for the shared order service.
 */
function cms_order_chatgpt_import_google_reports(): array
{
    return google_reports_sync_deliveries();
}
