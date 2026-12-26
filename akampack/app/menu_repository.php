<?php
declare(strict_types=1);

require_once __DIR__ . '/content_renderer.php';
require_once __DIR__ . '/media_repository.php';

function cms_menu_repository_notify_multilingual(PDO $pdo): void
{
    if (function_exists('cms_multilingual_queue_shared_refresh')) {
        try {
            cms_multilingual_queue_shared_refresh($pdo);
        } catch (Throwable $exception) {
            error_log('Multilingual menu refresh queue failed: ' . $exception->getMessage());
        }
    }
}


function cms_menu_repository_site_sync_touch(PDO $pdo, int $menuId): void
{
    if (!function_exists('cms_site_sync_record_change') || $menuId < 1) return;
    $query = $pdo->prepare('SELECT slug FROM site_menus WHERE id=:id LIMIT 1');
    $query->execute(['id'=>$menuId]);
    $slug = $query->fetchColumn();
    if (is_string($slug) && $slug !== '') cms_site_sync_record_change($pdo,'menus',$slug,'active');
}

/** Validate a human-readable menu label. */
function cms_menu_name_validate(mixed $value): string
{
    if (!is_string($value) || preg_match('//u', $value) !== 1
        || trim($value) === '' || strlen(trim($value)) > 360
        || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
        throw new InvalidArgumentException('نام فهرست معتبر نیست.');
    }
    return trim($value);
}

/** Keep menu identifiers predictable and URL-independent. */
function cms_menu_slug_validate(mixed $value): string
{
    if (!is_string($value) || preg_match('/\A[a-z][a-z0-9_-]{2,63}\z/D', $value) !== 1) {
        throw new InvalidArgumentException('شناسه فهرست باید با حرف لاتین آغاز شود و فقط حروف کوچک، عدد، خط تیره و زیرخط داشته باشد.');
    }
    return $value;
}

/** Permit only local absolute paths, safe fragments, and credential-free HTTPS URLs. */
function cms_menu_url_validate(mixed $value): string
{
    if (!is_string($value) || $value === '' || strlen($value) > 2048
        || preg_match('/[\x00-\x20\x7F\\\\]/', $value) === 1) {
        throw new InvalidArgumentException('نشانی پیوند معتبر نیست.');
    }
    if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
        return $value;
    }
    if (preg_match('/\A#[A-Za-z0-9_.:-]{1,200}\z/D', $value) === 1) {
        return $value;
    }
    try {
        $parts = parse_url($value);
    } catch (ValueError) {
        $parts = false;
    }
    if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || !isset($parts['host']) || $parts['host'] === ''
        || filter_var($value, FILTER_VALIDATE_URL) === false
        || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))
        || isset($parts['user']) || isset($parts['pass'])) {
        throw new InvalidArgumentException('فقط پیوند داخلی یا نشانی HTTPS معتبر مجاز است.');
    }
    return $value;
}

/** Detect the optional menu appearance columns without breaking older installations. */
function cms_menu_repository_appearance_ready(PDO $pdo): bool
{
    try {
        $statement = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_menus'
               AND COLUMN_NAME IN ('template_key', 'overlay_enabled', 'sticky_enabled')"
        );
        return (int) $statement->fetchColumn() === 3;
    } catch (Throwable $exception) {
        error_log('Optional menu appearance schema check failed: ' . get_class($exception));
        return false;
    }
}

/** Normalize legacy or externally modified appearance flags before admin/public use. */
function cms_menu_repository_normalize_appearance(array $menu): array
{
    $overlay = (int) ($menu['overlay_enabled'] ?? 0) === 1;
    $sticky = (int) ($menu['sticky_enabled'] ?? 0) === 1;
    if ($overlay && $sticky) {
        $overlay = false;
        $sticky = false;
    }
    $menu['overlay_enabled'] = $overlay ? 1 : 0;
    $menu['sticky_enabled'] = $sticky ? 1 : 0;
    return $menu;
}

/** Return menus with item counts for the admin library. */
function cms_menu_repository_list(PDO $pdo): array
{
    return $pdo->query(
        'SELECT m.id, m.name, m.slug, m.status, m.updated_at, COUNT(i.id) AS item_count
         FROM site_menus m LEFT JOIN site_menu_items i ON i.menu_id = m.id
         GROUP BY m.id, m.name, m.slug, m.status, m.updated_at
         ORDER BY m.name ASC, m.id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);
}

/** Find one menu and its ordered items. */
function cms_menu_repository_find(PDO $pdo, int $menuId): ?array
{
    if ($menuId < 1) {
        return null;
    }
    $menuColumns = cms_menu_repository_appearance_ready($pdo)
        ? 'id, name, slug, status, custom_html, template_key, overlay_enabled, sticky_enabled, created_at, updated_at'
        : "id, name, slug, status, custom_html, 'classic' AS template_key, 0 AS overlay_enabled, 0 AS sticky_enabled, created_at, updated_at";
    $menuQuery = $pdo->prepare('SELECT ' . $menuColumns . ' FROM site_menus WHERE id = :id');
    $menuQuery->execute(['id' => $menuId]);
    $menu = $menuQuery->fetch(PDO::FETCH_ASSOC);
    if (!is_array($menu)) {
        return null;
    }
    $menu = cms_menu_repository_normalize_appearance($menu);
    $items = $pdo->prepare(
        'SELECT id, parent_id, title, link_type, content_id, url, target, status, sort_order
         FROM site_menu_items WHERE menu_id = :menu_id
         ORDER BY sort_order ASC, id ASC'
    );
    $items->execute(['menu_id' => $menuId]);
    $menu['items'] = $items->fetchAll(PDO::FETCH_ASSOC);
    return $menu;
}

/** Create a menu without accepting caller-supplied SQL identifiers. */
function cms_menu_repository_create(PDO $pdo, mixed $name, mixed $slug): int
{
    $name = cms_menu_name_validate($name);
    $slug = cms_menu_slug_validate($slug);
    $statement = $pdo->prepare(
        "INSERT INTO site_menus (name, slug, status) VALUES (:name, :slug, 'draft')"
    );
    $statement->execute(['name' => $name, 'slug' => $slug]);
    $lookup = $pdo->prepare('SELECT id FROM site_menus WHERE slug = :slug LIMIT 1');
    $lookup->execute(['slug' => $slug]);
    $menuId = filter_var($lookup->fetchColumn(), FILTER_VALIDATE_INT);
    if (!is_int($menuId) || $menuId < 1) {
        throw new RuntimeException('منو ایجاد شد اما شناسه آن از پایگاه داده قابل بازیابی نیست.');
    }
    cms_menu_repository_notify_multilingual($pdo);
    if (function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo,'menus',$slug,'active');
    return $menuId;
}

/** Publish or return a menu to draft state. */
function cms_menu_repository_set_status(PDO $pdo, int $menuId, mixed $status): bool
{
    if ($menuId < 1 || !is_string($status) || !in_array($status, ['draft', 'published'], true)) {
        throw new InvalidArgumentException('وضعیت فهرست معتبر نیست.');
    }
    $statement = $pdo->prepare('UPDATE site_menus SET status = :status WHERE id = :id');
    $statement->execute(['status' => $status, 'id' => $menuId]);
    if ($statement->rowCount() > 0) {
        cms_menu_repository_notify_multilingual($pdo);
        cms_menu_repository_site_sync_touch($pdo,$menuId);
        return true;
    }
    $exists = $pdo->prepare('SELECT 1 FROM site_menus WHERE id = :id');
    $exists->execute(['id' => $menuId]);
    $found = $exists->fetchColumn() !== false;
    if ($found) { cms_menu_repository_notify_multilingual($pdo); cms_menu_repository_site_sync_touch($pdo,$menuId); }
    return $found;
}

/** Add a validated menu item and ensure its optional parent belongs to the same menu. */
function cms_menu_repository_add_item(
    PDO $pdo,
    int $menuId,
    mixed $title,
    mixed $url,
    mixed $target,
    mixed $parentId = null,
    mixed $linkType = 'static',
    mixed $contentId = null
): int {
    if ($menuId < 1 || !is_string($title) || preg_match('//u', $title) !== 1
        || trim($title) === '' || strlen(trim($title)) > 360
        || preg_match('/[\x00-\x1F\x7F]/', $title) === 1
        || !is_string($target) || !in_array($target, ['_self', '_blank'], true)) {
        throw new InvalidArgumentException('عنوان یا تنظیمات پیوند معتبر نیست.');
    }
    if (!is_string($linkType) || !in_array($linkType, ['static', 'dynamic'], true)) {
        throw new InvalidArgumentException('نوع پیوند معتبر نیست.');
    }
    $content = null;
    if ($linkType === 'dynamic') {
        $content = filter_var($contentId, FILTER_VALIDATE_INT);
        if (!$content || $content < 1) throw new InvalidArgumentException('برای پیوند پویا یک برگه انتخاب کنید.');
        $page = $pdo->prepare("SELECT slug FROM content_items WHERE id = :id AND content_type = 'page' AND status = 'published'");
        $page->execute(['id' => $content]);
        $pageSlug = $page->fetchColumn();
        if (!is_string($pageSlug)) throw new InvalidArgumentException('برگه انتخاب‌شده منتشرشده یا معتبر نیست.');
        $url = '/page/' . rawurlencode($pageSlug) . '/';
    } else {
        if ($contentId !== null && $contentId !== '') throw new InvalidArgumentException('پیوند ثابت نباید شناسه برگه داشته باشد.');
        $url = cms_menu_url_validate($url);
    }
    $parent = null;
    if ($parentId !== null && $parentId !== '') {
        $parent = filter_var($parentId, FILTER_VALIDATE_INT);
        if (!$parent || $parent < 1) {
            throw new InvalidArgumentException('والد پیوند معتبر نیست.');
        }
        $parentQuery = $pdo->prepare(
            'SELECT id, parent_id FROM site_menu_items WHERE id = :id AND menu_id = :menu_id'
        );
        $parentQuery->execute(['id' => $parent, 'menu_id' => $menuId]);
        $parentRow = $parentQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($parentRow)) {
            throw new InvalidArgumentException('والد پیوند باید از همین فهرست انتخاب شود.');
        }
        $depth = 1;
        $cursor = $parentRow;
        while ($cursor['parent_id'] !== null) {
            $depth++;
            if ($depth >= 4) {
                throw new InvalidArgumentException('حداکثر عمق زیرپیوندها سه سطح است.');
            }
            $next = $pdo->prepare(
                'SELECT id, parent_id FROM site_menu_items WHERE id = :id AND menu_id = :menu_id'
            );
            $next->execute(['id' => (int) $cursor['parent_id'], 'menu_id' => $menuId]);
            $cursor = $next->fetch(PDO::FETCH_ASSOC);
            if (!is_array($cursor)) {
                throw new RuntimeException('ساختار والدهای فهرست ناسازگار است.');
            }
        }
    }
    $nextOrder = $pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM site_menu_items WHERE menu_id = :menu_id');
    $nextOrder->execute(['menu_id' => $menuId]);
    if ($parent !== null && $depth >= 3) {
        throw new InvalidArgumentException('حداکثر عمق زیرپیوندها سه سطح است.');
    }
    $statement = $pdo->prepare(
        "INSERT INTO site_menu_items (menu_id, parent_id, title, link_type, content_id, url, target, status, sort_order)
         VALUES (:menu_id, :parent_id, :title, :link_type, :content_id, :url, :target, 'active', :sort_order)"
    );
    $statement->execute([
        'menu_id' => $menuId,
        'parent_id' => $parent,
        'title' => trim($title),
        'link_type' => $linkType,
        'content_id' => $content,
        'url' => $url,
        'target' => $target,
        'sort_order' => (int) $nextOrder->fetchColumn(),
    ]);
    cms_menu_repository_notify_multilingual($pdo);
    cms_menu_repository_site_sync_touch($pdo,$menuId);
    return (int) $pdo->lastInsertId();
}

/** Update editable fields without permitting cross-menu moves or arbitrary URL schemes. */
function cms_menu_repository_update_item(
    PDO $pdo,
    int $menuId,
    int $itemId,
    mixed $title,
    mixed $url,
    mixed $target,
    mixed $status,
    mixed $sortOrder,
    mixed $linkType = 'static',
    mixed $contentId = null
): bool {
    if ($menuId < 1 || $itemId < 1 || !is_string($title)
        || preg_match('//u', $title) !== 1 || trim($title) === ''
        || strlen(trim($title)) > 360 || preg_match('/[\x00-\x1F\x7F]/', $title) === 1
        || !is_string($target) || !in_array($target, ['_self', '_blank'], true)
        || !is_string($status) || !in_array($status, ['active', 'disabled'], true)) {
        throw new InvalidArgumentException('اطلاعات پیوند معتبر نیست.');
    }
    if (!is_string($linkType) || !in_array($linkType, ['static', 'dynamic'], true)) {
        throw new InvalidArgumentException('نوع پیوند معتبر نیست.');
    }
    $content = null;
    if ($linkType === 'dynamic') {
        $content = filter_var($contentId, FILTER_VALIDATE_INT);
        if (!$content || $content < 1) throw new InvalidArgumentException('برای پیوند پویا یک برگه انتخاب کنید.');
        $page = $pdo->prepare("SELECT slug FROM content_items WHERE id = :id AND content_type = 'page' AND status = 'published'");
        $page->execute(['id' => $content]);
        $pageSlug = $page->fetchColumn();
        if (!is_string($pageSlug)) throw new InvalidArgumentException('برگه انتخاب‌شده منتشرشده یا معتبر نیست.');
        $url = '/page/' . rawurlencode($pageSlug) . '/';
    } else {
        if ($contentId !== null && $contentId !== '') throw new InvalidArgumentException('پیوند ثابت نباید شناسه برگه داشته باشد.');
        $url = cms_menu_url_validate($url);
    }
    $order = filter_var($sortOrder, FILTER_VALIDATE_INT);
    if ($order === false || $order < 0 || $order > 1000000) {
        throw new InvalidArgumentException('ترتیب پیوند باید عددی بین صفر تا یک میلیون باشد.');
    }
    $statement = $pdo->prepare(
        'UPDATE site_menu_items
         SET title = :title, link_type = :link_type, content_id = :content_id, url = :url, target = :target, status = :status, sort_order = :sort_order
         WHERE id = :id AND menu_id = :menu_id'
    );
    $statement->execute([
        'title' => trim($title), 'link_type' => $linkType, 'content_id' => $content, 'url' => $url, 'target' => $target,
        'status' => $status, 'sort_order' => $order, 'id' => $itemId, 'menu_id' => $menuId,
    ]);
    if ($statement->rowCount() > 0) {
        cms_menu_repository_notify_multilingual($pdo);
        cms_menu_repository_site_sync_touch($pdo,$menuId);
        return true;
    }
    $exists = $pdo->prepare('SELECT 1 FROM site_menu_items WHERE id = :id AND menu_id = :menu_id');
    $exists->execute(['id' => $itemId, 'menu_id' => $menuId]);
    $found = $exists->fetchColumn() !== false;
    if ($found) { cms_menu_repository_notify_multilingual($pdo); cms_menu_repository_site_sync_touch($pdo,$menuId); }
    return $found;
}

/** Remove one item only when it belongs to the requested menu. */
function cms_menu_repository_delete_item(PDO $pdo, int $menuId, int $itemId): bool
{
    if ($menuId < 1 || $itemId < 1) {
        return false;
    }
    $children = $pdo->prepare('SELECT COUNT(*) FROM site_menu_items WHERE parent_id = :id AND menu_id = :menu_id');
    $children->execute(['id' => $itemId, 'menu_id' => $menuId]);
    if ((int) $children->fetchColumn() > 0) {
        throw new InvalidArgumentException('ابتدا زیرپیوندهای این مورد را حذف یا جابه‌جا کنید.');
    }
    $statement = $pdo->prepare('DELETE FROM site_menu_items WHERE id = :id AND menu_id = :menu_id');
    $statement->execute(['id' => $itemId, 'menu_id' => $menuId]);
    $deleted = $statement->rowCount() === 1;
    if ($deleted) { cms_menu_repository_notify_multilingual($pdo); cms_menu_repository_site_sync_touch($pdo,$menuId); }
    return $deleted;
}

/** Delete a menu; its items are removed by the declared foreign-key cascade. */
function cms_menu_repository_delete(PDO $pdo, int $menuId): bool
{
    if ($menuId < 1) {
        return false;
    }
    $slugQuery = $pdo->prepare('SELECT slug FROM site_menus WHERE id=:id LIMIT 1');
    $slugQuery->execute(['id'=>$menuId]); $deletedSlug = $slugQuery->fetchColumn();
    $statement = $pdo->prepare('DELETE FROM site_menus WHERE id = :id');
    $statement->execute(['id' => $menuId]);
    $deleted = $statement->rowCount() === 1;
    if ($deleted) {
        cms_menu_repository_notify_multilingual($pdo);
        if (is_string($deletedSlug) && function_exists('cms_site_sync_record_change')) cms_site_sync_record_change($pdo,'menus',$deletedSlug,'deleted');
    }
    return $deleted;
}


/** Save a bounded, script-free custom HTML fragment for the selected menu. */
function cms_menu_repository_update_html(PDO $pdo, int $menuId, mixed $html): bool
{
    if ($menuId < 1) {
        throw new InvalidArgumentException('شناسه منو معتبر نیست؛ صفحه را تازه‌سازی کنید.');
    }
    if (!is_string($html) || strlen($html) > 524288 || preg_match('//u', is_string($html) ? $html : '') !== 1) {
        throw new InvalidArgumentException('کد HTML منو خالی، بیش‌ازحد بزرگ یا دارای نویسه نامعتبر است.');
    }
    if (preg_match('/<\s*(?:script|iframe|object|embed|form|input|base|meta)\b|javascript\s*:/i', $html) === 1) {
        throw new InvalidArgumentException('کد منو شامل تگ یا نشانی اجرایی غیرمجاز است. تگ‌های script، iframe، form و input و نشانی javascript مجاز نیستند.');
    }
    $html = cms_content_render_sanitize_html($html, true);
    if (strlen($html) > 524288) throw new InvalidArgumentException('HTML منو پس از پاک‌سازی از حد مجاز بزرگ‌تر است.');
    if (!$pdo->inTransaction()) {
        throw new InvalidArgumentException('ذخیره HTML منو باید در تراکنش انجام شود.');
    }
    cms_media_repository_lock_content_references($pdo, ['next_source' => ['custom_html' => $html]]);
    $statement = $pdo->prepare('UPDATE site_menus SET custom_html = :html WHERE id = :id');
    $statement->execute(['html' => $html, 'id' => $menuId]);
    if ($statement->rowCount() > 0) {
        cms_menu_repository_notify_multilingual($pdo);
        cms_menu_repository_site_sync_touch($pdo,$menuId);
        return true;
    }
    $exists = $pdo->prepare('SELECT 1 FROM site_menus WHERE id = :id');
    $exists->execute(['id' => $menuId]);
    return $exists->fetchColumn() !== false;
}

/** Load one published menu and only its active, already ordered navigation items. */
function cms_menu_repository_find_published_by_slug(PDO $pdo, string $slug): ?array
{
    if (preg_match('/\\A[a-z][a-z0-9_-]{2,63}\\z/D', $slug) !== 1) {
        throw new InvalidArgumentException('شناسه فهرست عمومی معتبر نیست.');
    }
    $menuColumns = cms_menu_repository_appearance_ready($pdo)
        ? 'id, name, slug, custom_html, template_key, overlay_enabled, sticky_enabled'
        : "id, name, slug, custom_html, 'classic' AS template_key, 0 AS overlay_enabled, 0 AS sticky_enabled";
    $statement = $pdo->prepare(
        'SELECT ' . $menuColumns . " FROM site_menus WHERE slug = :slug AND status = 'published' LIMIT 1"
    );
    $statement->execute(['slug' => $slug]);
    $menu = $statement->fetch(PDO::FETCH_ASSOC);
    if (!is_array($menu)) {
        return null;
    }
    $menu = cms_menu_repository_normalize_appearance($menu);
    $items = $pdo->prepare(
        "SELECT i.id, i.parent_id, i.title, i.link_type,
                CASE WHEN i.link_type = 'dynamic' THEN CONCAT('/', p.slug, '/') ELSE i.url END AS url,
                i.target, i.sort_order
         FROM site_menu_items i
         LEFT JOIN content_items p ON p.id = i.content_id AND p.content_type = 'page' AND p.status = 'published'
         WHERE i.menu_id = :menu_id AND i.status = 'active'
           AND (i.link_type = 'static' OR p.id IS NOT NULL)
         ORDER BY i.sort_order ASC, i.id ASC"
    );
    $items->execute(['menu_id' => (int) $menu['id']]);
    $menu['items'] = $items->fetchAll(PDO::FETCH_ASSOC);
    return $menu;
}


/** List only published menus for public-facing settings selectors. */
function cms_menu_repository_list_published(PDO $pdo): array
{
    $templateColumn = cms_menu_repository_appearance_ready($pdo) ? 'template_key' : "'classic' AS template_key";
    return $pdo->query(
        'SELECT id, name, slug, ' . $templateColumn . " FROM site_menus
         WHERE status = 'published' ORDER BY name ASC, id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
}
