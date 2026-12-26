<?php
declare(strict_types=1);

require_once __DIR__ . '/content_transfer.php';
require_once __DIR__ . '/content_repository.php';
require_once __DIR__ . '/content_renderer.php';
require_once __DIR__ . '/media_repository.php';
require_once __DIR__ . '/menu_repository.php';
require_once __DIR__ . '/settings_repository.php';

/** Convert a decoded JSON tree to the associative shape used by CMS repositories. */
function cms_admin_transfer_to_array(mixed $value): mixed
{
    if ($value instanceof stdClass) {
        $out = [];
        foreach (get_object_vars($value) as $key => $child) $out[$key] = cms_admin_transfer_to_array($child);
        return $out;
    }
    if (is_array($value)) return array_map('cms_admin_transfer_to_array', $value);
    return $value;
}

/** Resolve every portable media descriptor before any destination content is written. */
function cms_admin_transfer_resolve_document(PDO $pdo, array $document): array
{
    if (isset($document['featured_image']) && is_array($document['featured_image'])) {
        $resolved = cms_media_repository_resolve_transfer_media($pdo, (object) $document['featured_image'], 'content.document.featured_image');
        $document['featured_image'] = ['id' => $resolved['public_id'], 'url' => $resolved['url'], 'alt_text' => $resolved['alt_text']];
    }
    foreach (($document['sections'] ?? []) as $index => $section) {
        if (!is_array($section)) continue;
        foreach (['image_url' => 'section_image', 'video_url' => 'video', 'video_poster' => 'video_poster'] as $field => $role) {
            if (!isset($section[$field]) || !is_array($section[$field])) continue;
            $resolved = cms_media_repository_resolve_transfer_media($pdo, (object) $section[$field], 'content.document.sections[' . $index . '].' . $field);
            if (($resolved['role'] ?? '') !== $role) throw new CmsMediaTransferResolutionException('media.role_mismatch', 'content.document.sections[' . $index . '].' . $field, 'نقش رسانه با محل استفاده سازگار نیست.');
            $section[$field] = $resolved['url'];
        }
        $document['sections'][$index] = $section;
    }
    return $document;
}

/** Resolve article category descriptors by exact name, slug and description. */
function cms_admin_transfer_resolve_categories(PDO $pdo, array $categories): array
{
    $ids = [];
    foreach ($categories as $index => $category) {
        if (!is_array($category)) throw new InvalidArgumentException('دسته‌بندی انتقالی معتبر نیست.');
        $query = $pdo->prepare(
            'SELECT id FROM content_categories WHERE name = :name AND slug = :slug AND COALESCE(description, \'\') = :description LIMIT 2'
        );
        $query->execute([
            'name' => $category['name'],
            'slug' => $category['slug'],
            'description' => $category['description'],
        ]);
        $matches = $query->fetchAll(PDO::FETCH_COLUMN);
        if (count($matches) !== 1) {
            throw new CmsMediaTransferResolutionException(
                count($matches) > 1 ? 'category.ambiguous' : 'category.not_found',
                'content.categories[' . $index . ']',
                'دسته‌بندی با مشخصات دقیق فایل در مقصد پیدا نشد یا یکتا نیست.'
            );
        }
        $ids[] = (int) $matches[0];
    }
    return $ids;
}

/** Build the portable menu envelope without exposing source database identifiers. */
function cms_admin_transfer_export_menu(PDO $pdo, int $menuId): string
{
    $menu = cms_menu_repository_find($pdo, $menuId);
    if (!is_array($menu)) throw new RuntimeException('Menu was not found.');
    $idsToRefs = [];
    foreach ($menu['items'] as $index => $item) $idsToRefs[(string) $item['id']] = 'item-' . ($index + 1);
    $menuHtml = (string) ($menu['custom_html'] ?? '');
    if (strlen($menuHtml) > 524288 || preg_match('//u', $menuHtml) !== 1) throw new CmsMediaTransferResolutionException('menu.html_invalid', 'content.custom_html', 'HTML سفارشی منو خارج از محدوده مجاز است.');
    if (!class_exists(DOMDocument::class) || !hash_equals($menuHtml, cms_content_render_sanitize_html($menuHtml, true))) throw new CmsMediaTransferResolutionException('menu.html_policy', 'content.custom_html', 'HTML منوی مبدأ با قواعد امنیتی مقصد سازگار نیست.');
    if (preg_match('/<(?:img|video|audio|source|picture|iframe)\\b|url\\s*\\(/i', $menuHtml) === 1) {
        throw new CmsMediaTransferResolutionException('media.html_embedded_unsupported', 'content.custom_html', 'HTML سفارشی منو رسانه جاسازی‌شده دارد و برای جلوگیری از انتقال نشانی نصب مبدأ پذیرفته نشد.');
    }
    $items = [];
    foreach ($menu['items'] as $item) {
        $parentId = $item['parent_id'] ?? null;
        $link = ['kind' => 'static', 'url' => (string) $item['url']];
        if (($item['link_type'] ?? 'static') === 'dynamic') {
            $page = $pdo->prepare("SELECT slug FROM content_items WHERE id = :id AND content_type = 'page' AND status = 'published' LIMIT 1");
            $page->execute(['id' => (int) ($item['content_id'] ?? 0)]);
            $slug = $page->fetchColumn();
            if (!is_string($slug)) throw new RuntimeException('A dynamic menu page reference is unavailable.');
            $link = ['kind' => 'page', 'slug' => $slug];
        }
        $items[] = [
            'ref' => $idsToRefs[(string) $item['id']],
            'parent_ref' => $parentId === null ? null : ($idsToRefs[(string) $parentId] ?? null),
            'title' => (string) $item['title'],
            'link' => $link,
            'target' => (string) $item['target'],
            'status' => (string) $item['status'],
            'sort_order' => (int) $item['sort_order'],
        ];
    }
    $payload = [
        'metadata' => ['name' => (string) $menu['name'], 'slug' => (string) $menu['slug'], 'status' => (string) $menu['status']],
        'items' => $items,
        'custom_html' => $menuHtml,
        'appearance' => [
            'template_key' => (string) ($menu['template_key'] ?? 'classic'),
            'overlay_enabled' => (bool) ($menu['overlay_enabled'] ?? false),
            'sticky_enabled' => (bool) ($menu['sticky_enabled'] ?? false),
        ],
    ];
    return json_encode([
        'format' => 'kaveh-admin-transfer', 'format_version' => 1, 'content_type' => 'menu',
        'exported_at' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format(DateTimeInterface::ATOM),
        'content' => $payload,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/** Build the portable footer envelope; never include unrelated site settings. */
function cms_admin_transfer_export_footer(PDO $pdo): string
{
    $ready = cms_settings_repository_navigation_appearance_ready($pdo);
    $row = $pdo->query($ready
        ? 'SELECT footer_html, footer_menu_slug FROM site_settings WHERE id = 1'
        : 'SELECT footer_html FROM site_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    $footerHtml = is_array($row) && is_string($row['footer_html'] ?? null) ? $row['footer_html'] : '';
    if (strlen($footerHtml) > 524288 || preg_match('//u', $footerHtml) !== 1) throw new CmsMediaTransferResolutionException('footer.html_invalid', 'content.html', 'HTML فوتر خارج از محدوده مجاز است.');
    if (!class_exists(DOMDocument::class) || !hash_equals($footerHtml, cms_content_render_sanitize_html($footerHtml, true))) throw new CmsMediaTransferResolutionException('footer.html_policy', 'content.html', 'HTML فوتر مبدأ با قواعد امنیتی مقصد سازگار نیست.');
    if (preg_match('/<(?:img|video|audio|source|picture|iframe)\\b|url\\s*\\(/i', $footerHtml) === 1) {
        throw new CmsMediaTransferResolutionException('media.html_embedded_unsupported', 'content.html', 'HTML فوتر رسانه جاسازی‌شده دارد و برای جلوگیری از انتقال نشانی نصب مبدأ پذیرفته نشد.');
    }
    $payload = [
        'html' => $footerHtml,
        'footer_menu_slug' => $ready && is_array($row) && is_string($row['footer_menu_slug'] ?? null) ? $row['footer_menu_slug'] : null,
    ];
    return json_encode([
        'format' => 'kaveh-admin-transfer', 'format_version' => 1, 'content_type' => 'footer',
        'exported_at' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format(DateTimeInterface::ATOM),
        'content' => $payload,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/** Strictly validate menu/footer transfer envelopes. */
function cms_admin_transfer_validate_admin_json(string $json, string $type): array
{
    $errors = [];
    if (!in_array($type, ['menu', 'footer'], true) || $json === '' || strlen($json) > CMS_CONTENT_TRANSFER_MAX_BYTES || preg_match('//u', $json) !== 1) {
        $errors[] = cms_content_transfer_issue('json.input_invalid', '$', 'کد انتقال خالی، بیش‌ازحد بزرگ یا نامعتبر است.', 'کد کامل JSON را دوباره کپی و پیست کنید.');
    } else {
        try { $root = json_decode($json, false, CMS_CONTENT_TRANSFER_MAX_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING); }
        catch (JsonException) { $root = null; $errors[] = cms_content_transfer_issue('json.malformed', '$', 'ساختار JSON خراب است.', 'کد را بدون حذف یا اضافه‌شدن نویسه‌ها دوباره پیست کنید.'); }
        if ($root instanceof stdClass) {
            $nodes = 0;
            cms_content_transfer_walk($root, chr(36), 0, $nodes, $errors);
            if (($root->format ?? null) !== 'kaveh-admin-transfer' || ($root->format_version ?? null) !== 1 || ($root->content_type ?? null) !== $type || !cms_content_transfer_timestamp_is_valid($root->exported_at ?? null)) {
                $errors[] = cms_content_transfer_issue('envelope.invalid', '$', 'قالب یا نوع کد انتقال با بخش مقصد سازگار نیست.', 'کد مخصوص همین بخش را از نصب مبدأ دریافت کنید.');
            }
            $payload = $root->content ?? null;
            if (!$payload instanceof stdClass) $errors[] = cms_content_transfer_issue('schema.type', 'content', 'بخش content باید شیء JSON باشد.', 'ساختار content را اصلاح کنید.');
            elseif ($type === 'footer') {
                cms_content_transfer_check_keys($payload, ['html','footer_menu_slug'], ['html','footer_menu_slug'], 'content', $errors);
                if (!is_string($payload->html ?? null) || strlen($payload->html) > 524288 || preg_match('//u', is_string($payload->html ?? null) ? $payload->html : '') !== 1) $errors[] = cms_content_transfer_issue('footer.html_invalid', 'content.html', 'HTML فوتر باید متن UTF-8 و حداکثر ۵۱۲ کیلوبایت باشد.', 'HTML فوتر را اصلاح کنید.');
                if (($payload->footer_menu_slug ?? null) !== null && (!is_string($payload->footer_menu_slug) || preg_match('/\A[a-z][a-z0-9_-]{2,63}\z/D', $payload->footer_menu_slug) !== 1)) $errors[] = cms_content_transfer_issue('footer.menu_invalid', 'content.footer_menu_slug', 'شناسه منوی فوتر معتبر نیست.', 'شناسه منوی منتشرشده را بررسی کنید.');
            } else {
                cms_content_transfer_check_keys($payload, ['metadata','items','custom_html','appearance'], ['metadata','items','custom_html','appearance'], 'content', $errors);
                if (!(($payload->metadata ?? null) instanceof stdClass) || !(($payload->appearance ?? null) instanceof stdClass) || !is_array($payload->items) || !array_is_list($payload->items) || count($payload->items) > 500 || !is_string($payload->custom_html ?? null) || strlen($payload->custom_html) > 524288) {
                    $errors[] = cms_content_transfer_issue('menu.payload_invalid', 'content', 'ساختار منو یا تعداد پیوندها معتبر نیست.', 'قالب منو را مطابق نسخه اول اصلاح کنید.');
                } else {
                    cms_content_transfer_check_keys($payload->metadata, ['name','slug','status'], ['name','slug','status'], 'content.metadata', $errors);
                    cms_content_transfer_check_keys($payload->appearance, ['template_key','overlay_enabled','sticky_enabled'], ['template_key','overlay_enabled','sticky_enabled'], 'content.appearance', $errors);
                    if (!is_string($payload->metadata->name ?? null) || cms_content_transfer_unicode_length((string) ($payload->metadata->name ?? '')) > 120 || !is_string($payload->metadata->slug ?? null) || !is_string($payload->metadata->status ?? null) || !in_array($payload->metadata->status, ['draft','published'], true) || !is_string($payload->appearance->template_key ?? null) || strlen($payload->appearance->template_key) > 24 || preg_match('/\\A[a-z0-9_-]+\\z/D', $payload->appearance->template_key) !== 1 || !is_bool($payload->appearance->overlay_enabled ?? null) || !is_bool($payload->appearance->sticky_enabled ?? null) || ($payload->appearance->overlay_enabled && $payload->appearance->sticky_enabled)) $errors[] = cms_content_transfer_issue('menu.metadata_invalid', 'content.metadata', 'اطلاعات یا تنظیمات نمایش منو معتبر نیست.', 'نام، شناسه و تنظیمات نمایش منو را بررسی کنید.');
                    $seen = [];
                    foreach ($payload->items as $i => $item) {
                        $path = 'content.items[' . $i . ']';
                        if (!$item instanceof stdClass) { $errors[] = cms_content_transfer_issue('schema.type', $path, 'پیوند منو باید شیء JSON باشد.', 'ساختار پیوند را اصلاح کنید.'); continue; }
                        cms_content_transfer_check_keys($item, ['ref','parent_ref','title','link','target','status','sort_order'], ['ref','parent_ref','title','link','target','status','sort_order'], $path, $errors);
                        if (!is_string($item->ref ?? null) || preg_match('/\Aitem-[1-9][0-9]{0,2}\z/D', $item->ref) !== 1 || isset($seen[$item->ref])) $errors[] = cms_content_transfer_issue('menu.item_ref_invalid', $path . '.ref', 'شناسه داخلی پیوند تکراری یا نامعتبر است.', 'شناسه‌های item را یکتا کنید.');
                        else $seen[$item->ref] = $item;
                        if (!is_string($item->title ?? null) || trim($item->title) === '' || cms_content_transfer_unicode_length($item->title) > 120 || !in_array($item->target ?? null, ['_self','_blank'], true) || !in_array($item->status ?? null, ['active','disabled'], true) || !is_int($item->sort_order ?? null) || $item->sort_order < 0 || $item->sort_order > 1000000 || !(($item->link ?? null) instanceof stdClass)) $errors[] = cms_content_transfer_issue('menu.item_invalid', $path, 'عنوان، ترتیب، وضعیت یا پیوند منو معتبر نیست.', 'فیلدهای پیوند را مطابق قالب انتقال اصلاح کنید.');
                        if (($item->link ?? null) instanceof stdClass) {
                            if (($item->link->kind ?? null) === 'static') { if (!is_string($item->link->url ?? null)) $errors[] = cms_content_transfer_issue('menu.url_invalid', $path . '.link.url', 'نشانی پیوند ثابت معتبر نیست.', 'نشانی داخلی یا HTTPS وارد کنید.'); }
                            elseif (($item->link->kind ?? null) === 'page') { if (!is_string($item->link->slug ?? null) || preg_match('/\A[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*\z/uD', $item->link->slug) !== 1) $errors[] = cms_content_transfer_issue('menu.page_invalid', $path . '.link.slug', 'شناسه برگه پیوند پویا معتبر نیست.', 'slug برگه منتشرشده را بررسی کنید.'); }
                            else $errors[] = cms_content_transfer_issue('menu.link_kind_invalid', $path . '.link.kind', 'نوع پیوند پشتیبانی نمی‌شود.', 'از static یا page استفاده کنید.');
                        }
                    }
                    foreach ($payload->items as $i => $item) if ($item instanceof stdClass && $item->parent_ref !== null && (!is_string($item->parent_ref) || !isset($seen[$item->parent_ref]))) $errors[] = cms_content_transfer_issue('menu.parent_missing', 'content.items[' . $i . '].parent_ref', 'والد پیوند در فایل وجود ندارد.', 'parent_ref را به ref موجود متصل کنید.');
                }
            }
        } elseif ($root === null && $errors === []) $errors[] = cms_content_transfer_issue('json.root_type', '$', 'ریشه JSON باید شیء باشد.', 'کد کامل JSON را وارد کنید.');
    }
    return ['ok' => $errors === [], 'root' => $errors === [] ? $root : null, 'errors' => $errors, 'report' => $errors === [] ? '' : cms_content_transfer_error_report($errors)];
}

/** Apply one validated admin-surface envelope atomically to the selected menu or footer. */
function cms_admin_transfer_apply_admin(PDO $pdo, int $actorId, string $type, int $targetId, stdClass $root): void
{
    $payload = $root->content;
    if ($type === 'footer') {
        $html = $payload->html;
        $slug = $payload->footer_menu_slug;
        $ready = cms_settings_repository_navigation_appearance_ready($pdo);
        if (!$ready && $slug !== null && $slug !== '') throw new CmsMediaTransferResolutionException('footer.schema_unavailable', 'content.footer_menu_slug', 'ساختار انتخاب منوی فوتر در این نصب فعال نیست.');
        if ($slug !== null && $slug !== '' && cms_menu_repository_find_published_by_slug($pdo, $slug) === null) throw new CmsMediaTransferResolutionException('footer.menu_not_found', 'content.footer_menu_slug', 'منوی منتشرشده مقصد با این شناسه پیدا نشد.');
        if (!class_exists(DOMDocument::class)) throw new RuntimeException('PHP DOM extension is required.');
        if (preg_match('/<(?:img|video|audio|source|picture|iframe)\\b|url\\s*\\(/i', $html) === 1) throw new CmsMediaTransferResolutionException('media.html_embedded_unsupported', 'content.html', 'HTML فوتر رسانه جاسازی‌شده دارد و رسانه باید جداگانه در مقصد موجود باشد.');
        $clean = cms_content_render_sanitize_html($html, true);
        if (!hash_equals($html, $clean)) throw new CmsMediaTransferResolutionException('footer.html_policy', 'content.html', 'HTML انتقالی با قواعد امنیتی مقصد سازگار نیست و برای حفظ دقیق آن پذیرفته نشد.');
        $pdo->beginTransaction();
        try {
            if (!cms_authorization_lock_permission($pdo, $actorId, 'menus.manage')) throw new RuntimeException('Permission was revoked.');
            cms_media_repository_lock_content_references($pdo, ['next_source' => ['footer_html' => $html]]);
            if ($ready) {
                $statement = $pdo->prepare('UPDATE site_settings SET footer_html = :html, footer_menu_slug = :slug WHERE id = 1');
                $statement->execute(['html' => $html, 'slug' => $slug]);
            } else {
                $statement = $pdo->prepare('UPDATE site_settings SET footer_html = :html WHERE id = 1');
                $statement->execute(['html' => $html]);
            }
            if ($statement->rowCount() < 1) {
                $exists = $pdo->query('SELECT 1 FROM site_settings WHERE id = 1')->fetchColumn();
                if ($exists === false) throw new RuntimeException('Site settings row is missing.');
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        return;
    }

    if ($targetId < 1) throw new InvalidArgumentException('شناسه منوی مقصد معتبر نیست.');
    $menu = cms_menu_repository_find($pdo, $targetId);
    if (!is_array($menu)) throw new InvalidArgumentException('منوی مقصد پیدا نشد.');
    $html = $payload->custom_html;
    if (!class_exists(DOMDocument::class)) throw new RuntimeException('PHP DOM extension is required.');
    if (preg_match('/<(?:img|video|audio|source|picture|iframe)\\b|url\\s*\\(/i', $html) === 1) throw new CmsMediaTransferResolutionException('media.html_embedded_unsupported', 'content.custom_html', 'HTML منو رسانه جاسازی‌شده دارد و رسانه باید جداگانه در مقصد موجود باشد.');
    $clean = cms_content_render_sanitize_html($html, true);
    if (!hash_equals($html, $clean)) throw new CmsMediaTransferResolutionException('menu.html_policy', 'content.custom_html', 'HTML انتقالی با قواعد امنیتی مقصد سازگار نیست و برای حفظ دقیق آن پذیرفته نشد.');
     $name = cms_menu_name_validate($payload->metadata->name);
    if (cms_content_transfer_unicode_length($name) > 120) throw new InvalidArgumentException('نام منو بیش از ۱۲۰ نویسه است.');
    $slug = cms_menu_slug_validate($payload->metadata->slug);
    if (strlen($payload->appearance->template_key) > 24 || preg_match('/\\A[a-z0-9_-]+\\z/D', $payload->appearance->template_key) !== 1) throw new InvalidArgumentException('قالب منو معتبر نیست.');
    $appearanceReady = cms_menu_repository_appearance_ready($pdo);
    if (!$appearanceReady && ($payload->appearance->overlay_enabled || $payload->appearance->sticky_enabled || $payload->appearance->template_key !== 'classic')) throw new CmsMediaTransferResolutionException('menu.appearance_unavailable', 'content.appearance', 'تنظیمات نمایشی انتقالی در ساختار دیتابیس مقصد فعال نیست.');
    if ($payload->appearance->overlay_enabled && $payload->appearance->sticky_enabled) throw new InvalidArgumentException('حالت پوششی و چسبان هم‌زمان مجاز نیست.');
    $pdo->beginTransaction();
    try {
        if (!cms_authorization_lock_permission($pdo, $actorId, 'menus.manage')) throw new RuntimeException('Permission was revoked.');
        $lock = $pdo->prepare('SELECT id FROM site_menus WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $targetId]);
        if (!$lock->fetchColumn()) throw new RuntimeException('Menu target changed.');
        $duplicate = $pdo->prepare('SELECT id FROM site_menus WHERE slug = :slug AND id <> :id LIMIT 1');
        $duplicate->execute(['slug' => $slug, 'id' => $targetId]);
        if ($duplicate->fetchColumn() !== false) throw new CmsMediaTransferResolutionException('menu.slug_conflict', 'content.metadata.slug', 'شناسه منو در مقصد قبلاً استفاده شده است.');
        $pdo->prepare('UPDATE site_menus SET name = :name, slug = :slug, custom_html = :html WHERE id = :id')->execute(['name' => $name, 'slug' => $slug, 'html' => $html, 'id' => $targetId]);
        if ($appearanceReady) {
            $pdo->prepare('UPDATE site_menus SET template_key = :template, overlay_enabled = :overlay, sticky_enabled = :sticky WHERE id = :id')->execute([
                'template' => $payload->appearance->template_key, 'overlay' => (int) $payload->appearance->overlay_enabled,
                'sticky' => (int) $payload->appearance->sticky_enabled, 'id' => $targetId,
            ]);
        }
        $pdo->prepare('DELETE FROM site_menu_items WHERE menu_id = :id')->execute(['id' => $targetId]);
        $refs = [];
        $pending = cms_admin_transfer_to_array($payload->items);
        for ($depth = 0; $depth < 3 && $pending !== []; $depth++) {
            $next = [];
            foreach ($pending as $item) {
                $parentRef = $item['parent_ref'];
                if ($parentRef !== null && !isset($refs[$parentRef])) { $next[] = $item; continue; }
                $link = $item['link'];
                if ($link['kind'] === 'page') {
                    $page = $pdo->prepare("SELECT id, slug FROM content_items WHERE content_type = 'page' AND status = 'published' AND slug = :slug LIMIT 2");
                    $page->execute(['slug' => $link['slug']]);
                    $matches = $page->fetchAll(PDO::FETCH_ASSOC);
                    if (count($matches) !== 1) throw new CmsMediaTransferResolutionException('menu.page_not_found', 'content.items.' . $item['ref'] . '.link.slug', 'برگه منتشرشده مقصد با این slug پیدا نشد یا یکتا نیست.');
                    $linkType = 'dynamic'; $contentId = (int) $matches[0]['id']; $url = '/page/' . rawurlencode($matches[0]['slug']) . '/';
                } else { $linkType = 'static'; $contentId = null; $url = cms_menu_url_validate($link['url']); }
                $parentId = $parentRef === null ? null : $refs[$parentRef];
                if ($parentRef !== null) {
                    $depthQuery = $pdo->prepare('SELECT parent_id FROM site_menu_items WHERE id = :id AND menu_id = :menu');
                    $depthQuery->execute(['id' => $parentId, 'menu' => $targetId]);
                    $parent = $depthQuery->fetchColumn();
                    $level = 2;
                    while ($parent !== false && $parent !== null) {
                        $depthQuery->execute(['id' => (int) $parent, 'menu' => $targetId]);
                        $parent = $depthQuery->fetchColumn(); $level++;
                    }
                    if ($level > 3) throw new CmsMediaTransferResolutionException('menu.depth_limit', 'content.items.' . $item['ref'] . '.parent_ref', 'عمق منو از سه سطح بیشتر است.');
                }
                $insert = $pdo->prepare('INSERT INTO site_menu_items (menu_id,parent_id,title,link_type,content_id,url,target,status,sort_order) VALUES (:menu,:parent,:title,:kind,:content,:url,:target,:status,:sort)');
                $itemTitle = cms_menu_name_validate($item['title']);
                if (cms_content_transfer_unicode_length($itemTitle) > 120) throw new InvalidArgumentException('عنوان پیوند منو بیش از ۱۲۰ نویسه است.');
                $insert->execute(['menu'=>$targetId,'parent'=>$parentId,'title'=>$itemTitle,'kind'=>$linkType,'content'=>$contentId,'url'=>$url,'target'=>$item['target'],'status'=>$item['status'],'sort'=>$item['sort_order']]);
                $refs[$item['ref']] = (int) $pdo->lastInsertId();
            }
            $pending = $next;
        }
        if ($pending !== []) throw new CmsMediaTransferResolutionException('menu.parent_cycle', 'content.items', 'ساختار والدهای منو چرخه‌ای یا عمیق‌تر از حد مجاز است.');
        cms_media_repository_lock_content_references($pdo, ['next_source' => ['custom_html' => $html]]);
        cms_menu_repository_notify_multilingual($pdo);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/** Apply a page/article envelope using the existing guarded content repository update path. */
function cms_admin_transfer_apply_content(PDO $pdo, int $actorId, string $type, string $publicId, string $json): void
{
    $validated = cms_content_transfer_validate_json($json, $type);
    if (!$validated['ok']) throw new CmsContentTransferImportValidationException($validated['errors']);
    $current = cms_content_repository_find($pdo, $publicId);
    if (!is_array($current) || ($current['content_type'] ?? null) !== $type) throw new InvalidArgumentException('محتوای مقصد پیدا نشد.');
    if (!in_array($current['status'], ['draft','published'], true)) throw new InvalidArgumentException('محتوای بایگانی‌شده از این مسیر قابل جایگزینی نیست.');
    $payload = cms_admin_transfer_to_array($validated['envelope']->content);
    $document = cms_admin_transfer_resolve_document($pdo, $payload['document']);
    $categories = $type === 'article' ? cms_admin_transfer_resolve_categories($pdo, $payload['categories']) : [];
    $metadata = $payload['metadata'];
    $metadata['content_type'] = $type;
    $metadata['category_ids'] = $categories;
    $publishedAt = $current['status'] === 'published' && is_string($current['published_at'] ?? null) ? (string) $current['published_at'] : '';
    cms_content_repository_update(
        $pdo, $actorId, $publicId, (string) $current['source_hash'], $metadata, $document,
        (string) $current['status'], $publishedAt
    );
}

/** Stable exception carrying already-safe validation issues for the HTTP endpoint. */
class CmsContentTransferImportValidationException extends RuntimeException
{
    public function __construct(public readonly array $errors) { parent::__construct('Transfer validation failed.'); }
}
, 0, $nodes, $errors);
            cms_content_transfer_check_keys($root, ['format','format_version','content_type','exported_at','content'], ['format','format_version','content_type','exported_at','content'], '
            if (($root->format ?? null) !== 'kaveh-admin-transfer' || ($root->format_version ?? null) !== 1 || ($root->content_type ?? null) !== $type || !cms_content_transfer_timestamp_is_valid($root->exported_at ?? null)) {
                $errors[] = cms_content_transfer_issue('envelope.invalid', '$', 'قالب یا نوع کد انتقال با بخش مقصد سازگار نیست.', 'کد مخصوص همین بخش را از نصب مبدأ دریافت کنید.');
            }
            $payload = $root->content ?? null;
            if (!$payload instanceof stdClass) $errors[] = cms_content_transfer_issue('schema.type', 'content', 'بخش content باید شیء JSON باشد.', 'ساختار content را اصلاح کنید.');
            elseif ($type === 'footer') {
                cms_content_transfer_check_keys($payload, ['html','footer_menu_slug'], ['html','footer_menu_slug'], 'content', $errors);
                if (!is_string($payload->html ?? null) || strlen($payload->html) > 524288 || preg_match('//u', is_string($payload->html ?? null) ? $payload->html : '') !== 1) $errors[] = cms_content_transfer_issue('footer.html_invalid', 'content.html', 'HTML فوتر باید متن UTF-8 و حداکثر ۵۱۲ کیلوبایت باشد.', 'HTML فوتر را اصلاح کنید.');
                if (($payload->footer_menu_slug ?? null) !== null && (!is_string($payload->footer_menu_slug) || preg_match('/\A[a-z][a-z0-9_-]{2,63}\z/D', $payload->footer_menu_slug) !== 1)) $errors[] = cms_content_transfer_issue('footer.menu_invalid', 'content.footer_menu_slug', 'شناسه منوی فوتر معتبر نیست.', 'شناسه منوی منتشرشده را بررسی کنید.');
            } else {
                cms_content_transfer_check_keys($payload, ['metadata','items','custom_html','appearance'], ['metadata','items','custom_html','appearance'], 'content', $errors);
                if (!(($payload->metadata ?? null) instanceof stdClass) || !(($payload->appearance ?? null) instanceof stdClass) || !is_array($payload->items) || !array_is_list($payload->items) || count($payload->items) > 500 || !is_string($payload->custom_html ?? null) || strlen($payload->custom_html) > 524288) {
                    $errors[] = cms_content_transfer_issue('menu.payload_invalid', 'content', 'ساختار منو یا تعداد پیوندها معتبر نیست.', 'قالب منو را مطابق نسخه اول اصلاح کنید.');
                } else {
                    cms_content_transfer_check_keys($payload->metadata, ['name','slug','status'], ['name','slug','status'], 'content.metadata', $errors);
                    cms_content_transfer_check_keys($payload->appearance, ['template_key','overlay_enabled','sticky_enabled'], ['template_key','overlay_enabled','sticky_enabled'], 'content.appearance', $errors);
                    if (!is_string($payload->metadata->name ?? null) || cms_content_transfer_unicode_length((string) ($payload->metadata->name ?? '')) > 120 || !is_string($payload->metadata->slug ?? null) || !is_string($payload->metadata->status ?? null) || !in_array($payload->metadata->status, ['draft','published'], true) || !is_string($payload->appearance->template_key ?? null) || strlen($payload->appearance->template_key) > 24 || preg_match('/\\A[a-z0-9_-]+\\z/D', $payload->appearance->template_key) !== 1 || !is_bool($payload->appearance->overlay_enabled ?? null) || !is_bool($payload->appearance->sticky_enabled ?? null) || ($payload->appearance->overlay_enabled && $payload->appearance->sticky_enabled)) $errors[] = cms_content_transfer_issue('menu.metadata_invalid', 'content.metadata', 'اطلاعات یا تنظیمات نمایش منو معتبر نیست.', 'نام، شناسه و تنظیمات نمایش منو را بررسی کنید.');
                    $seen = [];
                    foreach ($payload->items as $i => $item) {
                        $path = 'content.items[' . $i . ']';
                        if (!$item instanceof stdClass) { $errors[] = cms_content_transfer_issue('schema.type', $path, 'پیوند منو باید شیء JSON باشد.', 'ساختار پیوند را اصلاح کنید.'); continue; }
                        cms_content_transfer_check_keys($item, ['ref','parent_ref','title','link','target','status','sort_order'], ['ref','parent_ref','title','link','target','status','sort_order'], $path, $errors);
                        if (!is_string($item->ref ?? null) || preg_match('/\Aitem-[1-9][0-9]{0,2}\z/D', $item->ref) !== 1 || isset($seen[$item->ref])) $errors[] = cms_content_transfer_issue('menu.item_ref_invalid', $path . '.ref', 'شناسه داخلی پیوند تکراری یا نامعتبر است.', 'شناسه‌های item را یکتا کنید.');
                        else $seen[$item->ref] = $item;
                        if (!is_string($item->title ?? null) || trim($item->title) === '' || cms_content_transfer_unicode_length($item->title) > 120 || !in_array($item->target ?? null, ['_self','_blank'], true) || !in_array($item->status ?? null, ['active','disabled'], true) || !is_int($item->sort_order ?? null) || $item->sort_order < 0 || $item->sort_order > 1000000 || !(($item->link ?? null) instanceof stdClass)) $errors[] = cms_content_transfer_issue('menu.item_invalid', $path, 'عنوان، ترتیب، وضعیت یا پیوند منو معتبر نیست.', 'فیلدهای پیوند را مطابق قالب انتقال اصلاح کنید.');
                        if (($item->link ?? null) instanceof stdClass) {
                            if (($item->link->kind ?? null) === 'static') { if (!is_string($item->link->url ?? null)) $errors[] = cms_content_transfer_issue('menu.url_invalid', $path . '.link.url', 'نشانی پیوند ثابت معتبر نیست.', 'نشانی داخلی یا HTTPS وارد کنید.'); }
                            elseif (($item->link->kind ?? null) === 'page') { if (!is_string($item->link->slug ?? null) || preg_match('/\A[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*\z/uD', $item->link->slug) !== 1) $errors[] = cms_content_transfer_issue('menu.page_invalid', $path . '.link.slug', 'شناسه برگه پیوند پویا معتبر نیست.', 'slug برگه منتشرشده را بررسی کنید.'); }
                            else $errors[] = cms_content_transfer_issue('menu.link_kind_invalid', $path . '.link.kind', 'نوع پیوند پشتیبانی نمی‌شود.', 'از static یا page استفاده کنید.');
                        }
                    }
                    foreach ($payload->items as $i => $item) if ($item instanceof stdClass && $item->parent_ref !== null && (!is_string($item->parent_ref) || !isset($seen[$item->parent_ref]))) $errors[] = cms_content_transfer_issue('menu.parent_missing', 'content.items[' . $i . '].parent_ref', 'والد پیوند در فایل وجود ندارد.', 'parent_ref را به ref موجود متصل کنید.');
                }
            }
        } elseif ($root === null && $errors === []) $errors[] = cms_content_transfer_issue('json.root_type', '$', 'ریشه JSON باید شیء باشد.', 'کد کامل JSON را وارد کنید.');
    }
    return ['ok' => $errors === [], 'root' => $errors === [] ? $root : null, 'errors' => $errors, 'report' => $errors === [] ? '' : cms_content_transfer_error_report($errors)];
}

/** Apply one validated admin-surface envelope atomically to the selected menu or footer. */
function cms_admin_transfer_apply_admin(PDO $pdo, int $actorId, string $type, int $targetId, stdClass $root): void
{
    $payload = $root->content;
    if ($type === 'footer') {
        $html = $payload->html;
        $slug = $payload->footer_menu_slug;
        $ready = cms_settings_repository_navigation_appearance_ready($pdo);
        if (!$ready && $slug !== null && $slug !== '') throw new CmsMediaTransferResolutionException('footer.schema_unavailable', 'content.footer_menu_slug', 'ساختار انتخاب منوی فوتر در این نصب فعال نیست.');
        if ($slug !== null && $slug !== '' && cms_menu_repository_find_published_by_slug($pdo, $slug) === null) throw new CmsMediaTransferResolutionException('footer.menu_not_found', 'content.footer_menu_slug', 'منوی منتشرشده مقصد با این شناسه پیدا نشد.');
        if (!class_exists(DOMDocument::class)) throw new RuntimeException('PHP DOM extension is required.');
        if (preg_match('/<(?:img|video|audio|source|picture|iframe)\\b|url\\s*\\(/i', $html) === 1) throw new CmsMediaTransferResolutionException('media.html_embedded_unsupported', 'content.html', 'HTML فوتر رسانه جاسازی‌شده دارد و رسانه باید جداگانه در مقصد موجود باشد.');
        $clean = cms_content_render_sanitize_html($html, true);
        if (!hash_equals($html, $clean)) throw new CmsMediaTransferResolutionException('footer.html_policy', 'content.html', 'HTML انتقالی با قواعد امنیتی مقصد سازگار نیست و برای حفظ دقیق آن پذیرفته نشد.');
        $pdo->beginTransaction();
        try {
            if (!cms_authorization_lock_permission($pdo, $actorId, 'menus.manage')) throw new RuntimeException('Permission was revoked.');
            cms_media_repository_lock_content_references($pdo, ['next_source' => ['footer_html' => $html]]);
            if ($ready) {
                $statement = $pdo->prepare('UPDATE site_settings SET footer_html = :html, footer_menu_slug = :slug WHERE id = 1');
                $statement->execute(['html' => $html, 'slug' => $slug]);
            } else {
                $statement = $pdo->prepare('UPDATE site_settings SET footer_html = :html WHERE id = 1');
                $statement->execute(['html' => $html]);
            }
            if ($statement->rowCount() < 1) {
                $exists = $pdo->query('SELECT 1 FROM site_settings WHERE id = 1')->fetchColumn();
                if ($exists === false) throw new RuntimeException('Site settings row is missing.');
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        return;
    }

    if ($targetId < 1) throw new InvalidArgumentException('شناسه منوی مقصد معتبر نیست.');
    $menu = cms_menu_repository_find($pdo, $targetId);
    if (!is_array($menu)) throw new InvalidArgumentException('منوی مقصد پیدا نشد.');
    $html = $payload->custom_html;
    if (!class_exists(DOMDocument::class)) throw new RuntimeException('PHP DOM extension is required.');
    if (preg_match('/<(?:img|video|audio|source|picture|iframe)\\b|url\\s*\\(/i', $html) === 1) throw new CmsMediaTransferResolutionException('media.html_embedded_unsupported', 'content.custom_html', 'HTML منو رسانه جاسازی‌شده دارد و رسانه باید جداگانه در مقصد موجود باشد.');
    $clean = cms_content_render_sanitize_html($html, true);
    if (!hash_equals($html, $clean)) throw new CmsMediaTransferResolutionException('menu.html_policy', 'content.custom_html', 'HTML انتقالی با قواعد امنیتی مقصد سازگار نیست و برای حفظ دقیق آن پذیرفته نشد.');
     $name = cms_menu_name_validate($payload->metadata->name);
    if (cms_content_transfer_unicode_length($name) > 120) throw new InvalidArgumentException('نام منو بیش از ۱۲۰ نویسه است.');
    $slug = cms_menu_slug_validate($payload->metadata->slug);
    if (strlen($payload->appearance->template_key) > 24 || preg_match('/\\A[a-z0-9_-]+\\z/D', $payload->appearance->template_key) !== 1) throw new InvalidArgumentException('قالب منو معتبر نیست.');
    $appearanceReady = cms_menu_repository_appearance_ready($pdo);
    if (!$appearanceReady && ($payload->appearance->overlay_enabled || $payload->appearance->sticky_enabled || $payload->appearance->template_key !== 'classic')) throw new CmsMediaTransferResolutionException('menu.appearance_unavailable', 'content.appearance', 'تنظیمات نمایشی انتقالی در ساختار دیتابیس مقصد فعال نیست.');
    if ($payload->appearance->overlay_enabled && $payload->appearance->sticky_enabled) throw new InvalidArgumentException('حالت پوششی و چسبان هم‌زمان مجاز نیست.');
    $pdo->beginTransaction();
    try {
        if (!cms_authorization_lock_permission($pdo, $actorId, 'menus.manage')) throw new RuntimeException('Permission was revoked.');
        $lock = $pdo->prepare('SELECT id FROM site_menus WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $targetId]);
        if (!$lock->fetchColumn()) throw new RuntimeException('Menu target changed.');
        $duplicate = $pdo->prepare('SELECT id FROM site_menus WHERE slug = :slug AND id <> :id LIMIT 1');
        $duplicate->execute(['slug' => $slug, 'id' => $targetId]);
        if ($duplicate->fetchColumn() !== false) throw new CmsMediaTransferResolutionException('menu.slug_conflict', 'content.metadata.slug', 'شناسه منو در مقصد قبلاً استفاده شده است.');
        $pdo->prepare('UPDATE site_menus SET name = :name, slug = :slug, custom_html = :html WHERE id = :id')->execute(['name' => $name, 'slug' => $slug, 'html' => $html, 'id' => $targetId]);
        if ($appearanceReady) {
            $pdo->prepare('UPDATE site_menus SET template_key = :template, overlay_enabled = :overlay, sticky_enabled = :sticky WHERE id = :id')->execute([
                'template' => $payload->appearance->template_key, 'overlay' => (int) $payload->appearance->overlay_enabled,
                'sticky' => (int) $payload->appearance->sticky_enabled, 'id' => $targetId,
            ]);
        }
        $pdo->prepare('DELETE FROM site_menu_items WHERE menu_id = :id')->execute(['id' => $targetId]);
        $refs = [];
        $pending = cms_admin_transfer_to_array($payload->items);
        for ($depth = 0; $depth < 3 && $pending !== []; $depth++) {
            $next = [];
            foreach ($pending as $item) {
                $parentRef = $item['parent_ref'];
                if ($parentRef !== null && !isset($refs[$parentRef])) { $next[] = $item; continue; }
                $link = $item['link'];
                if ($link['kind'] === 'page') {
                    $page = $pdo->prepare("SELECT id, slug FROM content_items WHERE content_type = 'page' AND status = 'published' AND slug = :slug LIMIT 2");
                    $page->execute(['slug' => $link['slug']]);
                    $matches = $page->fetchAll(PDO::FETCH_ASSOC);
                    if (count($matches) !== 1) throw new CmsMediaTransferResolutionException('menu.page_not_found', 'content.items.' . $item['ref'] . '.link.slug', 'برگه منتشرشده مقصد با این slug پیدا نشد یا یکتا نیست.');
                    $linkType = 'dynamic'; $contentId = (int) $matches[0]['id']; $url = '/page/' . rawurlencode($matches[0]['slug']) . '/';
                } else { $linkType = 'static'; $contentId = null; $url = cms_menu_url_validate($link['url']); }
                $parentId = $parentRef === null ? null : $refs[$parentRef];
                if ($parentRef !== null) {
                    $depthQuery = $pdo->prepare('SELECT parent_id FROM site_menu_items WHERE id = :id AND menu_id = :menu');
                    $depthQuery->execute(['id' => $parentId, 'menu' => $targetId]);
                    $parent = $depthQuery->fetchColumn();
                    $level = 2;
                    while ($parent !== false && $parent !== null) {
                        $depthQuery->execute(['id' => (int) $parent, 'menu' => $targetId]);
                        $parent = $depthQuery->fetchColumn(); $level++;
                    }
                    if ($level > 3) throw new CmsMediaTransferResolutionException('menu.depth_limit', 'content.items.' . $item['ref'] . '.parent_ref', 'عمق منو از سه سطح بیشتر است.');
                }
                $insert = $pdo->prepare('INSERT INTO site_menu_items (menu_id,parent_id,title,link_type,content_id,url,target,status,sort_order) VALUES (:menu,:parent,:title,:kind,:content,:url,:target,:status,:sort)');
                $itemTitle = cms_menu_name_validate($item['title']);
                if (cms_content_transfer_unicode_length($itemTitle) > 120) throw new InvalidArgumentException('عنوان پیوند منو بیش از ۱۲۰ نویسه است.');
                $insert->execute(['menu'=>$targetId,'parent'=>$parentId,'title'=>$itemTitle,'kind'=>$linkType,'content'=>$contentId,'url'=>$url,'target'=>$item['target'],'status'=>$item['status'],'sort'=>$item['sort_order']]);
                $refs[$item['ref']] = (int) $pdo->lastInsertId();
            }
            $pending = $next;
        }
        if ($pending !== []) throw new CmsMediaTransferResolutionException('menu.parent_cycle', 'content.items', 'ساختار والدهای منو چرخه‌ای یا عمیق‌تر از حد مجاز است.');
        cms_media_repository_lock_content_references($pdo, ['next_source' => ['custom_html' => $html]]);
        cms_menu_repository_notify_multilingual($pdo);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/** Apply a page/article envelope using the existing guarded content repository update path. */
function cms_admin_transfer_apply_content(PDO $pdo, int $actorId, string $type, string $publicId, string $json): void
{
    $validated = cms_content_transfer_validate_json($json, $type);
    if (!$validated['ok']) throw new CmsContentTransferImportValidationException($validated['errors']);
    $current = cms_content_repository_find($pdo, $publicId);
    if (!is_array($current) || ($current['content_type'] ?? null) !== $type) throw new InvalidArgumentException('محتوای مقصد پیدا نشد.');
    if (!in_array($current['status'], ['draft','published'], true)) throw new InvalidArgumentException('محتوای بایگانی‌شده از این مسیر قابل جایگزینی نیست.');
    $payload = cms_admin_transfer_to_array($validated['envelope']->content);
    $document = cms_admin_transfer_resolve_document($pdo, $payload['document']);
    $categories = $type === 'article' ? cms_admin_transfer_resolve_categories($pdo, $payload['categories']) : [];
    $metadata = $payload['metadata'];
    $metadata['content_type'] = $type;
    $metadata['category_ids'] = $categories;
    $publishedAt = $current['status'] === 'published' && is_string($current['published_at'] ?? null) ? (string) $current['published_at'] : '';
    cms_content_repository_update(
        $pdo, $actorId, $publicId, (string) $current['source_hash'], $metadata, $document,
        (string) $current['status'], $publishedAt
    );
}

/** Stable exception carrying already-safe validation issues for the HTTP endpoint. */
class CmsContentTransferImportValidationException extends RuntimeException
{
    public function __construct(public readonly array $errors) { parent::__construct('Transfer validation failed.'); }
}
, $errors);
            if (($root->format ?? null) !== 'kaveh-admin-transfer' || ($root->format_version ?? null) !== 1 || ($root->content_type ?? null) !== $type || !cms_content_transfer_timestamp_is_valid($root->exported_at ?? null)) {
                $errors[] = cms_content_transfer_issue('envelope.invalid', '$', 'قالب یا نوع کد انتقال با بخش مقصد سازگار نیست.', 'کد مخصوص همین بخش را از نصب مبدأ دریافت کنید.');
            }
            $payload = $root->content ?? null;
            if (!$payload instanceof stdClass) $errors[] = cms_content_transfer_issue('schema.type', 'content', 'بخش content باید شیء JSON باشد.', 'ساختار content را اصلاح کنید.');
            elseif ($type === 'footer') {
                cms_content_transfer_check_keys($payload, ['html','footer_menu_slug'], ['html','footer_menu_slug'], 'content', $errors);
                if (!is_string($payload->html ?? null) || strlen($payload->html) > 524288 || preg_match('//u', is_string($payload->html ?? null) ? $payload->html : '') !== 1) $errors[] = cms_content_transfer_issue('footer.html_invalid', 'content.html', 'HTML فوتر باید متن UTF-8 و حداکثر ۵۱۲ کیلوبایت باشد.', 'HTML فوتر را اصلاح کنید.');
                if (($payload->footer_menu_slug ?? null) !== null && (!is_string($payload->footer_menu_slug) || preg_match('/\A[a-z][a-z0-9_-]{2,63}\z/D', $payload->footer_menu_slug) !== 1)) $errors[] = cms_content_transfer_issue('footer.menu_invalid', 'content.footer_menu_slug', 'شناسه منوی فوتر معتبر نیست.', 'شناسه منوی منتشرشده را بررسی کنید.');
            } else {
                cms_content_transfer_check_keys($payload, ['metadata','items','custom_html','appearance'], ['metadata','items','custom_html','appearance'], 'content', $errors);
                if (!(($payload->metadata ?? null) instanceof stdClass) || !(($payload->appearance ?? null) instanceof stdClass) || !is_array($payload->items) || !array_is_list($payload->items) || count($payload->items) > 500 || !is_string($payload->custom_html ?? null) || strlen($payload->custom_html) > 524288) {
                    $errors[] = cms_content_transfer_issue('menu.payload_invalid', 'content', 'ساختار منو یا تعداد پیوندها معتبر نیست.', 'قالب منو را مطابق نسخه اول اصلاح کنید.');
                } else {
                    cms_content_transfer_check_keys($payload->metadata, ['name','slug','status'], ['name','slug','status'], 'content.metadata', $errors);
                    cms_content_transfer_check_keys($payload->appearance, ['template_key','overlay_enabled','sticky_enabled'], ['template_key','overlay_enabled','sticky_enabled'], 'content.appearance', $errors);
                    if (!is_string($payload->metadata->name ?? null) || cms_content_transfer_unicode_length((string) ($payload->metadata->name ?? '')) > 120 || !is_string($payload->metadata->slug ?? null) || !is_string($payload->metadata->status ?? null) || !in_array($payload->metadata->status, ['draft','published'], true) || !is_string($payload->appearance->template_key ?? null) || strlen($payload->appearance->template_key) > 24 || preg_match('/\\A[a-z0-9_-]+\\z/D', $payload->appearance->template_key) !== 1 || !is_bool($payload->appearance->overlay_enabled ?? null) || !is_bool($payload->appearance->sticky_enabled ?? null) || ($payload->appearance->overlay_enabled && $payload->appearance->sticky_enabled)) $errors[] = cms_content_transfer_issue('menu.metadata_invalid', 'content.metadata', 'اطلاعات یا تنظیمات نمایش منو معتبر نیست.', 'نام، شناسه و تنظیمات نمایش منو را بررسی کنید.');
                    $seen = [];
                    foreach ($payload->items as $i => $item) {
                        $path = 'content.items[' . $i . ']';
                        if (!$item instanceof stdClass) { $errors[] = cms_content_transfer_issue('schema.type', $path, 'پیوند منو باید شیء JSON باشد.', 'ساختار پیوند را اصلاح کنید.'); continue; }
                        cms_content_transfer_check_keys($item, ['ref','parent_ref','title','link','target','status','sort_order'], ['ref','parent_ref','title','link','target','status','sort_order'], $path, $errors);
                        if (!is_string($item->ref ?? null) || preg_match('/\Aitem-[1-9][0-9]{0,2}\z/D', $item->ref) !== 1 || isset($seen[$item->ref])) $errors[] = cms_content_transfer_issue('menu.item_ref_invalid', $path . '.ref', 'شناسه داخلی پیوند تکراری یا نامعتبر است.', 'شناسه‌های item را یکتا کنید.');
                        else $seen[$item->ref] = $item;
                        if (!is_string($item->title ?? null) || trim($item->title) === '' || cms_content_transfer_unicode_length($item->title) > 120 || !in_array($item->target ?? null, ['_self','_blank'], true) || !in_array($item->status ?? null, ['active','disabled'], true) || !is_int($item->sort_order ?? null) || $item->sort_order < 0 || $item->sort_order > 1000000 || !(($item->link ?? null) instanceof stdClass)) $errors[] = cms_content_transfer_issue('menu.item_invalid', $path, 'عنوان، ترتیب، وضعیت یا پیوند منو معتبر نیست.', 'فیلدهای پیوند را مطابق قالب انتقال اصلاح کنید.');
                        if (($item->link ?? null) instanceof stdClass) {
                            if (($item->link->kind ?? null) === 'static') { if (!is_string($item->link->url ?? null)) $errors[] = cms_content_transfer_issue('menu.url_invalid', $path . '.link.url', 'نشانی پیوند ثابت معتبر نیست.', 'نشانی داخلی یا HTTPS وارد کنید.'); }
                            elseif (($item->link->kind ?? null) === 'page') { if (!is_string($item->link->slug ?? null) || preg_match('/\A[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*\z/uD', $item->link->slug) !== 1) $errors[] = cms_content_transfer_issue('menu.page_invalid', $path . '.link.slug', 'شناسه برگه پیوند پویا معتبر نیست.', 'slug برگه منتشرشده را بررسی کنید.'); }
                            else $errors[] = cms_content_transfer_issue('menu.link_kind_invalid', $path . '.link.kind', 'نوع پیوند پشتیبانی نمی‌شود.', 'از static یا page استفاده کنید.');
                        }
                    }
                    foreach ($payload->items as $i => $item) if ($item instanceof stdClass && $item->parent_ref !== null && (!is_string($item->parent_ref) || !isset($seen[$item->parent_ref]))) $errors[] = cms_content_transfer_issue('menu.parent_missing', 'content.items[' . $i . '].parent_ref', 'والد پیوند در فایل وجود ندارد.', 'parent_ref را به ref موجود متصل کنید.');
                }
            }
        } elseif ($root === null && $errors === []) $errors[] = cms_content_transfer_issue('json.root_type', '$', 'ریشه JSON باید شیء باشد.', 'کد کامل JSON را وارد کنید.');
    }
    return ['ok' => $errors === [], 'root' => $errors === [] ? $root : null, 'errors' => $errors, 'report' => $errors === [] ? '' : cms_content_transfer_error_report($errors)];
}

/** Apply one validated admin-surface envelope atomically to the selected menu or footer. */
function cms_admin_transfer_apply_admin(PDO $pdo, int $actorId, string $type, int $targetId, stdClass $root): void
{
    $payload = $root->content;
    if ($type === 'footer') {
        $html = $payload->html;
        $slug = $payload->footer_menu_slug;
        $ready = cms_settings_repository_navigation_appearance_ready($pdo);
        if (!$ready && $slug !== null && $slug !== '') throw new CmsMediaTransferResolutionException('footer.schema_unavailable', 'content.footer_menu_slug', 'ساختار انتخاب منوی فوتر در این نصب فعال نیست.');
        if ($slug !== null && $slug !== '' && cms_menu_repository_find_published_by_slug($pdo, $slug) === null) throw new CmsMediaTransferResolutionException('footer.menu_not_found', 'content.footer_menu_slug', 'منوی منتشرشده مقصد با این شناسه پیدا نشد.');
        if (!class_exists(DOMDocument::class)) throw new RuntimeException('PHP DOM extension is required.');
        if (preg_match('/<(?:img|video|audio|source|picture|iframe)\\b|url\\s*\\(/i', $html) === 1) throw new CmsMediaTransferResolutionException('media.html_embedded_unsupported', 'content.html', 'HTML فوتر رسانه جاسازی‌شده دارد و رسانه باید جداگانه در مقصد موجود باشد.');
        $clean = cms_content_render_sanitize_html($html, true);
        if (!hash_equals($html, $clean)) throw new CmsMediaTransferResolutionException('footer.html_policy', 'content.html', 'HTML انتقالی با قواعد امنیتی مقصد سازگار نیست و برای حفظ دقیق آن پذیرفته نشد.');
        $pdo->beginTransaction();
        try {
            if (!cms_authorization_lock_permission($pdo, $actorId, 'menus.manage')) throw new RuntimeException('Permission was revoked.');
            cms_media_repository_lock_content_references($pdo, ['next_source' => ['footer_html' => $html]]);
            if ($ready) {
                $statement = $pdo->prepare('UPDATE site_settings SET footer_html = :html, footer_menu_slug = :slug WHERE id = 1');
                $statement->execute(['html' => $html, 'slug' => $slug]);
            } else {
                $statement = $pdo->prepare('UPDATE site_settings SET footer_html = :html WHERE id = 1');
                $statement->execute(['html' => $html]);
            }
            if ($statement->rowCount() < 1) {
                $exists = $pdo->query('SELECT 1 FROM site_settings WHERE id = 1')->fetchColumn();
                if ($exists === false) throw new RuntimeException('Site settings row is missing.');
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        return;
    }

    if ($targetId < 1) throw new InvalidArgumentException('شناسه منوی مقصد معتبر نیست.');
    $menu = cms_menu_repository_find($pdo, $targetId);
    if (!is_array($menu)) throw new InvalidArgumentException('منوی مقصد پیدا نشد.');
    $html = $payload->custom_html;
    if (!class_exists(DOMDocument::class)) throw new RuntimeException('PHP DOM extension is required.');
    if (preg_match('/<(?:img|video|audio|source|picture|iframe)\\b|url\\s*\\(/i', $html) === 1) throw new CmsMediaTransferResolutionException('media.html_embedded_unsupported', 'content.custom_html', 'HTML منو رسانه جاسازی‌شده دارد و رسانه باید جداگانه در مقصد موجود باشد.');
    $clean = cms_content_render_sanitize_html($html, true);
    if (!hash_equals($html, $clean)) throw new CmsMediaTransferResolutionException('menu.html_policy', 'content.custom_html', 'HTML انتقالی با قواعد امنیتی مقصد سازگار نیست و برای حفظ دقیق آن پذیرفته نشد.');
     $name = cms_menu_name_validate($payload->metadata->name);
    if (cms_content_transfer_unicode_length($name) > 120) throw new InvalidArgumentException('نام منو بیش از ۱۲۰ نویسه است.');
    $slug = cms_menu_slug_validate($payload->metadata->slug);
    if (strlen($payload->appearance->template_key) > 24 || preg_match('/\\A[a-z0-9_-]+\\z/D', $payload->appearance->template_key) !== 1) throw new InvalidArgumentException('قالب منو معتبر نیست.');
    $appearanceReady = cms_menu_repository_appearance_ready($pdo);
    if (!$appearanceReady && ($payload->appearance->overlay_enabled || $payload->appearance->sticky_enabled || $payload->appearance->template_key !== 'classic')) throw new CmsMediaTransferResolutionException('menu.appearance_unavailable', 'content.appearance', 'تنظیمات نمایشی انتقالی در ساختار دیتابیس مقصد فعال نیست.');
    if ($payload->appearance->overlay_enabled && $payload->appearance->sticky_enabled) throw new InvalidArgumentException('حالت پوششی و چسبان هم‌زمان مجاز نیست.');
    $pdo->beginTransaction();
    try {
        if (!cms_authorization_lock_permission($pdo, $actorId, 'menus.manage')) throw new RuntimeException('Permission was revoked.');
        $lock = $pdo->prepare('SELECT id FROM site_menus WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $targetId]);
        if (!$lock->fetchColumn()) throw new RuntimeException('Menu target changed.');
        $duplicate = $pdo->prepare('SELECT id FROM site_menus WHERE slug = :slug AND id <> :id LIMIT 1');
        $duplicate->execute(['slug' => $slug, 'id' => $targetId]);
        if ($duplicate->fetchColumn() !== false) throw new CmsMediaTransferResolutionException('menu.slug_conflict', 'content.metadata.slug', 'شناسه منو در مقصد قبلاً استفاده شده است.');
        $pdo->prepare('UPDATE site_menus SET name = :name, slug = :slug, custom_html = :html WHERE id = :id')->execute(['name' => $name, 'slug' => $slug, 'html' => $html, 'id' => $targetId]);
        if ($appearanceReady) {
            $pdo->prepare('UPDATE site_menus SET template_key = :template, overlay_enabled = :overlay, sticky_enabled = :sticky WHERE id = :id')->execute([
                'template' => $payload->appearance->template_key, 'overlay' => (int) $payload->appearance->overlay_enabled,
                'sticky' => (int) $payload->appearance->sticky_enabled, 'id' => $targetId,
            ]);
        }
        $pdo->prepare('DELETE FROM site_menu_items WHERE menu_id = :id')->execute(['id' => $targetId]);
        $refs = [];
        $pending = cms_admin_transfer_to_array($payload->items);
        for ($depth = 0; $depth < 3 && $pending !== []; $depth++) {
            $next = [];
            foreach ($pending as $item) {
                $parentRef = $item['parent_ref'];
                if ($parentRef !== null && !isset($refs[$parentRef])) { $next[] = $item; continue; }
                $link = $item['link'];
                if ($link['kind'] === 'page') {
                    $page = $pdo->prepare("SELECT id, slug FROM content_items WHERE content_type = 'page' AND status = 'published' AND slug = :slug LIMIT 2");
                    $page->execute(['slug' => $link['slug']]);
                    $matches = $page->fetchAll(PDO::FETCH_ASSOC);
                    if (count($matches) !== 1) throw new CmsMediaTransferResolutionException('menu.page_not_found', 'content.items.' . $item['ref'] . '.link.slug', 'برگه منتشرشده مقصد با این slug پیدا نشد یا یکتا نیست.');
                    $linkType = 'dynamic'; $contentId = (int) $matches[0]['id']; $url = '/page/' . rawurlencode($matches[0]['slug']) . '/';
                } else { $linkType = 'static'; $contentId = null; $url = cms_menu_url_validate($link['url']); }
                $parentId = $parentRef === null ? null : $refs[$parentRef];
                if ($parentRef !== null) {
                    $depthQuery = $pdo->prepare('SELECT parent_id FROM site_menu_items WHERE id = :id AND menu_id = :menu');
                    $depthQuery->execute(['id' => $parentId, 'menu' => $targetId]);
                    $parent = $depthQuery->fetchColumn();
                    $level = 2;
                    while ($parent !== false && $parent !== null) {
                        $depthQuery->execute(['id' => (int) $parent, 'menu' => $targetId]);
                        $parent = $depthQuery->fetchColumn(); $level++;
                    }
                    if ($level > 3) throw new CmsMediaTransferResolutionException('menu.depth_limit', 'content.items.' . $item['ref'] . '.parent_ref', 'عمق منو از سه سطح بیشتر است.');
                }
                $insert = $pdo->prepare('INSERT INTO site_menu_items (menu_id,parent_id,title,link_type,content_id,url,target,status,sort_order) VALUES (:menu,:parent,:title,:kind,:content,:url,:target,:status,:sort)');
                $itemTitle = cms_menu_name_validate($item['title']);
                if (cms_content_transfer_unicode_length($itemTitle) > 120) throw new InvalidArgumentException('عنوان پیوند منو بیش از ۱۲۰ نویسه است.');
                $insert->execute(['menu'=>$targetId,'parent'=>$parentId,'title'=>$itemTitle,'kind'=>$linkType,'content'=>$contentId,'url'=>$url,'target'=>$item['target'],'status'=>$item['status'],'sort'=>$item['sort_order']]);
                $refs[$item['ref']] = (int) $pdo->lastInsertId();
            }
            $pending = $next;
        }
        if ($pending !== []) throw new CmsMediaTransferResolutionException('menu.parent_cycle', 'content.items', 'ساختار والدهای منو چرخه‌ای یا عمیق‌تر از حد مجاز است.');
        cms_media_repository_lock_content_references($pdo, ['next_source' => ['custom_html' => $html]]);
        cms_menu_repository_notify_multilingual($pdo);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/** Apply a page/article envelope using the existing guarded content repository update path. */
function cms_admin_transfer_apply_content(PDO $pdo, int $actorId, string $type, string $publicId, string $json): void
{
    $validated = cms_content_transfer_validate_json($json, $type);
    if (!$validated['ok']) throw new CmsContentTransferImportValidationException($validated['errors']);
    $current = cms_content_repository_find($pdo, $publicId);
    if (!is_array($current) || ($current['content_type'] ?? null) !== $type) throw new InvalidArgumentException('محتوای مقصد پیدا نشد.');
    if (!in_array($current['status'], ['draft','published'], true)) throw new InvalidArgumentException('محتوای بایگانی‌شده از این مسیر قابل جایگزینی نیست.');
    $payload = cms_admin_transfer_to_array($validated['envelope']->content);
    $document = cms_admin_transfer_resolve_document($pdo, $payload['document']);
    $categories = $type === 'article' ? cms_admin_transfer_resolve_categories($pdo, $payload['categories']) : [];
    $metadata = $payload['metadata'];
    $metadata['content_type'] = $type;
    $metadata['category_ids'] = $categories;
    $publishedAt = $current['status'] === 'published' && is_string($current['published_at'] ?? null) ? (string) $current['published_at'] : '';
    cms_content_repository_update(
        $pdo, $actorId, $publicId, (string) $current['source_hash'], $metadata, $document,
        (string) $current['status'], $publishedAt
    );
}

/** Stable exception carrying already-safe validation issues for the HTTP endpoint. */
class CmsContentTransferImportValidationException extends RuntimeException
{
    public function __construct(public readonly array $errors) { parent::__construct('Transfer validation failed.'); }
}
, 0, $nodes, $errors);
            if (($root->format ?? null) !== 'kaveh-admin-transfer' || ($root->format_version ?? null) !== 1 || ($root->content_type ?? null) !== $type || !cms_content_transfer_timestamp_is_valid($root->exported_at ?? null)) {
                $errors[] = cms_content_transfer_issue('envelope.invalid', '$', 'قالب یا نوع کد انتقال با بخش مقصد سازگار نیست.', 'کد مخصوص همین بخش را از نصب مبدأ دریافت کنید.');
            }
            $payload = $root->content ?? null;
            if (!$payload instanceof stdClass) $errors[] = cms_content_transfer_issue('schema.type', 'content', 'بخش content باید شیء JSON باشد.', 'ساختار content را اصلاح کنید.');
            elseif ($type === 'footer') {
                cms_content_transfer_check_keys($payload, ['html','footer_menu_slug'], ['html','footer_menu_slug'], 'content', $errors);
                if (!is_string($payload->html ?? null) || strlen($payload->html) > 524288 || preg_match('//u', is_string($payload->html ?? null) ? $payload->html : '') !== 1) $errors[] = cms_content_transfer_issue('footer.html_invalid', 'content.html', 'HTML فوتر باید متن UTF-8 و حداکثر ۵۱۲ کیلوبایت باشد.', 'HTML فوتر را اصلاح کنید.');
                if (($payload->footer_menu_slug ?? null) !== null && (!is_string($payload->footer_menu_slug) || preg_match('/\A[a-z][a-z0-9_-]{2,63}\z/D', $payload->footer_menu_slug) !== 1)) $errors[] = cms_content_transfer_issue('footer.menu_invalid', 'content.footer_menu_slug', 'شناسه منوی فوتر معتبر نیست.', 'شناسه منوی منتشرشده را بررسی کنید.');
            } else {
                cms_content_transfer_check_keys($payload, ['metadata','items','custom_html','appearance'], ['metadata','items','custom_html','appearance'], 'content', $errors);
                if (!(($payload->metadata ?? null) instanceof stdClass) || !(($payload->appearance ?? null) instanceof stdClass) || !is_array($payload->items) || !array_is_list($payload->items) || count($payload->items) > 500 || !is_string($payload->custom_html ?? null) || strlen($payload->custom_html) > 524288) {
                    $errors[] = cms_content_transfer_issue('menu.payload_invalid', 'content', 'ساختار منو یا تعداد پیوندها معتبر نیست.', 'قالب منو را مطابق نسخه اول اصلاح کنید.');
                } else {
                    cms_content_transfer_check_keys($payload->metadata, ['name','slug','status'], ['name','slug','status'], 'content.metadata', $errors);
                    cms_content_transfer_check_keys($payload->appearance, ['template_key','overlay_enabled','sticky_enabled'], ['template_key','overlay_enabled','sticky_enabled'], 'content.appearance', $errors);
                    if (!is_string($payload->metadata->name ?? null) || cms_content_transfer_unicode_length((string) ($payload->metadata->name ?? '')) > 120 || !is_string($payload->metadata->slug ?? null) || !is_string($payload->metadata->status ?? null) || !in_array($payload->metadata->status, ['draft','published'], true) || !is_string($payload->appearance->template_key ?? null) || strlen($payload->appearance->template_key) > 24 || preg_match('/\\A[a-z0-9_-]+\\z/D', $payload->appearance->template_key) !== 1 || !is_bool($payload->appearance->overlay_enabled ?? null) || !is_bool($payload->appearance->sticky_enabled ?? null) || ($payload->appearance->overlay_enabled && $payload->appearance->sticky_enabled)) $errors[] = cms_content_transfer_issue('menu.metadata_invalid', 'content.metadata', 'اطلاعات یا تنظیمات نمایش منو معتبر نیست.', 'نام، شناسه و تنظیمات نمایش منو را بررسی کنید.');
                    $seen = [];
                    foreach ($payload->items as $i => $item) {
                        $path = 'content.items[' . $i . ']';
                        if (!$item instanceof stdClass) { $errors[] = cms_content_transfer_issue('schema.type', $path, 'پیوند منو باید شیء JSON باشد.', 'ساختار پیوند را اصلاح کنید.'); continue; }
                        cms_content_transfer_check_keys($item, ['ref','parent_ref','title','link','target','status','sort_order'], ['ref','parent_ref','title','link','target','status','sort_order'], $path, $errors);
                        if (!is_string($item->ref ?? null) || preg_match('/\Aitem-[1-9][0-9]{0,2}\z/D', $item->ref) !== 1 || isset($seen[$item->ref])) $errors[] = cms_content_transfer_issue('menu.item_ref_invalid', $path . '.ref', 'شناسه داخلی پیوند تکراری یا نامعتبر است.', 'شناسه‌های item را یکتا کنید.');
                        else $seen[$item->ref] = $item;
                        if (!is_string($item->title ?? null) || trim($item->title) === '' || cms_content_transfer_unicode_length($item->title) > 120 || !in_array($item->target ?? null, ['_self','_blank'], true) || !in_array($item->status ?? null, ['active','disabled'], true) || !is_int($item->sort_order ?? null) || $item->sort_order < 0 || $item->sort_order > 1000000 || !(($item->link ?? null) instanceof stdClass)) $errors[] = cms_content_transfer_issue('menu.item_invalid', $path, 'عنوان، ترتیب، وضعیت یا پیوند منو معتبر نیست.', 'فیلدهای پیوند را مطابق قالب انتقال اصلاح کنید.');
                        if (($item->link ?? null) instanceof stdClass) {
                            if (($item->link->kind ?? null) === 'static') { if (!is_string($item->link->url ?? null)) $errors[] = cms_content_transfer_issue('menu.url_invalid', $path . '.link.url', 'نشانی پیوند ثابت معتبر نیست.', 'نشانی داخلی یا HTTPS وارد کنید.'); }
                            elseif (($item->link->kind ?? null) === 'page') { if (!is_string($item->link->slug ?? null) || preg_match('/\A[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*\z/uD', $item->link->slug) !== 1) $errors[] = cms_content_transfer_issue('menu.page_invalid', $path . '.link.slug', 'شناسه برگه پیوند پویا معتبر نیست.', 'slug برگه منتشرشده را بررسی کنید.'); }
                            else $errors[] = cms_content_transfer_issue('menu.link_kind_invalid', $path . '.link.kind', 'نوع پیوند پشتیبانی نمی‌شود.', 'از static یا page استفاده کنید.');
                        }
                    }
                    foreach ($payload->items as $i => $item) if ($item instanceof stdClass && $item->parent_ref !== null && (!is_string($item->parent_ref) || !isset($seen[$item->parent_ref]))) $errors[] = cms_content_transfer_issue('menu.parent_missing', 'content.items[' . $i . '].parent_ref', 'والد پیوند در فایل وجود ندارد.', 'parent_ref را به ref موجود متصل کنید.');
                }
            }
        } elseif ($root === null && $errors === []) $errors[] = cms_content_transfer_issue('json.root_type', '$', 'ریشه JSON باید شیء باشد.', 'کد کامل JSON را وارد کنید.');
    }
    return ['ok' => $errors === [], 'root' => $errors === [] ? $root : null, 'errors' => $errors, 'report' => $errors === [] ? '' : cms_content_transfer_error_report($errors)];
}

/** Apply one validated admin-surface envelope atomically to the selected menu or footer. */
function cms_admin_transfer_apply_admin(PDO $pdo, int $actorId, string $type, int $targetId, stdClass $root): void
{
    $payload = $root->content;
    if ($type === 'footer') {
        $html = $payload->html;
        $slug = $payload->footer_menu_slug;
        $ready = cms_settings_repository_navigation_appearance_ready($pdo);
        if (!$ready && $slug !== null && $slug !== '') throw new CmsMediaTransferResolutionException('footer.schema_unavailable', 'content.footer_menu_slug', 'ساختار انتخاب منوی فوتر در این نصب فعال نیست.');
        if ($slug !== null && $slug !== '' && cms_menu_repository_find_published_by_slug($pdo, $slug) === null) throw new CmsMediaTransferResolutionException('footer.menu_not_found', 'content.footer_menu_slug', 'منوی منتشرشده مقصد با این شناسه پیدا نشد.');
        if (!class_exists(DOMDocument::class)) throw new RuntimeException('PHP DOM extension is required.');
        if (preg_match('/<(?:img|video|audio|source|picture|iframe)\\b|url\\s*\\(/i', $html) === 1) throw new CmsMediaTransferResolutionException('media.html_embedded_unsupported', 'content.html', 'HTML فوتر رسانه جاسازی‌شده دارد و رسانه باید جداگانه در مقصد موجود باشد.');
        $clean = cms_content_render_sanitize_html($html, true);
        if (!hash_equals($html, $clean)) throw new CmsMediaTransferResolutionException('footer.html_policy', 'content.html', 'HTML انتقالی با قواعد امنیتی مقصد سازگار نیست و برای حفظ دقیق آن پذیرفته نشد.');
        $pdo->beginTransaction();
        try {
            if (!cms_authorization_lock_permission($pdo, $actorId, 'menus.manage')) throw new RuntimeException('Permission was revoked.');
            cms_media_repository_lock_content_references($pdo, ['next_source' => ['footer_html' => $html]]);
            if ($ready) {
                $statement = $pdo->prepare('UPDATE site_settings SET footer_html = :html, footer_menu_slug = :slug WHERE id = 1');
                $statement->execute(['html' => $html, 'slug' => $slug]);
            } else {
                $statement = $pdo->prepare('UPDATE site_settings SET footer_html = :html WHERE id = 1');
                $statement->execute(['html' => $html]);
            }
            if ($statement->rowCount() < 1) {
                $exists = $pdo->query('SELECT 1 FROM site_settings WHERE id = 1')->fetchColumn();
                if ($exists === false) throw new RuntimeException('Site settings row is missing.');
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        return;
    }

    if ($targetId < 1) throw new InvalidArgumentException('شناسه منوی مقصد معتبر نیست.');
    $menu = cms_menu_repository_find($pdo, $targetId);
    if (!is_array($menu)) throw new InvalidArgumentException('منوی مقصد پیدا نشد.');
    $html = $payload->custom_html;
    if (!class_exists(DOMDocument::class)) throw new RuntimeException('PHP DOM extension is required.');
    if (preg_match('/<(?:img|video|audio|source|picture|iframe)\\b|url\\s*\\(/i', $html) === 1) throw new CmsMediaTransferResolutionException('media.html_embedded_unsupported', 'content.custom_html', 'HTML منو رسانه جاسازی‌شده دارد و رسانه باید جداگانه در مقصد موجود باشد.');
    $clean = cms_content_render_sanitize_html($html, true);
    if (!hash_equals($html, $clean)) throw new CmsMediaTransferResolutionException('menu.html_policy', 'content.custom_html', 'HTML انتقالی با قواعد امنیتی مقصد سازگار نیست و برای حفظ دقیق آن پذیرفته نشد.');
     $name = cms_menu_name_validate($payload->metadata->name);
    if (cms_content_transfer_unicode_length($name) > 120) throw new InvalidArgumentException('نام منو بیش از ۱۲۰ نویسه است.');
    $slug = cms_menu_slug_validate($payload->metadata->slug);
    if (strlen($payload->appearance->template_key) > 24 || preg_match('/\\A[a-z0-9_-]+\\z/D', $payload->appearance->template_key) !== 1) throw new InvalidArgumentException('قالب منو معتبر نیست.');
    $appearanceReady = cms_menu_repository_appearance_ready($pdo);
    if (!$appearanceReady && ($payload->appearance->overlay_enabled || $payload->appearance->sticky_enabled || $payload->appearance->template_key !== 'classic')) throw new CmsMediaTransferResolutionException('menu.appearance_unavailable', 'content.appearance', 'تنظیمات نمایشی انتقالی در ساختار دیتابیس مقصد فعال نیست.');
    if ($payload->appearance->overlay_enabled && $payload->appearance->sticky_enabled) throw new InvalidArgumentException('حالت پوششی و چسبان هم‌زمان مجاز نیست.');
    $pdo->beginTransaction();
    try {
        if (!cms_authorization_lock_permission($pdo, $actorId, 'menus.manage')) throw new RuntimeException('Permission was revoked.');
        $lock = $pdo->prepare('SELECT id FROM site_menus WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $targetId]);
        if (!$lock->fetchColumn()) throw new RuntimeException('Menu target changed.');
        $duplicate = $pdo->prepare('SELECT id FROM site_menus WHERE slug = :slug AND id <> :id LIMIT 1');
        $duplicate->execute(['slug' => $slug, 'id' => $targetId]);
        if ($duplicate->fetchColumn() !== false) throw new CmsMediaTransferResolutionException('menu.slug_conflict', 'content.metadata.slug', 'شناسه منو در مقصد قبلاً استفاده شده است.');
        $pdo->prepare('UPDATE site_menus SET name = :name, slug = :slug, custom_html = :html WHERE id = :id')->execute(['name' => $name, 'slug' => $slug, 'html' => $html, 'id' => $targetId]);
        if ($appearanceReady) {
            $pdo->prepare('UPDATE site_menus SET template_key = :template, overlay_enabled = :overlay, sticky_enabled = :sticky WHERE id = :id')->execute([
                'template' => $payload->appearance->template_key, 'overlay' => (int) $payload->appearance->overlay_enabled,
                'sticky' => (int) $payload->appearance->sticky_enabled, 'id' => $targetId,
            ]);
        }
        $pdo->prepare('DELETE FROM site_menu_items WHERE menu_id = :id')->execute(['id' => $targetId]);
        $refs = [];
        $pending = cms_admin_transfer_to_array($payload->items);
        for ($depth = 0; $depth < 3 && $pending !== []; $depth++) {
            $next = [];
            foreach ($pending as $item) {
                $parentRef = $item['parent_ref'];
                if ($parentRef !== null && !isset($refs[$parentRef])) { $next[] = $item; continue; }
                $link = $item['link'];
                if ($link['kind'] === 'page') {
                    $page = $pdo->prepare("SELECT id, slug FROM content_items WHERE content_type = 'page' AND status = 'published' AND slug = :slug LIMIT 2");
                    $page->execute(['slug' => $link['slug']]);
                    $matches = $page->fetchAll(PDO::FETCH_ASSOC);
                    if (count($matches) !== 1) throw new CmsMediaTransferResolutionException('menu.page_not_found', 'content.items.' . $item['ref'] . '.link.slug', 'برگه منتشرشده مقصد با این slug پیدا نشد یا یکتا نیست.');
                    $linkType = 'dynamic'; $contentId = (int) $matches[0]['id']; $url = '/page/' . rawurlencode($matches[0]['slug']) . '/';
                } else { $linkType = 'static'; $contentId = null; $url = cms_menu_url_validate($link['url']); }
                $parentId = $parentRef === null ? null : $refs[$parentRef];
                if ($parentRef !== null) {
                    $depthQuery = $pdo->prepare('SELECT parent_id FROM site_menu_items WHERE id = :id AND menu_id = :menu');
                    $depthQuery->execute(['id' => $parentId, 'menu' => $targetId]);
                    $parent = $depthQuery->fetchColumn();
                    $level = 2;
                    while ($parent !== false && $parent !== null) {
                        $depthQuery->execute(['id' => (int) $parent, 'menu' => $targetId]);
                        $parent = $depthQuery->fetchColumn(); $level++;
                    }
                    if ($level > 3) throw new CmsMediaTransferResolutionException('menu.depth_limit', 'content.items.' . $item['ref'] . '.parent_ref', 'عمق منو از سه سطح بیشتر است.');
                }
                $insert = $pdo->prepare('INSERT INTO site_menu_items (menu_id,parent_id,title,link_type,content_id,url,target,status,sort_order) VALUES (:menu,:parent,:title,:kind,:content,:url,:target,:status,:sort)');
                $itemTitle = cms_menu_name_validate($item['title']);
                if (cms_content_transfer_unicode_length($itemTitle) > 120) throw new InvalidArgumentException('عنوان پیوند منو بیش از ۱۲۰ نویسه است.');
                $insert->execute(['menu'=>$targetId,'parent'=>$parentId,'title'=>$itemTitle,'kind'=>$linkType,'content'=>$contentId,'url'=>$url,'target'=>$item['target'],'status'=>$item['status'],'sort'=>$item['sort_order']]);
                $refs[$item['ref']] = (int) $pdo->lastInsertId();
            }
            $pending = $next;
        }
        if ($pending !== []) throw new CmsMediaTransferResolutionException('menu.parent_cycle', 'content.items', 'ساختار والدهای منو چرخه‌ای یا عمیق‌تر از حد مجاز است.');
        cms_media_repository_lock_content_references($pdo, ['next_source' => ['custom_html' => $html]]);
        cms_menu_repository_notify_multilingual($pdo);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/** Apply a page/article envelope using the existing guarded content repository update path. */
function cms_admin_transfer_apply_content(PDO $pdo, int $actorId, string $type, string $publicId, string $json): void
{
    $validated = cms_content_transfer_validate_json($json, $type);
    if (!$validated['ok']) throw new CmsContentTransferImportValidationException($validated['errors']);
    $current = cms_content_repository_find($pdo, $publicId);
    if (!is_array($current) || ($current['content_type'] ?? null) !== $type) throw new InvalidArgumentException('محتوای مقصد پیدا نشد.');
    if (!in_array($current['status'], ['draft','published'], true)) throw new InvalidArgumentException('محتوای بایگانی‌شده از این مسیر قابل جایگزینی نیست.');
    $payload = cms_admin_transfer_to_array($validated['envelope']->content);
    $document = cms_admin_transfer_resolve_document($pdo, $payload['document']);
    $categories = $type === 'article' ? cms_admin_transfer_resolve_categories($pdo, $payload['categories']) : [];
    $metadata = $payload['metadata'];
    $metadata['content_type'] = $type;
    $metadata['category_ids'] = $categories;
    $publishedAt = $current['status'] === 'published' && is_string($current['published_at'] ?? null) ? (string) $current['published_at'] : '';
    cms_content_repository_update(
        $pdo, $actorId, $publicId, (string) $current['source_hash'], $metadata, $document,
        (string) $current['status'], $publishedAt
    );
}

/** Stable exception carrying already-safe validation issues for the HTTP endpoint. */
class CmsContentTransferImportValidationException extends RuntimeException
{
    public function __construct(public readonly array $errors) { parent::__construct('Transfer validation failed.'); }
}
, 0, $nodes, $errors);
            cms_content_transfer_check_keys($root, ['format','format_version','content_type','exported_at','content'], ['format','format_version','content_type','exported_at','content'], '
            if (($root->format ?? null) !== 'kaveh-admin-transfer' || ($root->format_version ?? null) !== 1 || ($root->content_type ?? null) !== $type || !cms_content_transfer_timestamp_is_valid($root->exported_at ?? null)) {
                $errors[] = cms_content_transfer_issue('envelope.invalid', '$', 'قالب یا نوع کد انتقال با بخش مقصد سازگار نیست.', 'کد مخصوص همین بخش را از نصب مبدأ دریافت کنید.');
            }
            $payload = $root->content ?? null;
            if (!$payload instanceof stdClass) $errors[] = cms_content_transfer_issue('schema.type', 'content', 'بخش content باید شیء JSON باشد.', 'ساختار content را اصلاح کنید.');
            elseif ($type === 'footer') {
                cms_content_transfer_check_keys($payload, ['html','footer_menu_slug'], ['html','footer_menu_slug'], 'content', $errors);
                if (!is_string($payload->html ?? null) || strlen($payload->html) > 524288 || preg_match('//u', is_string($payload->html ?? null) ? $payload->html : '') !== 1) $errors[] = cms_content_transfer_issue('footer.html_invalid', 'content.html', 'HTML فوتر باید متن UTF-8 و حداکثر ۵۱۲ کیلوبایت باشد.', 'HTML فوتر را اصلاح کنید.');
                if (($payload->footer_menu_slug ?? null) !== null && (!is_string($payload->footer_menu_slug) || preg_match('/\A[a-z][a-z0-9_-]{2,63}\z/D', $payload->footer_menu_slug) !== 1)) $errors[] = cms_content_transfer_issue('footer.menu_invalid', 'content.footer_menu_slug', 'شناسه منوی فوتر معتبر نیست.', 'شناسه منوی منتشرشده را بررسی کنید.');
            } else {
                cms_content_transfer_check_keys($payload, ['metadata','items','custom_html','appearance'], ['metadata','items','custom_html','appearance'], 'content', $errors);
                if (!(($payload->metadata ?? null) instanceof stdClass) || !(($payload->appearance ?? null) instanceof stdClass) || !is_array($payload->items) || !array_is_list($payload->items) || count($payload->items) > 500 || !is_string($payload->custom_html ?? null) || strlen($payload->custom_html) > 524288) {
                    $errors[] = cms_content_transfer_issue('menu.payload_invalid', 'content', 'ساختار منو یا تعداد پیوندها معتبر نیست.', 'قالب منو را مطابق نسخه اول اصلاح کنید.');
                } else {
                    cms_content_transfer_check_keys($payload->metadata, ['name','slug','status'], ['name','slug','status'], 'content.metadata', $errors);
                    cms_content_transfer_check_keys($payload->appearance, ['template_key','overlay_enabled','sticky_enabled'], ['template_key','overlay_enabled','sticky_enabled'], 'content.appearance', $errors);
                    if (!is_string($payload->metadata->name ?? null) || cms_content_transfer_unicode_length((string) ($payload->metadata->name ?? '')) > 120 || !is_string($payload->metadata->slug ?? null) || !is_string($payload->metadata->status ?? null) || !in_array($payload->metadata->status, ['draft','published'], true) || !is_string($payload->appearance->template_key ?? null) || strlen($payload->appearance->template_key) > 24 || preg_match('/\\A[a-z0-9_-]+\\z/D', $payload->appearance->template_key) !== 1 || !is_bool($payload->appearance->overlay_enabled ?? null) || !is_bool($payload->appearance->sticky_enabled ?? null) || ($payload->appearance->overlay_enabled && $payload->appearance->sticky_enabled)) $errors[] = cms_content_transfer_issue('menu.metadata_invalid', 'content.metadata', 'اطلاعات یا تنظیمات نمایش منو معتبر نیست.', 'نام، شناسه و تنظیمات نمایش منو را بررسی کنید.');
                    $seen = [];
                    foreach ($payload->items as $i => $item) {
                        $path = 'content.items[' . $i . ']';
                        if (!$item instanceof stdClass) { $errors[] = cms_content_transfer_issue('schema.type', $path, 'پیوند منو باید شیء JSON باشد.', 'ساختار پیوند را اصلاح کنید.'); continue; }
                        cms_content_transfer_check_keys($item, ['ref','parent_ref','title','link','target','status','sort_order'], ['ref','parent_ref','title','link','target','status','sort_order'], $path, $errors);
                        if (!is_string($item->ref ?? null) || preg_match('/\Aitem-[1-9][0-9]{0,2}\z/D', $item->ref) !== 1 || isset($seen[$item->ref])) $errors[] = cms_content_transfer_issue('menu.item_ref_invalid', $path . '.ref', 'شناسه داخلی پیوند تکراری یا نامعتبر است.', 'شناسه‌های item را یکتا کنید.');
                        else $seen[$item->ref] = $item;
                        if (!is_string($item->title ?? null) || trim($item->title) === '' || cms_content_transfer_unicode_length($item->title) > 120 || !in_array($item->target ?? null, ['_self','_blank'], true) || !in_array($item->status ?? null, ['active','disabled'], true) || !is_int($item->sort_order ?? null) || $item->sort_order < 0 || $item->sort_order > 1000000 || !(($item->link ?? null) instanceof stdClass)) $errors[] = cms_content_transfer_issue('menu.item_invalid', $path, 'عنوان، ترتیب، وضعیت یا پیوند منو معتبر نیست.', 'فیلدهای پیوند را مطابق قالب انتقال اصلاح کنید.');
                        if (($item->link ?? null) instanceof stdClass) {
                            if (($item->link->kind ?? null) === 'static') { if (!is_string($item->link->url ?? null)) $errors[] = cms_content_transfer_issue('menu.url_invalid', $path . '.link.url', 'نشانی پیوند ثابت معتبر نیست.', 'نشانی داخلی یا HTTPS وارد کنید.'); }
                            elseif (($item->link->kind ?? null) === 'page') { if (!is_string($item->link->slug ?? null) || preg_match('/\A[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*\z/uD', $item->link->slug) !== 1) $errors[] = cms_content_transfer_issue('menu.page_invalid', $path . '.link.slug', 'شناسه برگه پیوند پویا معتبر نیست.', 'slug برگه منتشرشده را بررسی کنید.'); }
                            else $errors[] = cms_content_transfer_issue('menu.link_kind_invalid', $path . '.link.kind', 'نوع پیوند پشتیبانی نمی‌شود.', 'از static یا page استفاده کنید.');
                        }
                    }
                    foreach ($payload->items as $i => $item) if ($item instanceof stdClass && $item->parent_ref !== null && (!is_string($item->parent_ref) || !isset($seen[$item->parent_ref]))) $errors[] = cms_content_transfer_issue('menu.parent_missing', 'content.items[' . $i . '].parent_ref', 'والد پیوند در فایل وجود ندارد.', 'parent_ref را به ref موجود متصل کنید.');
                }
            }
        } elseif ($root === null && $errors === []) $errors[] = cms_content_transfer_issue('json.root_type', '$', 'ریشه JSON باید شیء باشد.', 'کد کامل JSON را وارد کنید.');
    }
    return ['ok' => $errors === [], 'root' => $errors === [] ? $root : null, 'errors' => $errors, 'report' => $errors === [] ? '' : cms_content_transfer_error_report($errors)];
}

/** Apply one validated admin-surface envelope atomically to the selected menu or footer. */
function cms_admin_transfer_apply_admin(PDO $pdo, int $actorId, string $type, int $targetId, stdClass $root): void
{
    $payload = $root->content;
    if ($type === 'footer') {
        $html = $payload->html;
        $slug = $payload->footer_menu_slug;
        $ready = cms_settings_repository_navigation_appearance_ready($pdo);
        if (!$ready && $slug !== null && $slug !== '') throw new CmsMediaTransferResolutionException('footer.schema_unavailable', 'content.footer_menu_slug', 'ساختار انتخاب منوی فوتر در این نصب فعال نیست.');
        if ($slug !== null && $slug !== '' && cms_menu_repository_find_published_by_slug($pdo, $slug) === null) throw new CmsMediaTransferResolutionException('footer.menu_not_found', 'content.footer_menu_slug', 'منوی منتشرشده مقصد با این شناسه پیدا نشد.');
        if (!class_exists(DOMDocument::class)) throw new RuntimeException('PHP DOM extension is required.');
        if (preg_match('/<(?:img|video|audio|source|picture|iframe)\\b|url\\s*\\(/i', $html) === 1) throw new CmsMediaTransferResolutionException('media.html_embedded_unsupported', 'content.html', 'HTML فوتر رسانه جاسازی‌شده دارد و رسانه باید جداگانه در مقصد موجود باشد.');
        $clean = cms_content_render_sanitize_html($html, true);
        if (!hash_equals($html, $clean)) throw new CmsMediaTransferResolutionException('footer.html_policy', 'content.html', 'HTML انتقالی با قواعد امنیتی مقصد سازگار نیست و برای حفظ دقیق آن پذیرفته نشد.');
        $pdo->beginTransaction();
        try {
            if (!cms_authorization_lock_permission($pdo, $actorId, 'menus.manage')) throw new RuntimeException('Permission was revoked.');
            cms_media_repository_lock_content_references($pdo, ['next_source' => ['footer_html' => $html]]);
            if ($ready) {
                $statement = $pdo->prepare('UPDATE site_settings SET footer_html = :html, footer_menu_slug = :slug WHERE id = 1');
                $statement->execute(['html' => $html, 'slug' => $slug]);
            } else {
                $statement = $pdo->prepare('UPDATE site_settings SET footer_html = :html WHERE id = 1');
                $statement->execute(['html' => $html]);
            }
            if ($statement->rowCount() < 1) {
                $exists = $pdo->query('SELECT 1 FROM site_settings WHERE id = 1')->fetchColumn();
                if ($exists === false) throw new RuntimeException('Site settings row is missing.');
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        return;
    }

    if ($targetId < 1) throw new InvalidArgumentException('شناسه منوی مقصد معتبر نیست.');
    $menu = cms_menu_repository_find($pdo, $targetId);
    if (!is_array($menu)) throw new InvalidArgumentException('منوی مقصد پیدا نشد.');
    $html = $payload->custom_html;
    if (!class_exists(DOMDocument::class)) throw new RuntimeException('PHP DOM extension is required.');
    if (preg_match('/<(?:img|video|audio|source|picture|iframe)\\b|url\\s*\\(/i', $html) === 1) throw new CmsMediaTransferResolutionException('media.html_embedded_unsupported', 'content.custom_html', 'HTML منو رسانه جاسازی‌شده دارد و رسانه باید جداگانه در مقصد موجود باشد.');
    $clean = cms_content_render_sanitize_html($html, true);
    if (!hash_equals($html, $clean)) throw new CmsMediaTransferResolutionException('menu.html_policy', 'content.custom_html', 'HTML انتقالی با قواعد امنیتی مقصد سازگار نیست و برای حفظ دقیق آن پذیرفته نشد.');
     $name = cms_menu_name_validate($payload->metadata->name);
    if (cms_content_transfer_unicode_length($name) > 120) throw new InvalidArgumentException('نام منو بیش از ۱۲۰ نویسه است.');
    $slug = cms_menu_slug_validate($payload->metadata->slug);
    if (strlen($payload->appearance->template_key) > 24 || preg_match('/\\A[a-z0-9_-]+\\z/D', $payload->appearance->template_key) !== 1) throw new InvalidArgumentException('قالب منو معتبر نیست.');
    $appearanceReady = cms_menu_repository_appearance_ready($pdo);
    if (!$appearanceReady && ($payload->appearance->overlay_enabled || $payload->appearance->sticky_enabled || $payload->appearance->template_key !== 'classic')) throw new CmsMediaTransferResolutionException('menu.appearance_unavailable', 'content.appearance', 'تنظیمات نمایشی انتقالی در ساختار دیتابیس مقصد فعال نیست.');
    if ($payload->appearance->overlay_enabled && $payload->appearance->sticky_enabled) throw new InvalidArgumentException('حالت پوششی و چسبان هم‌زمان مجاز نیست.');
    $pdo->beginTransaction();
    try {
        if (!cms_authorization_lock_permission($pdo, $actorId, 'menus.manage')) throw new RuntimeException('Permission was revoked.');
        $lock = $pdo->prepare('SELECT id FROM site_menus WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $targetId]);
        if (!$lock->fetchColumn()) throw new RuntimeException('Menu target changed.');
        $duplicate = $pdo->prepare('SELECT id FROM site_menus WHERE slug = :slug AND id <> :id LIMIT 1');
        $duplicate->execute(['slug' => $slug, 'id' => $targetId]);
        if ($duplicate->fetchColumn() !== false) throw new CmsMediaTransferResolutionException('menu.slug_conflict', 'content.metadata.slug', 'شناسه منو در مقصد قبلاً استفاده شده است.');
        $pdo->prepare('UPDATE site_menus SET name = :name, slug = :slug, custom_html = :html WHERE id = :id')->execute(['name' => $name, 'slug' => $slug, 'html' => $html, 'id' => $targetId]);
        if ($appearanceReady) {
            $pdo->prepare('UPDATE site_menus SET template_key = :template, overlay_enabled = :overlay, sticky_enabled = :sticky WHERE id = :id')->execute([
                'template' => $payload->appearance->template_key, 'overlay' => (int) $payload->appearance->overlay_enabled,
                'sticky' => (int) $payload->appearance->sticky_enabled, 'id' => $targetId,
            ]);
        }
        $pdo->prepare('DELETE FROM site_menu_items WHERE menu_id = :id')->execute(['id' => $targetId]);
        $refs = [];
        $pending = cms_admin_transfer_to_array($payload->items);
        for ($depth = 0; $depth < 3 && $pending !== []; $depth++) {
            $next = [];
            foreach ($pending as $item) {
                $parentRef = $item['parent_ref'];
                if ($parentRef !== null && !isset($refs[$parentRef])) { $next[] = $item; continue; }
                $link = $item['link'];
                if ($link['kind'] === 'page') {
                    $page = $pdo->prepare("SELECT id, slug FROM content_items WHERE content_type = 'page' AND status = 'published' AND slug = :slug LIMIT 2");
                    $page->execute(['slug' => $link['slug']]);
                    $matches = $page->fetchAll(PDO::FETCH_ASSOC);
                    if (count($matches) !== 1) throw new CmsMediaTransferResolutionException('menu.page_not_found', 'content.items.' . $item['ref'] . '.link.slug', 'برگه منتشرشده مقصد با این slug پیدا نشد یا یکتا نیست.');
                    $linkType = 'dynamic'; $contentId = (int) $matches[0]['id']; $url = '/page/' . rawurlencode($matches[0]['slug']) . '/';
                } else { $linkType = 'static'; $contentId = null; $url = cms_menu_url_validate($link['url']); }
                $parentId = $parentRef === null ? null : $refs[$parentRef];
                if ($parentRef !== null) {
                    $depthQuery = $pdo->prepare('SELECT parent_id FROM site_menu_items WHERE id = :id AND menu_id = :menu');
                    $depthQuery->execute(['id' => $parentId, 'menu' => $targetId]);
                    $parent = $depthQuery->fetchColumn();
                    $level = 2;
                    while ($parent !== false && $parent !== null) {
                        $depthQuery->execute(['id' => (int) $parent, 'menu' => $targetId]);
                        $parent = $depthQuery->fetchColumn(); $level++;
                    }
                    if ($level > 3) throw new CmsMediaTransferResolutionException('menu.depth_limit', 'content.items.' . $item['ref'] . '.parent_ref', 'عمق منو از سه سطح بیشتر است.');
                }
                $insert = $pdo->prepare('INSERT INTO site_menu_items (menu_id,parent_id,title,link_type,content_id,url,target,status,sort_order) VALUES (:menu,:parent,:title,:kind,:content,:url,:target,:status,:sort)');
                $itemTitle = cms_menu_name_validate($item['title']);
                if (cms_content_transfer_unicode_length($itemTitle) > 120) throw new InvalidArgumentException('عنوان پیوند منو بیش از ۱۲۰ نویسه است.');
                $insert->execute(['menu'=>$targetId,'parent'=>$parentId,'title'=>$itemTitle,'kind'=>$linkType,'content'=>$contentId,'url'=>$url,'target'=>$item['target'],'status'=>$item['status'],'sort'=>$item['sort_order']]);
                $refs[$item['ref']] = (int) $pdo->lastInsertId();
            }
            $pending = $next;
        }
        if ($pending !== []) throw new CmsMediaTransferResolutionException('menu.parent_cycle', 'content.items', 'ساختار والدهای منو چرخه‌ای یا عمیق‌تر از حد مجاز است.');
        cms_media_repository_lock_content_references($pdo, ['next_source' => ['custom_html' => $html]]);
        cms_menu_repository_notify_multilingual($pdo);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/** Apply a page/article envelope using the existing guarded content repository update path. */
function cms_admin_transfer_apply_content(PDO $pdo, int $actorId, string $type, string $publicId, string $json): void
{
    $validated = cms_content_transfer_validate_json($json, $type);
    if (!$validated['ok']) throw new CmsContentTransferImportValidationException($validated['errors']);
    $current = cms_content_repository_find($pdo, $publicId);
    if (!is_array($current) || ($current['content_type'] ?? null) !== $type) throw new InvalidArgumentException('محتوای مقصد پیدا نشد.');
    if (!in_array($current['status'], ['draft','published'], true)) throw new InvalidArgumentException('محتوای بایگانی‌شده از این مسیر قابل جایگزینی نیست.');
    $payload = cms_admin_transfer_to_array($validated['envelope']->content);
    $document = cms_admin_transfer_resolve_document($pdo, $payload['document']);
    $categories = $type === 'article' ? cms_admin_transfer_resolve_categories($pdo, $payload['categories']) : [];
    $metadata = $payload['metadata'];
    $metadata['content_type'] = $type;
    $metadata['category_ids'] = $categories;
    $publishedAt = $current['status'] === 'published' && is_string($current['published_at'] ?? null) ? (string) $current['published_at'] : '';
    cms_content_repository_update(
        $pdo, $actorId, $publicId, (string) $current['source_hash'], $metadata, $document,
        (string) $current['status'], $publishedAt
    );
}

/** Stable exception carrying already-safe validation issues for the HTTP endpoint. */
class CmsContentTransferImportValidationException extends RuntimeException
{
    public function __construct(public readonly array $errors) { parent::__construct('Transfer validation failed.'); }
}
, $errors);
            if (($root->format ?? null) !== 'kaveh-admin-transfer' || ($root->format_version ?? null) !== 1 || ($root->content_type ?? null) !== $type || !cms_content_transfer_timestamp_is_valid($root->exported_at ?? null)) {
                $errors[] = cms_content_transfer_issue('envelope.invalid', '$', 'قالب یا نوع کد انتقال با بخش مقصد سازگار نیست.', 'کد مخصوص همین بخش را از نصب مبدأ دریافت کنید.');
            }
            $payload = $root->content ?? null;
            if (!$payload instanceof stdClass) $errors[] = cms_content_transfer_issue('schema.type', 'content', 'بخش content باید شیء JSON باشد.', 'ساختار content را اصلاح کنید.');
            elseif ($type === 'footer') {
                cms_content_transfer_check_keys($payload, ['html','footer_menu_slug'], ['html','footer_menu_slug'], 'content', $errors);
                if (!is_string($payload->html ?? null) || strlen($payload->html) > 524288 || preg_match('//u', is_string($payload->html ?? null) ? $payload->html : '') !== 1) $errors[] = cms_content_transfer_issue('footer.html_invalid', 'content.html', 'HTML فوتر باید متن UTF-8 و حداکثر ۵۱۲ کیلوبایت باشد.', 'HTML فوتر را اصلاح کنید.');
                if (($payload->footer_menu_slug ?? null) !== null && (!is_string($payload->footer_menu_slug) || preg_match('/\A[a-z][a-z0-9_-]{2,63}\z/D', $payload->footer_menu_slug) !== 1)) $errors[] = cms_content_transfer_issue('footer.menu_invalid', 'content.footer_menu_slug', 'شناسه منوی فوتر معتبر نیست.', 'شناسه منوی منتشرشده را بررسی کنید.');
            } else {
                cms_content_transfer_check_keys($payload, ['metadata','items','custom_html','appearance'], ['metadata','items','custom_html','appearance'], 'content', $errors);
                if (!(($payload->metadata ?? null) instanceof stdClass) || !(($payload->appearance ?? null) instanceof stdClass) || !is_array($payload->items) || !array_is_list($payload->items) || count($payload->items) > 500 || !is_string($payload->custom_html ?? null) || strlen($payload->custom_html) > 524288) {
                    $errors[] = cms_content_transfer_issue('menu.payload_invalid', 'content', 'ساختار منو یا تعداد پیوندها معتبر نیست.', 'قالب منو را مطابق نسخه اول اصلاح کنید.');
                } else {
                    cms_content_transfer_check_keys($payload->metadata, ['name','slug','status'], ['name','slug','status'], 'content.metadata', $errors);
                    cms_content_transfer_check_keys($payload->appearance, ['template_key','overlay_enabled','sticky_enabled'], ['template_key','overlay_enabled','sticky_enabled'], 'content.appearance', $errors);
                    if (!is_string($payload->metadata->name ?? null) || cms_content_transfer_unicode_length((string) ($payload->metadata->name ?? '')) > 120 || !is_string($payload->metadata->slug ?? null) || !is_string($payload->metadata->status ?? null) || !in_array($payload->metadata->status, ['draft','published'], true) || !is_string($payload->appearance->template_key ?? null) || strlen($payload->appearance->template_key) > 24 || preg_match('/\\A[a-z0-9_-]+\\z/D', $payload->appearance->template_key) !== 1 || !is_bool($payload->appearance->overlay_enabled ?? null) || !is_bool($payload->appearance->sticky_enabled ?? null) || ($payload->appearance->overlay_enabled && $payload->appearance->sticky_enabled)) $errors[] = cms_content_transfer_issue('menu.metadata_invalid', 'content.metadata', 'اطلاعات یا تنظیمات نمایش منو معتبر نیست.', 'نام، شناسه و تنظیمات نمایش منو را بررسی کنید.');
                    $seen = [];
                    foreach ($payload->items as $i => $item) {
                        $path = 'content.items[' . $i . ']';
                        if (!$item instanceof stdClass) { $errors[] = cms_content_transfer_issue('schema.type', $path, 'پیوند منو باید شیء JSON باشد.', 'ساختار پیوند را اصلاح کنید.'); continue; }
                        cms_content_transfer_check_keys($item, ['ref','parent_ref','title','link','target','status','sort_order'], ['ref','parent_ref','title','link','target','status','sort_order'], $path, $errors);
                        if (!is_string($item->ref ?? null) || preg_match('/\Aitem-[1-9][0-9]{0,2}\z/D', $item->ref) !== 1 || isset($seen[$item->ref])) $errors[] = cms_content_transfer_issue('menu.item_ref_invalid', $path . '.ref', 'شناسه داخلی پیوند تکراری یا نامعتبر است.', 'شناسه‌های item را یکتا کنید.');
                        else $seen[$item->ref] = $item;
                        if (!is_string($item->title ?? null) || trim($item->title) === '' || cms_content_transfer_unicode_length($item->title) > 120 || !in_array($item->target ?? null, ['_self','_blank'], true) || !in_array($item->status ?? null, ['active','disabled'], true) || !is_int($item->sort_order ?? null) || $item->sort_order < 0 || $item->sort_order > 1000000 || !(($item->link ?? null) instanceof stdClass)) $errors[] = cms_content_transfer_issue('menu.item_invalid', $path, 'عنوان، ترتیب، وضعیت یا پیوند منو معتبر نیست.', 'فیلدهای پیوند را مطابق قالب انتقال اصلاح کنید.');
                        if (($item->link ?? null) instanceof stdClass) {
                            if (($item->link->kind ?? null) === 'static') { if (!is_string($item->link->url ?? null)) $errors[] = cms_content_transfer_issue('menu.url_invalid', $path . '.link.url', 'نشانی پیوند ثابت معتبر نیست.', 'نشانی داخلی یا HTTPS وارد کنید.'); }
                            elseif (($item->link->kind ?? null) === 'page') { if (!is_string($item->link->slug ?? null) || preg_match('/\A[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*\z/uD', $item->link->slug) !== 1) $errors[] = cms_content_transfer_issue('menu.page_invalid', $path . '.link.slug', 'شناسه برگه پیوند پویا معتبر نیست.', 'slug برگه منتشرشده را بررسی کنید.'); }
                            else $errors[] = cms_content_transfer_issue('menu.link_kind_invalid', $path . '.link.kind', 'نوع پیوند پشتیبانی نمی‌شود.', 'از static یا page استفاده کنید.');
                        }
                    }
                    foreach ($payload->items as $i => $item) if ($item instanceof stdClass && $item->parent_ref !== null && (!is_string($item->parent_ref) || !isset($seen[$item->parent_ref]))) $errors[] = cms_content_transfer_issue('menu.parent_missing', 'content.items[' . $i . '].parent_ref', 'والد پیوند در فایل وجود ندارد.', 'parent_ref را به ref موجود متصل کنید.');
                }
            }
        } elseif ($root === null && $errors === []) $errors[] = cms_content_transfer_issue('json.root_type', '$', 'ریشه JSON باید شیء باشد.', 'کد کامل JSON را وارد کنید.');
    }
    return ['ok' => $errors === [], 'root' => $errors === [] ? $root : null, 'errors' => $errors, 'report' => $errors === [] ? '' : cms_content_transfer_error_report($errors)];
}

/** Apply one validated admin-surface envelope atomically to the selected menu or footer. */
function cms_admin_transfer_apply_admin(PDO $pdo, int $actorId, string $type, int $targetId, stdClass $root): void
{
    $payload = $root->content;
    if ($type === 'footer') {
        $html = $payload->html;
        $slug = $payload->footer_menu_slug;
        $ready = cms_settings_repository_navigation_appearance_ready($pdo);
        if (!$ready && $slug !== null && $slug !== '') throw new CmsMediaTransferResolutionException('footer.schema_unavailable', 'content.footer_menu_slug', 'ساختار انتخاب منوی فوتر در این نصب فعال نیست.');
        if ($slug !== null && $slug !== '' && cms_menu_repository_find_published_by_slug($pdo, $slug) === null) throw new CmsMediaTransferResolutionException('footer.menu_not_found', 'content.footer_menu_slug', 'منوی منتشرشده مقصد با این شناسه پیدا نشد.');
        if (!class_exists(DOMDocument::class)) throw new RuntimeException('PHP DOM extension is required.');
        if (preg_match('/<(?:img|video|audio|source|picture|iframe)\\b|url\\s*\\(/i', $html) === 1) throw new CmsMediaTransferResolutionException('media.html_embedded_unsupported', 'content.html', 'HTML فوتر رسانه جاسازی‌شده دارد و رسانه باید جداگانه در مقصد موجود باشد.');
        $clean = cms_content_render_sanitize_html($html, true);
        if (!hash_equals($html, $clean)) throw new CmsMediaTransferResolutionException('footer.html_policy', 'content.html', 'HTML انتقالی با قواعد امنیتی مقصد سازگار نیست و برای حفظ دقیق آن پذیرفته نشد.');
        $pdo->beginTransaction();
        try {
            if (!cms_authorization_lock_permission($pdo, $actorId, 'menus.manage')) throw new RuntimeException('Permission was revoked.');
            cms_media_repository_lock_content_references($pdo, ['next_source' => ['footer_html' => $html]]);
            if ($ready) {
                $statement = $pdo->prepare('UPDATE site_settings SET footer_html = :html, footer_menu_slug = :slug WHERE id = 1');
                $statement->execute(['html' => $html, 'slug' => $slug]);
            } else {
                $statement = $pdo->prepare('UPDATE site_settings SET footer_html = :html WHERE id = 1');
                $statement->execute(['html' => $html]);
            }
            if ($statement->rowCount() < 1) {
                $exists = $pdo->query('SELECT 1 FROM site_settings WHERE id = 1')->fetchColumn();
                if ($exists === false) throw new RuntimeException('Site settings row is missing.');
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        return;
    }

    if ($targetId < 1) throw new InvalidArgumentException('شناسه منوی مقصد معتبر نیست.');
    $menu = cms_menu_repository_find($pdo, $targetId);
    if (!is_array($menu)) throw new InvalidArgumentException('منوی مقصد پیدا نشد.');
    $html = $payload->custom_html;
    if (!class_exists(DOMDocument::class)) throw new RuntimeException('PHP DOM extension is required.');
    if (preg_match('/<(?:img|video|audio|source|picture|iframe)\\b|url\\s*\\(/i', $html) === 1) throw new CmsMediaTransferResolutionException('media.html_embedded_unsupported', 'content.custom_html', 'HTML منو رسانه جاسازی‌شده دارد و رسانه باید جداگانه در مقصد موجود باشد.');
    $clean = cms_content_render_sanitize_html($html, true);
    if (!hash_equals($html, $clean)) throw new CmsMediaTransferResolutionException('menu.html_policy', 'content.custom_html', 'HTML انتقالی با قواعد امنیتی مقصد سازگار نیست و برای حفظ دقیق آن پذیرفته نشد.');
     $name = cms_menu_name_validate($payload->metadata->name);
    if (cms_content_transfer_unicode_length($name) > 120) throw new InvalidArgumentException('نام منو بیش از ۱۲۰ نویسه است.');
    $slug = cms_menu_slug_validate($payload->metadata->slug);
    if (strlen($payload->appearance->template_key) > 24 || preg_match('/\\A[a-z0-9_-]+\\z/D', $payload->appearance->template_key) !== 1) throw new InvalidArgumentException('قالب منو معتبر نیست.');
    $appearanceReady = cms_menu_repository_appearance_ready($pdo);
    if (!$appearanceReady && ($payload->appearance->overlay_enabled || $payload->appearance->sticky_enabled || $payload->appearance->template_key !== 'classic')) throw new CmsMediaTransferResolutionException('menu.appearance_unavailable', 'content.appearance', 'تنظیمات نمایشی انتقالی در ساختار دیتابیس مقصد فعال نیست.');
    if ($payload->appearance->overlay_enabled && $payload->appearance->sticky_enabled) throw new InvalidArgumentException('حالت پوششی و چسبان هم‌زمان مجاز نیست.');
    $pdo->beginTransaction();
    try {
        if (!cms_authorization_lock_permission($pdo, $actorId, 'menus.manage')) throw new RuntimeException('Permission was revoked.');
        $lock = $pdo->prepare('SELECT id FROM site_menus WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $targetId]);
        if (!$lock->fetchColumn()) throw new RuntimeException('Menu target changed.');
        $duplicate = $pdo->prepare('SELECT id FROM site_menus WHERE slug = :slug AND id <> :id LIMIT 1');
        $duplicate->execute(['slug' => $slug, 'id' => $targetId]);
        if ($duplicate->fetchColumn() !== false) throw new CmsMediaTransferResolutionException('menu.slug_conflict', 'content.metadata.slug', 'شناسه منو در مقصد قبلاً استفاده شده است.');
        $pdo->prepare('UPDATE site_menus SET name = :name, slug = :slug, custom_html = :html WHERE id = :id')->execute(['name' => $name, 'slug' => $slug, 'html' => $html, 'id' => $targetId]);
        if ($appearanceReady) {
            $pdo->prepare('UPDATE site_menus SET template_key = :template, overlay_enabled = :overlay, sticky_enabled = :sticky WHERE id = :id')->execute([
                'template' => $payload->appearance->template_key, 'overlay' => (int) $payload->appearance->overlay_enabled,
                'sticky' => (int) $payload->appearance->sticky_enabled, 'id' => $targetId,
            ]);
        }
        $pdo->prepare('DELETE FROM site_menu_items WHERE menu_id = :id')->execute(['id' => $targetId]);
        $refs = [];
        $pending = cms_admin_transfer_to_array($payload->items);
        for ($depth = 0; $depth < 3 && $pending !== []; $depth++) {
            $next = [];
            foreach ($pending as $item) {
                $parentRef = $item['parent_ref'];
                if ($parentRef !== null && !isset($refs[$parentRef])) { $next[] = $item; continue; }
                $link = $item['link'];
                if ($link['kind'] === 'page') {
                    $page = $pdo->prepare("SELECT id, slug FROM content_items WHERE content_type = 'page' AND status = 'published' AND slug = :slug LIMIT 2");
                    $page->execute(['slug' => $link['slug']]);
                    $matches = $page->fetchAll(PDO::FETCH_ASSOC);
                    if (count($matches) !== 1) throw new CmsMediaTransferResolutionException('menu.page_not_found', 'content.items.' . $item['ref'] . '.link.slug', 'برگه منتشرشده مقصد با این slug پیدا نشد یا یکتا نیست.');
                    $linkType = 'dynamic'; $contentId = (int) $matches[0]['id']; $url = '/page/' . rawurlencode($matches[0]['slug']) . '/';
                } else { $linkType = 'static'; $contentId = null; $url = cms_menu_url_validate($link['url']); }
                $parentId = $parentRef === null ? null : $refs[$parentRef];
                if ($parentRef !== null) {
                    $depthQuery = $pdo->prepare('SELECT parent_id FROM site_menu_items WHERE id = :id AND menu_id = :menu');
                    $depthQuery->execute(['id' => $parentId, 'menu' => $targetId]);
                    $parent = $depthQuery->fetchColumn();
                    $level = 2;
                    while ($parent !== false && $parent !== null) {
                        $depthQuery->execute(['id' => (int) $parent, 'menu' => $targetId]);
                        $parent = $depthQuery->fetchColumn(); $level++;
                    }
                    if ($level > 3) throw new CmsMediaTransferResolutionException('menu.depth_limit', 'content.items.' . $item['ref'] . '.parent_ref', 'عمق منو از سه سطح بیشتر است.');
                }
                $insert = $pdo->prepare('INSERT INTO site_menu_items (menu_id,parent_id,title,link_type,content_id,url,target,status,sort_order) VALUES (:menu,:parent,:title,:kind,:content,:url,:target,:status,:sort)');
                $itemTitle = cms_menu_name_validate($item['title']);
                if (cms_content_transfer_unicode_length($itemTitle) > 120) throw new InvalidArgumentException('عنوان پیوند منو بیش از ۱۲۰ نویسه است.');
                $insert->execute(['menu'=>$targetId,'parent'=>$parentId,'title'=>$itemTitle,'kind'=>$linkType,'content'=>$contentId,'url'=>$url,'target'=>$item['target'],'status'=>$item['status'],'sort'=>$item['sort_order']]);
                $refs[$item['ref']] = (int) $pdo->lastInsertId();
            }
            $pending = $next;
        }
        if ($pending !== []) throw new CmsMediaTransferResolutionException('menu.parent_cycle', 'content.items', 'ساختار والدهای منو چرخه‌ای یا عمیق‌تر از حد مجاز است.');
        cms_media_repository_lock_content_references($pdo, ['next_source' => ['custom_html' => $html]]);
        cms_menu_repository_notify_multilingual($pdo);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/** Apply a page/article envelope using the existing guarded content repository update path. */
function cms_admin_transfer_apply_content(PDO $pdo, int $actorId, string $type, string $publicId, string $json): void
{
    $validated = cms_content_transfer_validate_json($json, $type);
    if (!$validated['ok']) throw new CmsContentTransferImportValidationException($validated['errors']);
    $current = cms_content_repository_find($pdo, $publicId);
    if (!is_array($current) || ($current['content_type'] ?? null) !== $type) throw new InvalidArgumentException('محتوای مقصد پیدا نشد.');
    if (!in_array($current['status'], ['draft','published'], true)) throw new InvalidArgumentException('محتوای بایگانی‌شده از این مسیر قابل جایگزینی نیست.');
    $payload = cms_admin_transfer_to_array($validated['envelope']->content);
    $document = cms_admin_transfer_resolve_document($pdo, $payload['document']);
    $categories = $type === 'article' ? cms_admin_transfer_resolve_categories($pdo, $payload['categories']) : [];
    $metadata = $payload['metadata'];
    $metadata['content_type'] = $type;
    $metadata['category_ids'] = $categories;
    $publishedAt = $current['status'] === 'published' && is_string($current['published_at'] ?? null) ? (string) $current['published_at'] : '';
    cms_content_repository_update(
        $pdo, $actorId, $publicId, (string) $current['source_hash'], $metadata, $document,
        (string) $current['status'], $publishedAt
    );
}

/** Stable exception carrying already-safe validation issues for the HTTP endpoint. */
class CmsContentTransferImportValidationException extends RuntimeException
{
    public function __construct(public readonly array $errors) { parent::__construct('Transfer validation failed.'); }
}
