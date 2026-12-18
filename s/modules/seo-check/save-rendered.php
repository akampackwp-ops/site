<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/bootstrap.php';
require_once APP_ROOT.'/app/auth.php';
require_once APP_ROOT.'/app/security.php';
require_once APP_ROOT.'/app/seo_report_html.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function seo_render_reply(int $status,array $data): never { http_response_code($status); echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
if (!$pdo instanceof PDO) seo_render_reply(503,['error'=>'ارتباط با پایگاه داده برقرار نیست.']);
auth_ensure_schema($pdo);
$user=auth_current_user($pdo);
if (!$user) seo_render_reply(403,['error'=>'دسترسی مجاز نیست.']);
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') seo_render_reply(405,['error'=>'روش درخواست معتبر نیست.']);
$rawInput=file_get_contents('php://input',false,null,0,2097153);
if(!is_string($rawInput)||strlen($rawInput)>2097152)seo_render_reply(413,['error'=>'حجم درخواست بیش از حد مجاز است.']);
$input=json_decode($rawInput,true);
if (!is_array($input) || !csrf_is_valid(is_string($input['csrf_token']??null)?$input['csrf_token']:null)) seo_render_reply(419,['error'=>'درخواست معتبر نیست.']);
$isAdmin=($user['role']??'')==='admin';$uid=$isAdmin?filter_var($input['user_id']??null,FILTER_VALIDATE_INT):(int)$user['id'];
if(!$uid||$uid<1)seo_render_reply(422,['error'=>'شناسه کاربر معتبر نیست.']);
if($isAdmin){$target=$pdo->prepare("SELECT id FROM users WHERE id=:id AND role='user' LIMIT 1");$target->execute(['id'=>$uid]);if(!$target->fetchColumn())seo_render_reply(404,['error'=>'کاربر موردنظر پیدا نشد.']);}elseif((int)$uid!==(int)$user['id'])seo_render_reply(403,['error'=>'دسترسی مجاز نیست.']);
$html=$input['report_html']??null;
if (!is_string($html) || strlen($html)>2000000 || strpos($html,'id="gsc-report-data"')===false) seo_render_reply(422,['error'=>'نسخه نمایشی گزارش معتبر نیست.']);
$safeHtml=seo_report_sanitize_html($html);
if(!is_string($safeHtml))seo_render_reply(422,['error'=>'ساختار گزارش معتبر نیست یا پاک‌سازی امن آن انجام نشد.']);
$html=$safeHtml;
try {
 $pdo->exec("ALTER TABLE user_seo_analysis_history ADD COLUMN IF NOT EXISTS report_html LONGTEXT NULL");
 $stmt=$pdo->prepare('UPDATE user_seo_analysis_history SET report_html=:html WHERE user_id=:uid ORDER BY id DESC LIMIT 1');
 $stmt->execute(['html'=>$html,'uid'=>(int)$uid]);
 if (!$stmt->rowCount()) seo_render_reply(404,['error'=>'گزارش ذخیره‌شده پیدا نشد.']);
 seo_render_reply(200,['saved'=>true]);
} catch(Throwable $e) { error_log('[SEO rendered report save] '.$e->getMessage()); seo_render_reply(500,['error'=>'ذخیره نسخه نمایشی گزارش ناموفق بود.']); }
