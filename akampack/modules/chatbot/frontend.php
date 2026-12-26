<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

try {
    $config = chatbot_config();
    if (empty($config['enabled'])) return;
} catch (Throwable $exception) {
    error_log('Chatbot public widget configuration unavailable: ' . get_class($exception));
    return;
}

$endpointPath = (defined('CMS_BASE_PATH') ? CMS_BASE_PATH : '') . '/modules/chatbot/public.php';
$title = htmlspecialchars((string)($config['title'] ?? 'پشتیبانی آنلاین'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$endpoint = htmlspecialchars($endpointPath, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$widgetVersion = 'blue-chat-16-video';
$styleUrl = htmlspecialchars($endpointPath . '?asset=css&v=' . rawurlencode($widgetVersion), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$iconUrl = htmlspecialchars($endpointPath . '?asset=icon-video&v=chat-video-1', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$scriptUrl = htmlspecialchars($endpointPath . '?asset=js&v=' . rawurlencode($widgetVersion), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

ob_start(static function (string $html) use ($endpoint, $styleUrl, $iconUrl, $scriptUrl, $title, $widgetVersion): string {
    if (http_response_code() >= 400) return $html;
    $styleLink = '<link rel="stylesheet" href="' . $styleUrl . '">';
    $widget = '<div id="kaveh-chat-root" data-endpoint="' . $endpoint . '" data-version="' . htmlspecialchars($widgetVersion, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
        . '<button type="button" id="kaveh-chat-launcher" aria-label="گفتگو با پشتیبانی" aria-controls="kaveh-chat" aria-expanded="false"><video autoplay muted loop playsinline preload="auto" disablepictureinpicture aria-hidden="true" tabindex="-1"><source src="' . $iconUrl . '" type="video/mp4"></video></button>'
        . '<section id="kaveh-chat" class="closed" role="dialog" aria-modal="false" aria-label="پشتیبانی آنلاین">'
        . '<header id="kaveh-chat-header"><strong>' . $title . '</strong><button type="button" id="kaveh-chat-close" aria-label="بستن">×</button></header>'
         . '<div id="kaveh-chat-body" aria-live="polite"><div class="kaveh-chat-message bot">چطور می‌تونم کمکتون کنم؟ 😊</div></div>'
        . '<form id="kaveh-chat-form"><input name="question" maxlength="3000" placeholder="پیام خود را بنویسید..." aria-label="پیام خود را بنویسید" autocomplete="off" required><button type="submit" aria-label="ارسال">➤</button></form>'
        . '</section></div><script src="' . $scriptUrl . '" defer></script>';
    $headPosition = stripos($html, '</head>');
    if ($headPosition !== false) {
        $html = substr($html, 0, $headPosition) . $styleLink . substr($html, $headPosition);
    } else {
        $widget = $styleLink . $widget;
    }
    $position = stripos($html, '</body>');
    if ($position === false) return $html . $widget;
    return substr($html, 0, $position) . $widget . substr($html, $position);
});
