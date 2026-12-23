<?php
declare(strict_types=1);

require_once __DIR__ . '/github.php';

/** OpenAI credentials and usage records stay in the private integrations directory. */
function cms_openai_config_path(): string
{
    return cms_github_storage_directory() . DIRECTORY_SEPARATOR . 'openai.json';
}

function cms_openai_config_read(): array
{
    $path = cms_openai_config_path();
    if (is_link($path)) throw new RuntimeException('فایل تنظیمات OpenAI معتبر نیست.');
    if (!is_file($path)) return ['schema' => 1, 'api_key' => [], 'model' => 'gpt-6-luna', 'enabled' => false, 'tested_at' => null];
    $raw = @file_get_contents($path);
    $data = is_string($raw) ? json_decode($raw, true, 16) : null;
    if (!is_array($data) || array_is_list($data) || (int)($data['schema'] ?? 0) !== 1) {
        throw new RuntimeException('ساختار تنظیمات OpenAI معتبر نیست.');
    }
    return $data + ['api_key' => [], 'model' => 'gpt-6-luna', 'enabled' => false, 'tested_at' => null];
}

function cms_openai_config_write(array $config): void
{
    $path = cms_openai_config_path();
    if (is_link($path) || is_link(dirname($path))) throw new RuntimeException('مسیر ذخیره کلید OpenAI امن نیست.');
    $json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(8));
    $handle = @fopen($tmp, 'x+b');
    if (!is_resource($handle)) throw new RuntimeException('فایل موقت OpenAI ساخته نشد.');
    try {
        if (PHP_OS_FAMILY !== 'Windows') @chmod($tmp, 0600);
        if (fwrite($handle, $json) !== strlen($json) || !fflush($handle)) throw new RuntimeException('ذخیره تنظیمات OpenAI کامل نشد.');
        if (function_exists('fsync')) @fsync($handle);
    } catch (Throwable $e) { fclose($handle); @unlink($tmp); throw $e; }
    fclose($handle);
    if (!@rename($tmp, $path)) { @unlink($tmp); throw new RuntimeException('ثبت تنظیمات OpenAI ناموفق بود.'); }
    if (PHP_OS_FAMILY !== 'Windows') @chmod($path, 0600);
}

function cms_openai_disconnect(): void
{
    $config = cms_openai_config_read();
    $config['api_key'] = [];
    $config['enabled'] = false;
    $config['tested_at'] = null;
    cms_openai_config_write($config);
}

function cms_openai_models(): array
{
    return [
        'gpt-6-luna' => 'GPT-6 Luna · اقتصادی',
        'gpt-5.4-mini' => 'GPT-5.4 mini · متعادل',
    ];
}

function cms_openai_api_key(): string
{
    $config = cms_openai_config_read();
    $box = $config['api_key'] ?? [];
    return is_array($box) ? cms_github_decrypt_token($box) : '';
}

function cms_openai_http(string $key, array $payload, ?string $idempotencyKey = null): array
{
    if ($key === '' || strlen($key) > 4096) throw new RuntimeException('کلید API معتبر نیست.');
    $ch = curl_init('https://api.openai.com/v1/responses');
    if ($ch === false) throw new RuntimeException('راه‌اندازی ارتباط OpenAI ممکن نشد.');
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $headers = ['Authorization: Bearer ' . $key, 'Content-Type: application/json'];
    if (is_string($idempotencyKey) && preg_match('/\\A[a-f0-9]{64}\\z/D', $idempotencyKey) === 1) $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 180, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $body, CURLOPT_MAXREDIRS => 0, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if (!is_string($raw) || $raw === '') throw new RuntimeException('ارتباط با OpenAI برقرار نشد: ' . substr($error, 0, 180));
    $data = json_decode($raw, true, 64);
    if (!is_array($data)) throw new RuntimeException('پاسخ OpenAI قابل خواندن نیست.');
    if ($status < 200 || $status >= 300) {
        $message = (string)($data['error']['message'] ?? 'خطای API');
        throw new RuntimeException('OpenAI HTTP ' . $status . ': ' . substr($message, 0, 500));
    }
    return $data;
}

function cms_openai_response_text(array $response): string
{
    $parts = [];
    foreach (($response['output'] ?? []) as $item) {
        if (!is_array($item)) continue;
        foreach (($item['content'] ?? []) as $content) {
            if (is_array($content) && ($content['type'] ?? '') === 'output_text' && is_string($content['text'] ?? null)) $parts[] = $content['text'];
        }
    }
    $text = trim(implode("\n", $parts));
    if ($text === '') throw new RuntimeException('مدل خروجی متنی تحویل نداد یا درخواست را کامل نکرد.');
    return $text;
}

function cms_openai_test_connection(): array
{
    $config = cms_openai_config_read();
    $key = cms_openai_api_key();
    if ($key === '') throw new RuntimeException('ابتدا کلید OpenAI را ذخیره کنید.');
    $model = (string)($config['model'] ?? 'gpt-6-luna');
    if (!isset(cms_openai_models()[$model])) throw new RuntimeException('مدل انتخاب‌شده مجاز نیست.');
    $response = cms_openai_http($key, [
        'model' => $model,
        'store' => false,
        'input' => 'Reply with exactly: KAVEH_OPENAI_OK',
        'max_output_tokens' => 40,
    ]);
    $text = cms_openai_response_text($response);
    if (!str_contains($text, 'KAVEH_OPENAI_OK')) throw new RuntimeException('پاسخ آزمایشی OpenAI با انتظار مطابقت نداشت.');
    $usage = is_array($response['usage'] ?? null) ? $response['usage'] : [];
    $inputTokens = max(0, (int)($usage['input_tokens'] ?? 0));
    $outputTokens = max(0, (int)($usage['output_tokens'] ?? 0));
    $rates = ['gpt-6-luna' => [0.10, 0.50], 'gpt-5.4-mini' => [0.75, 4.50]];
    try {
        cms_openai_usage_log([
            'module' => 'settings_test', 'order_id' => 'connection-test', 'model' => $model,
            'input_tokens' => $inputTokens, 'output_tokens' => $outputTokens,
            'estimated_usd' => round((($inputTokens * $rates[$model][0]) + ($outputTokens * $rates[$model][1])) / 1000000, 8),
            'response_id' => (string)($response['id'] ?? ''),
        ]);
    } catch (Throwable $usageError) { error_log('OpenAI test usage record could not be saved: ' . get_class($usageError)); }
    $config['tested_at'] = gmdate(DATE_ATOM);
    cms_openai_config_write($config);
    return ['model' => $model, 'usage' => $response['usage'] ?? []];
}

function cms_openai_usage_log(array $entry): void
{
    $directory = cms_github_storage_directory();
    $path = $directory . DIRECTORY_SEPARATOR . 'openai-usage.jsonl';
    $lockPath = $directory . DIRECTORY_SEPARATOR . 'openai-usage.lock';
    if (is_link($directory) || is_link($path) || is_link($lockPath)) {
        throw new RuntimeException('مسیر گزارش مصرف OpenAI امن نیست.');
    }
    $lock = @fopen($lockPath, 'c+b');
    if (!is_resource($lock)) throw new RuntimeException('قفل گزارش مصرف OpenAI در دسترس نیست.');
    try {
        if (PHP_OS_FAMILY !== 'Windows') @chmod($lockPath, 0600);
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('قفل گزارش مصرف OpenAI دریافت نشد.');
        $entry['recorded_at'] = gmdate(DATE_ATOM);
        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $handle = @fopen($path, 'ab');
        if (!is_resource($handle)) throw new RuntimeException('ثبت گزارش مصرف OpenAI ممکن نشد.');
        try {
            if (PHP_OS_FAMILY !== 'Windows') @chmod($path, 0600);
            if (fwrite($handle, $line) !== strlen($line) || !fflush($handle)) {
                throw new RuntimeException('ثبت مصرف OpenAI کامل نشد.');
            }
        } finally {
            fclose($handle);
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cms_openai_usage_summary(): array
{
    $path = cms_github_storage_directory() . DIRECTORY_SEPARATOR . 'openai-usage.jsonl';
    $summary = ['requests' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'estimated_usd' => 0.0];
    if (is_link($path) || !is_file($path) || !is_readable($path)) return $summary;
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) return $summary;
    try {
        while (($line = fgets($handle, 65536)) !== false) {
            $row = json_decode($line, true);
            if (!is_array($row)) continue;
            $summary['requests']++;
            $summary['input_tokens'] += max(0, (int)($row['input_tokens'] ?? 0));
            $summary['output_tokens'] += max(0, (int)($row['output_tokens'] ?? 0));
            $summary['estimated_usd'] += max(0.0, (float)($row['estimated_usd'] ?? 0));
        }
    } finally { fclose($handle); }
    return $summary;
}

function cms_order_chatgpt_openai_validate_delivery(string $module, string $orderId, array $package, array $delivery): void
{
    if (($delivery['schema_version'] ?? null) !== 1 || ($delivery['module'] ?? null) !== $module) {
        throw new RuntimeException('نسخه قرارداد یا شناسه ماژول در تحویل OpenAI معتبر نیست.');
    }
    if ($module === 'seo') {
        if (($delivery['order_id'] ?? null) !== $orderId || ($delivery['package_type'] ?? '') !== 'delivery'
            || ($delivery['delivery_type'] ?? '') !== 'seo_package' || ($delivery['status'] ?? '') !== 'ready'
            || !is_string($delivery['source_package_sha256'] ?? null)
            || !hash_equals((string)($package['package_sha256'] ?? ''), $delivery['source_package_sha256'])
            || ($delivery['seo_package']['format'] ?? '') !== 'kaveh-seo-package'
            || ($delivery['seo_package']['schema'] ?? null) !== 2 || !is_array($delivery['seo_package']['items'] ?? null)) {
            throw new RuntimeException('تحویل سئو با قرارداد و هش بسته سفارش تطبیق ندارد.');
        }
    } elseif ($module === 'multilingual') {
        if (($delivery['order_id'] ?? null) !== $orderId || ($delivery['package_type'] ?? '') !== 'delivery'
            || ($delivery['delivery_type'] ?? '') !== 'multilingual_translation_bundle' || ($delivery['status'] ?? '') !== 'ready'
            || !is_string($delivery['source_bundle_sha256'] ?? null)
            || !hash_equals((string)($package['bundle_sha256'] ?? ''), $delivery['source_bundle_sha256'])
            || ($delivery['bundle']['format'] ?? '') !== 'kaveh-translation-bundle'
            || !in_array(($delivery['bundle']['schema'] ?? null), [1, 2], true)
            || !is_array($delivery['bundle']['content_packages'] ?? null)
            || !is_array($delivery['bundle']['shared_packages'] ?? null)) {
            throw new RuntimeException('تحویل ترجمه با قرارداد و هش بسته سفارش تطبیق ندارد.');
        }
    } elseif ($module === 'content_studio') {
        if (($delivery['order_id'] ?? null) !== $orderId || ($delivery['contract'] ?? '') !== 'content-studio-delivery-v1'
            || ($delivery['status'] ?? '') !== 'ready' || !is_array($delivery['articles'] ?? null)
            || !array_is_list($delivery['articles']) || count($delivery['articles']) !== (int)($package['quantity'] ?? 0)
            || count($delivery['articles']) < 1) {
            throw new RuntimeException('تحویل استودیو محتوا با قرارداد یا تعداد مقاله‌های سفارش تطبیق ندارد.');
        }
    } elseif ($module === 'google_reports') {
        if (($delivery['package_type'] ?? '') !== 'analysis_delivery'
            || ($delivery['request_id'] ?? '') !== $orderId
            || !is_array($delivery['site'] ?? null) || !is_array($delivery['period'] ?? null)
            || !is_array($delivery['analysis'] ?? null) || !is_array($delivery['analysis']['findings'] ?? null)
            || !is_array($delivery['analysis']['actions'] ?? null)
            || trim((string)($delivery['analysis']['overview'] ?? '')) === ''
            || !is_array($delivery['actions'] ?? null)) {
            throw new RuntimeException('تحویل تحلیل گوگل با قرارداد سفارش تطبیق ندارد.');
        }
    } else {
        throw new RuntimeException('اجرای خودکار برای این ماژول هنوز قرارداد معتبر ندارد.');
    }
}

/** Execute one queued GitHub order and publish its result to the existing delivery inbox. */
function cms_order_chatgpt_openai_execute(string $module, string $orderId): array
{
    $config = cms_openai_config_read();
    if (empty($config['enabled']) || empty($config['tested_at'])) throw new RuntimeException('اجرای خودکار OpenAI فعال یا آزمایش‌شده نیست.');
    $model = (string)($config['model'] ?? '');
    if (!isset(cms_openai_models()[$model])) throw new RuntimeException('مدل OpenAI مجاز نیست.');
    $localPath = cms_order_chatgpt_local_path('orders', $module, $orderId);
    $local = cms_order_chatgpt_json_read($localPath);
    if (!in_array(($local['status'] ?? ''), ['pending', 'queued'], true)) return ['skipped' => true];
    $remotePath = cms_order_chatgpt_remote_directory($module, 'orders') . '/' . $orderId . '.json';
    $package = cms_order_chatgpt_github_read($remotePath);
    if (($package['module'] ?? '') !== $module || (string)($package['order_id'] ?? '') !== $orderId) {
        throw new RuntimeException('بسته سفارش در GitHub با سفارش محلی مطابقت ندارد.');
    }
    cms_order_chatgpt_update_local_order($module, $orderId, [
        'status' => 'processing', 'execution_mode' => 'openai', 'openai_model' => $model,
        'openai_started_at' => gmdate(DATE_ATOM), 'openai_attempts' => (int)($local['openai_attempts'] ?? 0) + 1,
    ]);
    $task = is_array($package['task'] ?? null) ? $package['task'] : [];
    $contract = match ($module) {
        'seo' => 'schema_version=1,module=seo,order_id=' . $orderId . ',package_type=delivery,delivery_type=seo_package,status=ready,source_package_sha256 equals order.package_sha256.',
        'multilingual' => 'schema_version=1,module=multilingual,order_id=' . $orderId . ',package_type=delivery,delivery_type=multilingual_translation_bundle,status=ready,source_bundle_sha256 equals order.bundle_sha256.',
        'content_studio' => 'schema_version=1,module=content_studio,order_id=' . $orderId . ',contract=content-studio-delivery-v1,status=ready,articles count equals order.quantity.',
        'google_reports' => 'schema_version=1,module=google_reports,package_type=analysis_delivery,request_id=' . $orderId . ',site and period copied exactly,analysis has overview/findings/actions and top-level actions.',
        default => throw new RuntimeException('ماژول برای اجرای OpenAI پشتیبانی نشده است.'),
    };
    $prompt = "You are the execution engine for Kaveh CMS. Complete the task below.\n"
        . "Return ONLY one valid JSON object representing the COMPLETE delivery envelope expected by this exact module.\n"
        . "CONTRACT: " . $contract . "\n"
        . "Do not return markdown, explanations, or code fences. Keep module, order_id and all source hashes/identifiers unchanged.\n"
        . "The delivery must be compatible with the module's existing importer. If required information is absent, do not fabricate it; return a clear failure object with status failed and error.\n\n"
        . "MODULE: " . $module . "\nORDER ID: " . $orderId . "\nTASK TITLE: " . (string)($task['title'] ?? '') . "\nINSTRUCTIONS: " . (string)($task['instructions'] ?? '') . "\n"
        . "ORIGINAL ORDER JSON:\n" . json_encode($package, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $response = cms_openai_http(cms_openai_api_key(), [
        'model' => $model, 'store' => false, 'input' => $prompt, 'max_output_tokens' => 24000,
        'text' => ['format' => ['type' => 'json_object']],
    ], hash('sha256', $module . '|' . $orderId . '|' . hash('sha256', json_encode($package, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))));
    try {
        cms_openai_usage_log([
            'module' => $module, 'order_id' => $orderId, 'model' => $model,
            'input_tokens' => $inputTokens, 'output_tokens' => $outputTokens,
            'estimated_usd' => round($estimated, 8), 'response_id' => (string)($response['id'] ?? ''),
        ]);
    } catch (Throwable $usageError) {
        error_log('OpenAI usage record could not be saved: ' . get_class($usageError));
    }
    $decoded = json_decode(cms_openai_response_text($response), true, 96);
    if (!is_array($decoded) || array_is_list($decoded)) throw new RuntimeException('خروجی OpenAI یک شیء JSON معتبر نیست.');
    cms_order_chatgpt_openai_validate_delivery($module, $orderId, $package, $decoded);
    if (($decoded['status'] ?? '') === 'failed') {
        throw new RuntimeException((string)($decoded['error'] ?? 'مدل نتوانست سفارش را انجام دهد.'));
    }
    $decoded['created_at'] = is_string($decoded['created_at'] ?? null) ? $decoded['created_at'] : gmdate(DATE_ATOM);
    $usage = is_array($response['usage'] ?? null) ? $response['usage'] : [];
    $inputTokens = max(0, (int)($usage['input_tokens'] ?? 0));
    $outputTokens = max(0, (int)($usage['output_tokens'] ?? 0));
    $rates = ['gpt-6-luna' => [0.10, 0.50], 'gpt-5.4-mini' => [0.75, 4.50]];
    $estimated = (($inputTokens * $rates[$model][0]) + ($outputTokens * $rates[$model][1])) / 1000000;
    $deliveryPath = cms_order_chatgpt_remote_directory($module, 'deliveries') . '/' . $orderId . '.json';
    cms_order_chatgpt_github_write($deliveryPath, $decoded, 'Deliver OpenAI order ' . $module . ' ' . $orderId);
    cms_order_chatgpt_update_local_order($module, $orderId, [
        'status' => 'delivery_received', 'openai_model' => $model,
        'openai_input_tokens' => $inputTokens, 'openai_output_tokens' => $outputTokens,
        'openai_estimated_usd' => round($estimated, 8), 'openai_completed_at' => gmdate(DATE_ATOM),
    ]);
    return ['delivered' => true, 'model' => $model, 'input_tokens' => $inputTokens, 'output_tokens' => $outputTokens, 'estimated_usd' => $estimated];
}
