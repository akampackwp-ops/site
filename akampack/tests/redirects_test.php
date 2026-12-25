<?php
declare(strict_types=1);

$private = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaveh-redirect-test-' . bin2hex(random_bytes(6));
if (!mkdir($private, 0700, true)) throw new RuntimeException('Could not create redirect test directory.');
define('CMS_PRIVATE_PATH', $private);
define('CMS_BASE_PATH', '/akampack');
require_once dirname(__DIR__) . '/app/redirects.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException('Redirect test failed: ' . $message);
};
try {
        $categoryPdo = new PDO('sqlite::memory:');
    $categoryPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $categoryPdo->exec('CREATE TABLE content_items (id INTEGER PRIMARY KEY, content_type TEXT NOT NULL, status TEXT NOT NULL)');
    $categoryPdo->exec('CREATE TABLE content_item_categories (content_item_id INTEGER NOT NULL, category_id INTEGER NOT NULL)');
    $categoryPdo->exec("WITH RECURSIVE seq(x) AS (SELECT 1 UNION ALL SELECT x + 1 FROM seq WHERE x < 13) INSERT INTO content_items (id, content_type, status) SELECT x, 'article', 'published' FROM seq");
    $categoryPdo->exec("INSERT INTO content_items (id, content_type, status) VALUES (14, 'article', 'draft')");
    $categoryPdo->exec('INSERT INTO content_item_categories (content_item_id, category_id) SELECT id, 9 FROM content_items');
    cms_redirect_record_category_slug_change($categoryPdo, 9, 'old-category', 'new-category');
    $categoryRedirects = cms_redirect_rules_read();
    $categoryRedirectMap = [];
    foreach ($categoryRedirects as $rule) $categoryRedirectMap[$rule['source']] = $rule;
    $assert(($categoryRedirectMap['/blog/category/old-category']['target'] ?? null) === '/blog/category/new-category'
        && ($categoryRedirectMap['/blog/category/old-category/page/2']['target'] ?? null) === '/blog/category/new-category/page/2'
        && count(array_filter($categoryRedirects, static fn(array $rule): bool => str_contains($rule['source'], 'old-category'))) === 2,
        'renamed category archives and their published pagination redirect to the new slug');
    cms_redirect_rules_write([]);

    // A translated category redirect must jump straight from its historical
    // locale prefix and old slug to the current prefix and latest slug.
    $localePublicRoot = $private . DIRECTORY_SEPARATOR . 'public';
    $localePublished = $localePublicRoot . DIRECTORY_SEPARATOR . 'published';
    if (!mkdir($localePublished, 0700, true)) throw new RuntimeException('Could not create locale redirect fixture.');
    file_put_contents($localePublished . DIRECTORY_SEPARATOR . '.multilingual-active', 'active');
    file_put_contents(
        $localePublished . DIRECTORY_SEPARATOR . 'locale-redirects.html',
        json_encode(['en' => 'english', 'legacy-en' => 'english'], JSON_THROW_ON_ERROR)
    );
    cms_redirect_rule_save('/en/articles/category/old-category', '/en/articles/category/new-category', 301, true);
    $_SERVER['REQUEST_URI'] = '/akampack/en/articles/category/old-category/?campaign=prefix-change';
    $rebasedCategoryDispatch = cms_redirect_dispatch_request($localePublicRoot);
    $assert(is_array($rebasedCategoryDispatch)
        && $rebasedCategoryDispatch['location'] === '/akampack/english/articles/category/new-category/?campaign=prefix-change'
        && $rebasedCategoryDispatch['status'] === 301,
        'historical locale-prefix and translated category-slug changes resolve in one permanent redirect with query preserved');
    cms_redirect_rule_save('/legacy-en/articles/category/old-category/page/2',
        '/legacy-en/articles/category/new-category/page/2', 302, true);
    $_SERVER['REQUEST_URI'] = '/akampack/legacy-en/articles/category/old-category/page/2?source=archive';
    $rebasedPaginationDispatch = cms_redirect_dispatch_request($localePublicRoot);
    $assert(is_array($rebasedPaginationDispatch)
        && $rebasedPaginationDispatch['location'] === '/akampack/english/articles/category/new-category/page/2/?source=archive'
        && $rebasedPaginationDispatch['status'] === 302,
        'historical locale aliases also rebase translated category pagination without losing redirect status');
    $assert(cms_redirect_apply_locale_prefix_alias(
        '/en/article/old-item', '/ar/article/current-item', ['en' => 'english']
    ) === '/ar/article/current-item',
        'prefix rebasing never changes a redirect whose destination belongs to another locale');
    cms_redirect_rules_write([]);

$assert(cms_redirect_normalize_path('/فیلم-شرینک/') === '/فیلم-شرینک', 'Persian paths normalize consistently');
    cms_redirect_rule_save('/old-film/', '/middle-film/', 301, false);
    cms_redirect_rule_save('/middle-film/', '/new-film/', 301, false);
    $rules = cms_redirect_rules_read();
    $bySource = [];
    foreach ($rules as $rule) $bySource[$rule['source']] = $rule;
    $assert(($bySource['/old-film']['target'] ?? '') === '/new-film', 'older rules are flattened to the final target');
    cms_redirect_rule_save('/old-disabled/', '/middle-disabled/', 301, false);
    cms_redirect_rule_toggle('/old-disabled/', false);
    cms_redirect_rule_save('/middle-disabled/', '/new-disabled/', 302, false);
    $disabledHistory = array_values(array_filter(cms_redirect_rules_read(), static fn(array $rule): bool => $rule['source'] === '/old-disabled'))[0] ?? null;
    $assert(is_array($disabledHistory) && $disabledHistory['target'] === '/new-disabled'
        && $disabledHistory['enabled'] === false && $disabledHistory['status'] === 301,
        'disabled historical redirects are flattened without changing their disabled state or original status');
    cms_redirect_rule_toggle('/old-disabled/', true);
    $_SERVER['REQUEST_URI'] = '/akampack/old-disabled/';
    $disabledHistoryDispatch = cms_redirect_dispatch_request();
    $assert(is_array($disabledHistoryDispatch) && $disabledHistoryDispatch['location'] === '/akampack/new-disabled/'
        && $disabledHistoryDispatch['status'] === 301,
        're-enabled historical redirects reach the latest destination in one hop');
    $cycleRejected = false;
    try { cms_redirect_rule_save('/new-film/', '/old-film/', 301, false); }
    catch (InvalidArgumentException) { $cycleRejected = true; }
    $assert($cycleRejected, 'redirect cycles are rejected');

    // A disabled rule may become cyclic after another rule is added; enabling it must be rejected.
    cms_redirect_rule_save('/cycle-a/', '/cycle-b/', 301, false);
    cms_redirect_rule_toggle('/cycle-a/', false);
    cms_redirect_rule_save('/cycle-b/', '/cycle-a/', 301, false);
    $reenableCycleRejected = false;
    try { cms_redirect_rule_toggle('/cycle-a/', true); }
    catch (InvalidArgumentException) { $reenableCycleRejected = true; }
    $cycleA = array_values(array_filter(cms_redirect_rules_read(), static fn(array $rule): bool => $rule['source'] === '/cycle-a'))[0] ?? null;
    $assert($reenableCycleRejected && is_array($cycleA) && $cycleA['enabled'] === false,
        'reenabling a disabled rule cannot introduce a redirect cycle');

    $queryRejected = false;
    try { cms_redirect_rule_save('/query-source/?page=1', '/query-target/', 301, false); }
    catch (InvalidArgumentException) { $queryRejected = true; }
    $assert($queryRejected, 'query strings are rejected instead of silently discarded');

    cms_redirect_record_content_slug_change(
        ['status' => 'published', 'content_type' => 'page', 'slug' => 'old-page'],
        ['slug' => 'new-page'],
        'published'
    );
    $automatic = array_values(array_filter(cms_redirect_rules_read(), static fn(array $rule): bool => $rule['source'] === '/old-page'))[0] ?? null;
    $assert(is_array($automatic) && $automatic['target'] === '/new-page' && $automatic['automatic'] === true,
        'published page slug changes create automatic permanent redirects');

    cms_redirect_record_content_slug_change(
        ['status' => 'published', 'content_type' => 'page', 'slug' => 'صفحه-قدیمی'],
        ['slug' => 'صفحه-جدید'],
        'published'
    );
    $unicodeAutomatic = array_values(array_filter(
        cms_redirect_rules_read(),
        static fn(array $rule): bool => $rule['source'] === '/صفحه-قدیمی'
    ))[0] ?? null;
    $assert(is_array($unicodeAutomatic) && $unicodeAutomatic['target'] === '/صفحه-جدید'
        && $unicodeAutomatic['status'] === 301 && $unicodeAutomatic['automatic'] === true,
        'published Persian slug changes create automatic permanent redirects');

    cms_redirect_rule_save('/article/مقاله-قدیمی/', '/article/مقاله-جدید/', 302, false);
    $_SERVER['REQUEST_URI'] = '/akampack/article/' . rawurlencode('مقاله-قدیمی') . '/?campaign=fa';
    $unicodeDispatch = cms_redirect_dispatch_request();
    $assert(is_array($unicodeDispatch)
        && $unicodeDispatch['location'] === '/akampack/article/' . rawurlencode('مقاله-جدید') . '/?campaign=fa'
        && $unicodeDispatch['status'] === 302,
        'Unicode article redirects URL-encode the final path, preserve query strings and retain temporary status');

    cms_redirect_rule_save('/manual-source/', '/manual-target/', 301, false);
    $manual = cms_redirect_rule_save('/manual-source/', '/auto-target/', 301, true);
    $assert(($manual['target'] ?? '') === '/manual-target', 'automatic rules never overwrite manual rules');

    cms_redirect_rule_toggle('/old-film/', false);
    $disabled = array_values(array_filter(cms_redirect_rules_read(), static fn(array $rule): bool => $rule['source'] === '/old-film'))[0] ?? null;
    $assert(is_array($disabled) && $disabled['enabled'] === false, 'redirect can be disabled');
    cms_redirect_rule_delete('/old-film/');
    $assert(!array_filter(cms_redirect_rules_read(), static fn(array $rule): bool => $rule['source'] === '/old-film'), 'redirect can be deleted');

    $_SERVER['REQUEST_URI'] = '/akampack/manual-source/?ref=old';
    $dispatch = cms_redirect_dispatch_request();
    $assert(is_array($dispatch) && $dispatch['location'] === '/akampack/manual-target/?ref=old' && $dispatch['status'] === 301,
        'dispatch respects installation base path and preserves query strings');

    $redirectStorage = $private . DIRECTORY_SEPARATOR . 'seo' . DIRECTORY_SEPARATOR . 'redirects.json';
    file_put_contents($redirectStorage, json_encode([
        'schema' => 1,
        'rules' => [
            ['source' => '/valid-source', 'target' => '/valid-target', 'status' => 301, 'enabled' => true, 'automatic' => false],
            ['source' => '/invalid-source', 'target' => '/invalid-target', 'status' => 307, 'enabled' => true, 'automatic' => false],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $corruptRulesRejected = false;
    try { cms_redirect_rules_read(); } catch (RuntimeException) { $corruptRulesRejected = true; }
    $assert($corruptRulesRejected, 'malformed stored rules fail closed instead of silently disappearing on the next save');

    file_put_contents($redirectStorage, json_encode([
        'schema' => 1,
        'rules' => [
            ['source' => '/duplicate-source', 'target' => '/first-target'],
            ['source' => '/duplicate-source', 'target' => '/second-target'],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $duplicateRulesRejected = false;
    try { cms_redirect_rules_read(); } catch (RuntimeException) { $duplicateRulesRejected = true; }
    $assert($duplicateRulesRejected, 'duplicate stored redirect sources are rejected rather than overwritten in memory');

    $_SERVER['REQUEST_URI'] = '/akampack/duplicate-source/';
    $corruptDispatch = cms_redirect_dispatch_request();
    $assert($corruptDispatch === null, 'corrupt redirect storage cannot make public request dispatch fail');

    echo "Redirect tests passed.\n";
} finally {
    $file = $private . DIRECTORY_SEPARATOR . 'seo' . DIRECTORY_SEPARATOR . 'redirects.json';
    if (is_file($file)) unlink($file);
    $directory = dirname($file);
    if (is_dir($directory)) rmdir($directory);
    $localePublished = $private . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'published';
    foreach (['.multilingual-active', 'locale-redirects.html'] as $name) {
        $path = $localePublished . DIRECTORY_SEPARATOR . $name;
        if (is_file($path) && !is_link($path)) unlink($path);
    }
    if (is_dir($localePublished)) rmdir($localePublished);
    $localePublicRoot = dirname($localePublished);
    if (is_dir($localePublicRoot)) rmdir($localePublicRoot);
    if (is_dir($private)) rmdir($private);
}
