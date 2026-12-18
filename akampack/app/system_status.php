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
    foreach (['pdo_mysql' => 'اتصال دیتابیس', 'mbstring' => 'پردازش متن', 'fileinfo' => 'تشخیص نوع فایل'] as $extension => $label) {
        $loaded = extension_loaded($extension);
        $add($label, $loaded ? 'فعال' : 'غیرفعال', $loaded ? 'ok' : 'error', $extension);
    }
    try {
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        $add('پایگاه داده', $version !== '' ? $version : 'متصل', 'ok', 'اتصال و پرس‌وجوی سلامت موفق بود.');
    } catch (Throwable) {
        $add('پایگاه داده', 'خطا', 'error', 'بررسی اتصال دیتابیس ناموفق بود.');
    }
    $toBytes = static function (string $raw): ?int {
        if (!preg_match('/\A([0-9]+)\s*([KMG]?)\z/i', trim($raw), $m)) return null;
        $factor = match (strtoupper($m[2])) { 'K' => 1024, 'M' => 1048576, 'G' => 1073741824, default => 1 };
        return (int) $m[1] * $factor;
    };
    foreach (['upload_max_filesize' => 'حداکثر حجم آپلود', 'post_max_size' => 'حداکثر حجم درخواست', 'memory_limit' => 'حافظه PHP'] as $key => $label) {
        $raw = (string) ini_get($key);
        $bytes = $toBytes($raw);
        $add($label, $raw !== '' ? $raw : 'نامشخص', $bytes === null || $bytes >= 33554432 ? 'ok' : 'warning', 'مقدار پیکربندی PHP');
    }
    $execution = (int) ini_get('max_execution_time');
    $add('زمان اجرای PHP', $execution === 0 ? 'بدون محدودیت' : $execution . ' ثانیه', ($execution === 0 || $execution >= 30) ? 'ok' : 'warning');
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
