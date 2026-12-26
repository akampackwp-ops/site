<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/site_sync.php';

$checks = 0;
$assert = static function (bool $condition, string $label) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException('Site sync test failed: ' . $label);
};
$throws = static function (callable $callback): bool {
    try { $callback(); return false; } catch (Throwable) { return true; }
};

$assert(cms_site_sync_peer_url_validate('https://example.com/cms') === 'https://example.com/cms', 'HTTPS peer URL with a base path is accepted');
$assert(cms_site_sync_peer_url_validate('http://localhost:8080/akampack') === 'http://localhost:8080/akampack', 'HTTP is allowed for localhost development');
$assert($throws(static fn () => cms_site_sync_peer_url_validate('http://example.com')), 'plain HTTP to a remote host is rejected');
$assert($throws(static fn () => cms_site_sync_peer_url_validate('https://user:pass@example.com')), 'credentials embedded in peer URL are rejected');
$assert($throws(static fn () => cms_site_sync_peer_url_validate('https://example.com/?token=x')), 'query strings in peer URL are rejected');
$assert($throws(static fn () => cms_site_sync_peer_url_validate('https://example.com/api/site-sync.php')), 'API endpoint path cannot be configured as peer root');
$assert(cms_site_sync_path_within('/srv/private/site-sync/history', '/srv/private'), 'private workspace containment accepts a child path');
$assert(!cms_site_sync_path_within('/srv/private-other/file', '/srv/private'), 'private workspace containment rejects prefix lookalikes');

$local = [
    'categories' => ['film' => ['slug'=>'film','name'=>'Film']],
    'content' => ['01ARZ3NDEKTSV4RRFFQ69G5FAV' => [
        'title'=>'Local title','source_document'=>['revision'=>2,'updated_at'=>'2026-01-01T00:00:00+00:00','content'=>['sections'=>[['text'=>'same']]]]
    ]],
    'menus' => [], 'media' => ['01ARZ3NDEKTSV4RRFFQ69G5FAW'=>['public_id'=>'01ARZ3NDEKTSV4RRFFQ69G5FAW','stored_name'=>'local.webp','archive_path'=>'media/a.bin','sha256'=>str_repeat('a',64)]],
    'site' => ['settings'=>['site_name'=>'A']]
];
$remote = $local;
$remote['content']['01ARZ3NDEKTSV4RRFFQ69G5FAV']['source_document']['revision'] = 7;
$remote['content']['01ARZ3NDEKTSV4RRFFQ69G5FAV']['source_document']['updated_at'] = '2026-02-01T00:00:00+00:00';
$remote['media']['01ARZ3NDEKTSV4RRFFQ69G5FAW']['stored_name'] = 'host-unique.webp';
$remote['media']['01ARZ3NDEKTSV4RRFFQ69G5FAW']['archive_path'] = 'media/other.bin';
$assert(cms_site_sync_diff($local, $remote) === [], 'storage names and content revision metadata do not create false differences');
$remote['site']['settings']['site_name'] = 'B';
$remote['categories']['shrink'] = ['slug'=>'shrink','name'=>'Shrink'];
$changes = cms_site_sync_diff($local, $remote);
$assert(count($changes) === 3, 'diff lists both sides of a conflict and one remote-only category');
$assert(count(array_filter($changes, static fn($item) => $item['state'] === 'different')) === 2, 'different records are marked as explicit conflicts');
$assert(count(array_filter($changes, static fn($item) => $item['state'] === 'only-remote')) === 1, 'remote-only records are identified without proposing deletion');
$assert(count(array_filter($changes, static fn($item) => $item['type'] === 'site')) === 2, 'site settings are compared as one stable object');

$private = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kaveh-site-sync-' . bin2hex(random_bytes(8));
if (!mkdir($private, 0700, true)) throw new RuntimeException('Could not create site sync test workspace.');
try {
    $workspace = cms_site_sync_workspace($private);
    $assert(is_dir($workspace['staging']) && is_dir($workspace['history']), 'private workspace and staging directories are created');
    $secret = bin2hex(random_bytes(32));
    cms_site_sync_config_save('https://example.com/kaveh', 'Online site', $secret, $private);
    $config = cms_site_sync_config_read($private);
    $assert($config['configured'] === true && $config['peer_name'] === 'Online site', 'peer connection settings round-trip');
    $assert(hash_equals($secret, $config['shared_secret']), 'shared secret is stored without changing its value');
    $validTimestamp = (string) time();
    $validNonce = str_repeat('a',32);
    $validSignature = cms_site_sync_signature($secret,$validTimestamp,$validNonce,'payload');
    $assert(cms_site_sync_request_authenticate($secret,$validTimestamp,$validNonce,$validSignature,'payload',$private), 'valid signed request is accepted once');
    $assert(!cms_site_sync_request_authenticate($secret,$validTimestamp,$validNonce,$validSignature,'payload',$private), 'replayed nonce is rejected');
    $assert(!cms_site_sync_request_authenticate($secret, (string)time(), str_repeat('b',32),
        cms_site_sync_signature($secret,(string)time(),str_repeat('b',32),'tampered'), 'payload', $private), 'body tampering invalidates the HMAC');
    $assert(!cms_site_sync_request_authenticate($secret, (string)(time()-900), str_repeat('c',32),
        cms_site_sync_signature($secret,(string)(time()-900),str_repeat('c',32),'payload'), 'payload', $private), 'stale signed requests are rejected');

    if (class_exists(ZipArchive::class)) {
        $mediaBytes = 'test-media-bytes';
        $mediaId = '01ARZ3NDEKTSV4RRFFQ69G5FAX';
        $data = ['schema'=>CMS_SITE_SYNC_SCHEMA,'site_id'=>'test-site','created_at'=>gmdate(DATE_ATOM),
            'categories'=>['test-category'=>['slug'=>'test-category','name'=>'Test category','description'=>null]],'content'=>[],'menus'=>[],
            'media'=>[$mediaId=>['public_id'=>$mediaId,'stored_name'=>'test.webp','original_name'=>'test.webp',
                'mime_type'=>'image/webp','file_size'=>strlen($mediaBytes),'width'=>1,'height'=>1,'alt_text'=>'',
                'sha256'=>hash('sha256',$mediaBytes),'archive_path'=>'media/'.$mediaId.'.bin']],
            'site'=>['settings'=>['site_name'=>'Test','favicon_media_public_id'=>$mediaId,'default_article_category_slug'=>'test-category']]];
        $json = json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $manifest = ['format'=>'kaveh-site-sync','schema'=>CMS_SITE_SYNC_SCHEMA,'source_site_id'=>'test-site',
            'created_at'=>gmdate(DATE_ATOM),'selection'=>[],'overwrite'=>false,'data_sha256'=>hash('sha256',$json)];
        $zipPath = $workspace['staging'].DIRECTORY_SEPARATOR.'fixture.zip';
        $zip = new ZipArchive();
        if ($zip->open($zipPath,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Could not create ZIP fixture.');
        $zip->addFromString('manifest.json',json_encode($manifest,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        $zip->addFromString('data.json',$json);
        $zip->addFromString('media/'.$mediaId.'.bin',$mediaBytes);
        $zip->close();
        $inspected = cms_site_sync_package_data($zipPath);
        $assert($inspected['manifest']['format']==='kaveh-site-sync', 'valid sync ZIP manifest is accepted');
        $assert(isset($inspected['data']['media'][$mediaId]), 'media metadata and binary hash are validated');
        $filteredPath = cms_site_sync_package_filter($zipPath, ['site:settings'], false, $private);
        try {
            $filtered = cms_site_sync_package_data($filteredPath);
            $assert(isset($filtered['data']['site']['settings']['site_name']), 'selected site settings are retained in a filtered package');
            $assert(isset($filtered['data']['media'][$mediaId]), 'favicon media is included as a selected settings dependency');
            $assert(isset($filtered['data']['categories']['test-category']), 'default article category is included as a selected settings dependency');
        } finally { if (is_file($filteredPath)) @unlink($filteredPath); }
        $badPath = $workspace['staging'].DIRECTORY_SEPARATOR.'bad.zip';
        $badZip = new ZipArchive(); $badZip->open($badPath,ZipArchive::CREATE|ZipArchive::OVERWRITE);
        $manifest['data_sha256']=str_repeat('0',64);
        $badZip->addFromString('manifest.json',json_encode($manifest));
        $badZip->addFromString('data.json',$json);
        $badZip->addFromString('media/'.$mediaId.'.bin',$mediaBytes);
        $badZip->close();
        $assert($throws(static fn () => cms_site_sync_package_inspect($badPath)), 'tampered package data hash is rejected');
        $manifest['data_sha256']=hash('sha256',$json);
        $unsafePath = $workspace['staging'].DIRECTORY_SEPARATOR.'unsafe-entry.zip';
        $unsafeZip = new ZipArchive(); $unsafeZip->open($unsafePath,ZipArchive::CREATE|ZipArchive::OVERWRITE);
        $unsafeZip->addFromString('manifest.json',json_encode($manifest));
        $unsafeZip->addFromString('data.json',$json);
        $unsafeZip->addFromString('../outside.txt','not allowed');
        $unsafeZip->close();
        $assert($throws(static fn () => cms_site_sync_package_inspect($unsafePath)), 'archive traversal and unexpected entries are rejected');
    }
} finally {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($private, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) { if ($entry->isDir() && !$entry->isLink()) @rmdir($entry->getPathname()); else @unlink($entry->getPathname()); }
    @rmdir($private);
}
echo 'Site sync tests passed: ' . $checks . ' assertions.' . PHP_EOL;
