<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/auth.php';
require_once dirname(__DIR__, 2) . '/app/security.php';

if (!$pdo instanceof PDO) { http_response_code(503); exit; }
auth_ensure_schema($pdo);
$user = auth_current_user($pdo);
if (!$user || ($user['role'] ?? '') !== 'admin') { http_response_code(403); exit; }

$pdo->exec("CREATE TABLE IF NOT EXISTS prepared_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(180) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    image_filename VARCHAR(255) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_prepared_messages_active (is_active, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) { http_response_code(400); exit; }
$stmt = $pdo->prepare('SELECT image_filename FROM prepared_messages WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $id]);
$filename = (string)$stmt->fetchColumn();
if ($filename === '' || basename($filename) !== $filename) { http_response_code(404); exit; }

$directory = dirname(__DIR__, 2) . '/storage/private/prepared-messages';
$storageRoot = dirname(__DIR__, 2) . '/storage';
$privateRoot = $storageRoot . '/private';
$root = realpath($directory);
$filePath = $directory . '/' . $filename;
$file = realpath($filePath);
if (is_link($storageRoot) || is_link($privateRoot) || is_link($directory) || is_link($filePath)
    || !$root || !$file || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) { http_response_code(404); exit; }
$handle = @fopen($file, 'rb');
if (!$handle) { http_response_code(404); exit; }
try {
    $pathStat = @lstat($filePath);
    $handleStat = @fstat($handle);
    if (is_link($filePath) || !is_array($pathStat) || !is_array($handleStat)
        || (($pathStat['mode'] & 0170000) !== 0100000)
        || (int)$pathStat['dev'] !== (int)$handleStat['dev']
        || (int)$pathStat['ino'] !== (int)$handleStat['ino']
        || (int)$handleStat['size'] < 1 || (int)$handleStat['size'] > 10 * 1024 * 1024) {
        http_response_code(404);
        exit;
    }
    $imageBytes = stream_get_contents($handle, 10 * 1024 * 1024 + 1);
    $afterStat = @fstat($handle);
    $pathAfterStat = @lstat($filePath);
    if (!is_string($imageBytes) || strlen($imageBytes) !== (int)$handleStat['size']
        || strlen($imageBytes) > 10 * 1024 * 1024
        || !is_array($afterStat) || (int)$afterStat['size'] !== (int)$handleStat['size']
        || is_link($filePath) || !is_array($pathAfterStat)
        || (int)$pathAfterStat['dev'] !== (int)$handleStat['dev']
        || (int)$pathAfterStat['ino'] !== (int)$handleStat['ino']) {
        http_response_code(404);
        exit;
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($imageBytes);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(415);
        exit;
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($imageBytes));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Content-Disposition: inline; filename="prepared-message-image"');
    echo $imageBytes;
} finally {
    fclose($handle);
}
