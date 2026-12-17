<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$read = static function (string $relative) use ($root): string {
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $contents = file_get_contents($path);
    if (!is_string($contents)) {
        throw new RuntimeException('Could not read content admin route: ' . $relative);
    }
    return $contents;
};
$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Content admin route contract failed: ' . $label);
    }
};

$list = $read('admin/content.php');
$pagesRoute = $read('admin/pages.php');
$pageCreateRoute = $read('admin/page-create.php');
$articleCreateRoute = $read('admin/article-create.php');
$pageEditRoute = $read('admin/page-edit.php');
$articleEditRoute = $read('admin/article-edit.php');
$articlesRoute = $read('admin/articles.php');
$contentAdmin = $read('app/content_admin.php');
$builder = $read('admin/assets/builder.js');
$create = $read('admin/content-create.php');
$edit = $read('admin/content-edit.php');
$auditWriter = $read('app/security_audit.php');
$auditPage = $read('admin/audit.php');
$dashboard = $read('admin/index.php');
$auth = $read('app/auth.php');
$password = $read('admin/password.php');
$logout = $read('admin/logout.php');
$login = $read('admin/login.php');
$users = $read('admin/users.php');
$userEdit = $read('admin/user-edit.php');
$roles = $read('admin/roles.php');
$audit = $read('admin/audit.php');
$authorization = $read('app/authorization.php');

$assert(str_contains($list, "cms_require_permission('content.manage')"), 'list route checks content permission');
$assert(str_contains($dashboard, "($item['target'] ?? 'pages') . '.php'") && !str_contains($dashboard, "'/admin/content.php')"), 'sidebar sends pages and articles to their independent routes');
$assert(str_contains($list, "?status=' . rawurlencode") && !str_contains($list, ". '&status='"), 'pagination query string starts with a valid question mark');
$assert(!str_contains($list, 'content-tabs') && !str_contains($list, 'name="type"'), 'page and article lists do not present a combined type switch');
$assert(str_contains($list, 'page-create.php') && str_contains($list, 'article-create.php'), 'each content area opens its own create route');
$assert(str_contains($list, 'page-edit.php') && str_contains($list, 'article-edit.php'), 'each content area opens its own edit route');
$assert(str_contains($create, "cms_require_permission('content.manage')"), 'create route checks content permission');
$assert(str_contains($pageCreateRoute, "\$_GET['type'] = 'page'") && str_contains($pageCreateRoute, "\$_POST['content_type'] = 'page'"), 'page creation route pins content type server-side');
$assert(str_contains($articleCreateRoute, "\$_GET['type'] = 'article'") && str_contains($articleCreateRoute, "\$_POST['content_type'] = 'article'"), 'article creation route pins content type server-side');
$assert(str_contains($pageEditRoute, "\$_GET['content_type'] = 'page'") && str_contains($articleEditRoute, "\$_GET['content_type'] = 'article'"), 'edit entry points pin their content type server-side');
$assert(str_contains($edit, "\$expectedType = \$_GET['content_type'] ?? null;") && str_contains($edit, "\$item['content_type'] !== \$expectedType"), 'shared edit service rejects cross-type content identifiers');
$assert(str_contains($edit, "cms_require_permission('content.manage')"), 'edit route checks content permission');
$assert(str_contains($create, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)'), 'create route validates CSRF');
$assert(str_contains($edit, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)'), 'edit route validates CSRF');
$assert(str_contains($create, 'cms_content_repository_create_draft(cms_auth_db(), (int) $actor[\'id\']'), 'author comes from authenticated session');
$assert(str_contains($edit, 'cms_content_repository_update_draft($pdo, $id, $postedHash'), 'edit route uses optimistic repository update');
$assert(!str_contains($list, 'source_json_path') && !str_contains($list, 'source_document'), 'list route does not expose private source');
$assert(str_contains($auditWriter, '\'content_draft_created\'') && str_contains($auditWriter, '\'content_draft_updated\''), 'audit writer allow-lists content events');
$assert(str_contains($auditPage, '\'content_draft_created\'') && str_contains($auditPage, '\'content_draft_updated\''), 'audit page labels content events');
$assert(str_contains($dashboard, "'/admin/' . ($item['target'] ?? 'pages') . '.php'") && str_contains($dashboard, "'target' => 'articles'"), 'dashboard exposes separate page and article destinations');
$assert(str_contains($dashboard, "'label' => 'برگه‌ها'") && str_contains($dashboard, "'label' => 'مقالات'"), 'dashboard labels pages and articles independently');
$assert(!str_contains($dashboard, "'label' => 'مدیریت نقش‌ها'") && !str_contains($dashboard, "'label' => 'صفحه‌ساز'"), 'role assignment and page builder are not standalone dashboard destinations');
$assert(str_contains($list, "(\$_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'"), 'HEAD requests do not consume flash notices');
$assert(str_contains($list, "cms_content_admin_flash_take(\$_SESSION)"), 'GET list consumes one-time flash notice');
$assert(str_contains($list, "require_once dirname(__DIR__) . '/app/content_admin.php';"), 'list route loads notice helper');
$assert(str_contains($contentAdmin, "\$notice['expires_at'] <= (\$now ?? time())"), 'flash expires at exact TTL boundary');
$assert(str_contains($list, '$listPath = $type') && str_contains($list, "'pages.php'") && str_contains($list, "'articles.php'"), 'content list builds dedicated page and article destinations');
$assert(str_contains($pagesRoute, "\$_GET['type'] = 'page'") && str_contains($articlesRoute, "\$_GET['type'] = 'article'"), 'dedicated routes force their own content type');
$assert(str_contains($create, "'pages.php'") && str_contains($create, "'articles.php'") && str_contains($edit, "'pages.php'") && str_contains($edit, "'articles.php'"), 'create and edit workflows return to the correct content area');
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
$assert(str_contains($create, 'name="source_json" spellcheck="false" autocapitalize="off"'), 'create JSON editor preserves exact source text');
$assert(str_contains($edit, 'name="source_json" spellcheck="false" autocapitalize="off"'), 'edit JSON editor preserves exact source text');
$assert(str_contains($create, 'cms_escape($error)'), 'create error output remains escaped');
$assert(str_contains($edit, 'cms_escape($error)'), 'edit error output remains escaped');
$assert(str_contains($create, "\$typeSource = (\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST'"), 'create type source follows request method');
$assert(str_contains($create, "? (\$_POST['content_type'] ?? 'page')"), 'POST type is taken only from submitted form');
$assert(str_contains($create, ": (\$_GET['type'] ?? 'page')"), 'GET and HEAD type is taken only from query');
$assert(str_contains($edit, "\$idSource = (\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST'"), 'edit identifier source follows request method');
$assert(str_contains($edit, "? (\$_POST['public_id'] ?? '')"), 'POST edit identifier comes only from form body');
$assert(str_contains($edit, ": (\$_GET['id'] ?? '')"), 'GET and HEAD edit identifier comes only from query');
$assert(str_contains($edit, '$postedHashValid = is_string($postedHash) && preg_match'), 'edit hash validity is computed once');
$assert(str_contains($edit, 'if ($postedHashValid) {\n        $expectedHash = $postedHash;'), 'invalid submitted hash is not reflected into the form');
$assert(str_contains($create, '$typeIsValid = is_string($typeSource) && in_array($typeSource, [\'page\', \'article\'], true);'), 'create route validates submitted content type explicitly');
$assert(str_contains($create, 'if (!$typeIsValid) {\n        http_response_code(400);'), 'invalid POST content type is rejected instead of becoming a page');
$assert(str_contains($create, "exit('نوع محتوا معتبر نیست.');"), 'invalid content type receives a clear client error');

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
$assert(strpos($logout, "if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')") < strpos($logout, 'cms_auth_start();'), 'logout route rejects unsupported methods before session startup');
$assert(strpos($logout, 'cms_auth_start();') < strpos($logout, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)'), 'logout route starts session before validating its CSRF token');
$assert(strpos($logout, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)') < strpos($logout, 'cms_auth_clear_session();'), 'logout route validates CSRF before clearing the session');

$assert(str_contains($login, "header('Allow: GET, HEAD, POST')") && str_contains($login, 'http_response_code(405);'), 'login route declares supported request methods');
$assert(strpos($login, 'cms_admin_security_headers();') < strpos($login, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))"), 'login route sends security headers before method rejection');
$assert(strpos($login, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD', 'POST'], true))") < strpos($login, 'cms_auth_start();'), 'login route rejects unsupported methods before session startup');
$assert(strpos($login, 'cms_auth_start();') < strpos($login, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)'), 'login route starts session before POST CSRF validation');
$assert(str_contains($login, "if (\$_SERVER['REQUEST_METHOD'] === 'POST')") && str_contains($login, 'cms_csrf_valid($_POST[\'csrf\'] ?? null)'), 'login POST retains CSRF validation');

$assert(str_contains($dashboard, "header('Allow: GET, HEAD')") && str_contains($dashboard, 'http_response_code(405);'), 'dashboard route declares read-only HTTP methods');
$assert(strpos($dashboard, 'cms_admin_security_headers();') < strpos($dashboard, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true))"), 'dashboard applies security headers before method rejection');
$assert(strpos($dashboard, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true))") < strpos($dashboard, "cms_require_permission('dashboard.view')"), 'dashboard rejects unsupported methods before permission checks');
$assert(strpos($authorization, 'function cms_require_permission') < strpos($authorization, 'cms_require_login()'), 'permission entry point resolves login only after the route invokes it');
$assert(str_contains($list, "header('Allow: GET, HEAD')") && str_contains($list, 'http_response_code(405);'), 'content list route declares read-only HTTP methods');
$assert(strpos($list, 'cms_admin_security_headers();') < strpos($list, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true))"), 'content list applies security headers before method rejection');
$assert(strpos($list, "if (!in_array(\$_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true))") < strpos($list, "cms_require_permission('content.manage')"), 'content list rejects unsupported methods before permission checks');
$assert(strpos($auth, 'function cms_current_user(): ?array') < strpos($auth, 'cms_auth_start();', strpos($auth, 'function cms_current_user(): ?array')), 'current-user resolution starts the session after the route method guard permits access');
$assert(str_contains($dashboard, "['GET', 'HEAD']") && str_contains($list, "['GET', 'HEAD']"), 'dashboard and content list are read-only routes');
$assert(str_contains($dashboard, 'cms_require_permission(\'dashboard.view\')') && str_contains($list, 'cms_require_permission(\'content.manage\')'), 'dashboard and content list retain permission enforcement');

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
$assert(strpos($logout, 'cms_admin_security_headers();') < strpos($logout, "if (\($_SERVER['REQUEST_METHOD'] ?? ''\) !== 'POST')"), 'logout route applies security headers before method rejection');
$assert(strpos($logout, "if (\($_SERVER['REQUEST_METHOD'] ?? ''\) !== 'POST')") < strpos($logout, 'cms_auth_start()'), 'logout route checks method before session startup');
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
$assert(str_contains($auth, "Content-Security-Policy: default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'"), 'content security policy keeps resources same-origin and blocks objects and framing');

$assert(strpos($users, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid") < strpos($users, '$pdo = cms_auth_db();'), 'user route validates POST CSRF before opening its route database connection');
$assert(strpos($users, "cms_require_permission('users.manage')") < strpos($users, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid"), 'user route authenticates and authorizes before CSRF validation');
$assert(str_contains($users, "cms_security_audit_log('user_management_csrf_rejected'") && str_contains($users, 'http_response_code(403);'), 'user route preserves CSRF rejection audit and 403 response');
$assert(strpos($roles, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid") < strpos($roles, '$pdo = cms_auth_db();'), 'role route validates POST CSRF before opening its route database connection');
$assert(strpos($roles, "cms_require_permission('roles.manage')") < strpos($roles, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid"), 'role route authenticates and authorizes before CSRF validation');
$assert(str_contains($roles, "cms_security_audit_log('role_management_csrf_rejected'") && str_contains($roles, 'http_response_code(403);'), 'role route preserves CSRF rejection audit and 403 response');
$assert(strpos($password, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid") < strpos($password, '$pdo = cms_auth_db();'), 'password route validates POST CSRF before opening its route database connection');
$assert(strpos($password, 'cms_require_login();') < strpos($password, "if ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !cms_csrf_valid"), 'password route authenticates before CSRF validation');
$assert(str_contains($password, "cms_security_audit_log('password_change_csrf_rejected'") && str_contains($password, 'http_response_code(403);'), 'password route preserves CSRF rejection audit and 403 response');
$assert(!str_contains($users, "if ($_SERVER['REQUEST_METHOD'] === 'POST') {\n    if (!cms_csrf_valid") && !str_contains($roles, "if ($_SERVER['REQUEST_METHOD'] === 'POST') {\n    if (!cms_csrf_valid") && !str_contains($password, "if ($_SERVER['REQUEST_METHOD'] === 'POST') {\n    if (!cms_csrf_valid"), 'admin CSRF validation is not deferred until after route database setup');


$assert(str_contains($auth, 'const CMS_SESSION_IDLE_TIMEOUT = 1800;'), 'authentication enforces the documented 30-minute idle timeout');
$assert(str_contains($auth, 'const CMS_SESSION_ABSOLUTE_TIMEOUT = 43200;'), 'authentication enforces the documented 12-hour absolute timeout');
$assert(str_contains($auth, 'const CMS_SESSION_REGENERATE_INTERVAL = 900;'), 'authentication rotates session identifiers every 15 minutes');
$assert(str_contains($auth, "'session.use_strict_mode' => '1'"), 'session strict mode is mandatory');
$assert(str_contains($auth, "'session.use_cookies' => '1'") && str_contains($auth, "'session.use_only_cookies' => '1'") && str_contains($auth, "'session.use_trans_sid' => '0'"), 'session identifiers are accepted only through cookies');
$assert(str_contains($auth, "'session.cookie_httponly' => '1'") && str_contains($auth, "'session.cookie_samesite' => 'Lax'"), 'session cookie ini policy requires HttpOnly and SameSite Lax');
$assert(str_contains($auth, "'lifetime' => 0") && str_contains($auth, "'path' => CMS_BASE_PATH !== '' ? CMS_BASE_PATH . '/' : '/'"), 'session cookie is browser-session scoped to the application path');
$assert(str_contains($auth, "'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'") && str_contains($auth, "'httponly' => true") && str_contains($auth, "'samesite' => 'Lax'"), 'session cookie transport and browser protections are configured together');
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


$assert(str_contains($auditWriter, "if (!in_array(\$event, $allowedEvents, true))") && str_contains($auditWriter, "return false;"), 'audit writer rejects event names outside its explicit allowlist');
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
$assert(str_contains($auditPage, 'array_slice(array_reverse($records), 0, 100)') && str_contains($auditPage, 'flock($handle, LOCK_UN)') && str_contains($auditPage, 'fclose($handle)'), 'audit reader limits display to the latest 100 records and releases resources');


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
$assert(!str_contains($users, 'name="role_ids[]"') && !str_contains($users, 'role_operation') && !str_contains($users, '$canManageRoles'), 'user list does not contain inline role controls');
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
$assert(str_contains($create, 'data-add-section="hero"') && str_contains($create, 'data-add-section="image_text"'), 'builder exposes reusable section insertion controls');
$assert(str_contains($edit, 'ویرایش پیشرفته ساختار محتوا (JSON)'), 'advanced JSON editing remains available as fallback');
$assert(str_contains($read('admin/assets/builder.js'), 'Object.assign({},value,{title:'), 'builder preserves legacy top-level content fields when normalizing');
$assert(str_contains($read('admin/assets/builder.js'), "typeof value.body==='string'") && str_contains($read('admin/assets/builder.js'), "normalized.push({type:'text'"), 'builder migrates legacy body text into an editable section');
$assert(str_contains($read('admin/assets/builder.js'), "source.addEventListener('change'") && str_contains($read('admin/assets/builder.js'), 'sourceInvalid'), 'advanced JSON edits are parsed and invalid JSON blocks submission');
$builderScript = $read('admin/assets/builder.js');
$builderCss = $read('admin/assets/builder.css');
$assert(str_contains($builderScript, "sections.length>50") && str_contains($builderScript, "sections.map(s=>"), 'builder validates section count and each submitted section instead of truncating');
$assert(str_contains($builderScript, "Object.keys(s).some(k=>!keys.has(k))"), 'builder rejects unsupported section keys instead of silently dropping them');
$assert(str_contains($builderScript, "if(!sourceInvalid)source.value=JSON.stringify(data,null,2)"), 'malformed initial JSON is preserved for correction and is not overwritten');
$assert(str_contains($builderScript, "if(sourceInvalid)return;source.value=JSON.stringify(data,null,2)"), 'builder controls cannot overwrite an invalid advanced JSON document');
$assert(str_contains($builderScript, "data=normalize(JSON.parse(source.value))"), 'every form submission revalidates the current JSON source');


$assert(str_contains($read('app/content_admin.php'), "['hero', 'text', 'image_text']"), 'server validates an explicit allowlist of section types');
$assert(str_contains($read('app/content_admin.php'), "['light', 'muted', 'dark']"), 'server validates section palette options');
$assert(str_contains($read('app/content_admin.php'), "['left', 'right']"), 'server validates image placement options');
$preview = $read('admin/content-preview.php');
$renderer = $read('app/content_renderer.php');
$assert(str_contains($preview, "cms_require_permission('content.manage')"), 'private preview requires content permission');
$assert(str_contains($preview, "require_once dirname(__DIR__) . '/app/content_admin.php';"), 'preview loads the shared content validator and repository dependencies');
$assert(str_contains($preview, "header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0')"), 'private preview explicitly disables caching');
$assert(str_contains($preview, "header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet')"), 'private preview is excluded from search indexing and snippets');
$assert(str_contains($preview, "header('Referrer-Policy: same-origin')") && str_contains($preview, "header('X-Content-Type-Options: nosniff')"), 'private preview limits referrer disclosure and MIME sniffing');
$assert(str_contains($preview, "header('Vary: Cookie')"), 'private preview response varies by authenticated session cookie');
$assert(str_contains($preview, "style-src 'self';") && !str_contains($preview, "style-src 'self' 'unsafe-inline'"), 'private preview CSP does not allow inline styles');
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
$assert(str_contains($preview, "($_POST['preview_fragment'] ?? null) === '1'"), 'preview route exposes a dedicated fragment response mode');
$assert(str_contains($preview, "\$_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest'"), 'fragment preview requires the explicit same-origin AJAX request marker');
$assert(strpos($preview, "HTTP_X_REQUESTED_WITH") < strpos($preview, "\$fragmentSource = \$_POST['source_json'] ?? null"), 'fragment requests are rejected before decoding or rendering submitted source');
$assert(str_contains($preview, "\$fragmentKeys = ['csrf', 'preview_fragment', 'content_type', 'source_json'];"), 'fragment endpoint accepts only the four fields emitted by its dedicated FormData request');
$assert(str_contains($preview, "array_diff(array_keys(\$_POST), \$fragmentKeys) !== []"), 'fragment endpoint rejects unexpected POST fields instead of silently ignoring them');
$assert(strpos($preview, 'array_diff(array_keys($_POST), $fragmentKeys)') < strpos($preview, 'HTTP_X_REQUESTED_WITH'), 'fragment field allowlist is checked before AJAX marker and source decoding');
$assert(strpos($preview, "cms_csrf_valid(\$_POST['csrf'] ?? null)") < strpos($preview, "($_POST['preview_fragment'] ?? null) === '1'"), 'server-rendered fragment mode is protected by CSRF validation');
$assert(str_contains($preview, "cms_content_admin_decode_source(\$fragmentSource)") && str_contains($preview, "cms_content_render_document(\$fragmentDocument)"), 'fragment mode validates JSON and renders only through the shared renderer');
$assert(str_contains($preview, "header('Content-Type: text/html; charset=utf-8')"), 'fragment mode declares an explicit UTF-8 HTML response');
$assert(str_contains($create, 'data-preview-url=') && str_contains($edit, 'data-preview-url='), 'create and edit workflows expose the same-origin preview endpoint to the builder');
$assert(str_contains($create, 'data-builder-preview-content') && str_contains($edit, 'data-builder-preview-content'), 'both content forms include a dedicated server-rendered preview surface');
$assert(str_contains($create, '/assets/content-renderer.css') && str_contains($edit, '/assets/content-renderer.css'), 'builder forms load the shared public renderer stylesheet');
$assert(str_contains($builderScript, 'scheduleServerPreview') && str_contains($builderScript, "fetch(root.dataset.previewUrl"), 'builder refreshes its server-rendered preview after content changes');
$assert(str_contains($builderScript, 'previewDetails=root.querySelector(\'.builder-server-preview\')') && str_contains($builderScript, '!previewDetails.open'), 'server preview requests are deferred while the preview disclosure is collapsed');
$assert(str_contains($builderScript, "previewDetails?.addEventListener('toggle'") && str_contains($builderScript, 'if(previewDetails?.open)scheduleServerPreview()'), 'server preview refreshes when expanded and avoids an initial hidden request');
$assert(str_contains($builderScript, "stopServerPreview('پیش‌نمایش بسته است؛ برای کاهش درخواست‌ها هنگام بازکردن دوباره به‌روزرسانی می‌شود.')"), 'collapsing the preview aborts pending work and invalidates its response');
$assert(str_contains($builderScript, 'credentials:\'same-origin\'') && str_contains($builderScript, "body.append('preview_fragment','1')"), 'builder fragment requests stay same-origin and explicitly select fragment mode');
$assert(str_contains($builderScript, 'const body=new FormData()') && !str_contains($builderScript, 'new URLSearchParams({preview_fragment'), 'builder uses multipart form data to avoid percent-encoding expansion for Persian text');
$assert(str_contains($builderScript, 'previewController?.abort()') && str_contains($builderScript, 'signal:controller.signal'), 'builder cancels stale preview requests while newer edits are pending');
$assert(str_contains($builderScript, 'previewSequence=0') && str_contains($builderScript, 'sequence!==previewSequence'), 'builder ignores responses from superseded preview requests even if cancellation races');
$assert(str_contains($builderScript, "stopServerPreview('فرم در حال ارسال است؛ پیش‌نمایش زنده متوقف شد.')"), 'builder cancels background preview work before saving or opening the separate form preview');
$assert(str_contains($builderScript, "previewContent.setAttribute('aria-busy','true')") && str_contains($builderScript, "previewContent.removeAttribute('aria-busy')"), 'builder exposes and clears an accessible preview loading state');
$assert(str_contains($builderScript, 'previewSequence++;window.clearTimeout(previewTimer)'), 'stopping preview invalidates all pending response sequence tokens');
$assert(str_contains($builderCss, '.builder-preview-content[aria-busy="true"]'), 'builder preview loading state has a visible non-blocking style');
$assert(str_contains($builderScript, 'const stopServerPreview=message=>') && str_contains($builderScript, 'window.clearTimeout(previewTimer)'), 'builder can stop pending preview timers when the source becomes invalid');
$assert(substr_count($builderScript, 'stopServerPreview(\'پیش‌نمایش متوقف شد؛ ابتدا خطای ساختار JSON را اصلاح کنید.\')') === 2, 'invalid advanced JSON cancels server preview on change and submit');
$assert(str_contains($builderScript, 'previewContent.innerHTML=html'), 'builder inserts only the authenticated server-rendered fragment into the preview surface');
$assert(str_contains($preview, "header('X-CMS-Preview-Fragment: 1')"), 'fragment endpoint marks its successful HTML response with a dedicated preview header');
$assert(str_contains($builderScript, "response.headers.get('X-CMS-Preview-Fragment')!=='1'"), 'builder refuses HTML responses without the dedicated fragment marker');
$assert(str_contains($builderScript, 'previewContent.replaceChildren()'), 'builder clears stale preview markup before requesting a fresh fragment');
$assert(str_contains($builderScript, 'utf8Bytes(html)>33554432'), 'builder refuses rendered fragments larger than the 32 MiB display ceiling');
$assert(str_contains($builderScript, 'preview response exceeds the 32 MiB display limit'), 'oversized preview responses follow the normal safe error path');
$assert(str_contains($builderScript, 'const maxPreviewBytes=33554432'), 'builder defines a strict 32 MiB response byte ceiling');
$assert(str_contains($builderScript, "response.headers.get('content-length')"), 'builder rejects oversized declared response lengths before reading the body');
$assert(str_contains($builderScript, 'response.body.getReader()'), 'builder reads preview HTML through a bounded response stream');
$assert(str_contains($builderScript, 'total+=value.byteLength'), 'builder measures actual streamed response bytes rather than decoded character length');
$assert(str_contains($builderScript, 'await reader.cancel()'), 'builder cancels oversized preview response streams immediately');
$assert(str_contains($builderScript, "new TextDecoder('utf-8',{fatal:true})"), 'builder rejects malformed UTF-8 in server-rendered preview fragments');
$assert(!str_contains($builderScript, 'response.text()'), 'builder does not buffer an unbounded preview body before enforcing the size ceiling');
$assert(str_contains($builderScript, 'response.redirected'), 'builder refuses redirected responses such as an expired-session login page');
$assert(str_contains($preview, "hash_equals((string) \$item['source_hash'], \$postedHash)"), 'edit preview refuses stale source versions');
$assert(str_contains($preview, "\$item['status'] !== 'draft'"), 'unsaved edit preview is restricted to drafts');
$assert(str_contains($create, 'formaction="<?= cms_escape(CMS_BASE_PATH . \'/admin/content-preview.php\') ?>"') && str_contains($edit, 'formaction="<?= cms_escape(CMS_BASE_PATH . \'/admin/content-preview.php\') ?>"'), 'create and edit forms submit a separate no-save preview action');
$assert(str_contains($edit, 'name="content_type"') && str_contains($edit, 'name="expected_hash"'), 'edit preview carries type and optimistic version identity');
$assert(str_contains($renderer, 'htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, \'UTF-8\')'), 'shared renderer escapes user content');
$assert(str_contains($renderer, 'function cms_content_render_image_url_is_valid(string $url): bool'), 'renderer centralizes image URL validation');
$assert(str_contains($renderer, 'rawurldecode($decoded)') && str_contains($renderer, "explode('/', \$decoded)") && str_contains($renderer, "\$segment === '.' || \$segment === '..'"), 'renderer rejects encoded local path traversal');
$assert(str_contains($renderer, "str_contains(\$decoded, '\\\\')"), 'renderer rejects encoded backslashes after URL decoding');
$assert(str_contains($contentAdmin, "cms_content_render_image_url_is_valid(\$imageUrl)"), 'admin source validation delegates to the shared renderer URL policy');
$assert(str_contains($builder, 'decodeURIComponent(decoded)') && str_contains($builder, 'pass<8'), 'builder checks repeated percent encoding before accepting local image paths');
$assert(str_contains($builder, 'new TextEncoder().encode(value).length'), 'builder measures UTF-8 bytes consistently with PHP byte limits');
$assert(str_contains($builder, 'utf8Bytes(s[key])>limit'), 'builder enforces server-equivalent byte limits for section text fields');
$assert(str_contains($builder, 'const fieldByteLimits={eyebrow:120,heading:360,body:20000,image_url:2048}'), 'builder defines exact per-field UTF-8 byte ceilings');
$assert(str_contains($builder, 'if(limit&&utf8Bytes(v)>limit)'), 'builder blocks over-limit inline edits before syncing source JSON');
$assert(str_contains($builder, 'if(node)node.textContent=data.sections[i][k]||\'\''), 'builder restores prior inline text when a byte ceiling is exceeded');
$assert(str_contains($builder, 'input.maxLength=2048'), 'builder image URL field has a browser-side character ceiling');
$assert(substr_count($builder, 'utf8Bytes(source.value)>maxSourceBytes') === 3, 'builder enforces the five-megabyte JSON byte ceiling on load, change and submit');
$assert(str_contains($builder, 'maxSourceBytes=5242880'), 'builder uses the same five-megabyte source limit as the server');
$assert(str_contains($builder, "part==='.'||part==='..'"), 'builder rejects dot segments in decoded local image paths');
$assert(str_contains($builder, 'value.split(/[?#]/,1)[0]') && str_contains($renderer, 'parse_url($url, PHP_URL_PATH)'), 'builder and renderer isolate the raw path before decoding reserved delimiters');
$assert(str_contains($builder, "catch(_){return '';}"), 'builder rejects malformed encoded local image paths');
$assert(str_contains($builder, '%(?![0-9a-fA-F]{2})'), 'builder rejects incomplete percent escapes before URL decoding');
$assert(str_contains($renderer, "preg_match('/%(?![0-9a-fA-F]{2})/', \$path)"), 'renderer rejects malformed percent escapes in local paths');
$assert(str_contains($renderer, "preg_match('//u', \$decoded) !== 1"), 'renderer rejects invalid UTF-8 after local path decoding');
echo "Content admin route contract tests passed (332 assertions).\n";
