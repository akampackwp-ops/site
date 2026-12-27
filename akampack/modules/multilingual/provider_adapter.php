<?php
declare(strict_types=1);

/**
 * Optional OpenAI-compatible translation provider adapter.
 * Credentials and endpoint are read only from process environment; they are
 * never persisted in the CMS database or private content JSON.
 */

function cms_multilingual_provider_configuration(): ?array
{
    static $checked = false;
    static $cached = null;
    if ($checked) return $cached;
    // Prefer a complete portable CMS configuration; fall back as a complete
    // legacy set so endpoint, key and model can never be mixed across installs.
    $endpoint = getenv('CMS_TRANSLATION_ENDPOINT');
    $apiKey = getenv('CMS_TRANSLATION_API_KEY');
    $model = getenv('CMS_TRANSLATION_MODEL');
    $portableConfigured = is_string($endpoint) && trim($endpoint) !== ''
        && is_string($apiKey) && trim($apiKey) !== ''
        && is_string($model) && trim($model) !== '';
    if (!$portableConfigured) {
        $endpoint = getenv('KAVEH_TRANSLATION_ENDPOINT');
        $apiKey = getenv('KAVEH_TRANSLATION_API_KEY');
        $model = getenv('KAVEH_TRANSLATION_MODEL');
    }
    if (!is_string($endpoint) || trim($endpoint) === ''
        || !is_string($apiKey) || trim($apiKey) === ''
        || !is_string($model) || trim($model) === ''
        || preg_match('/[\\r\\n\\x00-\\x1F\\x7F]/', $apiKey) === 1
        || preg_match('/[\\r\\n\\x00-\\x1F\\x7F]/', $model) === 1) {
        $checked = true;
        return $cached = null;
    }
    $parts = parse_url(trim($endpoint));
    if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
        || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['fragment']) || strlen($endpoint) > 2048
        || strlen($apiKey) > 8192 || strlen($model) > 200) {
        throw new RuntimeException('تنظیمات اتصال سرویس ترجمه معتبر نیست.');
    }
    $host = strtolower((string) $parts['host']);
    if ($host === 'localhost' || str_ends_with($host, '.local')
        || filter_var($host, FILTER_VALIDATE_IP) !== false
        || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
        throw new RuntimeException('میزبان سرویس ترجمه باید یک نام دامنه عمومی معتبر باشد.');
    }
    $resolved = [];
    foreach ((array) @dns_get_record($host, DNS_A | DNS_AAAA) as $record) {
        if (isset($record['ip'])) $resolved[] = $record['ip'];
        if (isset($record['ipv6'])) $resolved[] = $record['ipv6'];
    }
    if ($resolved === []) throw new RuntimeException('نشانی سرویس ترجمه قابل resolve نیست.');
    foreach ($resolved as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw new RuntimeException('میزبان سرویس ترجمه به نشانی شبکه خصوصی یا رزروشده اشاره می‌کند.');
        }
    }
    $port = isset($parts['port']) ? (int) $parts['port'] : 443;
    if ($port < 1 || $port > 65535) throw new RuntimeException('درگاه سرویس ترجمه معتبر نیست.');
    $pinnedIp = $resolved[0];
    $curlIp = str_contains($pinnedIp, ':') ? '[' . $pinnedIp . ']' : $pinnedIp;
    $cached = [
        'endpoint' => trim($endpoint),
        'api_key' => trim($apiKey),
        'model' => trim($model),
        'resolve_entry' => $host . ':' . $port . ':' . $curlIp,
    ];
    $checked = true;
    return $cached;
}

function cms_multilingual_provider_brand_reference(): array
{
    if (!function_exists('cms_order_chatgpt_brand_reference')) {
        throw new RuntimeException('مرجع برند نصب فعال در هسته بارگذاری نشده است.');
    }
    $reference = cms_order_chatgpt_brand_reference();
    if (!is_array($reference) || trim((string) ($reference['entrypoint'] ?? '')) === ''
        || !is_array($reference['documents'] ?? null)
        || !defined('CMS_BRAND_REFERENCE_PATH') || !is_string(CMS_BRAND_REFERENCE_PATH)) {
        throw new RuntimeException('مرجع برند نصب فعال معتبر نیست.');
    }
    $root = realpath(CMS_BRAND_REFERENCE_PATH);
    if ($root === false || !is_dir($root) || is_link(CMS_BRAND_REFERENCE_PATH)) {
        throw new RuntimeException('مسیر مرجع برند برای سرویس ترجمه معتبر نیست.');
    }

    // Only send the public, translation-relevant documents explicitly listed by the core.
    $allowed = [
        'README.md',
        'website-development/MULTILINGUAL.md',
        'company-info/knowledge/company-core/company-name-translation-variants.md',
        'company-info/knowledge/company-core/company-identity-and-name-forms.md',
        'company-info/knowledge/company-core/company-product-portfolio-overview.md',
    ];
    $folder = trim((string) ($reference['folder'] ?? ''), '/');
    if ($folder === '') {
        throw new RuntimeException('مسیر مرجع برند برای سرویس ترجمه خالی است.');
    }
    $documents = [];
    $totalBytes = 0;
    foreach ($reference['documents'] as $document) {
        if (!is_string($document) || !str_starts_with($document, $folder . '/')) continue;
        $relative = substr($document, strlen($folder) + 1);
        if (!in_array($relative, $allowed, true)) continue;
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (!is_file($path) || is_link($path)) continue;
        $realPath = realpath($path);
        if ($realPath === false || !str_starts_with($realPath, $root . DIRECTORY_SEPARATOR)) continue;
        $size = filesize($realPath);
        if (!is_int($size) || $size < 1 || $size > 12000 || $totalBytes + $size > 30000) continue;
        $contents = file_get_contents($realPath);
        if (!is_string($contents) || preg_match('//u', $contents) !== 1) continue;
        $documents[$relative] = $contents;
        $totalBytes += strlen($contents);
    }
    if (!isset($documents['README.md'])) {
        throw new RuntimeException('فایل ورودی مرجع برند برای ترجمه در دسترس نیست.');
    }
    $reference['document_contents'] = $documents;
    $reference['content_available'] = count($documents) > 1;
    return $reference;
}
/** Translate registered shared navigation/footer strings through the same provider. */
function cms_multilingual_provider_translate_shared(array $package): array
{
    $config = cms_multilingual_provider_configuration();
    if ($config === null) throw new RuntimeException('سرویس ترجمه خودکار پیکربندی نشده است.');
    $brandReference = cms_multilingual_provider_brand_reference();
    if (!function_exists('curl_init')) throw new RuntimeException('افزونه cURL برای اتصال امن سرویس ترجمه فعال نیست.');
    $locale = $package['target_locale'] ?? null;
    if (!is_string($locale) || $locale === '' || !is_array($package['segments'] ?? null)) {
        throw new InvalidArgumentException('بسته اجزای مشترک برای ترجمه معتبر نیست.');
    }
    $instruction = [
        'task' => 'Translate shared website navigation, footer and interface strings.',
        'target_locale' => $locale,
        'brand_reference' => $brandReference,
        'rules' => [
            'Return only the exact original shared package JSON schema.',
            'Translate only each segments[].translation value.',
            'Preserve every id, key, source, source_hash and order exactly; translate only the translation value.',
            'Never translate URL, href, src, identifiers, product codes or placeholders.',
            'Preserve numeric values and their order. English must use ASCII digits (30, 250, 1400), never Persian or Arabic-Indic digits; Arabic must preserve the exact source digit glyphs and never convert them between Persian, Arabic-Indic or Latin forms; do not convert Solar Hijri dates to Gregorian. If an ordinal is written in source words, translate it in words without adding digits.',
            'Translate measurement units naturally but preserve their physical dimension and scale; never convert microns to millimeters, kilograms to grams, gauge to mil or otherwise change the unit. Percent signs may use the target locale glyph, but cannot be omitted or added.',
            'Translate country names and all visible accessibility text, including image alt, title, aria-label and placeholder. In English, Türkiye is Turkey and «پرچم ترکیه» is Flag of Turkey.',
            'Use the actual text in brand_reference.document_contents for approved company, brand and product names. Do not leave Persian source copy in non-Persian output; for Arabic, use standard Arabic spellings and do not retain Persian-specific letters. Never invent an unconfirmed legal name.',
            'Keep shared navigation and footer labels short and visually compact.',
            'Do not add, remove or rename segments.',
        ],
        'package' => $package,
    ];
    $payload = json_encode([
        'model' => $config['model'],
        'temperature' => 0.1,
        'response_format' => ['type' => 'json_object'],
        'messages' => [
            ['role' => 'system', 'content' => 'You are a precise professional website translator. Output valid JSON only.'],
            ['role' => 'user', 'content' => json_encode($instruction, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $response = '';
    $handle = curl_init($config['endpoint']);
    if ($handle === false) throw new RuntimeException('ساخت اتصال سرویس ترجمه ناموفق بود.');
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $config['api_key'],
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_RESOLVE => [$config['resolve_entry']],
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$response): int {
            if (strlen($response) + strlen($chunk) > 2_097_152) return 0;
            $response .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $error = curl_error($handle);
    curl_close($handle);
    if ($ok !== true || $status < 200 || $status >= 300) {
        throw new RuntimeException('سرویس ترجمه مشترک پاسخ معتبر نداد (HTTP ' . $status . '). ' . substr($error, 0, 300));
    }
    $envelope = json_decode($response, true, 64, JSON_THROW_ON_ERROR);
    $content = $envelope['choices'][0]['message']['content'] ?? null;
    if (!is_string($content) || trim($content) === '') throw new RuntimeException('پاسخ سرویس ترجمه مشترک خالی است.');
    $translated = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($translated) || array_is_list($translated)) {
        throw new RuntimeException('ساختار پاسخ ترجمه مشترک معتبر نیست.');
    }
    return $translated;
}

/** Send one fixed-locale package and accept only a JSON package response. */
function cms_multilingual_provider_translate(array $package): array
{
    $config = cms_multilingual_provider_configuration();
    if ($config === null) {
        throw new RuntimeException('سرویس ترجمه خودکار پیکربندی نشده است.');
    }
    $brandReference = cms_multilingual_provider_brand_reference();
    if (!function_exists('curl_init')) {
        throw new RuntimeException('افزونه cURL برای اتصال امن سرویس ترجمه فعال نیست.');
    }
    $locale = $package['target']['locale'] ?? null;
    if (!is_string($locale) || $locale === '' || !is_array($package['segments'] ?? null)) {
        throw new InvalidArgumentException('بسته ورودی سرویس ترجمه معتبر نیست.');
    }

    $instruction = [
        'task' => 'Translate this CMS content package.',
        'target_locale' => $locale,
        'brand_reference' => $brandReference,
        'rules' => [
            'Return only a JSON object with the exact original package schema.',
            'Translate target.title, target.excerpt, target.category, target.seo_title, target.seo_description and every segments[].translation.',
            'Generate a lowercase ASCII hyphenated target.slug and category_slug when category is nonempty.',
            'Preserve every source field, segment id, path, source, hash, URL, placeholder, HTML tag, entity and ordering exactly. Only target fields and designated translations may change.',
            'Preserve numeric values, order and measurement dimensions. English must use ASCII digits (30, 250, 1400), never Persian or Arabic-Indic digits. Arabic must preserve the exact source digit glyphs and never convert them between Persian, Arabic-Indic or Latin forms. Do not spell out numbers written as digits in the source; translate source word ordinals as words and do not introduce new digits. Never convert Solar Hijri dates to Gregorian.',
            'Translate measurement units naturally while preserving physical dimension and scale; never convert microns to millimeters, kilograms to grams, gauge to mil, or otherwise change the measurement unit.',
            'Preserve every technical abbreviation, product code and Latin token found in the source or brand_reference.document_contents exactly. In RTL text, separate Latin tokens from native-script letters with spaces; never attach a conjunction or preposition directly to a code.',
            'Translate all visible text and accessibility attributes, including image alt, title, aria-label and placeholder. Translate country names to conventional target-language names (Türkiye becomes Turkey in English). Do not leave Persian source copy in any non-Persian language; in Arabic use standard Arabic spellings and do not retain Persian-specific letters.',
            'Use the actual text in brand_reference.document_contents for approved company, brand and product names. If the reference content is unavailable or does not confirm an official legal name, do not invent one; use only the approved public brand or mark the affected segment for review.',
            'Use segment context hints such as role=button and role=heading. For page-builder pages, keep button labels concise and close to source visual width (aim for no more than about 20% expansion when meaning allows), keep headings short and preserve explicit line breaks. Articles may use freer, fuller phrasing.',
            'Never translate URL, href, src, path, slug identifiers or structural values.',
            'Do not add or remove segments or fields.',
        ],
        'package' => $package,
    ];
    $payload = json_encode([
        'model' => $config['model'],
        'temperature' => 0.1,
        'response_format' => ['type' => 'json_object'],
        'messages' => [
            ['role' => 'system', 'content' => 'You are a precise professional website translator. Output valid JSON only.'],
            ['role' => 'user', 'content' => json_encode($instruction, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    $response = '';
    $handle = curl_init($config['endpoint']);
    if ($handle === false) throw new RuntimeException('ساخت اتصال سرویس ترجمه ناموفق بود.');
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $config['api_key'],
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_RESOLVE => [$config['resolve_entry']],
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$response): int {
            if (strlen($response) + strlen($chunk) > 4_194_304) return 0;
            $response .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $error = curl_error($handle);
    curl_close($handle);
    if ($ok !== true || $status < 200 || $status >= 300) {
        throw new RuntimeException('سرویس ترجمه پاسخ معتبر نداد (HTTP ' . $status . '). ' . substr($error, 0, 300));
    }

    $envelope = json_decode($response, true, 64, JSON_THROW_ON_ERROR);
    $content = $envelope['choices'][0]['message']['content'] ?? null;
    if (!is_string($content) || trim($content) === '') {
        throw new RuntimeException('پاسخ سرویس ترجمه فاقد محتوای JSON است.');
    }
    $translated = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($translated) || array_is_list($translated)) {
        throw new RuntimeException('ساختار ترجمه دریافتی معتبر نیست.');
    }
    return $translated;
}
