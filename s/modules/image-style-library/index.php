<?php
declare(strict_types=1);

require_once APP_ROOT . '/app/helpers.php';


function image_style_library_read_small_file(string $path, int $maxBytes): ?string
{
    if ($maxBytes < 1 || is_link($path)) return null;
    $handle = @fopen($path, 'rb');
    if (!$handle) return null;
    try {
        $pathStat = @lstat($path);
        $handleStat = @fstat($handle);
        if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']
            || (int)$handleStat['size'] < 0 || (int)$handleStat['size'] > $maxBytes) return null;
        $contents = stream_get_contents($handle, $maxBytes + 1);
        $afterStat = @fstat($handle);
        $pathAfter = @lstat($path);
        if (!is_string($contents) || strlen($contents) > $maxBytes
            || strlen($contents) !== (int)$handleStat['size']
            || !is_array($afterStat) || (int)$afterStat['size'] !== (int)$handleStat['size']
            || is_link($path) || !is_array($pathAfter)
            || (int)$pathAfter['dev'] !== (int)$handleStat['dev']
            || (int)$pathAfter['ino'] !== (int)$handleStat['ino']) return null;
        return $contents;
    } finally {
        fclose($handle);
    }
}

function image_style_library_private_ready(string $directory): bool
{
    $storage = APP_ROOT . '/storage';
    $private = $storage . '/private';
    foreach ([$storage, $private, $directory] as $path) {
        if (is_link($path)) return false;
    }
    if (!is_dir($storage) && !@mkdir($storage, 0700, true) && !is_dir($storage)) return false;
    if (!is_dir($private) && !@mkdir($private, 0700) && !is_dir($private)) return false;
    if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) return false;
    foreach ([$storage, $private, $directory] as $path) {
        if (!@chmod($path, 0700)) return false;
    }
    $root = realpath($private);
    $real = realpath($directory);
    if (!$root || !$real || $real !== $root . DIRECTORY_SEPARATOR . 'image-style-library') return false;

    $deny = $directory . '/.htaccess';
    if (is_link($deny)) return false;
    if (!is_file($deny)) {
        $handle = @fopen($deny, 'x');
        if (!$handle) return false;
        $rules = "Options -Indexes
Require all denied
Deny from all
";
        $offset = 0;
        while ($offset < strlen($rules)) {
            $written = fwrite($handle, substr($rules, $offset));
            if ($written === false || $written === 0) {
                fclose($handle);
                if (!is_link($deny)) @unlink($deny);
                return false;
            }
            $offset += $written;
        }
        $ok = fflush($handle);
        fclose($handle);
        if (!$ok) return false;
        if (!@chmod($deny, 0600)) {
            @unlink($deny);
            return false;
        }
    }
    if (!@chmod($deny, 0600)) return false;
    $rules = image_style_library_read_small_file($deny, 4096);
    return !is_link($deny) && is_string($rules)
        && strpos($rules, 'Require all denied') !== false
        && strpos($rules, 'Deny from all') !== false;
}

function image_style_library_read_json(string $path): ?array
{
    if (is_link($path)) return null;
    if (!file_exists($path)) return [];
    if (!is_file($path)) return null;
    $maxBytes = 5 * 1024 * 1024;
    $size = @filesize($path);
    if (!is_int($size) || $size < 0 || $size > $maxBytes) return null;
    $handle = @fopen($path, 'rb');
    if (!$handle) return null;
    try {
        $pathStat = @lstat($path);
        $handleStat = @fstat($handle);
        if (is_link($path) || !is_array($pathStat) || !is_array($handleStat)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (int)$pathStat['dev'] !== (int)$handleStat['dev']
            || (int)$pathStat['ino'] !== (int)$handleStat['ino']
            || !flock($handle, LOCK_SH)) return null;
        $raw = stream_get_contents($handle, $maxBytes + 1);
        if (!is_string($raw) || strlen($raw) > $maxBytes) return null;
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    } finally {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}

function image_style_library_write_json(string $path, array $data): bool
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json) || strlen($json) > 5 * 1024 * 1024) return false;
    $directory = dirname($path);
    if (is_link($directory) || !is_dir($directory) || is_link($path)) return false;

    $lockPath = $path . '.lock';
    if (is_link($lockPath)) return false;
    $lock = @fopen($lockPath, 'c');
    if (!$lock) return false;
    $temporary = '';
    try {
        $lockPathStat = @lstat($lockPath);
        $lockHandleStat = @fstat($lock);
        if (is_link($lockPath) || !is_array($lockPathStat) || !is_array($lockHandleStat)
            || (($lockPathStat['mode'] & 0170000) !== 0100000)
            || (int)$lockPathStat['dev'] !== (int)$lockHandleStat['dev']
            || (int)$lockPathStat['ino'] !== (int)$lockHandleStat['ino']
            || !flock($lock, LOCK_EX)) return false;
        $lockPathStat = @lstat($lockPath);
        $lockHandleStat = @fstat($lock);
        if (is_link($lockPath) || !is_array($lockPathStat) || !is_array($lockHandleStat)
            || (int)$lockPathStat['dev'] !== (int)$lockHandleStat['dev']
            || (int)$lockPathStat['ino'] !== (int)$lockHandleStat['ino']
            || !@chmod($lockPath, 0600)) return false;

        $temporary = $directory . '/.' . basename($path) . '-' . bin2hex(random_bytes(16)) . '.tmp';
        if (is_link($temporary)) return false;
        $handle = @fopen($temporary, 'x+b');
        if (!$handle) return false;
        try {
            if (!@chmod($temporary, 0600)) return false;
            $offset = 0;
            $length = strlen($json);
            while ($offset < $length) {
                $written = fwrite($handle, substr($json, $offset));
                if ($written === false || $written === 0) return false;
                $offset += $written;
            }
            if (!fflush($handle)) return false;
            $tempStat = @fstat($handle);
            if (!is_array($tempStat) || (int)$tempStat['size'] !== $length) return false;
        } finally {
            fclose($handle);
        }

        $tempHash = hash_file('sha256', $temporary);
        if (is_link($temporary) || !is_string($tempHash) || !hash_equals(hash('sha256', $json), $tempHash)) return false;
        if (is_link($path) || !@rename($temporary, $path)) return false;
        $temporary = '';
        return !is_link($path) && is_file($path) && @chmod($path, 0600);
    } catch (Throwable $e) {
        error_log('[Image style library JSON write] ' . $e->getMessage());
        return false;
    } finally {
        if ($temporary !== '' && !is_link($temporary) && is_file($temporary)) @unlink($temporary);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

$privateDir = APP_ROOT . '/storage/private/image-style-library';
$metadataFile = app_global_json_path('image-style-library/styles.json');
$settingsFile = app_global_json_path('image-style-library/settings.json');
$legacyMetadataFile = $privateDir . '/styles.json';
$legacySettingsFile = $privateDir . '/settings.json';
if (is_file($legacyMetadataFile)) $metadataFile = app_json_path_from_legacy($legacyMetadataFile);
if (is_file($legacySettingsFile)) $settingsFile = app_json_path_from_legacy($legacySettingsFile);
$useStylesInOperations = true;
$disableStylesInOperations = false;
$message = '';
$messageType = 'notice';
$styles = [];
$storageReady = image_style_library_private_ready($privateDir);
$librarySettings = $storageReady ? image_style_library_read_json($settingsFile) : null;
$loadedStyles = $storageReady ? image_style_library_read_json($metadataFile) : null;
if (!is_array($librarySettings) || !is_array($loadedStyles)) {
    $storageReady = false;
    $message = 'فایل‌های کتابخانه امن یا معتبر نیستند؛ برای جلوگیری از آسیب به اطلاعات، تغییرات متوقف شد.';
}
if ($storageReady && !file_exists($metadataFile) && !image_style_library_write_json($metadataFile, [])) {
    $storageReady = false;
    $message = 'ساخت فایل اطلاعات کتابخانه ناموفق بود.';
}
if (!is_array($librarySettings)) $librarySettings = [];
if (!is_array($loadedStyles)) $loadedStyles = [];
$loadStyles = static function () use (&$loadedStyles): array {
    return $loadedStyles;
};
$saveStyles = static function (array $items) use ($metadataFile, &$loadedStyles): bool {
    $items = array_values($items);
    if (!image_style_library_write_json($metadataFile, $items)) return false;
    $loadedStyles = $items;
    return true;
};
$styles = $loadedStyles;
// Social platforms share one image format; normalize legacy selections to Instagram.
$legacyPlatformsChanged = false;
foreach ($styles as &$savedStyle) {
    $savedPlatforms = is_array($savedStyle['platforms'] ?? null) ? $savedStyle['platforms'] : [];
    $normalizedPlatforms = [];
    foreach ($savedPlatforms as $savedPlatform) {
        if ($savedPlatform === 'website') $normalizedPlatforms[] = 'website';
        elseif (in_array($savedPlatform, ['instagram', 'telegram', 'eitaa', 'bale', 'rubika'], true)) $normalizedPlatforms[] = 'instagram';
    }
    $normalizedPlatforms = array_values(array_unique($normalizedPlatforms));
    if ($normalizedPlatforms !== $savedPlatforms) {
        $savedStyle['platforms'] = $normalizedPlatforms;
        $legacyPlatformsChanged = true;
    }
}
unset($savedStyle);
if ($legacyPlatformsChanged) $saveStyles($styles);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$storageReady) {
    $message = $message !== '' ? $message : 'ذخیره‌سازی امن کتابخانه در دسترس نیست.';
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!csrf_is_valid(is_string($_POST['_csrf_token'] ?? null) ? $_POST['_csrf_token'] : null)) {
        $message = 'درخواست معتبر نیست؛ صفحه را تازه‌سازی کن.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $id = preg_replace('/[^a-f0-9]/', '', (string) ($_POST['id'] ?? ''));

        if ($action === 'save_usage_setting') {
            $useStylesInOperations = ($_POST['use_in_operations'] ?? '') !== '0';
            $disableStylesInOperations = !$useStylesInOperations;
            $settingsJson = json_encode(['use_in_operations' => $useStylesInOperations, 'updated_at' => date(DATE_ATOM)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            if (is_string($settingsJson) && image_style_library_write_json($settingsFile, ['use_in_operations' => $useStylesInOperations, 'updated_at' => date(DATE_ATOM)])) {
                $librarySettings = ['use_in_operations' => $useStylesInOperations];
                $message = $disableStylesInOperations ? 'استفاده از تصاویر این کتابخانه در عملیات محتوا غیرفعال شد.' : 'استفاده از تصاویر این کتابخانه در عملیات محتوا فعال شد.';
                $messageType = 'success';
            } else {
                $message = 'ذخیره وضعیت کتابخانه انجام نشد.';
            }
        } elseif ($action === 'add_style') {
            $title = 'تصویر مرجع';
            $category = 'product';
            $description = '';
            $imageStyle = 'modern';
            $designType = 'advertising';
            $usageInstructions = '';
            $keywords = '';
            $platforms = ['website', 'instagram'];
            $allowedCategories = ['product', 'industrial', 'educational', 'corporate', 'food', 'service', 'marketing_sales', 'other'];
            $allowedImageStyles = ['modern', 'minimal', 'luxury', 'playful', 'technical', 'editorial', 'photorealistic', 'bold_typography', 'other'];
            $allowedDesignTypes = ['advertising' => 'طرح تبلیغاتی', 'product_stock' => 'استوک محصول', 'poster' => 'پوستر', 'banner' => 'بنر', 'infographic' => 'اینفوگرافیک', 'educational' => 'محتوای آموزشی', 'social_post' => 'پست شبکه اجتماعی', 'other' => 'سایر'];
            $allowedPlatforms = ['website', 'instagram'];
            if (!in_array($category, $allowedCategories, true)) {
                $message = 'دسته‌بندی انتخاب‌شده معتبر نیست.';
            } elseif (!in_array($imageStyle, $allowedImageStyles, true)) {
                $message = 'سبک تصویر انتخاب‌شده معتبر نیست.';
            } elseif (!array_key_exists($designType, $allowedDesignTypes)) {
                $message = 'نوع طراحی انتخاب‌شده معتبر نیست.';
            } elseif (mb_strlen($description) > 2500 || mb_strlen($usageInstructions) > 2500 || mb_strlen($keywords) > 1200) {
                $message = 'توضیحات و دستورالعمل هرکدام حداکثر ۲۵۰۰ و موضوعات مرتبط حداکثر ۱۲۰۰ نویسه باشند.';
            } elseif (!isset($_FILES['reference_image']) || !is_array($_FILES['reference_image'])) {
                $message = 'یک تصویر نمونه انتخاب کن.';
            } else {
                $file = $_FILES['reference_image'];
                $tmp = (string) ($file['tmp_name'] ?? '');
                $size = (int) ($file['size'] ?? 0);
                $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
                $finfo = class_exists('finfo') && is_file($tmp) ? new finfo(FILEINFO_MIME_TYPE) : null;
                $mime = $finfo ? (string) $finfo->file($tmp) : '';
                $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                if ($uploadError !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
                    $message = 'آپلود تصویر ناموفق بود.';
                } elseif ($size < 1 || $size > 25 * 1024 * 1024) {
                    $message = 'حجم تصویر باید حداکثر ۲۵ مگابایت باشد.';
                } elseif (!isset($extensions[$mime]) || !is_array($imageInfo = @getimagesize($tmp))
                    || (int)($imageInfo[0] ?? 0) < 1 || (int)($imageInfo[1] ?? 0) < 1
                    || (int)$imageInfo[0] > 6000 || (int)$imageInfo[1] > 6000
                    || ((int)$imageInfo[0] * (int)$imageInfo[1]) > 25000000
                    || ($imageInfo['mime'] ?? '') !== $mime) {
                    $message = 'فقط تصویر معتبر JPG، PNG یا WEBP با ابعاد حداکثر ۲۵ مگاپیکسل قابل قبول است.';
                } else {
                    $selectedPlatforms = is_array($platforms) ? array_values(array_intersect($allowedPlatforms, array_map('strval', $platforms))) : [];
                    $newId = bin2hex(random_bytes(8));
                    $filename = $newId . '.' . $extensions[$mime];
                    $destination = $privateDir . '/' . $filename;
                    if (!move_uploaded_file($tmp, $destination)) {
                        $message = 'ذخیره تصویر روی سرور انجام نشد؛ دسترسی پوشه storage را بررسی کن.';
                    } elseif (!@chmod($destination, 0600)) {
                        if (!is_link($destination) && is_file($destination)) @unlink($destination);
                        $message = 'تنظیم دسترسی امن فایل تصویر ناموفق بود؛ تصویر ذخیره نشد.';
                    } else {
                        // Analyze the visual language once at upload and reuse the cached description later.
                        $visualAnalysis = '';
                        try {
                            require_once APP_ROOT . '/modules/dashboard/services/AIProviderFactory.php';
                            $imageHandle = @fopen($destination, 'rb');
                            if (!$imageHandle) throw new RuntimeException('خواندن تصویر سبک ناموفق بود.');
                            try {
                                $pathStat = @lstat($destination);
                                $handleStat = @fstat($imageHandle);
                                if (is_link($destination) || !is_array($pathStat) || !is_array($handleStat)
                                    || (int)$pathStat['dev'] !== (int)$handleStat['dev']
                                    || (int)$pathStat['ino'] !== (int)$handleStat['ino']
                                    || (int)$handleStat['size'] < 1 || (int)$handleStat['size'] > 25 * 1024 * 1024) {
                                    throw new RuntimeException('اندازه یا مسیر تصویر سبک معتبر نیست.');
                                }
                                $imageBytes = stream_get_contents($imageHandle, 25 * 1024 * 1024 + 1);
                                $afterStat = @fstat($imageHandle);
                                if (!is_string($imageBytes) || strlen($imageBytes) !== (int)$handleStat['size']
                                    || strlen($imageBytes) > 25 * 1024 * 1024 || !is_array($afterStat)
                                    || (int)$afterStat['size'] !== (int)$handleStat['size']) {
                                    throw new RuntimeException('خواندن تصویر سبک کامل یا معتبر نبود.');
                                }
                            } finally {
                                fclose($imageHandle);
                            }
                            $ai = AIProviderFactory::createRouter(['timeout' => 120]);
                            $analysisResponse = $ai->generate([
                                ['role' => 'system', 'content' => 'Analyze the visual design language of the reference image, not the identity of its subject. Return only valid JSON with one string key: visual_analysis. In Persian, describe reusable visual characteristics in 3-6 concise sentences: composition and layout, camera angle/framing, lighting and shadows, color palette, background/surfaces, typography or graphic treatment if present, and overall visual mood. Distinguish general style from subject-specific content. Do not copy text, brand names, logos, or product identity. Do not invent details that are not visible.'],
                                ['role' => 'user', 'content' => [
                                    ['type' => 'text', 'text' => 'ویژگی‌های بصری قابل استفاده مجدد این نمونه را برای طراحی تصویرهای جدید استخراج کن؛ تمرکز فقط بر ترکیب‌بندی، نور، رنگ، زاویه، پس‌زمینه و عناصر گرافیکی باشد.'],
                                    ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . base64_encode($imageBytes), 'detail' => 'high']]
                                ]]
                            ], ['max_completion_tokens' => 900, 'response_format' => ['type' => 'json_object']]);
                            $analysisRaw = trim((string)($analysisResponse['content'] ?? ''));
                            $analysisData = json_decode($analysisRaw, true);
                            $visualAnalysis = is_array($analysisData) ? mb_substr(trim((string)($analysisData['visual_analysis'] ?? '')), 0, 2500, 'UTF-8') : '';
                            if ($visualAnalysis === '') throw new RuntimeException('تحلیل بصری معتبر دریافت نشد.');
                        } catch (Throwable $analysisError) {
                            error_log('[Image style visual analysis] ' . $title . ': ' . $analysisError->getMessage());
                        }
                        $styles[] = [
                            'id' => $newId,
                            'title' => $title,
                            'category' => $category,
                            'description' => $description,
                            'image_style' => $imageStyle,
                            'design_type' => $designType,
                            'usage_instructions' => $usageInstructions,
                            'keywords' => $keywords,
                            'platforms' => $selectedPlatforms,
                            'filename' => $filename,
                            'mime' => $mime,
                            'visual_analysis' => $visualAnalysis,
                            'active' => true,
                            'created_at' => date(DATE_ATOM),
                        ];
                        if ($saveStyles($styles)) {
                            $message = 'نمونه سبک تصویری ذخیره شد.';
                            $messageType = 'success';
                        } else {
                            @unlink($destination);
                            array_pop($styles);
                            $message = 'ذخیره اطلاعات سبک ناموفق بود.';
                        }
                    }
                }
            }
        } elseif (in_array($action, ['toggle_style', 'delete_style'], true)) {
            $found = false;
            $deleteFilename = '';
            foreach ($styles as $index => $style) {
                if (($style['id'] ?? '') !== $id) continue;
                $found = true;
                if ($action === 'toggle_style') {
                    $styles[$index]['active'] = !empty($style['active']) ? false : true;
                    $message = !empty($styles[$index]['active']) ? 'این سبک برای انتخاب خودکار فعال شد.' : 'این سبک از انتخاب خودکار خارج شد.';
                } else {
                    $deleteFilename = (string) ($style['filename'] ?? '');
                    unset($styles[$index]);
                    $message = 'نمونه سبک حذف شد.';
                }
                $messageType = 'success';
                break;
            }
            if (!$found) {
                $message = 'سبک موردنظر پیدا نشد.';
            } elseif (!$saveStyles($styles)) {
                $message = 'ذخیره تغییرات انجام نشد.';
            } elseif ($action === 'delete_style' && $deleteFilename !== '' && basename($deleteFilename) === $deleteFilename) {
                $deletePath = $privateDir . DIRECTORY_SEPARATOR . $deleteFilename;
                $privateRootReal = realpath($privateDir);
                $deleteReal = is_link($deletePath) ? false : realpath($deletePath);
                if ($privateRootReal && $deleteReal && strpos($deleteReal, $privateRootReal . DIRECTORY_SEPARATOR) === 0 && is_file($deleteReal)) {
                    if (!@unlink($deleteReal)) $message = 'اطلاعات سبک حذف شد، اما پاک‌سازی فایل تصویر کامل نشد.';
                }
            }
        }
    }
    $styles = $loadStyles();
}

$categoryLabels = [
    'product' => 'تبلیغ محصول',
    'industrial' => 'صنعتی و شرکتی',
    'educational' => 'آموزشی و مقاله',
    'corporate' => 'معرفی برند',
    'food' => 'غذا و خوراکی',
    'service' => 'خدمات',
    'marketing_sales' => 'بازاریابی و فروش',
    'other' => 'سایر',
];
$imageStyleLabels = [
    'modern' => 'مدرن و تکنولوژیک',
    'minimal' => 'مینیمال و ساده',
    'luxury' => 'لوکس و پریمیوم',
    'playful' => 'شاد و پرانرژی',
    'technical' => 'فنی و صنعتی',
    'editorial' => 'تحریریه‌ای و محتوایی',
    'photorealistic' => 'واقع‌گرایانه و عکاسانه',
    'bold_typography' => 'تایپوگرافی و تیتر درشت',
    'other' => 'سایر',
];
$designTypeLabels = ['advertising' => 'تبلیغاتی', 'product_stock' => 'استوک محصول', 'poster' => 'پوستر', 'banner' => 'بنر', 'infographic' => 'اینفوگرافیک', 'educational' => 'آموزشی', 'social_post' => 'پست شبکه اجتماعی', 'other' => 'سایر'];
$platformLabels = ['website' => 'وردپرس', 'instagram' => 'اینستاگرام'];
$activeCount = count(array_filter($styles, static fn($item) => !empty($item['active'])));
?>
<section class="panel image-style-page">
  <h2>کتابخانه سبک‌های تصویری</h2>
  

  <?php if ($message !== ''): ?><div class="image-style-message <?= e($messageType) ?>" role="status"><?= e($message) ?></div><?php endif; ?>

  <form class="image-style-form image-style-upload-only" method="post" enctype="multipart/form-data">
    <input type="hidden" name="_csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="add_style">
    <input type="file" id="image-style-reference-files" name="reference_image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" multiple hidden>
    <div class="wp-knowledge-dropzone image-style-dropzone" id="image-style-dropzone" role="button" tabindex="0" aria-controls="image-style-reference-files">
      <span class="wp-knowledge-upload-icon" aria-hidden="true">＋</span>
      <strong>تصاویر را اینجا بکش یا برای انتخاب کلیک کن</strong>
      <span>JPG، PNG و WebP · حداکثر ۲۵ مگابایت برای هر تصویر · تا ۲۰ تصویر در هر نوبت</span>
    </div>
    <div class="wp-knowledge-status" id="image-style-upload-status" role="status" aria-live="polite" hidden></div>
  </form>

<script>
(function(){
 const form=document.querySelector('.image-style-upload-only');
 const input=document.getElementById('image-style-reference-files');
 const zone=document.getElementById('image-style-dropzone');
 const status=document.getElementById('image-style-upload-status');
 if(!form||!input||!zone||!status)return;
 let uploading=false;
 function message(value,error){
  status.hidden=false;
  status.className='wp-knowledge-status'+(error?' is-error':' is-success');
  status.textContent=value;
 }
 function validFiles(files){
  const accepted=Array.from(files||[]).filter(file=>/^image\/(jpeg|png|webp)$/.test(file.type)&&file.size>0&&file.size<=25*1024*1024);
  if(accepted.length!==files.length)message('فقط JPG، PNG و WebP تا حجم ۲۵ مگابایت قابل قبول است.',true);
  if(accepted.length>20){message('در هر نوبت حداکثر ۲۰ تصویر انتخاب کن.',true);return [];}
  return accepted;
 }
 async function upload(files){
  if(uploading)return;
  const selected=validFiles(files);
  if(!selected.length)return;
  uploading=true;
  zone.classList.add('is-uploading');
  let saved=0,failed=0;
  try{
   for(let i=0;i<selected.length;i++){
    message('در حال بارگذاری تصویر '+(i+1)+' از '+selected.length+'…',false);
    const data=new FormData();
    data.append('_csrf_token',form.querySelector('[name="_csrf_token"]').value);
    data.append('action','add_style');
    data.append('reference_image',selected[i]);
    const response=await fetch(window.location.href,{method:'POST',body:data,credentials:'same-origin'});
    const html=await response.text();
    if(!response.ok||!html.includes('نمونه سبک تصویری ذخیره شد.'))failed++;
    else saved++;
   }
   message(saved+' تصویر ذخیره شد.'+(failed?' '+failed+' تصویر ناموفق بود.':''),failed>0);
   if(saved)window.location.reload();
  }catch(error){message('بارگذاری تصاویر ناموفق بود؛ دوباره تلاش کن.',true);}
  finally{uploading=false;zone.classList.remove('is-uploading');input.value='';}
 }
 zone.addEventListener('click',()=>{if(!uploading)input.click();});
 zone.addEventListener('keydown',event=>{if(event.key==='Enter'||event.key===' '){event.preventDefault();if(!uploading)input.click();}});
 input.addEventListener('change',()=>{if(input.files.length)upload(input.files);});
 ['dragenter','dragover'].forEach(type=>zone.addEventListener(type,event=>{event.preventDefault();if(!uploading)zone.classList.add('is-dragging');}));
 ['dragleave','drop'].forEach(type=>zone.addEventListener(type,event=>{event.preventDefault();zone.classList.remove('is-dragging');}));
 zone.addEventListener('drop',event=>{if(uploading)return;const files=event.dataTransfer?.files;if(files?.length)upload(files);});
})();
</script>

  <?php if (!$styles): ?>
    <div class="image-style-empty"><span class="image-style-empty-icon"><svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg></span><strong>هنوز نمونه‌ای اضافه نشده</strong><p>از یک پست یا طرحی که دوست داری شروع کن؛ لازم نیست همه ۱۰۰ نمونه را یک‌جا وارد کنی.</p></div>
  <?php else: ?>
    <div class="image-style-grid">
      <?php foreach (array_reverse($styles) as $style): ?>
        <article class="image-style-card">
          <div class="image-style-thumb">
            <img src="modules/image-style-library/image.php?id=<?= e((string)($style['id'] ?? '')) ?>" alt="" loading="lazy">
            <form class="image-style-delete-top" method="post" data-app-confirm="این تصویر حذف شود؟">
              <input type="hidden" name="_csrf_token" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="id" value="<?= e((string)$style['id']) ?>">
              <input type="hidden" name="action" value="delete_style">
              <button type="submit" class="image-style-delete-icon" title="حذف تصویر" aria-label="حذف تصویر"><svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2m3 0-1 14H6L5 6m4 4v6m6-6v6"/></svg></button>
            </form>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>


