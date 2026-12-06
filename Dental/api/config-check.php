<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$configFile = dirname(__DIR__, 3) . '/dental-private/bale.php';
$exists = is_file($configFile);
$config = $exists ? require $configFile : [];

$tokenReady = is_array($config)
    && !empty($config['bale_bot_token'])
    && is_string($config['bale_bot_token']);

$chatIds = [];
if (is_array($config)) {
    if (isset($config['bale_chat_ids']) && is_array($config['bale_chat_ids'])) {
        $chatIds = $config['bale_chat_ids'];
    } elseif (!empty($config['bale_chat_id'])) {
        $chatIds = [$config['bale_chat_id']];
    }
}
$chatIds = array_values(array_filter(array_map(
    static fn($id) => trim((string) $id),
    $chatIds
), static fn($id) => $id !== ''));

echo json_encode([
    'config_file_found' => $exists,
    'token_configured' => $tokenReady,
    'recipient_count' => count($chatIds),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
