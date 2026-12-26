<?php
declare(strict_types=1);

require_once __DIR__ . '/rate_limit.php';

/**
 * Keep internal audit diagnostics best-effort. A custom PHP error handler or
 * a broken error-log destination must not make audit failures escape.
 */
function cms_security_audit_log_internal_diagnostic(string $message): void
{
    try {
        @error_log($message);
    } catch (Throwable) {
        // Audit logging must remain fail-soft, including its diagnostics.
    }
}

/**
 * Best-effort rollback for a failed JSONL append. Each recovery operation is
 * attempted independently so one failure does not suppress later checks.
 *
 * @param resource $handle Locked audit-log file handle.
 */
function cms_security_audit_rollback_append($handle, int $originalSize, string $path): bool
{
    $truncated = false;
    try {
        $truncated = ftruncate($handle, $originalSize);
    } catch (Throwable) {
        $truncated = false;
    }

    $flushed = false;
    try {
        $flushed = fflush($handle);
    } catch (Throwable) {
        $flushed = false;
    }

    $synced = false;
    try {
        $synced = fsync($handle);
    } catch (Throwable) {
        $synced = false;
    }

    $metadataMatches = false;
    try {
        clearstatcache(true, $path);
        $handleInfo = fstat($handle);
        $pathInfo = @lstat($path);
        $resolvedInfo = @stat($path);
        $metadataMatches = is_array($handleInfo)
            && is_array($pathInfo)
            && is_array($resolvedInfo)
            && (($handleInfo['mode'] & 0170000) === 0100000)
            && (($pathInfo['mode'] & 0170000) === 0100000)
            && (($resolvedInfo['mode'] & 0170000) === 0100000)
            && $handleInfo['dev'] === $pathInfo['dev']
            && $handleInfo['ino'] === $pathInfo['ino']
            && $handleInfo['dev'] === $resolvedInfo['dev']
            && $handleInfo['ino'] === $resolvedInfo['ino']
            && isset($handleInfo['size'], $pathInfo['size'], $resolvedInfo['size'])
            && is_int($handleInfo['size'])
            && $handleInfo['size'] === $originalSize
            && $pathInfo['size'] === $originalSize
            && $resolvedInfo['size'] === $originalSize;
        if ($metadataMatches && PHP_OS_FAMILY !== 'Windows') {
            $metadataMatches = (($handleInfo['mode'] & 0077) === 0)
                && (($pathInfo['mode'] & 0077) === 0)
                && (($resolvedInfo['mode'] & 0077) === 0);
        }
    } catch (Throwable) {
        $metadataMatches = false;
    }

    return $truncated && $flushed && $synced && $metadataMatches;
}

/**
 * Attempt to unlock and close an audit handle independently. Audit cleanup
 * remains fail-soft and must not replace the result of the logging attempt.
 *
 * @param resource $handle Locked audit-log file handle.
 */
function cms_security_audit_close_handle($handle): bool
{
    $unlocked = false;
    try {
        $unlocked = flock($handle, LOCK_UN);
    } catch (Throwable) {
        $unlocked = false;
    }

    $closed = false;
    try {
        $closed = fclose($handle);
    } catch (Throwable) {
        $closed = false;
    }

    return $unlocked && $closed;
}

/**
 * Append a privacy-preserving security event to private monthly JSONL logs.
 * Audit failures must never expose details to visitors or break authentication.
 */
function cms_security_audit_log(string $event, ?string $username = null, ?string $ip = null, ?string $subjectUsername = null): bool
{
    $allowedEvents = [
        'login_success',
        'login_session_regeneration_failed',
        'login_failure',
        'login_rate_limited',
        'login_csrf_rejected',
        'login_invalid_input',
        'login_rehash_conflict',
        'login_rehash_failed',
        'logout_success',
        'logout_csrf_rejected',
        'user_created',
        'user_status_changed',
        'user_management_csrf_rejected',
        'password_change_csrf_rejected',
        'password_change_failed',
        'password_change_conflict',
        'password_change_success',
        'profile_updated',
        'profile_and_password_updated',
        'role_created',
        'role_permissions_updated',
        'role_management_csrf_rejected',
        'user_role_changed',
        'content_management_csrf_rejected',
        'content_draft_created',
        'content_draft_updated',
        'content_published_updated',
        'content_status_changed_to_draft',
        'content_deleted',
        'content_bulk_action',
        'content_archived',
        'content_restored',
        'content_published',
        'content_unpublished',
        'media_upload_success',
        'media_directory_import',
        'media_alt_updated',
        'media_deleted',
        'media_management_csrf_rejected',
        'menu_management_csrf_rejected',
        'menu_created',
        'menu_status_changed',
        'menu_item_created',
        'menu_item_updated',
        'menu_item_deleted',
        'menu_deleted',
        'menu_html_updated',
        'menu_html_and_appearance_updated',
        'settings_management_csrf_rejected',
        'github_connection_csrf_rejected',
        'github_connection_updated',
        'github_connection_tested',
        'github_connection_removed',
        'module_management_csrf_rejected',
        'module_installed',
        'module_activated',
        'module_deactivated',
        'module_emergency_deactivated',
        'module_lifecycle_failed',
        'seo_settings_csrf_rejected',
        'seo_settings_updated',
        'site_settings_updated',
        'full_site_backup_created',
        'backup_download_requested',
        'database_tables_optimized',
        'content_revision_history_purged',
        'multilingual_target_languages_updated',
        'multilingual_translation_robots_updated',
        'system_update_release_created',
        'system_update_package_imported',
    ];
    if (!in_array($event, $allowedEvents, true)) {
        return false;
    }

    // Bound caller-controlled values before normalization and HMAC work.
    if (($username !== null && strlen($username) > 256)
        || ($ip !== null && strlen($ip) > 45)
        || ($subjectUsername !== null && strlen($subjectUsername) > 256)) {
        return false;
    }

    try {
        $securityDirectory = CMS_PRIVATE_PATH . DIRECTORY_SEPARATOR . 'security';
        if (!is_dir($securityDirectory) && !mkdir($securityDirectory, 0700, true) && !is_dir($securityDirectory)) {
            throw new RuntimeException('Audit parent directory unavailable.');
        }
        if (is_link($securityDirectory) || !is_dir($securityDirectory) || !is_writable($securityDirectory)) {
            throw new RuntimeException('Audit parent directory is not safe.');
        }
        $resolvedSecurityDirectory = realpath($securityDirectory);
        if ($resolvedSecurityDirectory === false) {
            throw new RuntimeException('Audit parent directory path cannot be resolved.');
        }
        @chmod($securityDirectory, 0700);
        clearstatcache(true, $securityDirectory);
        $securityDirectoryEntry = @lstat($securityDirectory);
        $securityDirectoryResolvedAfterModeChange = realpath($securityDirectory);
        if (!is_array($securityDirectoryEntry)
            || (($securityDirectoryEntry['mode'] & 0170000) !== 0040000)
            || $securityDirectoryResolvedAfterModeChange === false
            || $securityDirectoryResolvedAfterModeChange !== $resolvedSecurityDirectory) {
            throw new RuntimeException('Audit parent directory changed during permission validation.');
        }
        $securityDirectoryInfo = @stat($securityDirectory);
        if (PHP_OS_FAMILY !== 'Windows'
            && (!is_array($securityDirectoryInfo) || (($securityDirectoryInfo['mode'] & 0077) !== 0))) {
            throw new RuntimeException('Audit parent directory permissions are too broad.');
        }

        $directory = $securityDirectory . DIRECTORY_SEPARATOR . 'audit';
        if (!is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory)) {
            throw new RuntimeException('Audit directory unavailable.');
        }
        if (is_link($directory) || !is_dir($directory) || !is_writable($directory)) {
            throw new RuntimeException('Audit directory is not safe.');
        }
        $resolvedSecurityDirectory = realpath($securityDirectory);
        $resolvedAuditDirectory = realpath($directory);
        if ($resolvedSecurityDirectory === false || $resolvedAuditDirectory === false) {
            throw new RuntimeException('Audit directory path cannot be resolved.');
        }
        $normalizedSecurityDirectory = rtrim(str_replace('\\', '/', $resolvedSecurityDirectory), '/');
        $normalizedAuditDirectory = str_replace('\\', '/', $resolvedAuditDirectory);
        $expectedAuditDirectory = $normalizedSecurityDirectory . '/audit';
        if (PHP_OS_FAMILY === 'Windows') {
            $normalizedAuditDirectory = strtolower($normalizedAuditDirectory);
            $expectedAuditDirectory = strtolower($expectedAuditDirectory);
        }
        if ($normalizedAuditDirectory !== $expectedAuditDirectory) {
            throw new RuntimeException('Audit directory resolves outside its expected parent.');
        }
        @chmod($directory, 0700);
        clearstatcache(true, $directory);
        $auditDirectoryEntry = @lstat($directory);
        $auditDirectoryResolvedAfterModeChange = realpath($directory);
        if (!is_array($auditDirectoryEntry)
            || (($auditDirectoryEntry['mode'] & 0170000) !== 0040000)
            || $auditDirectoryResolvedAfterModeChange === false
            || $auditDirectoryResolvedAfterModeChange !== $resolvedAuditDirectory) {
            throw new RuntimeException('Audit directory changed during permission validation.');
        }
        $directoryInfo = @stat($directory);
        if (PHP_OS_FAMILY !== 'Windows' && (!is_array($directoryInfo) || (($directoryInfo['mode'] & 0077) !== 0))) {
            throw new RuntimeException('Audit directory permissions are too broad.');
        }

        $now = time();
        $path = $directory . DIRECTORY_SEPARATOR . gmdate('Y-m', $now) . '.jsonl';
        if (is_link($path)) {
            throw new RuntimeException('Audit log cannot be a symbolic link.');
        }

        $record = [
            'time' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'event' => $event,
            'user_ref' => $username !== null && $username !== ''
                ? cms_rate_limit_key('audit-user', strtolower(trim($username)))
                : null,
            'subject_ref' => $subjectUsername !== null && $subjectUsername !== ''
                ? cms_rate_limit_key('audit-subject', strtolower(trim($subjectUsername)))
                : null,
            'ip_ref' => $ip !== null && filter_var($ip, FILTER_VALIDATE_IP)
                ? cms_rate_limit_key('audit-ip', $ip)
                : null,
        ];
        $line = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";

        $handle = @fopen($path, 'ab');
        if ($handle === false) {
            throw new RuntimeException('Audit log cannot be opened.');
        }

        try {
            $opened = fstat($handle);
            $current = @lstat($path);
            if (!is_array($opened) || !is_array($current)
                || (($opened['mode'] & 0170000) !== 0100000)
                || (($current['mode'] & 0170000) !== 0100000)
                || $opened['dev'] !== $current['dev']
                || $opened['ino'] !== $current['ino']) {
                throw new RuntimeException('Audit log path changed.');
            }
            @chmod($path, 0600);
            clearstatcache(true, $path);
            $postChmodHandleInfo = fstat($handle);
            $postChmodPathInfo = @lstat($path);
            if (!is_array($postChmodHandleInfo) || !is_array($postChmodPathInfo)
                || (($postChmodHandleInfo['mode'] & 0170000) !== 0100000)
                || (($postChmodPathInfo['mode'] & 0170000) !== 0100000)
                || $postChmodHandleInfo['dev'] !== $postChmodPathInfo['dev']
                || $postChmodHandleInfo['ino'] !== $postChmodPathInfo['ino']) {
                throw new RuntimeException('Audit log identity changed during permission validation.');
            }
            $permissionInfo = @stat($path);
            if (PHP_OS_FAMILY !== 'Windows'
                && (!is_array($permissionInfo) || (($permissionInfo['mode'] & 0077) !== 0))) {
                throw new RuntimeException('Audit log permissions are too broad.');
            }
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Audit log lock failed.');
            }

            // Re-check the pathname after acquiring the handle lock. This
            // detects replacement between the initial open and the write.
            clearstatcache(true, $path);
            $lockedHandleInfo = fstat($handle);
            $lockedPathInfo = @lstat($path);
            if (!is_array($lockedHandleInfo) || !is_array($lockedPathInfo)
                || (($lockedHandleInfo['mode'] & 0170000) !== 0100000)
                || (($lockedPathInfo['mode'] & 0170000) !== 0100000)
                || $lockedHandleInfo['dev'] !== $lockedPathInfo['dev']
                || $lockedHandleInfo['ino'] !== $lockedPathInfo['ino']) {
                throw new RuntimeException('Audit log path changed after locking.');
            }
            if (PHP_OS_FAMILY !== 'Windows' && (($lockedHandleInfo['mode'] & 0077) !== 0)) {
                throw new RuntimeException('Opened audit log permissions are too broad.');
            }

            // Append mode writes at EOF regardless of the current pointer.
            // Verify that the handle is still positioned at the locked file's
            // actual end before measuring size and attempting the append.
            if (fseek($handle, 0, SEEK_END) !== 0) {
                throw new RuntimeException('Audit log end position could not be verified.');
            }
            $endPosition = ftell($handle);
            $info = fstat($handle);
            if (!is_int($endPosition) || !is_array($info)
                || !isset($info['size']) || !is_int($info['size'])
                || $endPosition !== $info['size']) {
                throw new RuntimeException('Audit log end position does not match file size.');
            }
            if (!is_array($info) || !isset($info['size']) || !is_int($info['size'])) {
                throw new RuntimeException('Audit log size could not be verified.');
            }
            $originalSize = $info['size'];
            if ($originalSize + strlen($line) > 8388608) {
                cms_security_audit_log_internal_diagnostic('CMS security audit monthly file reached its size limit.');
                return false;
            }

            // Keep each JSONL event all-or-nothing. If a short write or flush
            // failure occurs, roll the file back to its pre-append length.
            try {
                $written = 0;
                $length = strlen($line);
                while ($written < $length) {
                    $count = fwrite($handle, substr($line, $written));
                    if ($count === false || $count === 0) {
                        throw new RuntimeException('Audit log write failed.');
                    }
                    $written += $count;
                }
                if (!fflush($handle)) {
                    throw new RuntimeException('Audit log flush failed.');
                }
                if (!fsync($handle)) {
                    throw new RuntimeException('Audit log sync failed.');
                }
                clearstatcache(true, $path);
                $afterWriteInfo = fstat($handle);
                $afterWritePathInfo = @lstat($path);
                $afterWriteResolvedInfo = @stat($path);
                $expectedFinalSize = $originalSize + $length;
                $afterWriteMetadataMatches = is_array($afterWriteInfo)
                    && is_array($afterWritePathInfo)
                    && is_array($afterWriteResolvedInfo)
                    && (($afterWriteInfo['mode'] & 0170000) === 0100000)
                    && (($afterWritePathInfo['mode'] & 0170000) === 0100000)
                    && (($afterWriteResolvedInfo['mode'] & 0170000) === 0100000)
                    && $afterWriteInfo['dev'] === $afterWritePathInfo['dev']
                    && $afterWriteInfo['ino'] === $afterWritePathInfo['ino']
                    && $afterWriteInfo['dev'] === $afterWriteResolvedInfo['dev']
                    && $afterWriteInfo['ino'] === $afterWriteResolvedInfo['ino']
                    && isset($afterWriteInfo['size'], $afterWritePathInfo['size'], $afterWriteResolvedInfo['size'])
                    && is_int($afterWriteInfo['size'])
                    && $afterWriteInfo['size'] === $expectedFinalSize
                    && $afterWritePathInfo['size'] === $expectedFinalSize
                    && $afterWriteResolvedInfo['size'] === $expectedFinalSize;
                if ($afterWriteMetadataMatches && PHP_OS_FAMILY !== 'Windows') {
                    $afterWriteMetadataMatches = (($afterWriteInfo['mode'] & 0077) === 0)
                        && (($afterWritePathInfo['mode'] & 0077) === 0)
                        && (($afterWriteResolvedInfo['mode'] & 0077) === 0);
                }
                if (!$afterWriteMetadataMatches) {
                    throw new RuntimeException('Audit log final path identity, permissions or size verification failed.');
                }
            } catch (Throwable $writeFailure) {
                if (!cms_security_audit_rollback_append($handle, $originalSize, $path)) {
                    cms_security_audit_log_internal_diagnostic('CMS security audit partial-write rollback failed.');
                }
                throw $writeFailure;
            }
            return true;
        } finally {
            if (is_resource($handle) && !cms_security_audit_close_handle($handle)) {
                cms_security_audit_log_internal_diagnostic('CMS security audit handle release failed.');
            }
        }
    } catch (Throwable) {
        cms_security_audit_log_internal_diagnostic('CMS security audit write failed.');
        return false;
    }
}
