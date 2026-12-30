<?php
declare(strict_types=1);

/**
 * Read-only audit of published content metadata against private JSON bytes.
 *
 * Run from the repository root with the site's PHP CLI. This script never
 * creates directories, opens/creates lock files, changes permissions, writes
 * files, updates SQL, or repairs hashes.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$repositoryRoot = dirname(__DIR__, 2);
define('CMS_SKIP_MODULE_BOOT', true);
require_once $repositoryRoot . '/akampack/app/auth.php';
require_once $repositoryRoot . '/akampack/app/content_json.php';

$report = [
    'mode' => 'read-only',
    'database' => null,
    'private_json_root' => null,
    'checked' => 0,
    'match' => 0,
    'mismatch' => 0,
    'missing_or_unreadable' => 0,
    'invalid_metadata' => 0,
    'items' => [],
];

try {
    if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
        throw new RuntimeException('CMS installation is not ready.');
    }
    if (!defined('CMS_PRIVATE_PATH') || !defined('CMS_JSON_PATH')) {
        throw new RuntimeException('Private JSON storage is not configured.');
    }

    $privateRoot = realpath(CMS_PRIVATE_PATH);
    $jsonRoot = realpath(CMS_JSON_PATH);
    if ($privateRoot === false || $jsonRoot === false
        || is_link(CMS_PRIVATE_PATH) || is_link(CMS_JSON_PATH)
        || dirname($jsonRoot) !== $privateRoot || !is_dir($jsonRoot)) {
        throw new RuntimeException('Private JSON root is missing or unsafe.');
    }
    $report['private_json_root'] = $jsonRoot;

    $pdo = cms_auth_db();
    $report['database'] = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $rows = $pdo->query(
        "SELECT public_id, content_type, slug, title, source_json_path, source_hash
         FROM content_items
         WHERE status = 'published'
         ORDER BY content_type, slug, public_id"
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $report['checked']++;
        $id = (string) ($row['public_id'] ?? '');
        $type = (string) ($row['content_type'] ?? '');
        $expectedPath = ($type === 'page' ? 'pages/' : ($type === 'article' ? 'articles/' : ''))
            . $id . '.json';
        $expectedHash = (string) ($row['source_hash'] ?? '');
        $item = [
            'public_id' => $id,
            'content_type' => $type,
            'slug' => (string) ($row['slug'] ?? ''),
            'title' => (string) ($row['title'] ?? ''),
            'database_path' => (string) ($row['source_json_path'] ?? ''),
            'expected_path' => $expectedPath,
            'database_sha256' => $expectedHash,
            'file_sha256' => null,
            'status' => null,
            'detail' => null,
        ];

        if (!cms_content_json_type_is_valid($type)
            || !cms_content_json_id_is_valid($id)
            || !hash_equals($expectedPath, $item['database_path'])
            || preg_match('/\\A[a-f0-9]{64}\\z/D', $expectedHash) !== 1) {
            $item['status'] = 'invalid_metadata';
            $item['detail'] = 'شناسه، نوع، مسیر یا هش ثبت‌شده در دیتابیس معتبر نیست.';
            $report['invalid_metadata']++;
            $report['items'][] = $item;
            continue;
        }

        $folder = $jsonRoot . DIRECTORY_SEPARATOR . ($type === 'page' ? 'pages' : 'articles');
        $filePath = $folder . DIRECTORY_SEPARATOR . $id . '.json';
        $folderInfo = @lstat($folder);
        if (!is_array($folderInfo) || (($folderInfo['mode'] & 0170000) !== 0040000)
            || is_link($folder) || realpath($folder) === false
            || dirname((string) realpath($folder)) !== $jsonRoot
            || is_link($filePath) || !is_file($filePath)) {
            $item['status'] = 'missing_or_unreadable';
            $item['detail'] = 'پوشه یا فایل JSON وجود ندارد یا مسیر آن امن نیست.';
            $report['missing_or_unreadable']++;
            $report['items'][] = $item;
            continue;
        }

        try {
            // This helper opens the existing file read-only and verifies its
            // handle/path identity before returning the SHA-256 of exact bytes.
            $file = cms_content_json_read_path($filePath);
            $item['file_sha256'] = $file['hash'];
            if (hash_equals($expectedHash, $file['hash'])) {
                $item['status'] = 'match';
                $report['match']++;
            } else {
                $item['status'] = 'mismatch';
                $item['detail'] = 'هش فایل فعلی با هش ثبت‌شده در دیتابیس یکسان نیست.';
                $report['mismatch']++;
            }
        } catch (Throwable $error) {
            $item['status'] = 'missing_or_unreadable';
            $item['detail'] = get_class($error) . ': ' . $error->getMessage();
            $report['missing_or_unreadable']++;
        }
        $report['items'][] = $item;
    }

    $report['result'] = ($report['mismatch'] + $report['missing_or_unreadable'] + $report['invalid_metadata']) === 0
        ? 'all_match'
        : 'attention_required';
} catch (Throwable $error) {
    $report['result'] = 'audit_failed';
    $report['error'] = get_class($error) . ': ' . $error->getMessage();
    fwrite(STDERR, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(1);
}

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit($report['result'] === 'all_match' ? 0 : 2);
