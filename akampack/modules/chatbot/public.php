<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) { http_response_code(503); exit; }
require_once __DIR__ . '/lib.php';
$asset = $_GET['asset'] ?? '';
if (is_string($asset) && in_array($asset, ['css', 'js', 'icon'], true)) {
    if ($asset === 'css') { header('Content-Type: text/css; charset=utf-8'); readfile(__DIR__ . '/style.css'); exit; }
    if ($asset === 'js') { header('Content-Type: application/javascript; charset=utf-8'); readfile(__DIR__ . '/script.js'); exit; }
    header('Content-Type: image/svg+xml; charset=utf-8'); readfile(__DIR__ . '/comment.svg'); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); http_response_code(405); exit; }
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store, private'); header('X-Content-Type-Options: nosniff');
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? ''); $host = preg_replace('/:\\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
if ($origin !== '') { $originHost = parse_url($origin, PHP_URL_HOST); if (!is_string($originHost) || strcasecmp($originHost, $host) !== 0) { http_response_code(403); echo json_encode(['error' => 'درخواست نامعتبر است.']); exit; } }
$raw = file_get_contents('php://input'); $data = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($data)) { http_response_code(400); echo json_encode(['error' => 'درخواست معتبر نیست.']); exit; }
try { echo json_encode(chatbot_handle_question($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); }
catch (InvalidArgumentException $e) { http_response_code(422); echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE); }
catch (Throwable $e) { error_log('Chatbot request failed: ' . get_class($e) . ' / ' . $e->getMessage()); http_response_code(503); echo json_encode(['error' => 'پاسخ‌گویی در حال حاضر ممکن نیست. اتصال هوش مصنوعی یا تنظیمات ماژول را بررسی کنید.'], JSON_UNESCAPED_UNICODE); }
