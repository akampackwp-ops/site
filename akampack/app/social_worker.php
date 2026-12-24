<?php
declare(strict_types=1);

require_once __DIR__ . '/social_queue.php';
require_once __DIR__ . '/social_publisher.php';
require_once __DIR__ . '/media_repository.php';

function cms_social_worker_process(PDO $pdo, int $limit = 10): array
{
    if ($limit < 1 || $limit > 100) throw new InvalidArgumentException('محدوده پردازش صف اجتماعی معتبر نیست.');
    $lock = cms_social_queue_lock();
    if ($lock === false) return ['status' => 'locked', 'processed' => 0, 'items' => []];
    $items = [];
    $processed = 0;
    try {
        $queue = cms_social_queue_items();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        foreach ($queue as $item) {
            $file = (string)$item['_file'];
            $path = (string)$item['_path'];
            unset($item['_file'], $item['_path']);
            if (($item['status'] ?? '') === 'processing') {
                $started = is_string($item['started_at'] ?? null) ? strtotime($item['started_at']) : false;
                if ($started === false || $started > $now->getTimestamp() || $started < $now->getTimestamp() - 900) {
                    $item['status'] = 'needs_review';
                    $item['last_error'] = 'اجرای قبلی Worker ناتمام مانده است؛ نتیجه انتشار ممکن است نامشخص باشد. برای جلوگیری از ارسال تکراری، بررسی دستی لازم است.';
                    $item['review_required_at'] = gmdate(DATE_ATOM);
                    cms_social_queue_write($file, $item);
                }
                continue;
            }
            if (($item['status'] ?? '') !== 'queued' || $processed >= $limit) continue;
            try {
                $scheduleValue = $item['schedule_at'] ?? null;
                if (!is_string($scheduleValue)) throw new RuntimeException('زمان انتشار صف ثبت نشده است.');
                $scheduled = new DateTimeImmutable($scheduleValue);
                if ($scheduled > $now) continue;
            } catch (Throwable $e) {
                $item['status'] = 'needs_review';
                $item['last_error'] = 'زمان انتشار صف معتبر نیست؛ بررسی دستی لازم است.';
                $item['review_required_at'] = gmdate(DATE_ATOM);
                cms_social_queue_write($file, $item);
                continue;
            }

            $item['status'] = 'processing';
            $item['started_at'] = gmdate(DATE_ATOM);
            $item['attempts'] = is_int($item['attempts'] ?? null) ? $item['attempts'] + 1 : 1;
            cms_social_queue_write($file, $item);
            $processed++;

            $result = ['channels' => [], 'status' => 'failed', 'started_at' => $item['started_at']];
            $priorResults = is_array($item['previous_results'] ?? null) ? $item['previous_results'] : [];
            $allChannels = $item['all_channels'] ?? $item['channels'] ?? [];
            $channels = $item['channels'] ?? [];
            $retryCount = $item['retry_count'] ?? 0;
            try {
                if (!is_array($channels) || !array_is_list($channels) || $channels === []
                    || !is_array($allChannels) || !array_is_list($allChannels) || $allChannels === []
                    || !is_int($retryCount) || $retryCount < 0 || $retryCount > 3) {
                    throw new RuntimeException('ساختار شبکه‌ها یا شمارنده تلاش صف معتبر نیست.');
                }
                $platforms = cms_social_platforms();
                foreach ($allChannels as $channel) if (!is_string($channel) || !isset($platforms[$channel])) throw new RuntimeException('فهرست شبکه‌های صف شامل مقدار نامعتبر است.');
                foreach ($channels as $channel) if (!is_string($channel) || !in_array($channel, $allChannels, true)) throw new RuntimeException('شبکه انتخاب‌شده برای ارسال در فهرست اصلی وجود ندارد.');
                if (count(array_unique($allChannels)) !== count($allChannels) || count(array_unique($channels)) !== count($channels)) throw new RuntimeException('فهرست شبکه‌های صف دارای مقدار تکراری است.');
                if ($retryCount > 0) {
                    foreach ($allChannels as $channel) if (!isset($priorResults[$channel]) || !is_array($priorResults[$channel]) || !is_bool($priorResults[$channel]['ok'] ?? null) || !empty($priorResults[$channel]['uncertain'])) throw new RuntimeException('سوابق تلاش قبلی ناقص یا نامطمئن است؛ ارسال مجدد خودکار مجاز نیست.');
                    $expected = [];
                    foreach ($allChannels as $channel) if (empty($priorResults[$channel]['ok'])) $expected[] = $channel;
                    if ($expected !== $channels) throw new RuntimeException('فهرست شبکه‌های تلاش مجدد با نتایج قبلی مطابقت ندارد.');
                }

                $image = is_array($item['image'] ?? null) ? $item['image'] : [];
                $publicId = $image['public_id'] ?? null;
                if (!is_string($publicId) || !function_exists('cms_media_public_id_is_valid') || !cms_media_public_id_is_valid($publicId)) throw new RuntimeException('شناسه تصویر صف اجتماعی معتبر نیست.');
                $media = cms_media_repository_find($pdo, $publicId);
                if (!is_array($media) || !is_string($media['stored_name'] ?? null) || $media['stored_name'] === '') throw new RuntimeException('فایل تصویر صف در کتابخانه رسانه پیدا نشد.');
                $imagePath = cms_media_resolve_stored_file($media['stored_name']);
                if (!is_string($imagePath) || $imagePath === '' || is_link($imagePath) || !is_file($imagePath) || !is_readable($imagePath)) throw new RuntimeException('فایل تصویر صف در مسیر امن و قابل‌خواندن نیست.');

                $stored = cms_social_connections_read();
                $platformRows = is_array($stored['platforms'] ?? null) ? $stored['platforms'] : [];
                $uncertain = false;
                foreach ($channels as $platform) {
                    try {
                        $connection = $platformRows[$platform] ?? [];
                        $caption = cms_social_caption(
                            is_array($item['social_content'] ?? null) ? $item['social_content'] : [],
                            $platform,
                            is_string($item['article_url'] ?? null) ? $item['article_url'] : '',
                            is_string($item['social_title'] ?? null) ? $item['social_title'] : (string)($item['title'] ?? '')
                        );
                        $altText = (string)($image['alt_text'] ?? '');
                        $idempotencyKey = hash('sha256', 'kaveh-social:' . $file . ':' . $platform . ':attempt:' . $retryCount);
                        $sent = cms_social_send_platform($platform, is_array($connection) ? $connection : [], $imagePath, $caption, $altText, $idempotencyKey);
                        $providerStatus = (string)($sent['provider_status'] ?? '');
                        if ($platform === 'instagram' && $providerStatus === 'processing') {
                            $uncertain = true;
                            $result['channels'][$platform] = ['ok' => false, 'uncertain' => true, 'message' => 'سرویس انتشار درخواست را پذیرفته اما نتیجه نهایی هنوز تأیید نشده است.', 'url' => $sent['url'] ?? '', 'provider_id' => $sent['provider_id'] ?? '', 'provider_status' => $providerStatus];
                        } else {
                            $result['channels'][$platform] = ['ok' => true, 'message' => (string)($sent['message'] ?? 'ارسال انجام شد.'), 'url' => $sent['url'] ?? '', 'provider_id' => $sent['provider_id'] ?? '', 'provider_status' => $providerStatus];
                        }
                    } catch (Throwable $sendError) {
                        $isUncertain = $sendError instanceof CmsSocialDeliveryUncertainException;
                        $uncertain = $uncertain || $isUncertain;
                        $message = $sendError->getMessage();
                        $result['channels'][$platform] = ['ok' => false, 'uncertain' => $isUncertain, 'message' => function_exists('mb_substr') ? mb_substr($message, 0, 700, 'UTF-8') : substr($message, 0, 700)];
                    }
                }
                $combined = array_merge($priorResults, $result['channels']);
                $successes = 0;
                foreach ($allChannels as $channel) if (!empty($combined[$channel]['ok'])) $successes++;
                $failures = count($allChannels) - $successes;
                $result['channels'] = $combined;
                $result['status'] = $uncertain ? 'needs_review' : ($successes > 0 && $failures === 0 ? 'sent' : ($successes > 0 ? 'partial_failed' : 'failed'));
                $result['completed_at'] = gmdate(DATE_ATOM);
                $item['all_channels'] = $allChannels;
                $item['status'] = $result['status'];
                $item['results'] = $combined;
                $item['completed_at'] = $result['completed_at'];
                unset($item['previous_results']);
                if ($uncertain) {
                    $item['last_error'] = 'نتیجه یک یا چند سرویس انتشار نامشخص است؛ پیش از هر تلاش مجدد، کانال را دستی بررسی کنید.';
                    $item['review_required_at'] = $result['completed_at'];
                } elseif ($failures > 0) {
                    $item['last_error'] = 'ارسال به همه شبکه‌های انتخاب‌شده موفق نبود؛ شبکه‌های ناموفق پس از بررسی قابل تلاش مجدد هستند.';
                } else {
                    unset($item['last_error']);
                }
            } catch (Throwable $error) {
                $message = $error->getMessage();
                $result['error'] = function_exists('mb_substr') ? mb_substr($message, 0, 1000, 'UTF-8') : substr($message, 0, 1000);
                $result['status'] = 'needs_review';
                $result['completed_at'] = gmdate(DATE_ATOM);
                $item['status'] = 'needs_review';
                $item['last_error'] = 'پردازش صف اجتماعی با خطا متوقف شد؛ بررسی دستی لازم است.';
                $item['review_required_at'] = $result['completed_at'];
                $item['completed_at'] = $result['completed_at'];
                $known = is_array($result['channels'] ?? null) ? $result['channels'] : [];
                $item['results'] = array_merge($priorResults, $known);
            }
            cms_social_queue_write($file, $item);
            $items[] = ['file' => $file, 'status' => $item['status'], 'results' => $item['results'] ?? [], 'error' => $result['error'] ?? $item['last_error'] ?? ''];
        }
        return ['status' => 'ok', 'processed' => $processed, 'items' => $items, 'checked_at' => gmdate(DATE_ATOM)];
    } finally {
        cms_social_queue_unlock($lock);
    }
}
