<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$read = static function (string $relative) use ($root): string {
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $contents = file_get_contents($path);
    if (!is_string($contents)) {
        throw new RuntimeException('Could not read content admin route: ' . $relative);
    }
    return str_replace("\r\n", "\n", $contents);
};
$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Content admin route contract failed: ' . $label);
    }
};

$list = $read('admin/content.php');
$statusRoute = $read('admin/content-status.php');
$repository = $read('app/content_repository.php');
$pagesRoute = $read('admin/pages.php');
$pageEditRoute = $read('admin/page-edit.php');
$articleEditRoute = $read('admin/article-edit.php');
$articlesRoute = $read('admin/articles.php');
$contentAdmin = $read('app/content_admin.php');
$builder = $read('admin/assets/builder.js');
$builderCss = $read('admin/assets/builder.css');
$create = $read('admin/content-edit.php');
$edit = $read('admin/content-edit.php');
$editBack = $read('admin/content-edit-back.php');
$auditWriter = $read('app/security_audit.php');
$auditPage = $read('admin/audit.php');
$dashboard = $read('admin/layout-start.php');
$dashboardRoute = $read('admin/index.php');
$auth = $read('app/auth.php');
$password = $read('admin/password.php');
$logout = $read('admin/logout.php');
$login = $read('admin/login.php');
$users = $read('admin/users.php');
$userEdit = $read('admin/user-edit.php');
$roles = $read('admin/roles.php');
$audit = $read('admin/audit.php');
$authorization = $read('app/authorization.php');
$ui = $read('app/ui.php');
$contentCss = $read('admin/assets/content.css');
$icons = $read('assets/icons.svg');

$assert(str_contains($list, "\$type === 'article' ? 'article/' : ''")
    && str_contains($edit, "\$item['content_type'] === 'article' ? 'article/' : ''")
    && str_contains($editBack, "\$item['content_type'] === 'article' ? 'article/' : ''"),
    'content lists and both editor implementations use root-level page URLs and /article/ URLs for articles');
$assert(str_contains($statusRoute, "'publish'") && str_contains($statusRoute, "'unpublish'"), 'content status route supports guarded publishing and unpublishing');
$assert(str_contains($statusRoute, "!== 'POST'") && str_contains($statusRoute, "header('Allow: POST')"), 'content status endpoint rejects non-POST requests');
$assert(str_contains($statusRoute, "\$allowedFields = ['csrf', 'public_id', 'content_type', 'expected_hash', 'action']") && str_contains($statusRoute, "array_diff(array_keys(\$_POST), \$allowedFields) !== []"), 'content status endpoint rejects unexpected form fields');
$assert(str_contains($statusRoute, "header('Location: ' . CMS_BASE_PATH . '/admin/' . \$listPath, true, 303)"), 'successful content status changes use a POST-redirect-GET response');
$assert(strpos($statusRoute, 'cms_content_repository_set_publish_state') < strpos($statusRoute, "cms_security_audit_log(\n    \$event"), 'publication audit event is written only after the state transition succeeds');
$assert(strpos($statusRoute, "cms_security_audit_log(\n    \$event") < strpos($statusRoute, "cms_content_admin_flash_set(\$_SESSION, \$notice)"), 'success notice is stored after the successful audit attempt');

$assert(str_contains($repository, 'function cms_content_repository_set_publish_state'), 'repository exposes optimistic publication state transitions');
$assert(str_contains($statusRoute, 'cms_content_render_document($document)'), 'publishing validates the saved source with the public renderer');
$assert(str_contains($statusRoute, 'cms_content_repository_set_publish_state'), 'publishing uses an optimistic repository transition');
$assert(str_contains($statusRoute, "cms_content_repository_set_publish_state(\n            \$pdo,\n            (int) \$actor['id']"), 'single-item publishing passes the authenticated actor to the transactional permission guard');
$assert(str_contains($statusRoute, "cms_content_repository_set_archive_state(\n            \$pdo,\n            (int) \$actor['id']"), 'single-item archive and restore pass the authenticated actor to the transactional permission guard');
$assert(str_contains($list, 'value="publish"') && str_contains($list, 'value="unpublish"'), 'content list exposes publish and withdraw actions for the correct states');
$assert(str_contains($list, 'جست‌وجو در عنوان مقاله') && str_contains($list, 'جست‌وجو در عنوان یا نشانی برگه') && str_contains($repository, "? ' AND INSTR(title, :title_search) > 0'") && str_contains($repository, ": ' AND (INSTR(title, :title_search) > 0 OR INSTR(slug, :slug_search) > 0)'"), 'article search is title-only while page search also includes slug');
$assert(str_contains($list, "\$item['published_at'] ?? \$item['updated_at']") && str_contains($list, 'تاریخ و ساعت</th>'), 'published rows display their publication date while drafts show last update');
$assert(str_contains($contentAdmin, "'published', 'unpublished'"), 'flash notices include publishing transitions');
$assert(str_contains($contentAdmin, "in_array(\$notice['code'], ['created', 'updated', 'archived', 'restored', 'published', 'unpublished', 'deleted', 'bulk_completed', 'bulk_partial'], true)"), 'flash consumer accepts every notice code emitted by content status actions');
$assert(str_contains($auditWriter, "'content_published'") && str_contains($auditWriter, "'content_unpublished'"), 'audit writer allow-lists publication events');
$assert(str_contains($auditPage, "'content_published'") && str_contains($auditPage, "'content_unpublished'"), 'audit page labels publication events');
$assert(str_contains($list, "cms_require_permission('content.manage')"), 'list route checks content permission');
$assert(str_contains($dashboard, "'key' => 'pages'") && str_contains($dashboard, "'url' => '/admin/pages.php'") && str_contains($dashboard, "'key' => 'articles'") && str_contains($dashboard, "'url' => '/admin/articles.php'") && !str_contains($dashboard, "'/admin/content.php'"), 'sidebar sends pages and articles to their independent routes');
$assert(str_contains($list, "?status=' . rawurlencode") && !str_contains($list, ". '&status='"), 'pagination query string starts with a valid question mark');
$assert(!str_contains($list, 'content-tabs') && !str_contains($list, 'name="type"'), 'page and article lists do not present a combined type switch');
$assert(str_contains($list, "(\$type === 'page' ? 'page-edit.php' : 'article-edit.php')"), 'each content area opens its own type-specific create and edit entry point');
$assert(str_contains($list, 'page-edit.php') && str_contains($list, 'article-edit.php'), 'each content area opens its own edit route');
$assert(str_contains($create, "cms_require_permission('content.manage')"), 'create route checks content permission');
$assert(str_contains($pageEditRoute, "\$_GET['content_type'] = 'page'"), 'page creation and editing entry point pins content type server-side');
$assert(str_contains($articleEditRoute, "\$_GET['content_type'] = 'article'"), 'article creation and editing entry point pins content type server-side');
$assert(str_contains($pageEditRoute, "\$_GET['content_type'] = 'page'") && str_contains($articleEditRoute, "\$_GET['content_type'] = 'article'"), 'edit entry points pin their content type server-side');
$assert(str_contains($edit, "\$expectedType = \$_GET['content_type'] ?? null;") && str_contains($edit, "\$item['content_type'] !== \$expectedType"), 'shared edit service rejects cross-type content identifiers');
$assert(str_contains($edit, "cms_require_permission('content.manage')"), 'edit route checks content permission');
$assert(str_contains($create, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)'), 'create route validates CSRF');
$assert(str_contains($edit, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)'), 'edit route validates CSRF');
$assert(str_contains($create, 'cms_content_repository_create($pdo, (int) $actor[\'id\']'), 'author comes from authenticated session');
$assert(str_contains($edit, 'cms_content_repository_update($pdo, (int) $actor[\'id\'], $id, (string) $postedHash'), 'edit route passes the authenticated actor to the optimistic repository update');
$editUpdateStart = strpos($edit, '$updated = cms_content_repository_update(');
$editUpdateEnd = is_int($editUpdateStart) ? strpos($edit, 'cms_content_revisions_push(', $editUpdateStart) : false;
$editUpdateSource = is_int($editUpdateStart) && is_int($editUpdateEnd)
    ? substr($edit, $editUpdateStart, $editUpdateEnd - $editUpdateStart) : '';
$assert($editUpdateSource !== ''
    && str_contains($editUpdateSource, "if (function_exists('cms_multilingual_build_source_entry'))")
    && str_contains($editUpdateSource, 'cms_multilingual_build_source_entry($pdo, $id);')
    && !str_contains($editUpdateSource, "if (\$formStatus === 'published' && function_exists('cms_multilingual_build_source_entry'))"),
    'editing a published page as a draft still withdraws stale multilingual HTML and page routes');
$assert(str_contains($repository, 'int $actorId') && str_contains($repository, "cms_authorization_lock_permission(\$pdo, \$actorId, 'content.manage')"), 'content repository accepts actor identity and revalidates mutation permission inside transactions');
$assert(str_contains($repository, 'function cms_content_repository_delete(') && str_contains($repository, 'int $actorId'), 'content deletion requires an explicit authenticated actor');
$assert(str_contains($create, 'cms_content_repository_create($pdo, (int) $actor[\'id\']'), 'draft creation supplies the authenticated actor identity');
$assert(str_contains($read('admin/content-actions.php'), 'cms_content_repository_delete($pdo, (int) $actor[\'id\']'), 'bulk deletion supplies the authenticated actor identity');
$assert(!str_contains($list, 'source_json_path') && !str_contains($list, 'source_document'), 'list route does not expose private source');
$assert(str_contains($auditWriter, '\'content_draft_created\'') && str_contains($auditWriter, '\'content_draft_updated\''), 'audit writer allow-lists content events');
$assert(str_contains($auditPage, '\'content_draft_created\'') && str_contains($auditPage, '\'content_draft_updated\''), 'audit page labels content events');
 $assert(str_contains($dashboard, "'key' => 'pages'") && str_contains($dashboard, "'url' => '/admin/pages.php'") && str_contains($dashboard, "'key' => 'articles'") && str_contains($dashboard, "'url' => '/admin/articles.php'"), 'sidebar exposes separate page and article destinations');
$assert(str_contains($dashboard, "'label' => 'برگه‌ها'") && str_contains($dashboard, "'label' => 'مقالات'"), 'dashboard labels pages and articles independently');
$assert(!str_contains($dashboard, "'label' => 'مدیریت نقش‌ها'") && !str_contains($dashboard, "'label' => 'صفحه‌ساز'"), 'role assignment and page builder are not standalone dashboard destinations');
$assert(str_contains($list, "(\$_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'"), 'HEAD requests do not consume flash notices');
$assert(str_contains($list, "cms_content_admin_flash_take(\$_SESSION)"), 'GET list consumes one-time flash notice');
$assert(str_contains($list, "require_once dirname(__DIR__) . '/app/content_admin.php';"), 'list route loads notice helper');
$assert(str_contains($contentAdmin, "\$notice['expires_at'] <= (\$now ?? time())"), 'flash expires at exact TTL boundary');
$assert(str_contains($list, '$listPath = $type') && str_contains($list, "'pages.php'") && str_contains($list, "'articles.php'"), 'content list builds dedicated page and article destinations');
$assert(str_contains($pagesRoute, "\$_GET['type'] = 'page'") && str_contains($articlesRoute, "\$_GET['type'] = 'article'"), 'dedicated routes force their own content type');
$assert(str_contains($create, "CMS_BASE_PATH . '/admin/pages.php'") && str_contains($create, "CMS_BASE_PATH . '/admin/articles.php'") && str_contains($edit, "CMS_BASE_PATH . '/admin/pages.php'") && str_contains($edit, "CMS_BASE_PATH . '/admin/articles.php'"), 'page and article editor workbars return to their respective content areas');
$assert(str_contains($list, 'class="content-summary" role="status" aria-live="polite"'), 'result count is always announced accessibly');
$assert(str_contains($list, "(int) \$totalItems"), 'result summary escapes count as integer');
$assert(str_contains($list, "\$type === 'page' ? 'مدیریت برگه‌ها' : 'مدیریت مقالات'"), 'each content route presents its own section heading');
$assert(str_contains($list, 'صفحه <?= (int) $page ?> از <?= (int) $totalPages ?>'), 'pagination summary is separate from total count');
$assert(str_contains($list, 'class="content-summary"'), 'summary remains visible when pagination is not needed');
$assert(str_contains($list, 'role="status" aria-live="polite"'), 'summary supports assistive technology');
$assert(str_contains($list, 'totalPages'), 'real page count remains derived from filtered results');
$assert(str_contains($list, 'totalItems > 0'), 'empty result avoids a misleading page indicator');
$assert(str_contains($list, 'class="pagination"'), 'navigation remains conditional on multiple pages');
$assert(str_contains($list, 'scope="col"'), 'table retains column header semantics');
$assert(str_contains($create, 'id="form-error" role="alert" aria-live="assertive"'), 'create form errors are announced immediately');
$assert(str_contains($edit, 'id="form-error" role="alert" aria-live="assertive"'), 'edit form errors are announced immediately');
$assert(str_contains($create, 'aria-describedby="form-error"'), 'create form associates its error summary');
$assert(str_contains($edit, 'aria-describedby="form-error"'), 'edit form associates its error summary');
$assert(str_contains($create, 'autocapitalize="off" spellcheck="false"'), 'create slug input avoids unwanted automatic edits');
$assert(str_contains($edit, 'autocapitalize="off" spellcheck="false"'), 'edit slug input avoids unwanted automatic edits');
$assert(str_contains($create, '<input type="hidden" name="source_json" value="<?= cms_escape($sourceText) ?>">'), 'create JSON source is preserved in the escaped hidden form field');
$assert(str_contains($edit, '<input type="hidden" name="source_json" value="<?= cms_escape($sourceText) ?>">'), 'edit JSON source is preserved in the escaped hidden form field');
$assert(str_contains($create, 'cms_escape($error)'), 'create error output remains escaped');
$assert(str_contains($edit, 'cms_escape($error)'), 'edit error output remains escaped');
$assert(str_contains($edit, '$expectedType = $_GET[\'content_type\'] ?? null;') && str_contains($edit, '!in_array($expectedType, [\'page\', \'article\'], true)'), 'shared editor accepts only a trusted route-selected page or article type');
$assert(str_contains($edit, '$item[\'content_type\'] !== $expectedType'), 'shared editor prevents an identifier from crossing between page and article routes');
$assert(str_contains($pageEditRoute, '$_GET[\'content_type\'] = \'page\'') && str_contains($articleEditRoute, '$_GET[\'content_type\'] = \'article\''), 'each editor entry point pins its own content type');
$assert(str_contains($edit, '$allowedQueryKeys = [\'id\', \'slug\', \'content_type\'];') && str_contains($edit, 'array_diff(array_keys($_GET), $allowedQueryKeys) !== []') && str_contains($edit, 'foreach ($_GET as $queryValue)') && str_contains($edit, '!is_string($queryValue)'), 'shared editor rejects unexpected and array-valued query parameters before content lookup');
$assert(str_contains($edit, "\$idSource = (\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST'"), 'edit identifier source follows request method');
$assert(str_contains($edit, "? (\$_POST['public_id'] ?? '')"), 'POST edit identifier comes only from form body');
$assert(str_contains($edit, ": (\$_GET['id'] ?? '')"), 'GET and HEAD edit identifier comes only from query');
$assert(str_contains($edit, '$postedHashValid = $isNew') && str_contains($edit, 'is_string($postedHash) && preg_match(\'/\\A[a-f0-9]{64}\\z/D\', $postedHash) === 1') && substr_count($edit, '$postedHashValid =') === 1, 'edit hash validity is computed once and validates only a canonical SHA-256 hash');
$assert(str_contains($edit, '} elseif (!$isNew && $postedHashValid) {' . "\n" . '        $expectedHash = $postedHash;'), 'only a valid submitted SHA-256 is reused; an invalid hash leaves the database source hash in the form');

$assert(strpos($edit, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid") < strpos($edit, '$pdo = cms_auth_db();'), 'edit POST CSRF is checked before database access');
$assert(strpos($edit, 'cms_content_repository_find($pdo, $id)') > strpos($edit, '$pdo = cms_auth_db();'), 'edit repository lookup follows early request validation');
$assert(substr_count($edit, "cms_csrf_valid(\$_POST['csrf'] ?? null)") === 1, 'edit route validates CSRF exactly once');

$assert(str_contains($edit, "!array_key_exists('source_json', \$_POST)"), 'edit route requires the JSON source field to be present');
$assert(str_contains($edit, "!is_string(\$_POST['source_json'])"), 'edit route rejects a non-string JSON source');
$assert(str_contains($edit, "else {\n        \$sourceText = \$_POST['source_json'];"), 'edit route uses only the explicitly submitted JSON source');

$assert(str_contains($auth, "header('Cross-Origin-Resource-Policy: same-origin')"), 'admin responses restrict cross-origin resource embedding');
$assert(str_contains($auth, "header('X-Permitted-Cross-Domain-Policies: none')"), 'admin responses disable legacy cross-domain policy files');
$assert(str_contains($auth, "header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0')"), 'admin responses are not stored by caches');
$assert(str_contains($auth, "header('Pragma: no-cache')"), 'admin responses retain legacy no-cache directive');
$assert(str_contains($auth, "header(\"Content-Security-Policy: default-src 'self'"), 'admin responses retain restrictive content security policy');
$assert(str_contains($auth, 'cms_admin_security_headers();'), 'admin security headers are applied during session initialization');

$assert(str_contains($password, "header('Allow: GET, HEAD, POST')"), 'password route declares allowed request methods');
$assert(strpos($password, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") < strpos($password, 'cms_require_login();'), 'password route rejects unsupported methods before authentication');
$assert(strpos($password, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") < strpos($password, 'cms_auth_db();'), 'password route rejects unsupported methods before database access');
$assert(str_contains($password, "if (\$_SERVER['REQUEST_METHOD'] === 'POST')") && str_contains($password, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)'), 'password route retains CSRF validation for POST');

$assert(str_contains($users, "header('Allow: GET, HEAD, POST')") && str_contains($roles, "header('Allow: GET, HEAD, POST')"), 'user and role routes declare their allowed methods');
$assert(strpos($users, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") < strpos($users, "cms_require_permission('users.manage')"), 'user route rejects unsupported methods before permission checks');
$assert(strpos($users, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") < strpos($users, 'cms_auth_db();'), 'user route rejects unsupported methods before database access');
$assert(strpos($roles, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") < strpos($roles, "cms_require_permission('roles.manage')"), 'role route rejects unsupported methods before permission checks');
$assert(strpos($roles, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") < strpos($roles, 'cms_auth_db();'), 'role route rejects unsupported methods before database access');
$assert(str_contains($audit, "header('Allow: GET, HEAD')") && str_contains($audit, 'http_response_code(405);'), 'audit route explicitly permits read-only methods');
$assert(strpos($audit, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true))") < strpos($audit, "cms_require_permission('roles.manage')"), 'audit route rejects non-read methods before authorization');
$assert(!str_contains($audit, "\$_SERVER['REQUEST_METHOD'] === 'POST'"), 'audit route remains read-only');
$assert(str_contains($users, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)') && str_contains($roles, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)'), 'user and role mutations retain CSRF validation');

$assert(str_contains($logout, "header('Allow: POST')") && str_contains($logout, 'http_response_code(405);'), 'logout route permits POST only');
$assert(strpos($logout, 'if (($_SERVER[\'REQUEST_METHOD\'] ?? \'\') !== \'POST\')') < strpos($logout, 'cms_auth_start();'), 'logout route rejects unsupported methods before session startup');
$assert(strpos($logout, 'cms_auth_start();') < strpos($logout, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)'), 'logout route starts session before validating its CSRF token');
$assert(strpos($logout, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)') < strpos($logout, 'cms_auth_clear_session();'), 'logout route validates CSRF before clearing the session');

$assert(str_contains($login, "header('Allow: GET, HEAD, POST')") && str_contains($login, 'http_response_code(405);'), 'login route declares supported request methods');
$assert(strpos($login, 'cms_admin_security_headers();') < strpos($login, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))"), 'login route sends security headers before method rejection');
$assert(strpos($login, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") < strpos($login, 'cms_auth_start();'), 'login route rejects unsupported methods before session startup');
$assert(strpos($login, 'cms_auth_start();') < strpos($login, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)'), 'login route starts session before POST CSRF validation');
$assert(str_contains($login, "if (\$_SERVER['REQUEST_METHOD'] === 'POST')") && str_contains($login, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)'), 'login POST retains CSRF validation');

$assert(str_contains($dashboardRoute, "header('Allow: GET, HEAD')") && str_contains($dashboardRoute, 'http_response_code(405);'), 'dashboard route declares read-only HTTP methods');
$assert(strpos($dashboardRoute, 'cms_admin_security_headers();') < strpos($dashboardRoute, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true))"), 'dashboard applies security headers before method rejection');
$assert(strpos($dashboardRoute, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true))") < strpos($dashboardRoute, "cms_require_permission('settings.manage')"), 'admin entry rejects unsupported methods before permission checks');
$assert(strpos($authorization, 'function cms_require_permission') < strpos($authorization, 'cms_require_login()'), 'permission entry point resolves login only after the route invokes it');
$assert(str_contains($list, "header('Allow: GET, HEAD')") && str_contains($list, 'http_response_code(405);'), 'content list route declares read-only HTTP methods');
$assert(strpos($list, 'cms_admin_security_headers();') < strpos($list, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true))"), 'content list applies security headers before method rejection');
$assert(strpos($list, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true))") < strpos($list, "cms_require_permission('content.manage')"), 'content list rejects unsupported methods before permission checks');
$assert(strpos($auth, 'function cms_current_user(): ?array') < strpos($auth, 'cms_auth_start();', strpos($auth, 'function cms_current_user(): ?array')), 'current-user resolution starts the session after the route method guard permits access');
$assert(str_contains($dashboardRoute, "['GET', 'HEAD']") && str_contains($list, "['GET', 'HEAD']"), 'dashboard and content list are read-only routes');
$assert(str_contains($dashboardRoute, 'cms_require_permission(\'settings.manage\')') && str_contains($list, 'cms_require_permission(\'content.manage\')'), 'dashboard and content list retain permission enforcement');

$assert(strpos($users, 'cms_admin_security_headers();') < strpos($users, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))"), 'user route applies security headers before method rejection');
$assert(strpos($users, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") < strpos($users, "cms_require_permission('users.manage')"), 'user route checks method before authentication and permission');
$assert(substr_count($users, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") === 1, 'user route has exactly one method guard');
$assert(strpos($roles, 'cms_admin_security_headers();') < strpos($roles, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))"), 'role route applies security headers before method rejection');
$assert(strpos($roles, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") < strpos($roles, "cms_require_permission('roles.manage')"), 'role route checks method before authentication and permission');
$assert(substr_count($roles, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") === 1, 'role route has exactly one method guard');
$assert(strpos($audit, 'cms_admin_security_headers();') < strpos($audit, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true))"), 'audit route applies security headers before method rejection');
$assert(strpos($audit, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true))") < strpos($audit, "cms_require_permission('roles.manage')"), 'audit route checks method before authentication and permission');
$assert(str_contains($audit, "header('Allow: GET, HEAD')") && str_contains($audit, 'http_response_code(405);'), 'audit route preserves read-only 405 response contract');
$assert(substr_count($audit, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true))") === 1 && !str_contains($audit, "\$_SERVER['REQUEST_METHOD'] === 'POST'"), 'audit route has one method guard and remains read-only');

$assert(strpos($create, 'cms_admin_security_headers();') < strpos($create, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))"), 'content create applies security headers before method rejection');
$assert(strpos($create, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") < strpos($create, "cms_require_permission('content.manage')"), 'content create checks method before authorization');
$assert(str_contains($edit, "!array_key_exists('source_json', \$_POST)") && str_contains($edit, "strlen(\$_POST['source_json']) > 5242880"), 'content edit requires explicit bounded JSON source');
$assert(strpos($edit, 'cms_admin_security_headers();') < strpos($edit, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))"), 'content edit applies security headers before method rejection');
$assert(strpos($edit, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") < strpos($edit, "cms_require_permission('content.manage')"), 'content edit checks method before authorization');
$assert(strpos($password, 'cms_admin_security_headers();') < strpos($password, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))"), 'password route applies security headers before method rejection');
$assert(strpos($password, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") < strpos($password, 'cms_require_login()'), 'password route checks method before login requirement');
$assert(strpos($logout, 'cms_admin_security_headers();') < strpos($logout, 'if (($_SERVER[\'REQUEST_METHOD\'] ?? \'\') !== \'POST\')'), 'logout route applies security headers before method rejection');
$assert(strpos($logout, 'if (($_SERVER[\'REQUEST_METHOD\'] ?? \'\') !== \'POST\')') < strpos($logout, 'cms_auth_start()'), 'logout route checks method before session startup');
$assert(str_contains($logout, "header('Allow: POST');") && str_contains($logout, 'http_response_code(405);'), 'logout retains POST-only 405 response contract');
$assert(str_contains($create, "cms_csrf_valid(\$_POST['csrf'] ?? null)") && str_contains($edit, "cms_csrf_valid(\$_POST['csrf'] ?? null)"), 'content create and edit retain POST CSRF validation');

$assert(substr_count($auth, 'function cms_admin_security_headers(): void') === 1, 'shared admin security header helper is defined exactly once');
$assert(strpos($auth, 'if (headers_sent())') < strpos($auth, "header('X-Content-Type-Options: nosniff')"), 'security header helper safely exits when headers are already sent');
$assert(str_contains($auth, "header('X-Content-Type-Options: nosniff')"), 'security headers prevent MIME sniffing');
$assert(str_contains($auth, "header('X-Frame-Options: DENY')"), 'security headers deny legacy frame embedding');
$assert(str_contains($auth, "header('Cross-Origin-Resource-Policy: same-origin')"), 'security headers restrict cross-origin resource policy');
$assert(str_contains($auth, "header('Referrer-Policy: strict-origin-when-cross-origin')"), 'security headers set a restrictive referrer policy');
$assert(str_contains($auth, "header('Permissions-Policy: camera=(), microphone=(), geolocation=()')"), 'security headers disable unused sensitive browser capabilities');
$assert(str_contains($auth, "header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0')") && str_contains($auth, "header('Pragma: no-cache')"), 'admin responses prohibit browser and intermediary caching');
$assert(str_contains($auth, "header('X-Permitted-Cross-Domain-Policies: none')"), 'security headers disable legacy cross-domain policy files');
$assert(str_contains($auth, "Content-Security-Policy: default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' https: data:; media-src 'self' https:; font-src 'self'; connect-src 'self'"), 'content security policy keeps resources same-origin and blocks objects and framing');

$assert(strpos($users, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid") < strpos($users, '$pdo = cms_auth_db();'), 'user route validates POST CSRF before opening its route database connection');
$assert(strpos($users, "cms_require_permission('users.manage')") < strpos($users, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid"), 'user route authenticates and authorizes before CSRF validation');
$assert(str_contains($users, "cms_security_audit_log('user_management_csrf_rejected'") && str_contains($users, 'http_response_code(403);'), 'user route preserves CSRF rejection audit and 403 response');
$assert(strpos($roles, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid") < strpos($roles, '$pdo = cms_auth_db();'), 'role route validates POST CSRF before opening its route database connection');
$assert(strpos($roles, "cms_require_permission('roles.manage')") < strpos($roles, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid"), 'role route authenticates and authorizes before CSRF validation');
$assert(str_contains($roles, "cms_security_audit_log('role_management_csrf_rejected'") && str_contains($roles, 'http_response_code(403);'), 'role route preserves CSRF rejection audit and 403 response');
$assert(strpos($password, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid") < strpos($password, '$pdo = cms_auth_db();'), 'password route validates POST CSRF before opening its route database connection');
$assert(strpos($password, 'cms_require_login();') < strpos($password, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid"), 'password route authenticates before CSRF validation');
$assert(str_contains($password, "cms_security_audit_log('password_change_csrf_rejected'") && str_contains($password, 'http_response_code(403);'), 'password route preserves CSRF rejection audit and 403 response');
$assert(!str_contains($users, "if (\$_SERVER['REQUEST_METHOD'] === 'POST') {\n    if (!cms_csrf_valid") && !str_contains($roles, "if (\$_SERVER['REQUEST_METHOD'] === 'POST') {\n    if (!cms_csrf_valid") && !str_contains($password, "if (\$_SERVER['REQUEST_METHOD'] === 'POST') {\n    if (!cms_csrf_valid"), 'admin CSRF validation is not deferred until after route database setup');


$assert(str_contains($auth, 'const CMS_SESSION_IDLE_TIMEOUT = 1800;'), 'authentication enforces the documented 30-minute idle timeout');
$assert(str_contains($auth, 'const CMS_SESSION_ABSOLUTE_TIMEOUT = 43200;'), 'authentication enforces the documented 12-hour absolute timeout');
$assert(str_contains($auth, 'const CMS_SESSION_REGENERATE_INTERVAL = 900;'), 'authentication rotates session identifiers every 15 minutes');
$assert(str_contains($auth, "'session.use_strict_mode' => '1'"), 'session strict mode is mandatory');
$assert(str_contains($auth, "'session.use_cookies' => '1'") && str_contains($auth, "'session.use_only_cookies' => '1'") && str_contains($auth, "'session.use_trans_sid' => '0'"), 'session identifiers are accepted only through cookies');
$assert(str_contains($auth, "'session.cookie_httponly' => '1'") && str_contains($auth, "'session.cookie_samesite' => 'Lax'"), 'session cookie ini policy requires HttpOnly and SameSite Lax');
$assert(str_contains($auth, "'lifetime' => 0") && str_contains($auth, "'path' => CMS_BASE_PATH !== '' ? CMS_BASE_PATH . '/' : '/'"), 'session cookie is browser-session scoped to the application path');
$assert(str_contains($auth, "'secure' => !empty(\$_SERVER['HTTPS']) && \$_SERVER['HTTPS'] !== 'off'") && str_contains($auth, "'httponly' => true") && str_contains($auth, "'samesite' => 'Lax'"), 'session cookie transport and browser protections are configured together');
$assert(str_contains($auth, "session_name('cms_session');") && str_contains($auth, "session_name() !== 'cms_session'"), 'authentication uses and verifies its dedicated session cookie name');
$assert(str_contains($auth, "if (session_status() === PHP_SESSION_ACTIVE)") && str_contains($auth, '$activeCookieParams = session_get_cookie_params();') && str_contains($auth, '$activeCookieParams[\'path\'] !== $expectedCookiePath'), 'pre-existing sessions are checked against the required cookie configuration');


$assert(strpos($login, 'session_regenerate_id(true)') < strpos($login, '$_SESSION = [];'), 'login rotates the anonymous session ID before clearing anonymous state');
$assert(strpos($login, 'session_regenerate_id(true)') < strpos($login, '$_SESSION[\'cms_user_id\']'), 'login establishes authenticated identity only after session ID rotation');
$assert(str_contains($login, '$_SESSION[\'cms_authenticated_at\'] = time();') && str_contains($login, '$_SESSION[\'cms_last_activity\'] = time();') && str_contains($login, '$_SESSION[\'cms_session_rotated_at\'] = time();'), 'login initializes all authenticated session clocks');
$assert(str_contains($login, '$_SESSION[\'cms_auth_version\'] = $authVersion;') && str_contains($login, 'unset($_SESSION[\'cms_csrf\']);'), 'login binds the account auth version and discards the anonymous CSRF token');
$assert(strpos($password, '$update->rowCount() !== 1') < strpos($password, 'session_regenerate_id(true)'), 'password route rotates the session only after a successful conditional account update');
$assert(strpos($password, 'session_regenerate_id(true)') < strpos($password, '$_SESSION[\'cms_auth_version\'] ='), 'password route updates session auth version only after ID rotation');
$assert(str_contains($password, 'unset($_SESSION[\'cms_csrf\']);') && str_contains($password, '$_SESSION[\'cms_session_rotated_at\'] = time();') && str_contains($password, '$_SESSION[\'cms_last_activity\'] = time();'), 'password change invalidates CSRF and refreshes session clocks');
$assert(strpos($password, 'session_regenerate_id(true)') < strpos($password, "cms_security_audit_log('password_change_success'"), 'password success audit is written only after session rotation and state update');
$assert(strpos($logout, "cms_csrf_valid(\$_POST['csrf'] ?? null)") < strpos($logout, 'cms_auth_clear_session();'), 'logout validates CSRF before destroying the authenticated session');
$assert(strpos($logout, 'cms_auth_clear_session();') < strpos($logout, "cms_security_audit_log(\n    'logout_success'"), 'logout success audit is written only after session destruction');


$assert(str_contains($auditWriter, "if (!in_array(\$event, \$allowedEvents, true))") && str_contains($auditWriter, "return false;"), 'audit writer rejects event names outside its explicit allowlist');
$assert(str_contains($auditWriter, 'strlen($username) > 256') && str_contains($auditWriter, 'strlen($ip) > 45'), 'audit writer bounds caller-controlled identity values before normalization');
$assert(str_contains($auditWriter, "'time' => gmdate('Y-m-d\\TH:i:s\\Z', \$now)") && str_contains($auditWriter, "'event' => \$event"), 'audit writer emits canonical UTC timestamps and allowlisted event identifiers');
$assert(str_contains($auditWriter, "'user_ref' =>") && str_contains($auditWriter, "'ip_ref' =>") && str_contains($auditWriter, "cms_rate_limit_key('audit-user'") && str_contains($auditWriter, "cms_rate_limit_key('audit-ip'"), 'audit writer stores keyed pseudonymous references instead of raw usernames and IPs');
$assert(str_contains($auditWriter, 'JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES') && str_contains($auditWriter, '"\\n";'), 'audit writer encodes each event as one strict JSONL line');
$assert(str_contains($auditWriter, '8388608') && str_contains($auditWriter, '$originalSize + strlen($line)'), 'audit writer enforces the monthly log size ceiling');
$assert(str_contains($auditWriter, 'if (!fsync($handle))') && str_contains($auditWriter, 'if (!fflush($handle))'), 'audit writer flushes and synchronizes completed appends');
$assert(str_contains($auditWriter, 'cms_security_audit_rollback_append($handle, $originalSize, $path)') && str_contains($auditWriter, 'ftruncate($handle, $originalSize)'), 'audit writer attempts bounded rollback after a partial append');
$assert(str_contains($auditWriter, 'return $truncated && $flushed && $synced && $metadataMatches;'), 'audit rollback succeeds only when truncation, sync and file identity checks all pass');
$assert(str_contains($auditWriter, 'cms_security_audit_close_handle($handle)') && str_contains($auditWriter, 'finally {'), 'audit writer releases its file lock and handle in a finally cleanup path');


$assert(str_contains($auditPage, "cms_require_permission('roles.manage')") && str_contains($auditPage, "['GET', 'HEAD']"), 'audit reader is permission-gated and read-only');
$assert(str_contains($auditPage, '$monthPattern =') && str_contains($auditPage, '$selectedMonth = $_GET[\'month\'] ?? gmdate(\'Y-m\')'), 'audit reader restricts the requested month to canonical year-month format');
$assert(str_contains($auditPage, '!is_link($directory)') && str_contains($auditPage, '!is_link($securityDirectory)'), 'audit reader rejects symbolic links in the private directory chain');
$assert(str_contains($auditPage, '$expectedParent !== $privateRoot . DIRECTORY_SEPARATOR . \'security\'') && str_contains($auditPage, 'dirname($resolvedDirectory) !== $expectedParent'), 'audit reader anchors the resolved log directory beneath private storage');
$assert(str_contains($auditPage, '.jsonl') && str_contains($auditPage, 'is_link($candidate)'), 'audit reader enumerates monthly JSONL files and skips symlink entries');
$assert(str_contains($auditPage, '($opened[\'mode\'] & 0170000) !== 0100000') && str_contains($auditPage, '$opened[\'dev\'] !== $pathInfo[\'dev\']') && str_contains($auditPage, '$opened[\'size\'] > 8388608'), 'audit reader checks regular-file identity and the initial size bound');
$assert(str_contains($auditPage, 'flock($handle, LOCK_SH)') && str_contains($auditPage, '$locked[\'dev\'] !== $lockedPath[\'dev\']'), 'audit reader obtains a shared lock and rechecks file identity');
$assert(str_contains($auditPage, 'stream_get_contents($handle, 8388609)') && str_contains($auditPage, 'strlen($contents) > 8388608'), 'audit reader applies a bounded read with an overflow sentinel byte');
$assert(str_contains($auditPage, 'json_decode($line, true, 8, JSON_THROW_ON_ERROR)') && str_contains($auditPage, 'cms_audit_record_normalize('), 'audit reader bounds JSON nesting and normalizes records before display');
$assert(str_contains($auditPage, 'array_slice(array_reverse($records), 0, 100)') && str_contains($auditPage, 'cms_audit_record_close_handle($handle)'), 'audit reader limits display to the latest 100 records and releases resources');


$assert(str_contains($auditPage, '@stat($securityDirectory)') && str_contains($auditPage, '@stat($directory)'), 'audit reader inspects private directory permission metadata');
$assert(str_contains($auditPage, '($securityDirectoryInfo[\'mode\'] & 0077) !== 0') && str_contains($auditPage, '($auditDirectoryInfo[\'mode\'] & 0077) !== 0'), 'audit reader rejects group or world access to private audit directories');
$assert(str_contains($auditPage, '($opened[\'mode\'] & 0077) !== 0'), 'audit reader rejects a monthly file with overly broad permissions before locking');
$assert(str_contains($auditPage, '($locked[\'mode\'] & 0077) !== 0'), 'audit reader rechecks opened file permissions after acquiring the shared lock');
$assert(str_contains($auditPage, '$locked[\'size\'] > 8388608') && str_contains($auditPage, '$lockedSize = $locked[\'size\']'), 'audit reader revalidates the bounded file size while locked');
$assert(str_contains($auditPage, '$afterReadHandle = fstat($handle)') && str_contains($auditPage, '$afterReadPath = @lstat($path)'), 'audit reader captures handle and pathname metadata after reading');
$assert(str_contains($auditPage, '$afterReadResolved = @stat($path)') && str_contains($auditPage, '$readMetadataMatches = is_array($afterReadHandle)') && str_contains($auditPage, '($afterReadHandle[\'mode\'] & 0077) === 0'), 'audit reader verifies resolved pathname metadata and permissions after reading');
$assert(str_contains($auditPage, '$afterReadHandle[\'dev\'] === $locked[\'dev\']') && str_contains($auditPage, '$afterReadPath[\'ino\'] === $locked[\'ino\']'), 'audit reader ensures device and inode identity remain stable throughout the read');
$assert(str_contains($auditPage, '$afterReadHandle[\'size\'] === $lockedSize') && str_contains($auditPage, '$afterReadResolved[\'size\'] === $lockedSize'), 'audit reader rejects files whose size changes during the read');
$assert(str_contains($auditPage, 'cms_audit_record_close_handle($handle)') && str_contains($read('app/audit_record.php'), 'catch (Throwable)'), 'audit reader cleanup independently catches unlock and close failures');

$assert(str_contains($read('app/audit_record.php'), 'function cms_audit_record_close_handle($handle): bool'), 'audit reader cleanup helper is defined with an explicit result');
$assert(str_contains($read('app/audit_record.php'), 'if (!is_resource($handle))') && str_contains($read('app/audit_record.php'), 'return true;'), 'audit cleanup treats absent or already-closed handles as harmless');
$assert(str_contains($read('app/audit_record.php'), '@flock($handle, LOCK_UN)'), 'audit cleanup explicitly attempts to release the file lock');
$assert(str_contains($read('app/audit_record.php'), '$unlocked = false;') && str_contains($read('app/audit_record.php'), 'catch (Throwable)'), 'audit cleanup contains unlock failures');
$assert(str_contains($read('app/audit_record.php'), '@fclose($handle)'), 'audit cleanup attempts handle closure independently of unlock');
$assert(str_contains($read('app/audit_record.php'), '$closed = false;') && str_contains($read('app/audit_record.php'), 'return $unlocked && $closed;'), 'audit cleanup reports both unlock and close outcomes');
$assert(str_contains($read('tests/audit_record_test.php'), '$cleanupAssert(cms_audit_record_close_handle(null)'), 'audit cleanup runtime tests cover a null handle');
$assert(str_contains($read('tests/audit_record_test.php'), '$cleanupAssert(cms_audit_record_close_handle($closedHandle)') && str_contains($read('tests/audit_record_test.php'), 'repeated cleanup is harmless'), 'audit cleanup runtime tests cover already-closed and repeated handles');
$assert(str_contains($read('tests/audit_record_test.php'), 'flock($exclusiveHandle, LOCK_EX)') && str_contains($read('tests/audit_record_test.php'), 'exclusive lock can be acquired after reader cleanup'), 'audit cleanup runtime tests verify lock release permits a later writer');
$assert(str_contains($read('tests/audit_record_test.php'), 'handle closes even when stream unlock is unsupported') && str_contains($read('tests/audit_record_test.php'), 'cleanup reports its unlock and close result explicitly'), 'audit cleanup runtime tests cover streams without regular-file locking');

$assert(str_contains($auditPage, '$afterReadResolved[\'size\'] === $lockedSize' . "\n" . '                            && (PHP_OS_FAMILY'), 'audit reader metadata expression keeps size and permission checks in one valid condition');
$assert(strpos($auditPage, '$contents = stream_get_contents($handle, 8388609)') < strpos($auditPage, '$afterReadHandle = fstat($handle)'), 'audit reader captures handle metadata only after the bounded read');
$assert(str_contains($auditPage, '$afterReadPath = @lstat($path)') && str_contains($auditPage, '$afterReadResolved = @stat($path)'), 'audit reader compares both directory entry and resolved file metadata');
$assert(str_contains($auditPage, '($afterReadHandle[\'mode\'] & 0170000) === 0100000') && str_contains($auditPage, '($afterReadPath[\'mode\'] & 0170000) === 0100000') && str_contains($auditPage, '($afterReadResolved[\'mode\'] & 0170000) === 0100000'), 'audit reader requires all post-read references to remain regular files');
$assert(str_contains($auditPage, '$afterReadHandle[\'dev\'] === $locked[\'dev\']') && str_contains($auditPage, '$afterReadHandle[\'ino\'] === $locked[\'ino\']'), 'audit reader binds post-read handle device and inode to the locked identity');
$assert(str_contains($auditPage, '$afterReadPath[\'dev\'] === $locked[\'dev\']') && str_contains($auditPage, '$afterReadPath[\'ino\'] === $locked[\'ino\']'), 'audit reader binds post-read pathname device and inode to the locked identity');
$assert(str_contains($auditPage, '$afterReadResolved[\'dev\'] === $locked[\'dev\']') && str_contains($auditPage, '$afterReadResolved[\'ino\'] === $locked[\'ino\']'), 'audit reader binds post-read resolved path device and inode to the locked identity');
$assert(str_contains($auditPage, '$afterReadHandle[\'size\'] === $lockedSize') && str_contains($auditPage, '$afterReadPath[\'size\'] === $lockedSize') && str_contains($auditPage, '$afterReadResolved[\'size\'] === $lockedSize'), 'audit reader requires all post-read sizes to match the locked size');
$assert(str_contains($auditPage, '($afterReadPath[\'mode\'] & 0077) === 0') && str_contains($auditPage, '($afterReadResolved[\'mode\'] & 0077) === 0'), 'audit reader rechecks restrictive POSIX permissions on pathname metadata');
$assert(strpos($auditPage, 'if (!$readMetadataMatches)') < strpos($auditPage, '$lines = preg_split') && strpos($auditPage, 'if (is_array($lines ?? null))') > strpos($auditPage, 'if (!$readMetadataMatches)'), 'audit reader rejects changed metadata before decoding or processing lines');

$assert(str_contains($users, "CMS_BASE_PATH . '/admin/user-edit.php?id='"), 'user list opens an individual user management page');
$userListStart=strpos($users,'<h2>حساب‌های موجود</h2>');$userCreateStart=strpos($users,'<h2>ایجاد حساب کاربری</h2>');$userList=$userListStart!==false&&$userCreateStart!==false?substr($users,$userListStart,$userCreateStart-$userListStart):'';
$assert($userListStart!==false&&$userCreateStart!==false&&!str_contains($userList,'name="role_ids[]"')&&!str_contains($userList,'role_operation')&&!str_contains($userList,'$canManageRoles'),'user list does not contain inline role controls');
$assert(str_contains($users,'name="role_ids[]"')&&str_contains($users,'if ($canManageRoles):'),'new account roles are assigned only inside the create-user form');
$assert(str_contains($users, '<th>عملیات</th>') && !str_contains($users, '<th>واگذاری نقش</th>') && substr_count($users, '<td class="actions">') === 1, 'user list presents one action column instead of a role assignment column');
$assert(str_contains($userEdit, "cms_require_permission('users.manage')"), 'individual user page requires user management permission');
$assert(str_contains($userEdit, "cms_user_has_permission((int) \$actor['id'], 'roles.manage')"), 'role editing is additionally permission-gated');
$assert(str_contains($userEdit, "cms_csrf_valid(\$_POST['csrf'] ?? null)"), 'individual user role form validates CSRF');
$assert(str_contains($userEdit, 'name="role_ids[]"') && str_contains($userEdit, 'ذخیره نقش‌های کاربر'), 'roles are selected and saved inside the individual user form');
$assert(str_contains($userEdit, 'SELECT id, status FROM users WHERE id = :id FOR UPDATE'), 'role update locks the target account');
$assert(str_contains($userEdit, "SELECT id FROM roles WHERE slug = :slug FOR UPDATE"), 'role update serializes changes through the super admin role row');
$assert(str_contains($userEdit, 'نمی‌توانید نقش مدیرکل حساب جاری خود را حذف کنید.') && str_contains($userEdit, 'نقش آخرین مدیرکل فعال را نمی‌توان حذف کرد.'), 'role update protects the current and last active super administrator');
$assert(str_contains($userEdit, "'user_role_changed'") && str_contains($userEdit, 'cms_security_audit_log('), 'role update is security-audited');
$assert(str_contains($userEdit, "header('Allow: GET, HEAD, POST')") && str_contains($userEdit, "['GET', 'HEAD', 'POST']"), 'individual user route explicitly restricts request methods');

$assert(str_contains($create, 'data-content-builder') && str_contains($edit, 'data-content-builder'), 'page builder is embedded in create and edit content workflows');
$assert(!str_contains($create, 'name="source_json" required') && !str_contains($edit, 'name="source_json" required'), 'advanced JSON field is not a hidden required control');
$assert(str_contains($create, "assets/builder.js") && str_contains($edit, "assets/builder.js"), 'builder behavior is loaded in both content workflows');
$assert(!str_contains($builder, 'const libraryPicker=index=>') && !str_contains($builder, "panel.setAttribute('data-section-library','')") && !str_contains($builder, "makeButton('insert'"), 'builder keeps the removed section library and insert toolbar out of the editor');
$assert(str_contains($edit, 'data-html-source') && str_contains($edit, 'data-mode-code') && str_contains($edit, 'کد HTML'), 'advanced HTML code editing remains available as the visual builder fallback');
$assert(str_contains($read('admin/assets/builder.js'), 'Object.assign({},value,{title:'), 'builder preserves legacy top-level content fields when normalizing');
$assert(str_contains($builder, "typeof value.body==='string'") && str_contains($builder, 'parsePageSections(value.body)') && str_contains($builder, 'normalized.push(...parsePageSections(value.body))'), 'builder migrates legacy body HTML into editable sections');
$assert(str_contains($read('admin/assets/builder.js'), "source.addEventListener('change'") && str_contains($read('admin/assets/builder.js'), 'sourceInvalid'), 'advanced JSON edits are parsed and invalid JSON blocks submission');
$builderScript = $read('admin/assets/builder.js');
$visualPreview = $read('admin/assets/visual-preview.js');
$builderCss = $read('admin/assets/builder.css');
$assert(str_contains($builderScript, "sections.length>50") && str_contains($builderScript, "sections.map(s=>"), 'builder validates section count and each submitted section instead of truncating');
$assert(str_contains($builderScript, "Object.keys(s).some(k=>!keys.has(k))"), 'builder rejects unsupported section keys instead of silently dropping them');
$assert(str_contains($builderScript,'let lastSyncedValue=source.value;')&&str_contains($builderScript,'data=normalize({sections:[]});sourceInvalid=true;')&&str_contains($builderScript,'if(sourceInvalid)throw new Error'), 'malformed initial JSON is preserved for correction and is not overwritten');
$assert(str_contains($builderScript, "if(sourceInvalid){status.textContent='ابتدا ساختار JSON نامعتبر را اصلاح کنید.';return;}") && str_contains($builderScript, "titleInput?.addEventListener('input',()=>{if(sourceInvalid)return;"), 'builder controls cannot overwrite an invalid advanced JSON document');
$assert(str_contains($builderScript, "data=normalize(JSON.parse(source.value))"), 'every form submission revalidates the current JSON source');


$assert(str_contains($read('app/content_admin.php'), "['hero', 'text', 'image_text', 'cards', 'html']"), 'server validates an explicit allowlist of section types');
$assert(str_contains($read('app/content_admin.php'), "['light', 'muted', 'dark']"), 'server validates section palette options');
$assert(str_contains($read('app/content_admin.php'), "['left', 'right']"), 'server validates image placement options');
$preview = $read('admin/content-preview.php');
$renderer = $read('app/content_renderer.php');
$rendererCss = $read('assets/content-renderer.css');
$assert(str_contains($preview, "cms_require_permission('content.manage')"), 'private preview requires content permission');
$assert(str_contains($preview, "require_once dirname(__DIR__) . '/app/content_admin.php';"), 'preview loads the shared content validator and repository dependencies');
$assert(str_contains($preview, "header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0')"), 'private preview explicitly disables caching');
$assert(str_contains($preview, "header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet')"), 'private preview is excluded from search indexing and snippets');
$assert(str_contains($preview, "header('Referrer-Policy: same-origin')") && str_contains($preview, "header('X-Content-Type-Options: nosniff')"), 'private preview limits referrer disclosure and MIME sniffing');
$assert(str_contains($preview, "header('Vary: Cookie')"), 'private preview response varies by authenticated session cookie');
$assert(str_contains($preview, "style-src 'self' 'unsafe-inline';") && str_contains($preview, "script-src 'self';") && !str_contains($preview, "script-src 'self' 'unsafe-inline'"), 'private preview CSP permits sanitized inline CSS while keeping scripts same-origin');
$assert(!str_contains($preview, '<style>') && str_contains($preview, 'content-preview__notice'), 'private preview presentation uses the shared external stylesheet');
$assert(str_contains($preview, "\$metadata['seo_title']") && str_contains($preview, "\$metadata['seo_description']"), 'unsaved preview applies validated SEO title and description');
$assert(str_contains($preview, "\$item['seo_title']") && str_contains($preview, "\$item['seo_description']"), 'saved preview applies stored SEO title and description');
$assert(str_contains($preview, "cms_escape(\$seoTitle !== '' ? \$seoTitle : \$title)"), 'preview browser title falls back safely to the content title');
$assert(str_contains($preview, 'cms_escape($seoDescription)'), 'preview meta description is escaped before output');

$assert(str_contains($preview, "['GET', 'HEAD', 'POST']") && str_contains($preview, "header('Allow: GET, HEAD, POST')"), 'preview route allows only safe reads and the protected form submission');
$assert(str_contains($preview, "\$item['status'] !== 'draft'"), 'preview refuses non-draft content');
$assert(str_contains($preview, 'cms_content_repository_find(cms_auth_db(), $id)'), 'preview loads canonical repository content');
$assert(str_contains($preview, 'cms_content_render_document($item[\'source_document\'][\'content\'])'), 'preview uses the shared server-side renderer');
$assert(str_contains($preview, '/assets/content-renderer.css'), 'preview loads shared section CSS');
$assert(str_contains($edit, '/admin/content-preview.php?id=') && str_contains($edit, 'target="_blank"'), 'draft editor links to its saved private preview');
$assert(str_contains($preview, "['GET', 'HEAD', 'POST']"), 'preview accepts only read requests and protected form previews');
$assert(str_contains($preview, "cms_csrf_valid(\$_POST['csrf'] ?? null)"), 'unsaved preview validates CSRF');
$assert(str_contains($preview, "cms_content_admin_decode_source(\$sourceText)"), 'unsaved preview validates submitted JSON with the content schema');
$assert(str_contains($preview, 'cms_content_metadata_validate(['), 'unsaved preview applies the same title, slug and SEO metadata rules as saving');
$assert(str_contains($preview, "\$metadata['title']") && str_contains($preview, "\$metadata['excerpt']"), 'preview displays normalized validated metadata');
$assert(str_contains($preview, "strlen(\$sourceText) > 5242880"), 'preview enforces the five-megabyte JSON payload ceiling');

$assert(str_contains($preview, "cms_content_render_document(\$document)"), 'unsaved preview renders with the exact shared server renderer');
$assert(str_contains($preview, "(\$_POST['preview_fragment'] ?? null) === '1'"), 'preview route exposes a dedicated fragment response mode');
$assert(str_contains($preview, "\$_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest'"), 'fragment preview requires the explicit same-origin AJAX request marker');
$assert(strpos($preview, "HTTP_X_REQUESTED_WITH") < strpos($preview, "\$fragmentSource = \$_POST['source_json'] ?? null"), 'fragment requests are rejected before decoding or rendering submitted source');
$assert(str_contains($preview, "\$fragmentKeys = ['csrf', 'preview_fragment', 'content_type', 'source_json'];"), 'fragment endpoint accepts only the four fields emitted by its dedicated FormData request');
$assert(str_contains($preview, "array_diff(array_keys(\$_POST), \$fragmentKeys) !== []"), 'fragment endpoint rejects unexpected POST fields instead of silently ignoring them');
$assert(strpos($preview, 'array_diff(array_keys($_POST), $fragmentKeys)') < strpos($preview, 'HTTP_X_REQUESTED_WITH'), 'fragment field allowlist is checked before AJAX marker and source decoding');
$assert(strpos($preview, "cms_csrf_valid(\$_POST['csrf'] ?? null)") < strpos($preview, "(\$_POST['preview_fragment'] ?? null) === '1'"), 'server-rendered fragment mode is protected by CSRF validation');
$assert(str_contains($preview, "cms_content_admin_decode_source(\$fragmentSource)") && str_contains($preview, "cms_content_render_document(\$fragmentDocument)"), 'fragment mode validates JSON and renders only through the shared renderer');
$assert(str_contains($preview, "header('Content-Type: text/html; charset=utf-8')"), 'fragment mode declares an explicit UTF-8 HTML response');
$assert(str_contains($create, 'data-unified-preview-frame') && str_contains($create, 'sandbox="allow-same-origin"') && str_contains($create, 'referrerpolicy="no-referrer"') && str_contains($create, 'data-rich-editor'), 'page and article editing surfaces use their isolated preview and rich-text canvases');
$assert(str_contains($create, 'assets/visual-preview.js') && str_contains($create, 'assets/builder.js') && str_contains($builderScript, 'content-renderer.css?v=video-3'), 'page builder loads the shared unified preview renderer and public section stylesheet');
$assert(str_contains($builderScript, 'CMSVisualPreview.document(') && str_contains($builderScript, 'unifiedPreviewFrame.srcdoc='), 'builder renders page content inside its sandboxed unified preview iframe');
$assert(str_contains($builderScript, 'CMSVisualPreview.composeSections') && str_contains($builderScript, 'CMSVisualPreview.sectionOperation'), 'builder uses shared preview composition and bounded section operations');
$assert(str_contains($visualPreview, "script-src 'none'") && str_contains($visualPreview, "form-action 'none'") && str_contains($visualPreview, "connect-src 'none'") && str_contains($visualPreview, "frame-src 'none'"), 'unified preview CSP blocks scripts, forms, nested frames and network access');
$assert(str_contains($visualPreview, 'renderStructuredSection') && str_contains($visualPreview, 'escapeText') && str_contains($visualPreview, 'safeMediaUrl'), 'unified preview escapes section content and validates media URLs');
$assert(str_contains($visualPreview, 'ResizeObserver') && str_contains($visualPreview, 'observeHeight'), 'unified preview tracks rendered content height without fixed iframe sizing');
$assert(str_contains($visualPreview, "operation==='insert'") && str_contains($visualPreview, "operation==='move'") && str_contains($visualPreview, "operation==='remove'") && str_contains($visualPreview, "operation==='duplicate'"), 'shared preview supports bounded insertion, movement, removal and duplication of sections');
$assert(str_contains($builderScript, 'unifiedPreviewContainer') && str_contains($builderScript, 'unifiedPreviewFrame') && str_contains($builderScript, 'updateUnifiedPreview'), 'builder refreshes its unified preview when the page structure changes');
$assert(str_contains($builderScript, 'installUnifiedSectionTools') && str_contains($builderScript, 'syncUnifiedSection') && str_contains($builderScript, 'serializeSection'), 'builder exposes in-preview section controls and synchronizes direct edits into the source document');
$assert(str_contains($preview, "hash_equals((string) \$item['source_hash'], \$postedHash)"), 'edit preview refuses stale source versions');
$assert(str_contains($preview, "\$item['status'] !== 'draft'"), 'unsaved edit preview is restricted to drafts');
$assert(str_contains($create, 'data-preview-url="<?= cms_escape(CMS_BASE_PATH . \'/admin/content-preview.php\') ?>"') && str_contains($edit, "CMS_BASE_PATH . '/admin/content-preview.php?id='"), 'page builder and saved drafts expose the protected content preview endpoint');
$assert(str_contains($edit, 'name="content_type"') && str_contains($edit, 'name="expected_hash"'), 'edit preview carries type and optimistic version identity');
$assert(str_contains($renderer, 'htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, \'UTF-8\')'), 'shared renderer escapes user content');
$assert(str_contains($renderer, 'function cms_content_render_image_url_is_valid(string $url): bool'), 'renderer centralizes image URL validation');
$assert(str_contains($renderer, 'rawurldecode($decoded)') && str_contains($renderer, "explode('/', \$decoded)") && str_contains($renderer, "\$segment === '.' || \$segment === '..'"), 'renderer rejects encoded local path traversal');
$assert(str_contains($renderer, "str_contains(\$decoded, '\\\\')"), 'renderer rejects encoded backslashes after URL decoding');
$assert(str_contains($contentAdmin, "cms_content_render_image_url_is_valid(\$imageUrl)"), 'admin source validation delegates to the shared renderer URL policy');
$assert(str_contains($builder, 'decodeURIComponent(decoded)') && str_contains($builder, 'pass<8'), 'builder checks repeated percent encoding before accepting local image paths');
$assert(str_contains($builder, 'new TextEncoder().encode(value).length'), 'builder measures UTF-8 bytes consistently with PHP byte limits');
$assert(str_contains($builder, 'utf8Bytes(s[key])>limit'), 'builder enforces server-equivalent byte limits for section text fields');
$assert(str_contains($builder, 'const fieldByteLimits={eyebrow:120,heading:360,body:20000,image_url:2048,image_alt:500,image_caption:1000,video_url:2048,video_poster:2048}'), 'builder defines exact per-field UTF-8 byte ceilings');
$assert(str_contains($builder, 'if(limit&&utf8Bytes(v)>limit)'), 'builder blocks over-limit inline edits before syncing source JSON');
$assert(str_contains($builder, "if(node){if('value' in node)node.value=data.sections[i][k]||'';else node.textContent=data.sections[i][k]||'';}"), 'builder restores prior inline text when a byte ceiling is exceeded');
$assert(str_contains($builder, 'urlInput.maxLength=2048'), 'builder image URL field has a browser-side character ceiling');
$assert(substr_count($builder, 'utf8Bytes(source.value)>maxSourceBytes') === 3, 'builder enforces the five-megabyte JSON byte ceiling on load, change and submit');
$assert(str_contains($builder, 'maxSourceBytes=5242880'), 'builder uses the same five-megabyte source limit as the server');
$assert(str_contains($builder, "part==='.'||part==='..'"), 'builder rejects dot segments in decoded local image paths');
$assert(str_contains($builder, 'value.split(/[?#]/,1)[0]') && str_contains($renderer, 'parse_url($url, PHP_URL_PATH)'), 'builder and renderer isolate the raw path before decoding reserved delimiters');
$assert(str_contains($builder, "catch(_){return '';}"), 'builder rejects malformed encoded local image paths');
$assert(str_contains($builder, '%(?![0-9a-fA-F]{2})'), 'builder rejects incomplete percent escapes before URL decoding');
$assert(str_contains($renderer, "preg_match('/%(?![0-9a-fA-F]{2})/', \$path)"), 'renderer rejects malformed percent escapes in local paths');
$assert(str_contains($renderer, "preg_match('//u', \$decoded) !== 1"), 'renderer rejects invalid UTF-8 after local path decoding');
$assert(str_contains($renderer, "'image_caption' => 1000") && str_contains($contentAdmin, "'image_caption' => 1000"), 'admin decoder and renderer enforce the same 1000-byte image caption limit');
$assert(str_contains($builder, "const caption=Object.prototype.hasOwnProperty.call(s,'image_caption')?s.image_caption:''") && str_contains($builder, "if(caption!==''&&(s.type!=='image_text'||!image))"), 'builder normalizes legacy captions and rejects captions without a valid image-text section');
$assert(str_contains($visualPreview, "section.image_caption") && str_contains($visualPreview, '<figcaption class="content-section__caption">'), 'unified preview renders optional image captions as semantic figure captions');
$assert(str_contains($renderer, '<figcaption class="content-section__caption">') && str_contains($rendererCss, '.content-section__caption'), 'server renderer emits semantic captions with dedicated shared styling');
$assert(str_contains($visualPreview, "section.image_alt||section.heading||''") && str_contains($visualPreview, 'safeMediaUrl'), 'unified preview uses accessible image alternatives and validated media URLs');
$assert(str_contains($builderScript, 'CMSVisualPreview.composeSections') && str_contains($builderScript, 'CMSVisualPreview.serializeSection'), 'builder renders and serializes image captions through the shared preview renderer');
$assert(str_contains($builderScript, 'syncUnifiedSection') && str_contains($builderScript, 'updateUnifiedPreview'), 'direct preview edits are synchronized back to the structured source document');
$assert(str_contains($builder, "urlInput.type='text';urlInput.inputMode='url';urlInput.maxLength=2048"), 'builder link destination field accepts internal paths without native URL-type blocking');
$assert(str_contains($list, 'name="action" value="archive"') && str_contains($list, 'name="action" value="restore"'), 'content list exposes archive and restore actions');
$assert(str_contains($list, 'name="expected_hash"') && str_contains($list, 'cms_csrf_token()'), 'archive forms carry CSRF and optimistic source hash');
$assert(str_contains($statusRoute, "cms_require_permission('content.manage')") && str_contains($statusRoute, 'cms_csrf_valid'), 'status route requires content permission and CSRF');
$assert(str_contains($statusRoute, 'cms_content_repository_set_archive_state'), 'status route delegates transitions to repository');
$assert(str_contains($statusRoute, 'catch (PDOException') && str_contains($statusRoute, 'http_response_code(409)'), 'status route separates database failures from stale state conflicts');
$assert(str_contains($contentAdmin, "!in_array(\$code, ['created', 'updated', 'archived', 'restored', 'published', 'unpublished', 'deleted', 'bulk_completed', 'bulk_partial'], true)"), 'flash writer rejects codes outside the complete content lifecycle allowlist');
$assert(str_contains($contentAdmin, "!in_array(\$notice['code'], ['created', 'updated', 'archived', 'restored', 'published', 'unpublished', 'deleted', 'bulk_completed', 'bulk_partial'], true)"), 'flash reader rejects codes outside the complete content lifecycle allowlist');
$assert(str_contains($repository, 'expectedStatus ===') && str_contains($repository, 'targetStatus ==='), 'repository restricts archive transition states');
$assert(str_contains($statusRoute, "['archive', 'restore', 'publish', 'unpublish']"), 'status route allow-lists archive, restore, publish and unpublish actions');
$assert(str_contains($auditWriter, "'content_archived'") && str_contains($auditWriter, "'content_restored'"), 'archive transitions are allow-listed for audit');
$assert(str_contains($auditPage, "'content_archived'") && str_contains($auditPage, "'content_restored'"), 'audit page labels archive transitions');

$assert(str_contains($ui, 'function cms_ui_icon') && str_contains($ui, 'in_array($name, $allowed, true)'), 'shared icon helper accepts only registered sprite symbols');
$assert(str_contains($ui, "CMS_BASE_PATH . '/assets/icons.svg#'") && str_contains($ui, 'cms_escape($source)'), 'shared icon helper escapes the CMS-base sprite reference');
$assert(str_contains($dashboard, "require_once dirname(__DIR__) . '/app/ui.php';") && str_contains($dashboard, 'cms_ui_icon') && !str_contains($dashboard, 'cms_admin_icon'), 'dashboard uses the shared icon helper instead of a local duplicate');
$assert(!str_contains($dashboard, "cms_ui_icon(\$item['icon']) ?><?= cms_ui_icon"), 'dashboard navigation renders each icon once');
$assert(str_contains($list, "cms_ui_icon('plus')") && str_contains($list, "cms_ui_icon('pencil')"), 'content list uses shared icons for create and edit actions');
$assert(str_contains($list, "cms_ui_icon('archive')") && str_contains($list, "cms_ui_icon('rotate-ccw')"), 'content list uses distinct shared icons for archive and restore');
$assert(str_contains($icons, '<symbol id="rotate-ccw"') && str_contains($ui, "'rotate-ccw'"), 'restore icon is present in the shared sprite allowlist');
$assert(!str_contains($edit, '<style>') && str_contains($contentCss, '.content-actions{'), 'content editor actions use the shared stylesheet instead of inline CSS');


$assert(str_contains($edit, "if (\$item['content_type'] === 'page'):") && str_contains($edit, '<?php else: ?>') && substr_count($edit, 'name="published_at"') >= 2 && str_contains($edit, "\$postedPublicationDate"), 'Jalali publication date is editable for both articles and pages');
$assert(str_contains($edit, 'data-jalali-picker') && str_contains($edit, 'data-calendar-current'), 'page editor exposes the current publication date and an interactive Jalali calendar');
$assert(str_contains($edit, 'name="published_at" value=') && str_contains($edit, 'data-calendar-time'), 'page calendar submits the selected date and editable time through the existing publication field');
$assert(str_contains($edit, 'admin/assets/jalali-picker.js') && str_contains($read('admin/assets/jalali-picker.js'), 'data-month-prev') && str_contains($read('admin/assets/jalali-picker.js'), 'data-month-next'), 'page calendar loads its script and supports previous and next month navigation');
$assert(str_contains($contentCss, '.jalali-calendar{') && str_contains($contentCss, '.calendar-days button.is-selected'), 'Jalali popup and selected day have dedicated responsive styles');
$assert(str_contains($edit, '<div class="page-workbar">') && str_contains($edit, 'class="page-tool-icon page-slug-view"') && !str_contains($edit, '<header class="editor-header">'), 'page editor keeps the preview action inside the current page workbar');
$assert(str_contains($builderCss, '.editor-header{position:sticky;top:0') && str_contains($builderCss, 'margin:0 0 16px') && !str_contains($builderCss, 'margin:0 -16px 16px'), 'editor header width follows the content panel instead of overflowing its edges');
$assert(str_contains($builderCss, '.editor-sticky-actions .primary{margin-inline-start:auto') && str_contains($builderCss, 'flex:0 0 120px;width:120px') && str_contains($builderCss, '.editor-sticky-actions .secondary{background:#edf2f4;color:#345364;flex:0 0 120px;width:120px}'), 'save and view actions have equal fixed widths and are grouped on the left');
$assert(!str_contains($builderCss, 'به وقت تهران'), 'editor no longer appends a Tehran timezone label to publication date fields');

$assert(!str_contains($edit, 'name="robots"') && !str_contains($edit, 'دستور Robots این محتوا') && str_contains($repository, "'robots' => \$robots"), 'content editor no longer exposes a per-page robots override while repository compatibility remains');
$assert(!str_contains($edit, "'robots' => (string) (\$item['robots'] ?? '')") && !str_contains($edit, "'robots', 'source_json'"), 'the content editor no longer loads or accepts page-specific robots settings');

echo "Content admin route contract tests passed (431 assertions).\n";
