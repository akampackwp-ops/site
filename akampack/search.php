<?php
declare(strict_types=1);

if (!defined('CMS_SKIP_MODULE_BOOT')) define('CMS_SKIP_MODULE_BOOT', true);
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/module_manager.php';
if (!defined('CMS_INSTALLED') || CMS_INSTALLED !== true) {
    http_response_code(503);
    exit('سامانه نصب نشده است.');
}
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'self'; img-src 'self' https: data:; style-src 'self'; font-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");

$state = cms_module_state_read();
if (($state['multilingual']['status'] ?? null) !== 'active') {
    http_response_code(404);
    exit('جستجوی چندزبانه فعال نیست.');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('روش درخواست مجاز نیست.');
}
require_once __DIR__ . '/modules/multilingual/translation_service.php';
require_once __DIR__ . '/app/settings_repository.php';
require_once __DIR__ . '/app/content_renderer.php';
try {
    $locale = $_GET['locale'] ?? null;
    $term = $_GET['q'] ?? '';
    $categorySlug = $_GET['category'] ?? '';
    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
    if (!is_string($locale)
        || preg_match('/\\A[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2}|-[0-9]{3})?\\z/D', $locale) !== 1
        || !is_string($term) || preg_match('//u', $term) !== 1 || strlen($term) > 480
        || !is_string($categorySlug)
        || ($categorySlug !== '' && (preg_match('/\\A[a-z0-9]+(?:-[a-z0-9]+)*\\z/D', $categorySlug) !== 1 || strlen($categorySlug) > 190))
        || $page === false || $page < 1 || $page > 500) {
        throw new InvalidArgumentException('پارامترهای جستجو معتبر نیستند.');
    }
    $term = trim($term);
    $pdo = cms_db($config);
    $languageQuery = $pdo->prepare(
        'SELECT direction FROM mod_multilingual_languages
         WHERE locale = :locale AND is_enabled = 1 AND is_source = 0 LIMIT 1'
    );
    $languageQuery->execute(['locale' => $locale]);
    $direction = $languageQuery->fetchColumn();
    if (!is_string($direction)) {
        http_response_code(404);
        exit('زبان موردنظر فعال نیست.');
    }
    $urlPrefix = cms_multilingual_language_prefix($pdo, $locale);

    $categoryId = null;
    if ($categorySlug !== '') {
        $categoryQuery = $pdo->prepare(
            'SELECT id FROM mod_multilingual_categories WHERE locale = :locale AND slug = :slug LIMIT 1'
        );
        $categoryQuery->execute(['locale' => $locale, 'slug' => $categorySlug]);
        $categoryId = $categoryQuery->fetchColumn();
        if ($categoryId === false) {
            http_response_code(404);
            exit('دسته‌بندی پیدا نشد.');
        }
    }

    $where = "e.locale = :locale AND e.content_type = 'article' AND e.status = 'published'";
    $params = ['locale' => $locale];
    if ($term !== '') {
        $where .= " AND (INSTR(e.title, :search_title) > 0
            OR INSTR(e.slug, :search_slug) > 0
            OR INSTR(COALESCE(e.excerpt, ''), :search_excerpt) > 0)";
        $params['search_title'] = $term;
        $params['search_slug'] = $term;
        $params['search_excerpt'] = $term;
    }
    if ($categoryId !== null) {
        $where .= ' AND e.category_id = :category_id';
        $params['category_id'] = (int) $categoryId;
    }

    $count = $pdo->prepare("SELECT COUNT(*) FROM mod_multilingual_entries e WHERE " . $where);
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $perPage = 20;
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $pages);
    $offset = ($page - 1) * $perPage;

    $rows = $pdo->prepare(
        "SELECT e.title, e.slug, e.excerpt, e.content_type, e.published_at, c.name AS category_name
         FROM mod_multilingual_entries e
         LEFT JOIN mod_multilingual_categories c ON c.id = e.category_id
         WHERE " . $where . "
         ORDER BY e.published_at DESC, e.id DESC
         LIMIT :row_limit OFFSET :row_offset"
    );
    foreach ($params as $key => $value) {
        $rows->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $rows->bindValue(':row_limit', $perPage, PDO::PARAM_INT);
    $rows->bindValue(':row_offset', $offset, PDO::PARAM_INT);
    $rows->execute();
    $entries = $rows->fetchAll(PDO::FETCH_ASSOC);

    $categories = $pdo->prepare(
        "SELECT DISTINCT c.name, c.slug FROM mod_multilingual_categories c
         INNER JOIN mod_multilingual_entries e ON e.category_id = c.id
         WHERE c.locale = :locale AND e.locale = :entry_locale AND e.content_type = 'article' AND e.status = 'published'
         ORDER BY c.name ASC LIMIT 100"
    );
    $categories->execute(['locale' => $locale, 'entry_locale' => $locale]);
    $categoryRows = $categories->fetchAll(PDO::FETCH_ASSOC);

    $label = static fn (string $key, string $fallback): string =>
        cms_multilingual_shared_value($pdo, $locale, $key, $fallback);
    $heading = $label('blog:results_heading', 'نتایج جستجو');
    $allLabel = $label('blog:category_all', 'همه دسته‌ها');
    $filterLabel = $label('blog:filter_label', 'دسته‌بندی');
    $searchLabel = $label('blog:search_label', 'جستجو در مطالب');
    $placeholder = $label('blog:search_placeholder', 'عبارت موردنظر');
    $searchButton = $label('blog:search_button', 'جستجو');
    $body = '<section class="public-list"><h1>' . cms_content_render_escape($heading) . '</h1>';
    $body .= '<form class="public-search" method="get" action="' . cms_content_render_escape(cms_multilingual_base_path() . '/search.php') . '">'
        . '<input type="hidden" name="locale" value="' . cms_content_render_escape($locale) . '">'
        . '<label>' . cms_content_render_escape($searchLabel)
        . '<input type="search" name="q" maxlength="120" value="' . cms_content_render_escape($term)
        . '" placeholder="' . cms_content_render_escape($placeholder) . '"></label>'
        . '<label>' . cms_content_render_escape($filterLabel) . '<select name="category">'
        . '<option value="">' . cms_content_render_escape($allLabel) . '</option>';
    foreach ($categoryRows as $category) {
        $selected = $categorySlug === $category['slug'] ? ' selected' : '';
        $body .= '<option value="' . cms_content_render_escape((string) $category['slug']) . '"' . $selected . '>'
            . cms_content_render_escape((string) $category['name']) . '</option>';
    }
    $body .= '</select></label><button type="submit">' . cms_content_render_escape($searchButton) . '</button></form>';
    $body .= '<div class="public-items">';
    foreach ($entries as $entry) {
        $type = $entry['content_type'] === 'article' ? 'article' : 'page';
        $url = cms_multilingual_base_path() . '/' . $urlPrefix . '/' . $type . '/' . rawurlencode((string) $entry['slug']) . '/';
        $body .= '<article class="public-item"><h2><a href="' . cms_content_render_escape($url) . '">'
            . cms_content_render_escape((string) $entry['title']) . '</a></h2>';
        if (is_string($entry['category_name'] ?? null) && $entry['category_name'] !== '') {
            $body .= '<p class="public-category">' . cms_content_render_escape($entry['category_name']) . '</p>';
        }
        if (is_string($entry['excerpt']) && $entry['excerpt'] !== '') {
            $body .= '<p>' . cms_content_render_escape($entry['excerpt']) . '</p>';
        }
        $body .= '</article>';
    }
    if ($entries === []) {
        $body .= '<p>' . cms_content_render_escape($label('blog:no_results', 'نتیجه‌ای پیدا نشد')) . '</p>';
    }
    $body .= '</div>';

    if ($pages > 1) {
        $query = ['locale' => $locale];
        if ($term !== '') $query['q'] = $term;
        if ($categorySlug !== '') $query['category'] = $categorySlug;
        $previous = $page > 1 ? $page - 1 : null;
        $next = $page < $pages ? $page + 1 : null;
        $body .= '<nav class="public-pagination" aria-label="Pagination">';
        if ($previous !== null) {
            $body .= '<a href="' . cms_content_render_escape('?' . http_build_query($query + ['page' => $previous])) . '">'
                . cms_content_render_escape($label('blog:previous_page', 'قبلی')) . '</a>';
        }
        $body .= '<span>' . $page . ' / ' . $pages . '</span>';
        if ($next !== null) {
            $body .= '<a href="' . cms_content_render_escape('?' . http_build_query($query + ['page' => $next])) . '">'
                . cms_content_render_escape($label('blog:next_page', 'بعدی')) . '</a>';
        }
        $body .= '</nav>';
    }
    $body .= '</section>';
    $settings = cms_settings_repository_get($pdo);
    $siteName = cms_multilingual_shared_value($pdo, $locale, 'site:footer:site_name', (string) $settings['site_name']);
    $document = cms_multilingual_build_document(
        $pdo,
        $locale,
        $direction,
        $heading . ' — ' . $siteName,
        '',
        $body,
        $urlPrefix . '/articles/',
        'article',
        ''
    );
    $document = str_replace('</head>', '<meta name="robots" content="noindex,follow"></head>', $document);
    echo $document;
} catch (Throwable $exception) {
    error_log('Multilingual search failed: ' . $exception->getMessage());
    http_response_code(400);
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><title>جستجو</title><body><p>درخواست جستجو معتبر نیست.</p></body></html>';
}
