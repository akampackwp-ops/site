<?php

/**
 * Kaveh AI — central entry point for administrator and customer panels.
 */
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/helpers.php';
require_once __DIR__ . '/app/security.php';
require_once __DIR__ . '/app/auth.php';

if (!$pdo instanceof PDO) {
    header('Location: login.php');
    exit;
}

auth_ensure_schema($pdo);
$currentUser = auth_current_user($pdo);
if (!$currentUser) {
    header('Location: login.php');
    exit;
}
$modules = require __DIR__ . '/config/modules.php';
$requested = isset($_GET['module']) ? (string) $_GET['module'] : 'dashboard';

$customerModules = ['wordpress-publishing', 'instagram-connect', 'jobs', 'seo-check', 'seo-analysis-history'];

if (($currentUser['role'] ?? '') === 'admin' && in_array($requested, $customerModules, true) && !in_array($requested, ['seo-analysis-history', 'seo-check'], true)) {
    header('Location: index.php?module=dashboard');
    exit;
}

if (($currentUser['role'] ?? '') !== 'admin' && !in_array($requested, $customerModules, true)) {
    header('Location: index.php?module=wordpress-publishing');
    exit;
}

if (!isset($modules[$requested])) {
    http_response_code(404);
    $requested = 'not_found';
}

// Buffer the page only for the Telegram AJAX test so its JSON response can set headers cleanly.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && in_array(($_POST['action'] ?? ''), ['test_telegram', 'test_personal_telegram', 'test_bale', 'test_rubika'], true)
    && (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest')) {
    ob_start();
}

$pageTitle = $modules[$requested]['label'] ?? 'Not found';
$moduleEntry = $modules[$requested]['entry'] ?? null;

require __DIR__ . '/app/views/header.php';

if ($moduleEntry && is_file(__DIR__ . '/' . $moduleEntry)) {
    require __DIR__ . '/' . $moduleEntry;
} else {
    require __DIR__ . '/app/views/not_found.php';
}

require __DIR__ . '/app/views/footer.php';
