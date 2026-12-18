<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
$_GET['type'] = 'article';
$_POST['content_type'] = 'article';
require __DIR__ . '/content-create.php';
