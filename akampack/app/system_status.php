<?php
declare(strict_types=1);

function cms_system_status(PDO $pdo): array
{
    $items = [];
    $add = static function (string $label, string $value, string $state, string $detail = '') use (&$items): void {
        $items[] = ['label' => $label, 'value' => $value, 'state' => $state, 'detail' => $detail];
    };
    $phpOk = PHP_VERSION_ID >= 80500;
    $add('نسخه PHP', PHP_VERSION, $phpOk ? 'ok' : 'error', 'حداقل موردنیاز: 8.5');
    // Driver and utility extensions are implementation details; a successful
    // live query below already confirms the configured database connection.
    try {
        $pdo->query('SELECT 1')->fetchColumn();
        $add('اتصال پایگاه داده', 'سالم', 'ok', 'اتصال و پرس‌وجوی سلامت موفق بود.');
    } catch (Throwable) {
        $add('پایگاه داده', 'خطا', 'error', 'بررسی اتصال دیتابیس ناموفق بود.');
    }
    $toBytes = static function (string $raw): ?int {
        if (!preg_match('/\A([0-9]+)\s*([KMG]?)\z/i', trim($raw), $m)) return null;
        $factor = match (strtoupper($m[2])) { 'K' => 1024, 'M' => 1048576, 'G' => 1073741824, default => 1 };
        return (int) $m[1] * $factor;
    };
    foreach ([
        'upload_max_filesize' => ['حداکثر حجم آپلود', 8388608],
        'post_max_size' => ['حداکثر حجم درخواست', 8388608],
        'memory_limit' => ['حافظه PHP', 134217728],
    ] as $key => [$label, $minimum]) {
        $raw = (string) ini_get($key);
        $bytes = $toBytes($raw);
        $state = $bytes === null ? ($raw === '-1' ? 'ok' : 'warning') : ($bytes >= $minimum ? 'ok' : 'warning');
        $add($label, $raw !== '' ? $raw : 'نامشخص', $state, 'محدودیت مؤثر بر پردازش و بارگذاری سایت');
    }
    $execution = (int) ini_get('max_execution_time');
    $add('زمان اجرای PHP', $execution === 0 ? 'بدون محدودیت' : $execution . ' ثانیه', ($execution === 0 || $execution >= 30) ? 'ok' : 'warning');
    $inputVars = (int) ini_get('max_input_vars');
    $add('حداکثر متغیرهای فرم', (string) $inputVars, $inputVars >= 1000 ? 'ok' : 'warning', 'مقدار پایین ممکن است ذخیره فرم‌های بزرگ را ناقص کند.');
    $fileUploads = (int) ini_get('max_file_uploads');
    $add('تعداد فایل در هر بارگذاری', (string) $fileUploads, $fileUploads >= 10 ? 'ok' : 'warning');
    $applicationRoot = dirname(__DIR__);
    $codeDirectories = [
        __DIR__,
        $applicationRoot . DIRECTORY_SEPARATOR . 'admin',
        $applicationRoot . DIRECTORY_SEPARATOR . 'install',
        $applicationRoot . DIRECTORY_SEPARATOR . 'bin',
    ];
    $writableCodeDirectories = array_values(array_filter(
        $codeDirectories,
        static fn (string $path): bool => is_dir($path) && is_writable($path)
    ));
    $configWritable = is_file($applicationRoot . DIRECTORY_SEPARATOR . 'config.php')
        && is_writable($applicationRoot . DIRECTORY_SEPARATOR . 'config.php');
    $codeWritable = $writableCodeDirectories !== [] || $configWritable;
    $add('دسترسی نوشتن به کد سامانه', $codeWritable ? 'قابل نوشتن' : 'فقط خواندنی', $codeWritable ? 'warning' : 'ok',
        $codeWritable ? 'PHP به پوشه‌های کد یا فایل تنظیمات دسترسی نوشتن دارد؛ امکان تغییر یا حذف فایل‌ها وجود دارد.' : 'پوشه‌های کد و فایل تنظیمات از دسترسی نوشتن PHP محافظت شده‌اند.');
    if (defined('CMS_PRIVATE_PATH')) {
        $writable = is_dir(CMS_PRIVATE_PATH) && is_writable(CMS_PRIVATE_PATH);
        $add('فضای خصوصی', $writable ? 'قابل نوشتن' : 'نیازمند بررسی', $writable ? 'ok' : 'error', 'ذخیره‌سازی خصوصی CMS');
        $free = @disk_free_space(CMS_PRIVATE_PATH);
        if (is_float($free) || is_int($free)) {
            $add('فضای خالی دیسک', number_format((float) $free / 1073741824, 2) . ' GB', $free >= 536870912 ? 'ok' : 'warning');
        }
    }
    $errors = count(array_filter($items, static fn(array $item): bool => $item['state'] === 'error'));
    $warnings = count(array_filter($items, static fn(array $item): bool => $item['state'] === 'warning'));
    return ['items' => $items, 'errors' => $errors, 'warnings' => $warnings, 'state' => $errors > 0 ? 'error' : ($warnings > 0 ? 'warning' : 'ok')];
}
