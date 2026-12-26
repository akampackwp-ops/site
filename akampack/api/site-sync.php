<?php
declare(strict_types=1);

// Legacy shared-secret ZIP sync endpoint retired. Use the versioned Bearer API.
http_response_code(410);
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
echo json_encode(['apiVersion'=>'1.0','error'=>'gone','message'=>'این مسیر قدیمی غیرفعال است؛ از API نسخه ۱ استفاده کنید.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
