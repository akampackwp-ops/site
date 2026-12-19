<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$manifestPath = $root . '/module.json';
$manifest = json_decode((string)file_get_contents($manifestPath), true, 32, JSON_THROW_ON_ERROR);
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$assert(is_array($manifest) && !array_is_list($manifest), 'chatbot manifest is a JSON object');
$assert(($manifest['slug'] ?? null) === 'chatbot', 'chatbot slug matches its directory');
$assert(($manifest['api'] ?? null) === 1 && ($manifest['entry'] ?? null) === 'module.php', 'chatbot uses the supported module contract');
$assert(($manifest['admin_permission'] ?? null) === 'settings.manage', 'chatbot admin access is permission-gated');
$assert(($manifest['public_entry'] ?? null) === 'frontend.php', 'chatbot declares its isolated public entrypoint');
foreach (['mod_chatbot_chats', 'mod_chatbot_cache', 'mod_chatbot_access_codes', 'mod_chatbot_rate_limits'] as $table) {
    $assert(in_array($table, $manifest['tables'] ?? [], true), "manifest registers {$table}");
}
foreach (['admin.php', 'lib.php', 'module.php', 'frontend.php', 'public.php', 'script.js', 'style.css', 'comment.svg', '.htaccess', 'README.md'] as $file) {
    $path = $root . '/' . $file;
    $assert(is_file($path) && !is_link($path), "{$file} exists inside the chatbot module");
}
$lib = (string)file_get_contents($root . '/lib.php');
$admin = (string)file_get_contents($root . '/admin.php');
$public = (string)file_get_contents($root . '/public.php');
$module = (string)file_get_contents($root . '/module.php');
$frontend = (string)file_get_contents($root . '/frontend.php');
$htaccess = (string)file_get_contents($root . '/.htaccess');

$assert(str_contains($lib, 'cms_openai_http(') && str_contains($lib, 'cms_openai_config_read()'), 'chatbot uses the shared CMS OpenAI gateway and configuration');
$assert(!str_contains($lib, "empty(\$openai['enabled'])"), 'chatbot does not depend on the separate GitHub automatic-execution toggle');
$assert(str_contains($lib, "'module' => 'chatbot'"), 'chatbot API usage is attributed to its module');
$assert(!str_contains($lib, 'api.openai.com') && !str_contains($lib, 'ai_openai_key'), 'chatbot has no direct OpenAI endpoint or private API key');
$assert(!preg_match('/\\bABSPATH\\b|\\badd_action\\s*\\(|\\bwp_remote_post\\s*\\(|\\$wpdb/', $lib . $admin . $public . $module . $frontend), 'module runtime contains no WordPress integration');
$assert(str_contains($lib, "hash_hmac('sha256'") && str_contains($lib, 'code_hash'), 'access codes are stored as hashes');
$assert(str_contains($lib, "name === 'RESTRICTED'") && str_contains($lib, 'allowedPath'), 'restricted knowledge files require per-user access metadata');
$assert(str_contains($lib, '[ACCESS:') && str_contains($lib, 'preg_replace($pattern'), 'legacy inline knowledge access markers are filtered by user level');
$assert(str_contains($public, "cms_module_state_read()") && str_contains($public, 'mod_chatbot_rate_limits'), 'public endpoint checks module state and rate-limits requests');
$assert(str_contains($public, 'CMS_SKIP_MODULE_BOOT') && str_contains($public, 'app/module_manager.php'), 'chat endpoint avoids booting unrelated module runtime code');
$assert(str_contains($frontend, 'ob_start') && str_contains($frontend, 'kaveh-chat-root'), 'declared public entrypoint injects the widget without editing the theme');
$assert(str_contains($htaccess, 'public\\.php') && str_contains($htaccess, 'Require all denied'), 'direct module files are blocked by Apache except the public gateway');
$assert(!str_contains($lib, 'CompanyAI_AccessControl') && !str_contains($lib, 'علی رضایی'), 'legacy hardcoded identities are not migrated');

echo "Chatbot module checks passed: {$assertions} assertions.\n";
