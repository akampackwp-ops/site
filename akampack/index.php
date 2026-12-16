<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>سامانه مدیریت محتوا</title><body><main><h1>نصب سامانه مدیریت محتوا کامل نشده است</h1><p>برای شروع، راهنمای README را مطالعه کنید.</p></main></body></html>';
    exit;
}

http_response_code(200);
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>سامانه مدیریت محتوا</title><body><main><h1>سامانه مدیریت محتوا</h1><p>زیرساخت نصب فعال است؛ پنل مدیریت در مرحله بعد ساخته می‌شود.</p></main></body></html>';
