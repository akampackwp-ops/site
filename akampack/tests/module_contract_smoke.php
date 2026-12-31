<?php
declare(strict_types=1);

$root = dirname(__DIR__);

$modules = [
    'content_studio' => [
        'admin.php', 'asset.php', 'lib.php', 'module.php', 'order-chatgpt.php',
        'social.php', 'worker.php', 'style.css', 'script.js',
    ],
    'google_reports' => [
        'admin.php', 'asset.php', 'google.php', 'lib.php', 'module.php',
        'worker.php', 'style.css', 'script.js',
    ],
];

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$assert(is_file($root . '/app/seo.php') && !is_dir($root . '/modules/seo')
    && is_file($root . '/app/redirects.php')
    && is_file($root . '/app/system_updates.php')
    && is_file($root . '/modules/multilingual/translation_service.php'),
    'SEO, redirects and system updates remain core services while multilingual routing remains an explicit module');

$pageSeoPackage = (string) file_get_contents($root . '/seo/package_service.php');
$pageSeoOrders = (string) file_get_contents($root . '/seo/order-chatgpt.php');
$pageSeoAdmin = (string) file_get_contents($root . '/admin/seo.php');
$assert(str_contains($pageSeoPackage, "\$entry['review_mode'] = 'page_metadata_only'")
    && str_contains($pageSeoPackage, 'Do not evaluate or score body length')
    && str_contains($pageSeoPackage, 'Do not propose or perform text edits')
    && str_contains($pageSeoPackage, '$operations !== [] || $findings !== []'),
    'Page SEO reviews exclude page-builder content criteria and reject all content operations/findings on import');
$assert(str_contains($pageSeoOrders, "in_array(\$contentType, ['page', 'article'], true)")
    && str_contains($pageSeoOrders, "'page_metadata_only'")
    && !str_contains($pageSeoOrders, "return ['status' => 'ignored-page']"),
    'Automatic SEO order creation supports both pages and articles with a page-only metadata mode');
$assert(str_contains($pageSeoAdmin, "'enqueue_page_seo_orders'")
    && str_contains($pageSeoAdmin, 'cms_seo_create_auto_chatgpt_order')
    && str_contains($pageSeoAdmin, 'Page-builder pages use SEO metadata and current audit evidence; page-builder text is never scored'),
    'SEO admin exposes page-order creation and uses current page-only audit evidence without scoring page-builder text');

$installer = (string) file_get_contents($root . '/bin/install-workers-task.ps1');
$assert(str_contains($installer, 'Start-ScheduledTask -TaskName $worker.Name')
    && str_contains($installer, 'Get-ScheduledTaskInfo -TaskName $worker.Name')
    && str_contains($installer, 'did not confirm a new execution'),
    'Worker installer starts each registered task immediately and fails unless Windows confirms a new execution');
$assert(str_contains($installer, 'Kaveh-CMS-Google-Reports')
    && str_contains($installer, 'ExecutionTimeLimit (New-TimeSpan -Minutes 60)'),
    'Google Reports background task retains its dedicated 60-minute execution limit');
$adminLayout = (string) file_get_contents($root . '/admin/layout-start.php');
$assert(str_contains($adminLayout, "if (\$slug === 'multilingual')") && str_contains($adminLayout, "continue;"),
    'multilingual module is omitted from the sidebar because language settings live under Settings');
$assert(str_contains($adminLayout, "'google_reports' => 'تحلیل گوگل'"),
    'Google Reports uses the requested Google Analysis sidebar label');
$assert(str_contains($adminLayout, "'chatbot' => 'چت هوشمند'")
    && strpos($adminLayout, '// Keep the chatbot as the final sidebar destination') !== false
    && strpos($adminLayout, 'foreach ($chatbotNavigation as $chatbotItem)') > strpos($adminLayout, '// Keep the chatbot as the final sidebar destination'),
    'Chatbot is labeled and appended as the final sidebar destination');

$moduleWorkflow = (string) file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/php-module-check.yml');
$assert(str_contains($moduleWorkflow, 'akampack/app/order_chatgpt.php')
    && str_contains($moduleWorkflow, 'akampack/app/github.php')
    && str_contains($moduleWorkflow, 'php akampack/modules/google_reports/tests/module_test.php')
    && str_contains($moduleWorkflow, 'php akampack/modules/google_reports/tests/delivery_behavior_test.php'),
    'PHP module workflow watches central order changes and executes both Google Reports regression suites');

$orderService = (string) file_get_contents($root . '/app/order_chatgpt.php');
$orderServiceForChecks = preg_replace_callback(
    '~\\$docs\\s*\\.\\s*\'([^\']*)\'~',
    static fn (array $match): string => "'docs-cms/website-development/php-managed-website/" . $match[1] . "'",
    $orderService
) ?? $orderService;
$assert(str_contains($orderService, 'function cms_order_chatgpt_module_reference_documents(string $module): array'), 'central order service exposes module-specific ChatGPT documentation');
$completionStart = strpos($orderService, 'function cms_order_chatgpt_mark_completed');
$completionEnd = $completionStart === false ? false : strpos($orderService, 'function cms_order_chatgpt_mark_failed', $completionStart);
$completionSource = $completionStart === false ? '' : substr($orderService, $completionStart, $completionEnd === false ? null : $completionEnd - $completionStart);
$assert(str_contains($completionSource, "cms_order_chatgpt_remote_order_path(\$module, 'orders', \$orderId, \$local)") && !str_contains($completionSource, "cms_order_chatgpt_remote_order_path(\$module, 'orders', \$orderId, \$package)"), 'completed orders resolve their remote filename from the updated local order before publishing the completion marker');
$assert(str_contains($orderService, 'function cms_order_chatgpt_sync_completed_markers(string $module): array')
    && str_contains($orderService, "'remote_completion_pending' => true")
    && str_contains($orderService, "'remote_completion_pending' => false")
    && str_contains($orderService, "\$result['completion_markers'] = cms_order_chatgpt_sync_completed_markers(\$module)"), 'remote completion markers remain recoverable through central order synchronization after interrupted GitHub writes');
foreach ([
    'content_studio' => 'content_studio/order.schema.json',
    'seo' => '../seo/order.schema.json',
    'google_reports' => 'google_reports/analysis-request.schema.json',
] as $module => $schemaFile) {
    $schema = json_decode((string) file_get_contents($root . '/modules/' . $schemaFile), true, 64, JSON_THROW_ON_ERROR);
    $assert(in_array('brand_reference', $schema['required'] ?? [], true), "{$module}: order schema requires the central brand reference");
    $assert(in_array('brand_reference', $schema['properties']['task']['required'] ?? [], true), "{$module}: task schema requires the central brand reference");
    $assert(str_contains((string) ($schema['properties']['brand_reference']['properties']['entrypoint']['pattern'] ?? ''), 'docs-brand'), "{$module}: root brand entrypoint is exact");
    $assert(str_contains((string) ($schema['properties']['task']['properties']['brand_reference']['properties']['entrypoint']['pattern'] ?? ''), 'docs-brand'), "{$module}: task brand entrypoint is exact");
}
foreach ([
    'order-chatgpt/content_studio/README.md',
    'order-chatgpt/seo/README.md',
    'order-chatgpt/google_reports/README.md',
    'modules/google_reports/CHATGPT_WORKFLOW.md',
    'modules/google_reports/AI-ANALYSIS-GUIDE.md',
] as $reference) {
    $assert(is_file($root . '/../docs-cms/website-development/php-managed-website/' . $reference), "ChatGPT order reference exists: {$reference}");
}

$brandReferences = [
    'akampack/docs-brand/README.md',
    'akampack/docs-brand/company-info/COMPANY_KNOWLEDGE.md',
    'akampack/docs-brand/company-info/knowledge/README.md',
    'akampack/docs-brand/company-info/knowledge/INDEX.md',
    'akampack/docs-brand/company-info/knowledge/company-core/README.md',
    'akampack/docs-brand/company-info/knowledge/products/README.md',
];
foreach ($brandReferences as $reference) {
    $assert(is_file(dirname($root) . '/' . $reference), "ChatGPT brand reference exists: {$reference}");
    $relativeBrandPath = str_starts_with($reference, 'akampack/docs-brand/')
        ? substr($reference, strlen('akampack/docs-brand/'))
        : '';
    $attached = $reference === 'akampack/docs-brand/README.md'
        ? str_contains($orderService, 'CMS_BRAND_REFERENCE_FOLDER') && str_contains($orderService, "'entrypoint' => \$folder.'/README.md'")
        : ($relativeBrandPath !== '' && str_contains($orderService, "\$brandPath('" . $relativeBrandPath . "')"));
    $assert($attached, "central order service attaches brand reference: {$reference}");
}
foreach (['content_studio', 'seo', 'google_reports'] as $module) {
    $assert(str_contains($orderService, "'" . $module . "' => ["), "{$module}: central order service has a dedicated reference list");
}
$assert(!str_contains($orderService, "'multilingual' => [")
    && !str_contains($orderService, "modules/multilingual/order.schema.json"),
    'the central JSON order service no longer registers multilingual translation orders or schemas');


$moduleReferenceSets = [
    'content_studio' => [
        'docs-cms/website-development/php-managed-website/order-chatgpt/content_studio/README.md',
        'docs-cms/website-development/php-managed-website/modules/content_studio/README.md',
        'docs-cms/website-development/php-managed-website/modules/content_studio/BATCH_WORKFLOW.md',
        'akampack/order-chatgpt/content_studio/README.md',
        'akampack/order-chatgpt/content_studio/WRITING_RULES.md',
        'akampack/order-chatgpt/content_studio/PRODUCTION_WORKFLOW.md',
        'akampack/order-chatgpt/content_studio/writing-standards/README.md',
        'akampack/order-chatgpt/content_studio/writing-standards/EDITORIAL_RULES.md',
        'akampack/order-chatgpt/content_studio/writing-standards/TOPICS_AND_TITLES.md',
        'akampack/order-chatgpt/content_studio/writing-standards/RESEARCH_SEO_AND_TAXONOMY.md',
        'akampack/order-chatgpt/content_studio/writing-standards/SOCIAL_AND_IMAGES.md',
        'akampack/order-chatgpt/content_studio/writing-standards/SOURCE_REGISTER.md',
        'akampack/docs-brand/company-info/COMPANY_KNOWLEDGE.md',
        'akampack/docs-brand/company-info/knowledge/README.md',
        'akampack/docs-brand/company-info/knowledge/INDEX.md',
        'akampack/docs-brand/company-info/knowledge/company-core/README.md',
        'akampack/docs-brand/company-info/knowledge/products/README.md',
    ],
    'seo' => [
        'akampack/order-chatgpt/seo/README.md',
        'docs-cms/website-development/php-managed-website/order-chatgpt/seo/README.md',
        'akampack/seo/order.schema.json',
        'akampack/seo/delivery.schema.json',
        'akampack/docs-brand/company-info/COMPANY_KNOWLEDGE.md',
        'akampack/docs-brand/company-info/knowledge/README.md',
        'akampack/docs-brand/company-info/knowledge/company-core/README.md',
        'akampack/docs-brand/company-info/knowledge/products/README.md',
    ],
    'google_reports' => [
        'akampack/order-chatgpt/google_reports/README.md',
        'docs-cms/website-development/php-managed-website/order-chatgpt/google_reports/README.md',
        'docs-cms/website-development/php-managed-website/modules/google_reports/CHATGPT_WORKFLOW.md',
        'docs-cms/website-development/php-managed-website/modules/google_reports/AI-ANALYSIS-GUIDE.md',
        'akampack/modules/google_reports/analysis-request.schema.json',
        'akampack/modules/google_reports/delivery.schema.json',
        'akampack/docs-brand/company-info/COMPANY_KNOWLEDGE.md',
        'akampack/docs-brand/company-info/knowledge/README.md',
        'akampack/docs-brand/company-info/knowledge/company-core/README.md',
        'akampack/docs-brand/company-info/knowledge/products/README.md',
    ],
];
foreach ($moduleReferenceSets as $module => $references) {
    foreach ($references as $reference) {
        if (str_starts_with($reference, 'docs-cms/')) {
            $included = str_contains($orderServiceForChecks, $reference);
        } elseif (str_starts_with($reference, 'akampack/docs-brand/')) {
            $relative = substr($reference, strlen('akampack/docs-brand/'));
            $included = str_contains($orderServiceForChecks, "$" . "brandPath('" . $relative . "')");
        } elseif (str_starts_with($reference, 'akampack/')) {
            $relative = substr($reference, strlen('akampack/'));
            $included = str_contains($orderServiceForChecks, "$" . "sitePath('" . $relative . "')");
        } else {
            $included = false;
        }
        $assert($included, "{$module}: reference list includes {$reference}");
        $assert(is_file(dirname($root) . '/' . $reference), "{$module}: referenced file exists {$reference}");
    }
}
$attachStart = strpos($orderService, 'function cms_order_chatgpt_attach_brand_reference(');
$attachEnd = $attachStart !== false ? strpos($orderService, "\nfunction ", $attachStart + 10) : false;
$attachSource = $attachStart !== false && $attachEnd !== false ? substr($orderService, $attachStart, $attachEnd - $attachStart) : '';
$queueStart = strpos($orderService, 'function cms_order_chatgpt_queue_local_unlocked(');
$queueEnd = $queueStart !== false ? strpos($orderService, "\nfunction ", $queueStart + 10) : false;
$queueSource = $queueStart !== false && $queueEnd !== false ? substr($orderService, $queueStart, $queueEnd - $queueStart) : '';
$assert(str_contains($attachSource, 'cms_order_chatgpt_module_reference_documents($module)') && str_contains($attachSource, 'implode("\\n- ", $documents)'), 'module references are appended to task instructions at order submission');
$assert(str_contains($queueSource, 'cms_order_chatgpt_attach_brand_reference($package, $task)') && str_contains($queueSource, "'instructions' => is_string(\$task['instructions'] ?? null) ? \$task['instructions'] : ''"), 'queued order persists the fully assembled module and brand instructions into task.instructions');

$contentStudioOrders = glob($root . '/order-chatgpt/content_studio/orders/content-studio-*.json') ?: [];
$googleReportOrders = glob($root . '/order-chatgpt/google_reports/orders/google-reports-*.json') ?: [];
$contentStudioOrderRecords=[];
foreach($contentStudioOrders as $orderFile){
    $record=json_decode((string)file_get_contents($orderFile),true,64,JSON_THROW_ON_ERROR);
    $filename=basename($orderFile);
    $contentStudioOrderRecords[]=is_array($record)&&($record['module']??null)==='content_studio'&&($record['request_id']??null)===substr($filename,0,-5)&&($record['remote_order_filename']??null)===$filename&&preg_match('/\\A[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\\z/D',(string)($record['order_id']??''))===1;
}
$assert(is_dir($root . '/order-chatgpt/content_studio/orders')&&is_file($root . '/order-chatgpt/content_studio/orders/.gitkeep')&&count($contentStudioOrderRecords)===count($contentStudioOrders)&&count($contentStudioOrders)===4&&!in_array(false,$contentStudioOrderRecords,true),'existing Content Studio GitHub orders are preserved as valid legacy records and are not deleted during site-isolation checks');
$googleReportOrderRecords=[];
foreach($googleReportOrders as $orderFile){
    $record=json_decode((string)file_get_contents($orderFile),true,64,JSON_THROW_ON_ERROR);
    $filename=basename($orderFile);
    $googleReportOrderRecords[]=is_array($record)&&($record['module']??null)==='google_reports'&&($record['remote_order_filename']??null)===$filename&&preg_match('/\\Agoogle-reports-[1-5]\\.json\\z/D',$filename)===1;
}
$assert(count($googleReportOrders)>=1&&count($googleReportOrderRecords)===count($googleReportOrders)&&!in_array(false,$googleReportOrderRecords,true),'existing Google Reports GitHub orders are preserved as valid legacy records without recreating removed test fixtures');
$pendingOrderFiles = $googleReportOrders;
foreach ($pendingOrderFiles as $orderFile) {
    $order = json_decode((string) file_get_contents($orderFile), true, 64, JSON_THROW_ON_ERROR);
    $instructions = (string) ($order['task']['instructions'] ?? '');
    $assert(($order['status'] ?? null) === 'pending' && in_array(($order['queue_status'] ?? null), ['pending', 'completed'], true), basename($orderFile) . ': legacy queue state is preserved without rewriting the existing order');
    $assert(isset($order['brand_reference']['entrypoint'], $order['task']['brand_reference']['entrypoint']), basename($orderFile) . ': brand reference is present at root and task');
    foreach ([
        'akampack/docs-brand/README.md',
        'akampack/docs-brand/company-info/COMPANY_KNOWLEDGE.md',
        'akampack/docs-brand/company-info/knowledge/README.md',
        'akampack/docs-brand/company-info/knowledge/company-core/README.md',
        'akampack/docs-brand/company-info/knowledge/products/README.md',
    ] as $reference) {
        $assert(str_contains($instructions, $reference), basename($orderFile) . ': task includes ' . $reference);
    }
}

$allModuleManifests = [
    'chatbot' => ['admin.php', 'frontend.php', 'lib.php', 'module.php', 'public.php'],
    'content_studio' => ['admin.php', 'lib.php', 'module.php', 'worker.php'],
    'google_reports' => ['admin.php', 'google.php', 'lib.php', 'module.php', 'worker.php'],
    'multilingual' => ['module.php', 'translation_service.php'],
];
$assert(!is_file($root . '/modules/multilingual/provider_adapter.php'), 'multilingual: retired provider adapter is absent');
foreach ($allModuleManifests as $slug => $requiredFiles) {
    $directory = $root . '/modules/' . $slug;
    $manifestPath = $directory . '/module.json';
    $assert(is_file($manifestPath) && !is_link($manifestPath), "{$slug}: installable module manifest exists");
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 32, JSON_THROW_ON_ERROR);
    $assert(is_array($manifest) && !array_is_list($manifest), "{$slug}: manifest is a JSON object");
    $assert(($manifest['slug'] ?? null) === $slug && ($manifest['api'] ?? null) === 1, "{$slug}: manifest identity and API version match");
    $assert(($manifest['entry'] ?? null) === 'module.php', "{$slug}: manifest declares module.php entrypoint");
    foreach (['routes', 'services', 'permissions', 'tables'] as $field) {
        $assert(isset($manifest[$field]) && is_array($manifest[$field]) && array_is_list($manifest[$field]), "{$slug}: {$field} is a list");
    }
    foreach (($manifest['tables'] ?? []) as $table) {
        $assert(is_string($table) && str_starts_with($table, 'mod_' . $slug . '_'), "{$slug}: declared table uses the module-specific prefix");
    }
    $modulePhp = (string) file_get_contents($directory . '/module.php');
    foreach (($manifest['services'] ?? []) as $service) {
        $assert(is_string($service) && str_contains($modulePhp, "'" . $service . "' =>"), "{$slug}: service {$service} is registered by module.php");
    }
    $modulePhpSources = '';
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $entry) {
        if ($entry->isFile() && !$entry->isLink() && strtolower($entry->getExtension()) === 'php') {
            $modulePhpSources .= (string) file_get_contents($entry->getPathname());
        }
    }
    foreach (($manifest['tables'] ?? []) as $table) {
        $assert(str_contains($modulePhpSources, 'CREATE TABLE IF NOT EXISTS ' . $table), "{$slug}: declared table {$table} has an installer definition");
    }
    foreach ($requiredFiles as $file) {
        $filePath = $directory . '/' . $file;
        $assert(is_file($filePath) && !is_link($filePath), "{$slug}: required package file {$file} exists");
        $assert(str_starts_with((string) realpath($filePath), (string) realpath($directory) . DIRECTORY_SEPARATOR), "{$slug}: {$file} resolves inside the module directory");
    }
}

foreach ($modules as $slug => $requiredFiles) {
    $directory = $root . '/modules/' . $slug;
    $manifestPath = $directory . '/module.json';
    $assert(is_file($manifestPath) && !is_link($manifestPath), "{$slug}: manifest exists and is not a symlink");
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 32, JSON_THROW_ON_ERROR);
    $assert(is_array($manifest) && !array_is_list($manifest), "{$slug}: manifest is an object");
    $assert(($manifest['slug'] ?? null) === $slug, "{$slug}: manifest slug matches its directory");
    $assert(($manifest['api'] ?? null) === 1, "{$slug}: supported module API");
    $assert(($manifest['entry'] ?? null) === 'module.php', "{$slug}: valid entrypoint");
    $expectedPermission = $slug === 'content_studio' ? 'content.manage' : 'settings.manage';
    $assert(($manifest['admin_permission'] ?? null) === $expectedPermission, "{$slug}: declares its own admin permission");
    foreach (['routes', 'services', 'permissions', 'tables'] as $field) {
        $assert(isset($manifest[$field]) && is_array($manifest[$field]) && array_is_list($manifest[$field]), "{$slug}: {$field} is a list");
    }
    foreach ($requiredFiles as $file) {
        $path = $directory . '/' . $file;
        $assert(is_file($path) && !is_link($path), "{$slug}: {$file} exists and is not a symlink");
        $assert(realpath(dirname($path)) === realpath($directory), "{$slug}: {$file} stays inside its module directory");
    }
}

$dynamic = (string) file_get_contents($root . '/index.php');
$assert(str_contains($dynamic, "style-src 'self' 'unsafe-inline'"), 'dynamic public pages allow sanitized section styles under CSP');
$static = (string) file_get_contents($root . '/static.php');
$assert(str_contains($static, "style-src 'self' 'unsafe-inline'"), 'prebuilt multilingual pages allow sanitized section styles under CSP');
$assert(str_contains($static, 'Content-Security-Policy:'), 'prebuilt multilingual pages receive a content security policy');
$assert(str_contains($static, 'Permissions-Policy:'), 'prebuilt multilingual pages receive a restrictive permissions policy');
$assert(str_contains($static, "str_replace('{{KAVEH_LANGUAGE_SWITCHER}}', \$languageSwitcher, \$html)"),
    'Prebuilt multilingual page renderer replaces page-builder language tokens with the approved page links');
$preview = (string) file_get_contents($root . '/admin/content-preview.php');
$assert(str_contains($preview, "style-src 'self' 'unsafe-inline'"), 'private previews allow sanitized inline section styles under CSP');
$renderer = (string) file_get_contents($root . '/app/content_renderer.php');
$assert(str_contains($renderer, 'cms_content_render_image_url_is_valid($value)'), 'HTML section HTTPS URLs use the strict URL validator');
$assert(str_contains($renderer, "if (\$rel !== 'stylesheet' || !cms_content_render_image_url_is_valid(\$href))") && str_contains($renderer, 'A style element needs no HTML attributes'), 'custom HTML stylesheet and style elements cannot bypass attribute sanitization');
$assert(str_contains($renderer, "['fill', 'stroke', 'stop-color']") && str_contains($renderer, 'url\\\\(#[A-Za-z0-9_.:-]+\\\\)'), 'custom SVG paint attributes cannot reference remote resources');
$assert(str_contains($renderer, "\$name === 'xmlns'") && str_contains($renderer, "http://www.w3.org/2000/svg"), 'custom SVG namespace is restricted to the standard SVG namespace');
$publicIndex = (string) file_get_contents($root . '/index.php');
$publicIndexNormalized = str_replace(["\r\n", "\r"], "\n", $publicIndex);
$assert(str_contains($publicIndex, "!empty(\$settings['homepage_page_id'])"), 'Public root resolves the configured homepage page');
$assert(str_contains($publicIndex, "!is_array(\$item) && \$pageSlug === null && \$articleSlug === null"), 'Configured homepage does not override explicit content URLs');
$assert(str_contains($publicIndex, '$pageBuilderHasSwitcherToken')
    && str_contains($publicIndex, "str_contains(\$pageBuilderSection['html'], '{{KAVEH_LANGUAGE_SWITCHER}}')"),
    'Public page renderer detects the language switcher token inside page-builder HTML sections');
$assert(str_contains($publicIndex, '$item[\'source_document\'][\'content\'][\'sections\'][$sectionIndex][\'html\'] = str_replace(')
    && str_contains($publicIndexNormalized, "'{{KAVEH_LANGUAGE_SWITCHER}}',\n                        \$customMenuHtml === '' ? \$languageSwitcherHtml : ''"),
    'Public page renderer replaces the page-builder language token with approved language links');

$adminLayout = (string) file_get_contents($root . '/admin/layout-start.php');
$assert(str_contains($adminLayout, 'foreach (cms_modules_catalog() as $moduleItem)')
    && str_contains($adminLayout, "(" . '$moduleItem' . "['status'] ?? '') !== 'active'")
    && str_contains($adminLayout, "'key' => 'module-' . " . '$slug')
    && str_contains($adminLayout, "'url' => '/admin/module.php?module=' . rawurlencode(" . '$slug' . ")")
    && str_contains($adminLayout, "'permission' => " . '$permission')
    && str_contains($adminLayout, 'cms_module_slug_valid($slug)'),
    'shared admin sidebar discovers active modules and builds permission-protected routes from validated module slugs');
$assert(substr_count($adminLayout, "require_once dirname(__DIR__) . '/app/integrations.php';") === 1,
    'shared admin sidebar loads the integration registry once');

$uiSource = (string) file_get_contents($root . '/app/ui.php');
$assert(str_contains($adminLayout, "'chatbot' => 'message-circle'")
    && str_contains($adminLayout, "'content_studio' => 'pen-tool'")
    && str_contains($adminLayout, "'google_reports' => 'chart-no-axes-combined'")
    && str_contains($uiSource, "'message-circle'")
    && str_contains($uiSource, "'pen-tool'")
    && str_contains($uiSource, "'chart-no-axes-combined'"),
    'active modules use existing registered sidebar icons');

$router = (string) file_get_contents($root . '/admin/module.php');
$assert(strpos($router, '$user = cms_require_login();') < strpos($router, "isset(\$_GET['module'])"), 'module dispatch authenticates before loading a module');
$assert(strpos($router, "\$modulePermission = (string)") > strpos($router, "isset(\$_GET['module'])"), 'module permission is resolved from the requested module manifest after route identification');
$assert(str_contains($router, '$user = cms_require_permission($modulePermission);'), 'router enforces the manifest admin permission');
$moduleManager = (string) file_get_contents($root . '/app/module_manager.php');
$assert(str_contains($moduleManager, "!is_file(\$manifestPath)"), 'module discovery ignores unrelated directories without module.json');
$assert(str_contains($moduleManager, "\$GLOBALS['cms_module_boot_errors']"), 'module boot failures are isolated and recorded');
$assert(str_contains($moduleManager, 'CMS public module state could not be read'), 'corrupt module state does not abort CMS bootstrap');
$assert(str_contains($moduleManager, 'genuine broken installation'), 'missing installed packages remain visible to administrators');
$assert(str_contains($moduleManager, "'boot_error' =>"), 'module catalog exposes isolated boot failures');
$assert(str_contains($moduleManager, "'installed_status' =>"), 'module catalog distinguishes inactive broken packages from active broken packages');
$moduleAlias = (string) file_get_contents($root . '/admin/modules.php');
$assert(str_contains($moduleAlias, 'OAuth-only compatibility route') && str_contains($moduleAlias, "(\$_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'") && str_contains($moduleAlias, "(\$_GET['module'] ?? '') !== 'google_reports'") && str_contains($moduleAlias, "(\$_GET['oauth_callback'] ?? '') !== '1'"), 'legacy modules.php is restricted to the Google OAuth callback and does not restore module management UI');
$assert(str_contains($moduleManager, "'cms_module_routes' => [], 'cms_module_services' => [], 'cms_module_permissions' => []") && str_contains($moduleManager, 'foreach ($pending as $target => $registrations) $GLOBALS[$target] += $registrations;'), 'module registries are published atomically per module');
$assert(str_contains($moduleManager, 'function cms_module_with_state_lock'), 'module lifecycle operations have a shared state lock');
$assert(str_contains($moduleManager, 'function cms_module_force_deactivate'), 'broken installed modules can be disabled without running broken lifecycle code');
$assert(str_contains($moduleManager, 'غیرفعال‌سازی اضطراری فقط برای ماژول خراب'), 'emergency deactivation is limited to broken packages or boot failures');
foreach (['cms_module_install', 'cms_module_activate', 'cms_module_deactivate', 'cms_module_update'] as $lifecycleFunction) {
    $functionStart = strpos($moduleManager, 'function ' . $lifecycleFunction . '(');
    $functionEnd = strpos($moduleManager, "\nfunction ", $functionStart + 1);
    $functionBody = $functionStart === false ? '' : substr($moduleManager, $functionStart, $functionEnd === false ? null : $functionEnd - $functionStart);
    $assert(str_contains($functionBody, 'cms_module_with_state_lock('), $lifecycleFunction . ' serializes module state changes');
}

if (!defined('CMS_PRIVATE_PATH')) {
    $lockRoot = sys_get_temp_dir() . '/cms-module-lock-' . bin2hex(random_bytes(8));
    if (!mkdir($lockRoot, 0700) || !mkdir($lockRoot . '/security', 0700)) {
        throw new RuntimeException('Could not create isolated module-lock test directory.');
    }
    define('CMS_PRIVATE_PATH', $lockRoot);
    require_once $root . '/app/module_manager.php';
    $assert(cms_module_with_state_lock(static fn (): string => 'locked') === 'locked', 'module state lock executes its protected operation');
    $lockPath = cms_module_state_path() . '.lock';
    $blocker = fopen($lockPath, 'c+b');
    if (!is_resource($blocker) || !flock($blocker, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Could not acquire module-lock test blocker.');
    }
    $blocked = false;
    try {
        cms_module_with_state_lock(static fn (): bool => true);
    } catch (RuntimeException $exception) {
        $blocked = true;
    } finally {
        flock($blocker, LOCK_UN);
        fclose($blocker);
    }
    $assert($blocked, 'concurrent module lifecycle operations are rejected while the state lock is held');
    $now = gmdate('c');
    cms_module_state_write(['broken_module' => ['version' => '1.0.0', 'status' => 'active', 'installed_at' => $now, 'updated_at' => $now]]);
    $GLOBALS['cms_module_boot_errors'] = [];
    cms_module_force_deactivate('broken_module');
    $recoveredState = cms_module_state_read();
    $assert(($recoveredState['broken_module']['status'] ?? null) === 'inactive', 'emergency deactivation disables a missing installed package');
    $assert(count($recoveredState['broken_module'] ?? []) === 4, 'emergency deactivation preserves the strict module state record schema');
    @unlink(cms_module_state_path());
    @unlink($lockPath);
    @rmdir($lockRoot . '/security');
    @rmdir($lockRoot);
}

$audit = (string) file_get_contents($root . '/app/security_audit.php');
$userEdit = (string) file_get_contents($root . '/admin/user-edit.php');
$settings = (string) file_get_contents($root . '/admin/settings.php');
$assert(str_contains($audit, "'profile_updated'"), 'successful profile updates are accepted by the security audit allowlist');
$assert(str_contains($audit, "'profile_and_password_updated'"), 'successful profile and password updates are accepted by the security audit allowlist');
$assert(str_contains($userEdit, "'profile_and_password_updated' : 'profile_updated'"), 'profile update actions emit their corresponding audit events');
$assert(str_contains($userEdit, "(string) \$target['username']"), 'profile audit events identify the account by username rather than numeric database ID');
$assert(str_contains($audit, "'subject_ref' => \$subjectUsername"), 'Audit records can distinguish the affected account from the acting account');
$assert(str_contains($audit, "'menu_html_and_appearance_updated'"), 'custom menu HTML updates are accepted by the security audit allowlist');
$menus = (string) file_get_contents($root . '/admin/menus.php');
$assert(str_contains($menus, "cms_security_audit_log('menu_html_and_appearance_updated', (string) \$actor['username']") && str_contains($menus, "'menu:' . (string) \$id"), 'menu audit events identify the acting administrator and affected menu separately');
$assert(str_contains($userEdit, "'user_role_changed'") && str_contains($userEdit, "(string) \$actor['username']") && str_contains($userEdit, "(string) \$target['username']"), 'Role-change audit records actor and affected account separately');
$assert(str_contains($audit, "'backup_download_requested'"), 'backup download requests are accepted by the security audit allowlist');
$assert(str_contains($settings, "cms_security_audit_log('backup_download_requested'"), 'private backup downloads emit a security audit event');
foreach (['full_site_backup_created', 'database_tables_optimized', 'content_revision_history_purged'] as $maintenanceEvent) {
    $assert(str_contains($audit, "'" . $maintenanceEvent . "'"), $maintenanceEvent . ' is accepted by the security audit allowlist');
}
foreach (['full_site_backup_created', 'database_tables_optimized', 'content_revision_history_purged'] as $maintenanceEvent) {
    $assert(str_contains($settings, "'" . $maintenanceEvent . "'"), $maintenanceEvent . ' is emitted by the settings maintenance workflow');
}
$assert(str_contains($userEdit, "'profile_and_password_updated' : 'profile_updated'"), 'profile update actions emit their corresponding audit events');
$worker = (string) file_get_contents($root . '/modules/content_studio/worker.php');
$contentLib = (string) file_get_contents($root . '/modules/content_studio/lib.php');
$assert(str_contains($contentLib, "(\$order['delivery_file']??null)!==\$deliveryPath") && str_contains($orderService, "cms_order_chatgpt_remote_order_filename(\$module,\$orderId,\$package)"), 'Content Studio verifies the resolved delivery path against the order and its approved filename');
$assert(str_contains($contentLib, 'delivery-sync.lock'), 'Content Studio serializes concurrent delivery imports');
$assert(str_contains($contentLib, "(\$delivery['order_id']??'')!==\$orderId")&&str_contains($contentLib, "\$registeredOrderId=\$order['internal_order_id']??\$order['order_id']??null")&&str_contains($contentLib, "\$registeredOrderId!==\$orderId"), 'Content Studio binds a delivery to its original order ID');
$assert(str_contains($contentLib, "content_studio_sync():array"), 'Content Studio sync entrypoint exists');
$assert(str_contains($contentLib, 'content_studio_order_accepts_delivery') && str_contains($contentLib, '!content_studio_order_accepts_delivery($localOrder)'), 'Content Studio delivery sync skips terminal and superseded local orders');
$assert(str_contains($contentLib, 'content_studio_draft_source_matches') && str_contains($contentLib, "'content_studio_source'=>['module'=>'content_studio'"), 'Content Studio can recover a CMS draft after its database commit but before article state persistence');

if (!defined('CMS_BASE_PATH')) define('CMS_BASE_PATH', '/akampack');
require_once $root . '/modules/google_reports/lib.php';
$expectedRedirect = 'https://example.com/akampack/admin/modules.php?module=google_reports&oauth_callback=1';
$assert(google_reports_expected_redirect_uri('https://example.com') === $expectedRedirect, 'Google OAuth redirect URI is an absolute callback on the configured HTTPS site');
$assert(google_reports_expected_redirect_uri('http://example.com') === '', 'Google OAuth rejects non-HTTPS site origins');
$assert(google_reports_expected_redirect_uri('https://attacker.example/path') === '', 'Google OAuth rejects a configured site path that could duplicate the CMS base path');
$assert(google_reports_expected_redirect_uri('https://127.0.0.1') === '', 'Google OAuth rejects IP-literal redirect origins');
$assert(google_reports_expected_redirect_uri('https://localhost') === '', 'Google OAuth rejects local redirect origins');

$googleAdmin = (string) file_get_contents($root . '/modules/google_reports/admin.php');
$assert(str_contains($googleAdmin, "cms_require_permission('settings.manage')"), 'Google Reports checks settings permission inside its entrypoint');
$redirectValidationPosition = strpos($googleAdmin, 'google_reports_redirect_uri_is_valid($redirect)');
$oauthTransactionPosition = strpos($googleAdmin, 'google_reports_oauth_transaction_store($state,$verifier)');
$assert($redirectValidationPosition !== false && $oauthTransactionPosition !== false && $redirectValidationPosition < $oauthTransactionPosition, 'Google Reports validates the configured OAuth callback before creating the OAuth transaction');
$assert(str_contains($settings, '<input name="redirect_uri"') && str_contains($settings, '$googleRedirectDefault') && str_contains($googleAdmin, "CMS_BASE_PATH.'/admin/settings.php?tab=connections'"), 'Google OAuth settings are managed in the central connections page while the module entrypoint retains the callback flow');
$googleLib = (string) file_get_contents($root . '/modules/google_reports/lib.php');
$assert(str_contains($googleLib, 'google_reports_expected_redirect_uri($redirectSiteUrl)') && str_contains($googleLib, '$redirectUri = $redirect;'), 'Google OAuth callback is derived server-side from the configured site origin');
$assert(str_contains($googleLib, 'google_reports_sync_deliveries_unlocked'), 'Google Reports has a locked delivery import implementation');
$assert(str_contains($googleLib, 'delivery-sync.lock'), 'Google Reports serializes concurrent delivery imports');
$assert(str_contains($googleLib, "\$local['snapshot_id']"), 'Google Reports imports only analyses tied to a saved snapshot');
$seoPage = (string) file_get_contents($root . '/admin/seo.php');
$assert(!str_contains($seoPage, 'seo-import.php') && !str_contains($seoPage, 'seo-export.php'), 'SEO page has no manual package import or export controls');
$assert(!str_contains($seoPage, 'seo-stats') && !str_contains($seoPage, 'seo-tools') && !str_contains($seoPage, 'seo-import'), 'SEO page has no obsolete manual actions or summary-stat panels');
$assert(!str_contains($seoPage, 'ارسال سئو برای ChatGPT') && !str_contains($seoPage, 'پیگیری سفارش‌ها در گیت‌هاب'), 'SEO page does not duplicate central GitHub order actions');
$seoImport = (string) file_get_contents($root . '/admin/seo-import.php');
$seoExport = (string) file_get_contents($root . '/admin/seo-export.php');
$seoOrder = (string) file_get_contents($root . '/admin/seo-order.php');
foreach ([$seoImport, $seoExport, $seoOrder] as $legacySeoEndpoint) {
    $assert(str_contains($legacySeoEndpoint, "header('Location: ' . CMS_BASE_PATH . '/admin/seo.php'"), 'Legacy manual SEO endpoints safely redirect to the SEO overview');
}
$contentRepository = (string) file_get_contents($root . '/app/content_repository.php');
$automation = (string) file_get_contents($root . '/app/order_chatgpt_automation.php');
$assert(!str_contains($automation, 'cms_multilingual_publish_translation_notices(')
    && str_contains($automation, 'cms_seo_create_auto_chatgpt_order')
    && str_contains($automation, 'translation-notice-skipped-manual-request-only'),
    'automatic content events preserve SEO processing but leave translation notices for explicit manual requests');
$seoOrders = (string) file_get_contents($root . '/seo/order-chatgpt.php');
$githubOrders = (string) file_get_contents($root . '/admin/github.php');
$assert(str_contains($contentRepository, 'cms_order_chatgpt_enqueue_content_event($pdo, $publicId, $publicationEvent)')
    && str_contains($contentRepository, "\$publicationEvent = \$existing['status'] !== 'published' && \$targetStatus === 'published'"),
    'Publishing content queues SEO automation independently from manual-only translation requests');
$assert(str_contains($contentRepository, 'cms_order_chatgpt_enqueue_content_event($pdo, $id, $publicationEvent)')
    && str_contains($contentRepository, "\$publicationEvent = \$targetStatus === 'published' ? 'publication:'"),
    'Creating a draft queues content automation without creating a public translation notice');
$assert(str_contains($automation, "in_array((\$content['status'] ?? ''), ['draft', 'published'], true)"), 'Automatic SEO events accept saved drafts and published content');
$assert(str_contains($automation, "if ((\$current['status'] ?? '') !== 'published')")
    && !str_contains($automation, "cms_multilingual_publish_translation_notices(")
    && str_contains($automation, 'translation-notice-skipped-manual-request-only'),
    'automatic event processing never creates translation notices; those remain manual-only');
$assert(str_contains($automation, "'saved_content_changed'")
    && str_contains($automation, "'translation-reconcile-per-locale-v3'"),
    'content reconciliation events have a stable versioned identity independent from SEO audit state');
$assert(str_contains($automation, "'automation_version' => 5"), 'Translation event fingerprint version 5 excludes SEO-only metadata changes');
$assert(str_contains($seoOrders, "unset(\$identityItem['status'])"), 'SEO order idempotency ignores draft-to-published status transitions');
$assert(str_contains($seoOrders, "\$identityItems = \$package['items']") && !str_contains($seoOrders, "\$identityPackage = \$package"), 'SEO order idempotency excludes volatile package timestamps');
$assert(str_contains($seoOrders, 'function cms_seo_order_remote_presence')
    && str_contains($seoOrders, 'cms_seo_order_remote_presence($existing)')
    && str_contains($seoOrders, 'function cms_seo_retire_unpublished_order')
    && str_contains($seoOrders, "['completed', 'failed', 'superseded', 'cancelled', 'rejected']"),
    'only queued local outboxes or confirmed remote SEO orders suppress a retry; stale ghost records are retired');
$seoPackageService = (string) file_get_contents($root . '/seo/package_service.php');
$assert(str_contains($seoPackageService, "in_array((\$current['status'] ?? ''), ['draft', 'published'], true)"), 'SEO delivery remains valid when a draft is published while its order is processing');
$assert(str_contains($seoPackageService, "preg_match('/\\\\S/u', \$seo[\$field]) !== 1"), 'SEO delivery rejects empty and Unicode whitespace-only title, description or keyword fields');
$assert(str_contains($seoPackageService, 'function cms_seo_source_metadata_hash') && str_contains($seoPackageService, 'source_metadata_sha256'), 'SEO packages fingerprint all source metadata independently');
$assert(str_contains($seoPackageService, 'cms_seo_source_metadata_hash($current)'), 'SEO import rejects deliveries created against changed metadata');
$assert(str_contains($seoPackageService, "'schema' => 2"), 'New SEO package exports use schema version 2');
$assert(str_contains($seoOrders, "(\$delivery['seo_package']['schema'] ?? null) !== 2"), 'SEO delivery importer accepts only compatible package schemas');
$seoOrderSchema = json_decode((string) file_get_contents($root . '/seo/order.schema.json'), true, 32, JSON_THROW_ON_ERROR);
$seoDeliverySchema = json_decode((string) file_get_contents($root . '/seo/delivery.schema.json'), true, 32, JSON_THROW_ON_ERROR);
$assert(($seoOrderSchema['properties']['seo_package']['properties']['schema']['const'] ?? null) === 2, 'SEO order contract requires metadata-aware package schema version 2');
$assert(($seoDeliverySchema['properties']['seo_package']['properties']['schema']['const'] ?? null) === 2, 'SEO delivery contract requires metadata-aware package schema version 2');
$assert(in_array('source_metadata_sha256', $seoOrderSchema['properties']['seo_package']['properties']['items']['items']['required'] ?? [], true), 'SEO order schema requires the source metadata fingerprint');
$assert(in_array('source_metadata_sha256', $seoDeliverySchema['properties']['seo_package']['properties']['items']['items']['required'] ?? [], true), 'SEO delivery schema requires the source metadata fingerprint');
$assert(str_contains($automation, 'cms_seo_create_auto_chatgpt_order'), 'The central worker automatically creates missing SEO orders');
$assert(!str_contains($seoOrders, 'cms_order_chatgpt_enqueue_content_event')
    && !str_contains($seoOrders, 'translation_notice')
    && !str_contains($seoPackageService, 'cms_multilingual_publish_translation_notices')
    && str_contains($automation, 'translation-notice-skipped-manual-request-only'),
    'SEO delivery processing has no translation-notice calls or cross-module enqueue dependency');
$assert(str_contains($githubOrders, '$moduleCounts'), 'GitHub dashboard summarizes incomplete orders by module');
$bootstrapSource = (string) file_get_contents($root . '/app/bootstrap.php');
$assert(str_contains($bootstrapSource, 'CMS_ORDER_CHATGPT_REQUEST_AUTOMATION_REGISTERED')
    && str_contains($bootstrapSource, 'register_shutdown_function(static function () use ($config)')
    && str_contains($bootstrapSource, 'cms_order_chatgpt_process_auto_events(cms_db($config), 5)')
    && str_contains($bootstrapSource, 'fastcgi_finish_request'),
    'SEO content events advance automatically after normal CMS responses while translation notices remain manual-only');
$assert(str_contains($githubOrders, 'cms_order_chatgpt_process_auto_events(cms_auth_db(), 50, true)')
    && str_contains($githubOrders, 'order_chatgpt_automation.php'),
    'Manual GitHub send action processes a bounded content automation batch without requiring the CLI worker');
$translationService = (string) file_get_contents($root . '/modules/multilingual/translation_service.php');
$translationNoticeStart = strpos($translationService, 'function cms_multilingual_publish_translation_notices(');
$translationNoticeEnd = $translationNoticeStart === false ? false : strpos($translationService, "\nfunction ", $translationNoticeStart + 10);
$translationNoticeSource = $translationNoticeStart !== false && $translationNoticeEnd !== false
    ? substr($translationService, $translationNoticeStart, $translationNoticeEnd - $translationNoticeStart) : '';
$assert($translationNoticeSource !== ''
    && str_contains($translationNoticeSource, "'published'")
    && str_contains($translationNoticeSource, 'translation-notices/')
    && str_contains($translationNoticeSource, 'Track only translation-relevant source content')
    && !str_contains($translationNoticeSource, 'seo_title')
    && !str_contains($translationNoticeSource, 'seo_keyword')
    && !str_contains($translationNoticeSource, 'seo_description')
    && !str_contains($translationNoticeSource, 'order.schema.json')
    && !str_contains($translationNoticeSource, 'delivery.schema.json'),
    'translation notification generation writes plain-text notices independent of SEO metadata and JSON order dependencies');
$sourceBuildPosition = strpos($translationNoticeSource, 'cms_multilingual_build_source_entry($pdo, $contentId)');
$sourceVerifyPosition = strpos($translationNoticeSource, '$sourceOutputQuery =');
$noticeWritePosition = strpos($translationNoticeSource, "$" . "noticePath = 'sites/'");
$assert($sourceBuildPosition !== false && $sourceVerifyPosition !== false && $noticeWritePosition !== false
    && $sourceVerifyPosition < $noticeWritePosition
    && str_contains($translationNoticeSource, 'hash_file(\'sha256\', $sourceFile)')
    && !str_contains($translationNoticeSource, 'cms_github_workspace_request'),
    'the Persian source HTML and local output hash are verified before a plain-text notice is queued without a GitHub request');
$assert(str_contains($translationNoticeSource, 'INSERT INTO mod_multilingual_entries')
    && str_contains($translationNoticeSource, "'draft', :html_path")
    && str_contains($translationNoticeSource, 'html_path')
    && str_contains($translationNoticeSource, 'WHERE source_content_id = :source_id AND locale = :locale')
    && str_contains($translationNoticeSource, 'نامک زبان مقصد برای محتوای دیگری رزرو شده است'),
    'each locale receives one pending HTML target record without creating a JSON order or overwriting another page slug');

$multilingualManifest = json_decode((string) file_get_contents($root . '/modules/multilingual/module.json'), true, 32, JSON_THROW_ON_ERROR);
$multilingualModule = (string) file_get_contents($root . '/modules/multilingual/module.php');
$assert(!in_array('translation.export_package', $multilingualManifest['services'] ?? [], true)
    && !in_array('translation.import_package', $multilingualManifest['services'] ?? [], true)
    && !in_array('translation.export_shared', $multilingualManifest['services'] ?? [], true)
    && !in_array('translation.import_shared', $multilingualManifest['services'] ?? [], true)
    && !in_array('translation.export_bundle', $multilingualManifest['services'] ?? [], true)
    && !in_array('translation.import_bundle', $multilingualManifest['services'] ?? [], true),
    'the multilingual module no longer exposes legacy JSON bundle export/import services');
$assert(!is_file($root . '/modules/multilingual/order-chatgpt.php')
    && !is_file($root . '/modules/multilingual/order.schema.json')
    && !is_file($root . '/modules/multilingual/delivery.schema.json')
    && !is_file($root . '/modules/multilingual/status.schema.json')
    && !is_file($root . '/modules/multilingual/tests/fixtures/legacy-order-chatgpt.php'),
    'the retired multilingual order adapter, schemas and test fixture are absent');
$assert(!is_dir($root . '/order-chatgpt/multilingual'),
    'the application contains no multilingual JSON order storage directory');
$legacySiteOrderDirectories = glob(dirname($root) . '/sites/*/order-chatgpt/multilingual', GLOB_ONLYDIR) ?: [];
$assert($legacySiteOrderDirectories === [],
    'the repository contains no per-site multilingual JSON order, status or delivery directory');
$legacyWorker = (string) file_get_contents($root . '/bin/order-chatgpt-worker.php');
$assert(str_contains($legacyWorker, "$" . "module !== 'multilingual'")
    && !str_contains($legacyWorker, "cms_order_chatgpt_process_module('multilingual'"),
    'the generic order worker never dispatches the retired multilingual JSON pipeline');

$assert(!str_contains($translationService, 'function cms_multilingual_source_metadata_hash')
    && !str_contains($translationService, 'function cms_multilingual_export_bundle')
    && !str_contains($translationService, 'function cms_multilingual_import_bundle')
    && !str_contains($translationService, 'function cms_multilingual_process_translation_jobs')
    && !str_contains($translationService, 'function cms_multilingual_publish_entry')
    && !str_contains($translationService, 'function cms_multilingual_rebuild_published_entry'),
    'legacy JSON package, provider and private-body publisher functions are absent from runtime');
$assert(str_contains($translationNoticeSource, 'function cms_multilingual_publish_translation_notices')
    && str_contains($translationNoticeSource, 'translation-notices/')
    && str_contains($translationNoticeSource, 'akampack-source-fingerprint')
    && !str_contains($translationNoticeSource, 'seo_keyword')
    && !str_contains($translationNoticeSource, 'seo_title')
    && !str_contains($translationNoticeSource, 'seo_description')
    && str_contains($translationNoticeSource, 'تصویر شاخص'),
    'published content uses plain-text source-fingerprinted notices with accessible image text but no SEO translation instructions');

$assert(!str_contains($translationNoticeSource, 'order.schema.json')
    && !str_contains($translationNoticeSource, 'delivery.schema.json')
    && !str_contains($translationNoticeSource, 'cms_multilingual_import_chatgpt_orders'),
    'the notice publisher has no dependency on legacy JSON translation order or delivery packages');
$assert(!str_contains($multilingualModule, "'pending_source_meta_hash' => 'CHAR(64) NULL'") && str_contains($multilingualModule, "'source_meta_hash' => 'CHAR(64) NULL'"), 'Multilingual upgrade keeps only the active source metadata hash column');
$assert(str_contains($multilingualModule, 'cms_multilingual_sync_source_tree_to_enabled_locales($pdo)')
    && !str_contains($multilingualModule, 'cms_order_chatgpt_enqueue_content_event')
    && !str_contains($multilingualModule, 'cms_multilingual_queue_rebuild($pdo'),
    'Multilingual install, activation and upgrade only mirror Persian published HTML without translation queue generation');
$assert(!str_contains($multilingualModule, '$installRevision')
    && !str_contains($multilingualModule, '$activationRevision')
    && !str_contains($multilingualModule, '$upgradeRevision')
    && !str_contains($multilingualModule, 'translation-reconcile-multilingual-install-')
    && !str_contains($multilingualModule, 'translation-reconcile-multilingual-activate-')
    && !str_contains($multilingualModule, 'translation-reconcile-multilingual-upgrade-'),
    'Multilingual lifecycle callbacks do not enqueue automatic translation reconciliation events');
<<<<<<< Updated upstream
$assert(($multilingualManifest['version'] ?? '') === '1.18.100', 'published page identity language routing lifecycle is versioned');
=======
$assert(($multilingualManifest['version'] ?? '') === '1.18.97', 'published page identity language routing lifecycle is versioned');
>>>>>>> Stashed changes
$assert(!is_dir($root . '/order-chatgpt/multilingual'), 'the retired multilingual JSON order storage directory is absent from the application tree');
$assert(str_contains($multilingualModule, 'cms_multilingual_sync_source_tree_to_enabled_locales($pdo)')
    && !str_contains($multilingualModule, "'module-upgrade', 'pending'")
    && !str_contains($multilingualModule, "SELECT 'entry', public_id, 'fa'"),
    'Multilingual upgrade backfills enabled locale folders by copying the Persian published tree only');

echo "Module contract smoke checks passed: {$assertions} assertions.\n";
