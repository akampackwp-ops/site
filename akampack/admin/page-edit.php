<?php
declare(strict_types=1);
if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    $_GET['content_type'] = 'page';
}
require __DIR__ . '/content-edit.php';
