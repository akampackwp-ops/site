<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$read = static function (string $relative) use ($root): string {
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $source = file_get_contents($path);
    if (!is_string($source)) throw new RuntimeException('Unable to read test source: ' . $relative);
    return str_replace("\r\n", "\n", $source);
};
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) throw new RuntimeException('Connection ownership test failed: ' . $message);
};

$settings = $read('admin/settings.php');
$integrations = $read('app/integrations.php');
$moduleManager = $read('app/module_manager.php');
$settingsJs = $read('admin/assets/settings-save.js');
$cloudflare = $read('cloudflare/settings.php');
$openai = $read('app/openai.php');
$social = $read('app/social.php');
$socialApi = $read('api/social-queue.php');
$socialWorker = $read('bin/social-worker.php');
$contentStudioWorker = $read('modules/content_studio/worker.php');
$contentStudioAdmin = $read('modules/content_studio/admin.php');
$contentStudioSocial = $read('modules/content_studio/social.php');
$coreSocialWorker = $read('app/social_worker.php');
$socialAdmin = $read('admin/social.php');
$contentStudio = $read('modules/content_studio/lib.php');
$google = $read('modules/google_reports/lib.php');
$googleAlias = $read('admin/modules.php');

$assert(str_contains($integrations, "if ((\$entry['scope'] ?? '') === 'hosted') return !cms_integration_module_package_present('content_studio');"),
    'hosted Social integration is unavailable when the local producer module is installed');


$assert(substr_count($integrations, "'loader' =>") === 6
    && substr_count($integrations, "'permission' =>") === 6
    && substr_count($integrations, "'data_policy' =>") === 6
    && str_contains($integrations, "if (is_link(\$loaderPath) || !is_file(\$loaderPath)) return false;"),
    'every integration declares its loader, permission, screen and data-retention policy, and unavailable loaders fail closed');
$assert(str_contains($integrations, "'google_reports' => [")
    && str_contains($integrations, "'data_policy' => 'preserve_on_module_removal_until_explicit_purge'"),
    'module-owned Google credentials remain recoverable after folder removal until explicit data purge');
$assert(str_contains($integrations, 'function cms_integration_module_package_present(string $slug): bool')
    && str_contains($integrations, "manifest['slug'] ?? null"),
    'producer package presence is validated from its manifest independently of lifecycle status');
$assert(str_contains($settings, '$contentStudioInstalled = cms_integration_module_package_present(\'content_studio\');'),
    'Content Studio package presence is tracked separately from library readiness');
$assert(str_contains($settings, 'if ($activeSettingsTab === \'connections\' && !$contentStudioInstalled)'),
    'destination social credentials are loaded only when Content Studio is absent');
$assert(str_contains($settings, 'if ($contentStudioInstalled) throw new RuntimeException(\'اتصال حساب‌های اجتماعی فقط روی سایت آنلاینِ مقصد مدیریت می‌شود.\');'),
    'server-side connection updates are blocked on the local producer');
$assert(str_contains($settings, 'if (!$contentStudioAvailable || !function_exists(\'content_studio_social_destination_save\'))'),
    'destination actions require a ready Content Studio library');
$assert(str_contains($settings, 'disconnect_social_destination') && str_contains($contentStudio, 'function content_studio_social_destination_disconnect()'),
    'the local producer can explicitly remove only its destination credential');
$assert(strpos($settings, '<h2>اتصال GitHub</h2>') !== false && strpos($settings, '<section class="panel connection-panel google-connection-panel">') !== false && strpos($settings, '<h2>اتصال GitHub</h2>') < strpos($settings, '<section class="panel connection-panel google-connection-panel">'),
    'the core GitHub connection remains visible independently of Google Reports');
$assert(str_contains($settings, 'disconnect_openai') && str_contains($openai, 'function cms_openai_disconnect()'),
    'OpenAI credentials have an explicit core disconnect operation');
$assert(str_contains($settings, 'disconnect_cloudflare') && str_contains($cloudflare, 'function cms_cloudflare_settings_disconnect()'),
    'Cloudflare credentials have an explicit core disconnect operation');
$assert(str_contains($settings, 'disconnect_platform') && str_contains($social, 'function cms_social_connection_disconnect('),
    'each hosted social account can be disconnected independently');
$assert(str_contains($social, "function cms_social_secret_key(): string {\n    cms_social_storage_bootstrap();"),
    'legacy Social files are migrated before the core encryption key can be generated');
$assert(str_contains($social, 'function cms_social_migrate_legacy_data()') && str_contains($social, "['social-secret.key', 'social-connections.json', 'social-schedule.json']") && str_contains($social, 'file_exists($target)'),
    'legacy social credentials and schedule are copied into core storage without deleting rollback data');
$assert(str_contains($moduleManager, "if (\$slug === 'content_studio')") && str_contains($moduleManager, 'cms_social_storage_bootstrap();') && str_contains($moduleManager, 'cms_social_queue_migrate_legacy();'),
    'purging Content Studio first migrates Social credentials and queued posts into core storage');
$assert(str_contains($settings, "\$extra['cloudflare_status']"),
    'Cloudflare status is included in the shared AJAX response contract');
$assert(str_contains($settingsJs, 'result.cloudflare_status') && str_contains($settingsJs, '[data-cloudflare-status]'),
    'AJAX Cloudflare checks update the connection badge without a page reload');
$assert(str_contains($cloudflare, 'if (!$data[\'connected\']) return $refresh();'),
    'failed cached Cloudflare checks automatically retry');
$assert(str_contains($cloudflare, '$refresh = static function () use ($config)'),
    'invalid or stale Cloudflare cache entries are refreshed and persisted');
$assert(str_contains($settings, 'Cache-Control: no-store, private, max-age=0, must-revalidate'),
    'the connections page does not restore stale browser-cached status');
$assert(str_contains($socialApi, 'cms_integration_module_package_present(\'content_studio\')')
    && str_contains($socialApi, 'درگاه دریافت صف فقط روی سایت آنلاین مقصد فعال است'),
    'the queue ingestion API is disabled on local Content Studio installations');
$assert(str_contains($socialWorker, 'cms_integration_module_package_present(\'content_studio\')')
    && str_contains($socialWorker, 'Social publishing worker is disabled on local Content Studio installations'),
    'the Social worker is disabled at runtime on local producer installations');


$assert(str_contains($contentStudioAdmin, 'tab=publishing')
    && !str_contains($contentStudioAdmin, 'retry_social_queue')
    && !str_contains($contentStudioAdmin, 'data-cs-tab-panel="social"')
    && str_contains($contentStudioAdmin, 'social_destination_queue'),
    'local Content Studio shows destination delivery state but has no Social queue or retry controls');
$assert(str_contains($contentStudio, 'content_studio_social_destination_deliver(')
    && !str_contains($contentStudio, 'cms_social_queue_')
    && !str_contains($contentStudio, 'app/social_queue.php')
    && !str_contains($contentStudioWorker, 'cms_social_queue_'),
    'Content Studio sends Social payloads to the destination API and has no dependency on the core Social queue');
$assert(str_contains($contentStudioWorker, 'content_studio_queue_items()')
    && !str_contains($contentStudioWorker, 'content_studio_social_schedule_read')
    && !str_contains($contentStudioWorker, 'publisher.php')
    && !is_file($root . '/modules/content_studio/publisher.php'),
    'Content Studio worker and package no longer contain or load a Social publisher');
$assert(str_contains($contentStudioSocial, 'function content_studio_social_enabled_channels(): array')
    && !str_contains($contentStudioSocial, 'connections_read')
    && !str_contains($contentStudioSocial, 'connections_save')
    && !str_contains($contentStudioSocial, 'schedule_save'),
    'Content Studio exposes only destination channel metadata, not Social credentials or schedule ownership');
$assert(str_contains($coreSocialWorker, 'cms_social_send_platform(')
    && str_contains($coreSocialWorker, 'kaveh-social:'),
    'core Social worker owns provider delivery and idempotency');
$assert(str_contains($socialAdmin, 'cms_integration_module_package_present(\'content_studio\')')
    && str_contains($socialAdmin, 'صف انتشار شبکه‌های اجتماعی فقط روی سایت آنلاین مقصد'),
    'the Social queue admin page is disabled on local producer installations');
$assert(str_contains($google, 'admin/modules.php?module=google_reports&oauth_callback=1')
    && str_contains($googleAlias, 'OAuth-only compatibility route'),
    'Google OAuth keeps its registered callback URL without restoring a module manager page');

fwrite(STDOUT, 'Connection ownership tests passed (' . $assertions . " assertions).\\n");
