<?php
declare(strict_types=1);

if (($currentUser['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo '<section class="panel"><p class="notice">دسترسی مجاز نیست.</p></section>';
    return;
}

$pdo->exec("CREATE TABLE IF NOT EXISTS prepared_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(180) NOT NULL DEFAULT '',
    body MEDIUMTEXT NOT NULL,
    image_filename VARCHAR(255) NOT NULL DEFAULT '',
    time_slots VARCHAR(100) NOT NULL DEFAULT '[]',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_prepared_messages_active (is_active, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$columns = $pdo->query('SHOW COLUMNS FROM prepared_messages')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('time_slots', $columns, true)) {
    $pdo->exec("ALTER TABLE prepared_messages ADD COLUMN time_slots VARCHAR(100) NOT NULL DEFAULT '[]' AFTER image_filename");
}
if (!in_array('title', $columns, true)) {
    $pdo->exec("ALTER TABLE prepared_messages ADD COLUMN title VARCHAR(180) NOT NULL DEFAULT ''");
}
if (!in_array('image_filename', $columns, true)) {
    $pdo->exec("ALTER TABLE prepared_messages ADD COLUMN image_filename VARCHAR(255) NOT NULL DEFAULT ''");
}

$message = '';
$error = '';
$storageDir = APP_ROOT . '/storage/private/prepared-messages';
$allowedSlots = ['morning', 'noon', 'afternoon', 'night'];
$slotLabels = ['morning' => 'صبح', 'noon' => 'ظهر', 'afternoon' => 'بعدازظهر', 'night' => 'شب'];

if (is_link(APP_ROOT . '/storage') || is_link(APP_ROOT . '/storage/private') || is_link($storageDir)) {
    $error = 'مسیر پوشه خصوصی تصاویر معتبر نیست.';
}
if (!$error && !is_dir($storageDir) && !@mkdir($storageDir, 0700, true) && !is_dir($storageDir)) {
    $error = 'ساخت پوشه امن تصاویر ناموفق بود.';
}
if (!$error) {
    $privateRoot = realpath(APP_ROOT . '/storage/private');
    $realStorageDir = realpath($storageDir);
    if (!$privateRoot || !$realStorageDir || $realStorageDir !== $privateRoot . DIRECTORY_SEPARATOR . 'prepared-messages') {
        $error = 'مسیر پوشه خصوصی تصاویر معتبر نیست.';
    }
}
function prepared_messages_read_small_file(string $path, int $maxBytes): ?string
{
    if ($maxBytes < 0 || is_link($path)) return null;
    $before = @lstat($path);
    if (!is_array($before) || (($before['mode'] & 0170000) !== 0100000)
        || $before['size'] < 0 || $before['size'] > $maxBytes) return null;
    $handle = @fopen($path, 'rb');
    if (!$handle) return null;
    try {
        $opened = @fstat($handle);
        if (!is_array($opened) || (($opened['mode'] & 0170000) !== 0100000)
            || (int)$opened['dev'] !== (int)$before['dev'] || (int)$opened['ino'] !== (int)$before['ino']
            || (int)$opened['size'] !== (int)$before['size'] || is_link($path)) return null;
        $bytes = stream_get_contents($handle, $maxBytes + 1);
        $after = @fstat($handle);
        $pathAfter = @lstat($path);
        if (!is_string($bytes) || strlen($bytes) !== (int)$opened['size'] || strlen($bytes) > $maxBytes
            || !is_array($after) || (int)$after['dev'] !== (int)$opened['dev']
            || (int)$after['ino'] !== (int)$opened['ino'] || (int)$after['size'] !== (int)$opened['size']
            || is_link($path) || !is_array($pathAfter) || (int)$pathAfter['dev'] !== (int)$opened['dev']
            || (int)$pathAfter['ino'] !== (int)$opened['ino']) return null;
        return $bytes;
    } finally {
        fclose($handle);
    }
}

$denyFile = $storageDir . '/.htaccess';
if (!$error && is_link($denyFile)) {
    $error = 'فایل محافظ پوشه تصاویر معتبر نیست.';
}
if (!$error && !is_file($denyFile)) {
    $handle = @fopen($denyFile, 'x');
    if (!$handle) {
        $error = 'ایجاد محافظ پوشه تصاویر ناموفق بود.';
    } else {
        $rules = "Options -Indexes\nRequire all denied\nDeny from all\n";
        $offset = 0;
        while ($offset < strlen($rules)) {
            $written = fwrite($handle, substr($rules, $offset));
            if ($written === false || $written === 0) break;
            $offset += $written;
        }
        $ok = $offset === strlen($rules) && fflush($handle);
        fclose($handle);
        if (!$ok) {
            if (!is_link($denyFile)) @unlink($denyFile);
            $error = 'ایجاد محافظ پوشه تصاویر ناموفق بود.';
        } else {
            @chmod($denyFile, 0644);
        }
    }
}
if (!$error) {
    $rules = prepared_messages_read_small_file($denyFile, 4096);
    if (!@chmod($denyFile, 0644) || is_link($denyFile) || !is_string($rules) || strpos($rules, 'Require all denied') === false || strpos($rules, 'Deny from all') === false) {
        $error = 'محافظت از تصاویر خصوصی تأیید نشد.';
    }
}
if (!$error && !is_file($storageDir . '/index.html')) {
    $indexHandle = @fopen($storageDir . '/index.html', 'x');
    if ($indexHandle) fclose($indexHandle);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$error) {
    $csrfToken = $_POST['csrf_token'] ?? null;
    $actionInput = $_POST['action'] ?? '';
    $idInput = $_POST['id'] ?? null;
    if (!is_string($csrfToken) || !csrf_is_valid($csrfToken)) {
        $error = 'درخواست معتبر نیست؛ صفحه را تازه‌سازی کنید.';
    } elseif (!is_string($actionInput) || (!is_string($idInput) && !is_int($idInput))) {
        $error = 'ساختار اطلاعات ارسالی معتبر نیست.';
    } else {
        $action = $actionInput;
        $id = filter_var($idInput, FILTER_VALIDATE_INT);
        try {
            if ($action === 'create_draft') {
                $stmt = $pdo->prepare("INSERT INTO prepared_messages (title, body, image_filename, time_slots, is_active) VALUES ('', '', '', '[]', 0)");
                $stmt->execute();
                $newId = (int)$pdo->lastInsertId();
                $message = 'کارت خالی ایجاد شد؛ اطلاعات آن را تکمیل و ذخیره کنید.';
            }

            if ($action === 'delete' && $id) {
                $find = $pdo->prepare('SELECT image_filename FROM prepared_messages WHERE id = :id LIMIT 1');
                $find->execute(['id' => $id]);
                $found = $find->fetch(PDO::FETCH_ASSOC);
                if (!$found) throw new RuntimeException('پست موردنظر پیدا نشد.');
                $filename = (string)$found['image_filename'];
                $delete = $pdo->prepare('DELETE FROM prepared_messages WHERE id = :id');
                $delete->execute(['id' => $id]);
                if ($filename !== '' && basename($filename) === $filename) {
                    $file = realpath($storageDir . '/' . $filename);
                    $root = realpath($storageDir);
                    if ($file && $root && strpos($file, $root . DIRECTORY_SEPARATOR) === 0 && is_file($file)) @unlink($file);
                }
                $message = 'پست آماده حذف شد.';
            } elseif ($action === 'toggle' && $id) {
                $toggle = $pdo->prepare('UPDATE prepared_messages SET is_active = IF(is_active = 1, 0, 1) WHERE id = :id');
                $toggle->execute(['id' => $id]);
                $message = 'وضعیت پست تغییر کرد.';
            } elseif ($action === 'save' && $id) {
                $find = $pdo->prepare('SELECT image_filename FROM prepared_messages WHERE id = :id LIMIT 1');
                $find->execute(['id' => $id]);
                $existingFilename = $find->fetchColumn();
                if ($existingFilename === false) throw new RuntimeException('کارت موردنظر پیدا نشد.');

                $titleInput = $_POST['title'] ?? null;
                $bodyInput = $_POST['body'] ?? null;
                if (!is_string($titleInput) || !is_string($bodyInput)) throw new RuntimeException('عنوان و متن پست معتبر نیست.');
                $title = trim($titleInput);
                $body = trim($bodyInput);
                if ($title === '' || mb_strlen($title, 'UTF-8') > 180 || $body === '' || mb_strlen($body, 'UTF-8') > 10000) {
                    throw new RuntimeException('عنوان و متن پست را وارد کنید.');
                }

                $slots = $_POST['time_slots'] ?? [];
                if (!is_array($slots)) $slots = [];
                $slots = array_values(array_unique(array_filter($slots, static fn($slot) => is_string($slot) && in_array($slot, $allowedSlots, true))));
                $newFilename = '';
                $upload = $_FILES['image'] ?? null;
                if (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $uploadError = $upload['error'] ?? null;
                    $uploadTmpName = $upload['tmp_name'] ?? null;
                    $uploadSize = $upload['size'] ?? null;
                    if (!is_int($uploadError) || $uploadError !== UPLOAD_ERR_OK
                        || !is_string($uploadTmpName) || !is_int($uploadSize)
                        || !is_uploaded_file($uploadTmpName)
                        || $uploadSize < 1 || $uploadSize > 10 * 1024 * 1024) {
                        throw new RuntimeException('تصویر نامعتبر است؛ حداکثر حجم مجاز ۱۰ مگابایت است.');
                    }
                    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($uploadTmpName);
                    $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? '';
                    $info = @getimagesize($uploadTmpName);
                    if ($extension === '' || !is_array($info) || ($info['mime'] ?? '') !== $mime
                        || (int)$info[0] < 1 || (int)$info[1] < 1 || (int)$info[0] > 10000
                        || (int)$info[1] > 10000 || ((int)$info[0] * (int)$info[1]) > 20000000) {
                        throw new RuntimeException('فقط تصویر معتبر JPG، PNG یا WebP تا ۲۰ مگاپیکسل مجاز است.');
                    }
                    $newFilename = 'prepared_' . bin2hex(random_bytes(16)) . '.' . $extension;
                    $newImagePath = $storageDir . '/' . $newFilename;
                    if (!move_uploaded_file($uploadTmpName, $newImagePath)) {
                        throw new RuntimeException('ذخیره تصویر ناموفق بود.');
                    }
                    if (!@chmod($newImagePath, 0600)) {
                        if (!is_link($newImagePath) && is_file($newImagePath)) @unlink($newImagePath);
                        throw new RuntimeException('تنظیم دسترسی امن تصویر ناموفق بود؛ تصویر ذخیره نشد.');
                    }
                }

                $filename = $newFilename !== '' ? $newFilename : (string)$existingFilename;
                if ($filename === '') throw new RuntimeException('برای ذخیره پست، تصویر انتخاب کنید.');

                try {
                    $save = $pdo->prepare('UPDATE prepared_messages SET title = :title, body = :body, image_filename = :image, time_slots = :slots, is_active = 1 WHERE id = :id');
                    $save->execute([
                        'title' => $title,
                        'body' => $body,
                        'image' => $filename,
                        'slots' => json_encode($slots, JSON_UNESCAPED_UNICODE),
                        'id' => $id
                    ]);
                } catch (Throwable $saveError) {
                    if ($newFilename !== '') @unlink($storageDir . '/' . $newFilename);
                    throw $saveError;
                }

                if ($newFilename !== '' && (string)$existingFilename !== '' && basename((string)$existingFilename) === (string)$existingFilename) {
                    $old = realpath($storageDir . '/' . $existingFilename);
                    $root = realpath($storageDir);
                    if ($old && $root && strpos($old, $root . DIRECTORY_SEPARATOR) === 0 && is_file($old)) @unlink($old);
                }
                $message = 'پست آماده ذخیره شد.';
            } elseif (!in_array($action, ['delete', 'toggle', 'save'], true)) {
                throw new RuntimeException('درخواست نامعتبر است.');
            }
        } catch (Throwable $e) {
            $error = $e instanceof RuntimeException ? $e->getMessage() : 'ذخیره‌سازی انجام نشد؛ اطلاعات قبلی حفظ شد.';
            if (!($e instanceof RuntimeException)) error_log('[Prepared messages] ' . $e->getMessage());
        }
    }
}

$list = $pdo->query('SELECT id, title, body, image_filename, time_slots, is_active, created_at, updated_at FROM prepared_messages ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
?>
<section class="panel prepared-messages-panel">
    <div class="prepared-messages-heading">
        <div><h2>پست‌های آماده</h2></div>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="create_draft">
            <button class="button" type="submit">＋ افزودن پست</button>
        </form>
    </div>
    <?php if ($message !== ''): ?><div class="success"><?= e($message) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="notice"><?= e($error) ?></div><?php endif; ?>

    <?php if (!$list): ?>
        <div class="prepared-message-empty">هنوز پستی نساخته‌اید. برای ایجاد اولین کارت روی «افزودن پست» بزنید.</div>
    <?php else: ?>
        <div class="prepared-messages-grid">
        <?php foreach ($list as $item):
            $id = (int)$item['id'];
            $selectedSlots = json_decode((string)($item['time_slots'] ?? '[]'), true);
            if (!is_array($selectedSlots)) $selectedSlots = [];
        ?>
            <article class="prepared-message-card" id="prepared-message-<?= $id ?>">
                <div class="prepared-message-card-head"><strong>پست شماره <?= $id ?></strong><form method="post" id="prepared-delete-<?= $id ?>" class="prepared-message-delete-form" data-app-confirm="این پست حذف شود؟"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $id ?>"><button class="prepared-message-delete" type="submit" aria-label="حذف پست" title="حذف پست" ><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3m-9 0 1 13h10l1-13M10 11v5m4-5v5"/></svg></button></form></div>
                <form method="post" enctype="multipart/form-data" class="prepared-message-card-form">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <label for="prepared-title-<?= $id ?>">عنوان</label>
                    <input id="prepared-title-<?= $id ?>" name="title" maxlength="180" required value="<?= e((string)$item['title']) ?>" placeholder="مثلاً صبح بخیر">
                    <label for="prepared-body-<?= $id ?>">متن پیام</label>
                    <textarea id="prepared-body-<?= $id ?>" name="body" rows="5" maxlength="10000" required placeholder="متن پیام را وارد کنید..."><?= e((string)$item['body']) ?></textarea>
                    <label for="prepared-image-<?= $id ?>">تصویر پست</label>
                    <?php if ((string)$item['image_filename'] !== ''): ?>
                        <img class="prepared-message-card-image" src="modules/prepared-messages/image.php?id=<?= $id ?>&amp;v=<?= rawurlencode((string)$item['updated_at']) ?>" alt="تصویر پست">
                    <?php else: ?>
                        <label class="prepared-message-image-placeholder" for="prepared-image-<?= $id ?>">＋ انتخاب تصویر</label>
                    <?php endif; ?>
                    <input class="prepared-message-file-input" id="prepared-image-<?= $id ?>" name="image" type="file" accept="image/jpeg,image/png,image/webp" <?= (string)$item['image_filename'] === '' ? 'required' : '' ?>><label class="prepared-message-file-trigger" for="prepared-image-<?= $id ?>">انتخاب تصویر</label>
                    <div class="prepared-message-times">
                        <span>زمان‌های موردنظر</span>
                        <div class="prepared-message-time-options">
                        <?php foreach ($slotLabels as $slot => $label): ?>
                            <label><input type="checkbox" name="time_slots[]" value="<?= e($slot) ?>" <?= in_array($slot, $selectedSlots, true) ? 'checked' : '' ?>><span><?= e($label) ?></span></label>
                        <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="prepared-message-card-actions">
                        <button class="button" type="submit">ذخیره پست</button>
                        <?php if ((string)$item['image_filename'] !== ''): ?><button class="button-small" type="submit" form="prepared-toggle-<?= $id ?>">غیرفعال/فعال</button><?php endif; ?>
                    </div>
                </form>
                <form method="post" id="prepared-toggle-<?= $id ?>" hidden>
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $id ?>">
                </form>
            </article>
        <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
