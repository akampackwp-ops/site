<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/assets.php';
$_GET['type'] = 'page';
$_POST['content_type'] = 'page';
require __DIR__ . '/content-create.php';
