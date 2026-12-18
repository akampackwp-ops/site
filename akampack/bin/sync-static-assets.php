<?php
declare(strict_types=1);

/*
 * Synchronize the small, explicitly approved set of static theme documents
 * with the central CMS release version. Backup/delete folders are never read.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/assets.php';

$arguments = array_slice($argv, 1);
if (count($arguments) > 1 || ($arguments !== [] && $arguments[0] !== '--apply')) {
    fwrite(STDERR, "Usage: php bin/sync-static-assets.php [--apply]\n");
    exit(2);
}
$apply = $arguments === ['--apply'];

$cmsRoot = dirname(__DIR__);
$themeRoot = dirname($cmsRoot) . DIRECTORY_SEPARATOR . 'theme';
if (is_link($themeRoot) || !is_dir($themeRoot)) {
    fwrite(STDERR, "The active theme directory is missing or unsafe.\n");
    exit(1);
}
$themeReal = realpath($themeRoot);
if ($themeReal === false) {
    fwrite(STDERR, "The active theme directory cannot be resolved.\n");
    exit(1);
}

$files = ['home.html', 'product.html', 'elem.html'];
$changed = 0;
foreach ($files as $filename) {
    $path = $themeReal . DIRECTORY_SEPARATOR . $filename;
    if (is_link($path) || !is_file($path) || !is_readable($path)) {
        throw new RuntimeException('An approved active theme document is missing or unsafe: ' . $filename);
    }
    $resolved = realpath($path);
    if ($resolved === false || dirname($resolved) !== $themeReal) {
        throw new RuntimeException('An active theme document resolved outside the theme directory.');
    }
    $current = file_get_contents($resolved);
    if (!is_string($current) || strlen($current) > 5_242_880) {
        throw new RuntimeException('An active theme document is unreadable or too large.');
    }

    $updated = cms_asset_version_html($current);
    if (hash_equals(hash('sha256', $current), hash('sha256', $updated))) {
        fwrite(STDOUT, $filename . ": already at " . CMS_VERSION . "\n");
        continue;
    }
    if (!$apply) {
        fwrite(STDOUT, $filename . ": would update to " . CMS_VERSION . "\n");
        continue;
    }

    $temporary = $resolved . '.' . bin2hex(random_bytes(12)) . '.tmp';
    $handle = @fopen($temporary, 'x+b');
    if ($handle === false) {
        throw new RuntimeException('A temporary theme document could not be created.');
    }
    try {
        $offset = 0;
        $length = strlen($updated);
        while ($offset < $length) {
            $written = fwrite($handle, substr($updated, $offset));
            if (!is_int($written) || $written < 1) {
                throw new RuntimeException('A temporary theme document could not be written completely.');
            }
            $offset += $written;
        }
        if (!fflush($handle) || (function_exists('fsync') && !fsync($handle))) {
            throw new RuntimeException('A temporary theme document could not be flushed.');
        }
    } catch (Throwable $exception) {
        fclose($handle);
        @unlink($temporary);
        throw $exception;
    }
    fclose($handle);

    $originalMode = fileperms($resolved);
    if (is_int($originalMode)) {
        @chmod($temporary, $originalMode & 0777);
    }
    if (!@rename($temporary, $resolved)) {
        @unlink($temporary);
        throw new RuntimeException('The updated theme document could not be published safely.');
    }
    $verified = file_get_contents($resolved);
    if (!is_string($verified) || !hash_equals(hash('sha256', $updated), hash('sha256', $verified))) {
        throw new RuntimeException('The published theme document failed its content verification.');
    }
    $changed++;
    fwrite(STDOUT, $filename . ": updated to " . CMS_VERSION . "\n");
}

fwrite(STDOUT, $apply ? "Static theme assets synchronized. Updated documents: " . $changed . "\n" : "Dry run only. Use --apply to write changes.\n");
