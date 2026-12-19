<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';
if (PHP_SAPI !== 'cli' && !str_contains((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/modules/chatbot/public.php')
    && !str_contains((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/admin/modules.php')) {
    register_shutdown_function(static function (): void {
        if (headers_sent() && http_response_code() >= 400) return;
        try { $chatConfig = chatbot_config(); if (empty($chatConfig['enabled'])) return; } catch (Throwable $e) { return; }
        $chatTitle = htmlspecialchars((string)($chatConfig['title'] ?? 'پشتیبانی آنلاین'), ENT_QUOTES, 'UTF-8');
        $endpoint = (defined('CMS_BASE_PATH') ? CMS_BASE_PATH : '') . '/modules/chatbot/public.php';
        echo '<link rel="stylesheet" href="' . htmlspecialchars($endpoint . '?asset=css', ENT_QUOTES, 'UTF-8') . '">';
        echo '<div id="kaveh-chat-root" data-endpoint="' . htmlspecialchars($endpoint, ENT_QUOTES, 'UTF-8') . '">'
            . '<button type="button" id="kaveh-chat-launcher" aria-label="گفتگو با پشتیبانی"><img src="' . htmlspecialchars($endpoint . '?asset=icon', ENT_QUOTES, 'UTF-8') . '" alt=""></button>'
            . '<section id="kaveh-chat" class="closed" aria-label="پشتیبانی آنلاین">'
            . '<header id="kaveh-chat-header"><strong>' . $chatTitle . '</strong><button type="button" id="kaveh-chat-close" aria-label="بستن">×</button></header>'
            . '<div id="kaveh-chat-body" aria-live="polite"></div>'
            . '<form id="kaveh-chat-user"><input name="name" maxlength="100" placeholder="نام و نام خانوادگی" autocomplete="name" required><input name="phone" maxlength="30" placeholder="شماره موبایل" autocomplete="tel" required><button type="submit">تأیید</button></form>'
            . '<form id="kaveh-chat-form"><input name="question" maxlength="3000" placeholder="پیام خود را بنویسید..." autocomplete="off" required><button type="submit" aria-label="ارسال">➤</button></form>'
            . '</section></div>';
        echo '<script src="' . htmlspecialchars($endpoint . '?asset=js', ENT_QUOTES, 'UTF-8') . '" defer></script>';
    });
}
return [
    'lifecycle' => [
        'install' => static function (array $context): void { chatbot_storage_bootstrap(); chatbot_tables_install(); },
        'activate' => static function (array $context): void { chatbot_storage_bootstrap(); },
        'deactivate' => static function (array $context): void {},
        'update' => static function (array $context): void { chatbot_storage_bootstrap(); chatbot_tables_install(); },
    ],
    'routes' => [],
    'services' => ['chatbot' => static function (): array { return ['version' => CHATBOT_VERSION]; }],
];
