<?php
declare(strict_types=1);

/**
 * Integration ownership is independent from the screen that renders its form.
 * Core-owned integrations survive producer-module removal; module-owned
 * integrations are loaded only while their owning package is active.
 */
function cms_integrations_registry(): array
{
    return [
        'openai' => [
            'label' => 'OpenAI',
            'owner' => 'core',
            'scope' => 'shared',
            'storage' => 'integrations/openai.json',
            'screen' => 'connections',
        ],
        'github' => [
            'label' => 'GitHub',
            'owner' => 'core',
            'scope' => 'shared',
            'storage' => 'integrations/github.json',
            'screen' => 'connections',
        ],
        'cloudflare' => [
            'label' => 'Cloudflare',
            'owner' => 'core',
            'scope' => 'shared',
            'storage' => 'integrations/cloudflare.json',
            'screen' => 'connections',
        ],
        'social' => [
            'label' => 'شبکه‌های اجتماعی',
            'owner' => 'core',
            'scope' => 'hosted',
            'storage' => 'social/',
            'screen' => 'connections',
        ],
        'content_studio' => [
            'label' => 'اتصال مرکز عملیات به سایت مقصد',
            'owner' => 'module:content_studio',
            'scope' => 'local',
            'storage' => 'modules/content_studio/social-destination.json',
            'screen' => 'connections',
        ],
        'google_reports' => [
            'label' => 'Google Analytics و Search Console',
            'owner' => 'module:google_reports',
            'scope' => 'local',
            'storage' => 'modules/google_reports/',
            'screen' => 'connections',
        ],
    ];
}

/** Return true only when the owner and declared deployment scope are available. */
function cms_integration_is_available(string $integration): bool
{
    $registry = cms_integrations_registry();
    $entry = $registry[$integration] ?? null;
    if (!is_array($entry)) return false;
    $owner = (string)($entry['owner'] ?? '');
    if ($owner === 'core') {
        if (($entry['scope'] ?? '') === 'hosted') return !cms_integration_is_available('content_studio');
        return true;
    }
    if (!str_starts_with($owner, 'module:')) return false;
    $slug = substr($owner, 7);
    if (!function_exists('cms_module_state_read') || !function_exists('cms_module_slug_valid')
        || !cms_module_slug_valid($slug)) return false;
    try {
        $state = cms_module_state_read();
        $root = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . $slug;
        return ($state[$slug]['status'] ?? '') === 'active'
            && !is_link($root) && is_dir($root)
            && !is_link($root . DIRECTORY_SEPARATOR . 'module.json')
            && is_file($root . DIRECTORY_SEPARATOR . 'module.json');
    } catch (Throwable $exception) {
        error_log('Integration owner availability check failed (' . $integration . '): ' . get_class($exception));
        return false;
    }
}
