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
            'loader' => 'app/openai.php',
            'permission' => 'settings.manage',
            'data_policy' => 'preserve_until_explicit_disconnect',
            'label' => 'OpenAI',
            'owner' => 'core',
            'scope' => 'shared',
            'storage' => 'integrations/openai.json',
            'screen' => 'connections',
        ],
        'github' => [
            'loader' => 'app/github.php',
            'permission' => 'settings.manage',
            'data_policy' => 'preserve_until_explicit_disconnect',
            'label' => 'GitHub',
            'owner' => 'core',
            'scope' => 'shared',
            'storage' => 'integrations/github.json',
            'screen' => 'connections',
        ],
        'cloudflare' => [
            'loader' => 'cloudflare/settings.php',
            'permission' => 'settings.manage',
            'data_policy' => 'preserve_until_explicit_disconnect',
            'label' => 'Cloudflare',
            'owner' => 'core',
            'scope' => 'shared',
            'storage' => 'integrations/cloudflare.json',
            'screen' => 'connections',
        ],
        'social' => [
            'loader' => 'app/social.php',
            'permission' => 'settings.manage',
            'data_policy' => 'preserve_until_explicit_disconnect',
            'label' => 'شبکه‌های اجتماعی',
            'owner' => 'core',
            'scope' => 'hosted',
            'storage' => 'social/',
            'screen' => 'connections',
        ],
        'content_studio' => [
            'loader' => 'modules/content_studio/lib.php',
            'permission' => 'settings.manage',
            'data_policy' => 'remove_local_destination_only_on_explicit_disconnect_or_purge',
            'label' => 'اتصال مرکز عملیات به سایت مقصد',
            'owner' => 'module:content_studio',
            'scope' => 'local',
            'storage' => 'modules/content_studio/social-destination.json',
            'screen' => 'connections',
        ],
        'google_reports' => [
            'loader' => 'modules/google_reports/lib.php',
            'permission' => 'settings.manage',
            'data_policy' => 'preserve_on_module_removal_until_explicit_purge',
            'label' => 'Google Analytics و Search Console',
            'owner' => 'module:google_reports',
            'scope' => 'local',
            'storage' => 'modules/google_reports/',
            'screen' => 'connections',
        ],
    ];
}

/** Detect a valid local producer package independently of lifecycle state.
 * Hosted destination features must fail closed even if module synchronization
 * is temporarily unavailable or the package has not yet been activated.
 */
function cms_integration_module_package_present(string $slug): bool
{
    if (!function_exists('cms_module_slug_valid') || !cms_module_slug_valid($slug)) return false;
    $root = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . $slug;
    $manifestPath = $root . DIRECTORY_SEPARATOR . 'module.json';
    if (is_link($root) || !is_dir($root) || is_link($manifestPath) || !is_file($manifestPath)) return false;
    $size = @filesize($manifestPath);
    if (!is_int($size) || $size < 2 || $size > 65536) return false;
    $raw = @file_get_contents($manifestPath);
    if (!is_string($raw) || strlen($raw) !== $size) return false;
    try { $manifest = json_decode($raw, true, 16, JSON_THROW_ON_ERROR); }
    catch (Throwable $exception) { return false; }
    return is_array($manifest) && !array_is_list($manifest)
        && ($manifest['slug'] ?? null) === $slug;
}

/** Return true only when the owner and declared deployment scope are available. */
function cms_integration_is_available(string $integration): bool
{
    $registry = cms_integrations_registry();
    $entry = $registry[$integration] ?? null;
    if (!is_array($entry)) return false;
    $loader = (string)($entry['loader'] ?? '');
    $permission = (string)($entry['permission'] ?? '');
    $dataPolicy = (string)($entry['data_policy'] ?? '');
    $screen = (string)($entry['screen'] ?? '');
    if ($loader === '' || str_starts_with($loader, '/') || str_contains($loader, '..')
        || preg_match('/\\A[a-z][a-z0-9_.-]{1,99}\\.[a-z0-9.]+\\z/D', $permission) !== 1
        || $dataPolicy === '' || $screen !== 'connections') return false;
    $loaderPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $loader);
    if (is_link($loaderPath) || !is_file($loaderPath)) return false;
    $owner = (string)($entry['owner'] ?? '');
    if ($owner === 'core') {
        if (($entry['scope'] ?? '') === 'hosted') return !cms_integration_module_package_present('content_studio');
        return true;
    }
    if (!str_starts_with($owner, 'module:')) return false;
    $slug = substr($owner, 7);
    if (!function_exists('cms_module_state_read') || !function_exists('cms_module_slug_valid')
        || !cms_module_slug_valid($slug)) return false;
    try {
        $state = cms_module_state_read();
        return ($state[$slug]['status'] ?? '') === 'active'
            && cms_integration_module_package_present($slug);
    } catch (Throwable $exception) {
        error_log('Integration owner availability check failed (' . $integration . '): ' . get_class($exception));
        return false;
    }
}
