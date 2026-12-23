<?php
declare(strict_types=1);

/*
 * OAuth-only compatibility route.
 * Google OAuth clients may still have this exact callback URL registered.
 * No module-management UI or generic module dispatch is exposed here.
 */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
    || ($_GET['module'] ?? '') !== 'google_reports'
    || ($_GET['oauth_callback'] ?? '') !== '1') {
    http_response_code(404);
    exit('مسیر پیدا نشد.');
}
require __DIR__ . '/module.php';
