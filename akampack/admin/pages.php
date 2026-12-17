<?php
declare(strict_types=1);

// برگه‌ها مسیر مستقل مدیریتی دارند؛ منطق مشترک فهرست در content.php نگهداری می‌شود.
$_GET['type'] = 'page';
require __DIR__ . '/content.php';
