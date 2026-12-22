<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/publisher.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException('Content Studio publisher security test failed: ' . $message);
};
$throws = static function (callable $callback, string $message) use ($assert): void {
    try { $callback(); } catch (Throwable) { $assert(true, $message); return; }
    $assert(false, $message);
};

foreach (['8.8.8.8', '1.1.1.1', '2606:4700:4700::1111'] as $ip) $assert(content_studio_social_safe_ip($ip), 'accepts global IP ' . $ip);
foreach (['0.0.0.0','10.0.0.1','100.64.0.1','127.0.0.1','169.254.1.1','172.16.0.1','192.168.1.1','198.18.0.1','192.0.2.1','203.0.113.1','224.0.0.1','255.255.255.255','::1','fc00::1','fe80::1','2001:db8::1','::ffff:8.8.8.8','not-an-ip'] as $ip) $assert(!content_studio_social_safe_ip($ip), 'rejects private/reserved IP ' . $ip);

$assert(content_studio_social_ip_in_cidr('192.168.1.20','192.168.1.0',24), 'IPv4 CIDR contains matching address');
$assert(!content_studio_social_ip_in_cidr('192.168.2.20','192.168.1.0',24), 'IPv4 CIDR rejects outside address');
$assert(content_studio_social_ip_in_cidr('2001:db8::1','2001:db8::',32), 'IPv6 CIDR supports IPv6');
$assert(!content_studio_social_ip_in_cidr('2001:db9::1','2001:db8::',32), 'IPv6 CIDR rejects other prefix');
$assert(!content_studio_social_ip_in_cidr('8.8.8.8','2001:db8::',32), 'CIDR rejects mixed families');
$assert(!content_studio_social_ip_in_cidr('8.8.8.8','8.8.8.0',33), 'CIDR rejects invalid prefix');

$resolve = content_studio_social_build_resolve_entries('api.example.com', [['type'=>'A','ip'=>'8.8.8.8'],['type'=>'A','ip'=>'1.1.1.1'],['type'=>'A','ip'=>'8.8.8.8']]);
$assert($resolve === ['api.example.com:443:8.8.8.8','api.example.com:443:1.1.1.1'], 'DNS pinning entries are deduplicated in order');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',[['type'=>'A','ip'=>'127.0.0.1']]), 'DNS loopback answer rejected');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',[['type'=>'TXT','value'=>'x']]), 'unsupported DNS record rejected');
$throws(static fn()=>content_studio_social_build_resolve_entries('localhost',[['type'=>'A','ip'=>'8.8.8.8']]), 'invalid DNS host rejected');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',[]), 'empty DNS answers rejected');
$throws(static fn()=>content_studio_social_build_resolve_entries('api.example.com',array_fill(0,65,['type'=>'A','ip'=>'8.8.8.8'])), 'oversized DNS answer set rejected');

$assert(content_studio_social_resolve_url('https://8.8.8.8/api') === [], 'literal public IP does not require DNS pinning');
foreach (['http://api.example.com/path','https://localhost/path','https://127.0.0.1/path','https://10.0.0.1/path','https://api.example.com:444/path','https://user:pass@api.example.com/path','https://api.example.com/path#fragment','https://2130706433/path',"https://api.example.com/line\nbreak"] as $url) {
    $throws(static fn()=>content_studio_social_resolve_url($url), 'unsafe URL rejected: ' . str_replace("\n",'[newline]',$url));
}

$assert(content_studio_social_caption(['instagram'=>'  متن اصلی  '],'instagram') === 'متن اصلی', 'string caption is trimmed');
$assert(content_studio_social_caption(['telegram'=>['caption'=>'متن','cta'=>'اقدام','hashtags'=>['#الف','#الف',' #ب ']]],'telegram') === "متن\n\nاقدام\n\n#الف #ب", 'caption composition deduplicates hashtags and appends CTA');
$assert(content_studio_social_caption(['default'=>'متن پیش‌فرض'],'unknown') === 'متن پیش‌فرض', 'caption uses default fallback');
$throws(static fn()=>content_studio_social_caption(['instagram'=>''],'instagram'), 'empty caption rejected');
$throws(static fn()=>content_studio_social_caption(['instagram'=>str_repeat('ا',2201)],'instagram'), 'Instagram length limit enforced');
$throws(static fn()=>content_studio_social_caption(['telegram'=>str_repeat('ا',1025)],'telegram'), 'other platform length limit enforced');
$throws(static fn()=>content_studio_social_caption(['telegram'=>['caption'=>"\xFF"]],'telegram'), 'invalid UTF-8 caption rejected');

$assert(content_studio_social_api_ok(['ok'=>true],'telegram'), 'standard provider success accepted');
content_studio_social_validate_idempotency_key('order-123:instagram');
$assert(true, 'valid idempotency key accepted');
$throws(static fn()=>content_studio_social_validate_idempotency_key(str_repeat('a',192)), 'oversized idempotency key rejected');
$throws(static fn()=>content_studio_social_validate_idempotency_key('bad key'), 'idempotency key with whitespace rejected');
$throws(static fn()=>content_studio_social_validate_idempotency_key("bad\\nkey"), 'idempotency key with newline rejected');
$assert(!content_studio_social_api_ok(['ok'=>1],'telegram'), 'non-boolean success rejected');
$assert(content_studio_social_api_ok(['status'=>'ok'],'rubika'), 'Rubika success status is case-insensitive');
$assert(!content_studio_social_api_ok(['ok'=>true],'rubika'), 'Rubika requires its own success contract');
$assert(content_studio_social_decode(['raw'=>'{"ok":true}','status'=>200,'error'=>'']) === ['ok'=>true], 'valid 2xx JSON decodes');
$assert(content_studio_social_decode(['raw'=>'{"error":"denied"}','status'=>200,'error'=>'']) === ['error'=>'denied'], 'valid JSON error envelope is returned for provider-level validation');
$throws(static fn()=>content_studio_social_decode(['raw'=>'{"error":"denied"}','status'=>403,'error'=>'']), 'provider 4xx response rejected');
$throws(static fn()=>content_studio_social_decode(['raw'=>'','status'=>503,'error'=>'']), 'server error rejected as uncertain');
$throws(static fn()=>content_studio_social_decode(['raw'=>'','status'=>0,'error'=>'timeout']), 'transport failure rejected as uncertain');
$throws(static fn()=>content_studio_social_decode(['raw'=>'not-json','status'=>200,'error'=>'']), 'malformed 2xx response rejected as uncertain');

fwrite(STDOUT, 'Content Studio publisher security tests passed (' . $checks . " assertions).\n");
