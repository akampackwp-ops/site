<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    $_GET['content_type'] = 'article';
}
require __DIR__ . '/content-edit.php';
