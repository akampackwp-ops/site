<?php
declare(strict_types=1);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$isNewPage = in_array($method, ['GET', 'HEAD'], true)
    ? !isset($_GET['id'])
    : ($method === 'POST' && !isset($_POST['public_id']));

if ($isNewPage) {
    if (in_array($method, ['GET', 'HEAD'], true)) {
        $_GET['type'] = 'page';
    } elseif ($method === 'POST') {
        $_POST['content_type'] = 'page';
    }
    require __DIR__ . '/content-create.php';
    exit;
}

if (in_array($method, ['GET', 'HEAD'], true)) {
    $_GET['content_type'] = 'page';
} elseif ($method === 'POST') {
    $_POST['content_type'] = 'page';
}

require __DIR__ . '/content-edit.php';
