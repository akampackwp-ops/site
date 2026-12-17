<?php
declare(strict_types=1);

// مقالات مسیر مستقل مدیریتی دارند؛ منطق مشترک فهرست در content.php نگهداری می‌شود.
$_GET['type'] = 'article';
require __DIR__ . '/content.php';
