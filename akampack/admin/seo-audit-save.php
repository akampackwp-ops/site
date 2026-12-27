<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/authorization.php';
require_once dirname(__DIR__) . '/app/content_repository.php';
require_once dirname(__DIR__) . '/app/order_chatgpt.php';
require_once dirname(__DIR__) . '/seo/package_service.php';
require_once dirname(__DIR__) . '/seo/editor_audit.php';
require_once dirname(__DIR__) . '/app/security_audit.php';

cms_admin_security_headers();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'روش درخواست مجاز نیست.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$actor = cms_require_permission('content.manage');
if (!cms_csrf_valid($_POST['csrf'] ?? null)) {
    cms_security_audit_log('seo_editor_audit_csrf_rejected', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'درخواست معتبر نیست.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$contentId = is_string($_POST['content_id'] ?? null) ? $_POST['content_id'] : '';
$sourceHash = is_string($_POST['source_sha256'] ?? null) ? $_POST['source_sha256'] : '';
$reportText = is_string($_POST['report'] ?? null) ? $_POST['report'] : '';
if (strlen($reportText) > 262144 || $reportText === '') {
    http_response_code(413);
    echo json_encode(['status' => 'error', 'message' => 'گزارش خالی یا بیش از اندازه بزرگ است.'], JSON_UNESCAPED_UNICODE);
    exit;
}
try {
    $report = json_decode($reportText, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($report) || !hash_equals($sourceHash, (string) ($report['source_sha256'] ?? ''))) {
        throw new InvalidArgumentException('نسخه گزارش معتبر نیست.');
    }
    $pdo = cms_auth_db();
    $pdo->beginTransaction();
    if (!cms_authorization_lock_permission($pdo, (int) $actor['id'], 'content.manage')) {
        throw new RuntimeException('دسترسی ثبت گزارش سئو لغو شده است.');
    }
    $pdo->commit();
    $saved = cms_seo_editor_audit_save($pdo, $contentId, $report);
    if (($saved['score'] ?? null) === 100) {
        require_once dirname(__DIR__) . '/app/order_chatgpt_automation.php';
        cms_order_chatgpt_enqueue_content_event($pdo, $contentId, 'seo-score-updated:' . (string)$saved['source_sha256']);
    }
    cms_security_audit_log('seo_editor_audit_saved', (string) $actor['username'], filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null);
    echo json_encode(['status' => 'saved', 'finding_count' => (int) $saved['finding_count']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('SEO editor audit save failed: ' . get_class($exception));
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $exception instanceof InvalidArgumentException || $exception instanceof RuntimeException ? $exception->getMessage() : 'ثبت گزارش سئو انجام نشد.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
