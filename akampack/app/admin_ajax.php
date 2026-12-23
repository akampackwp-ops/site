<?php
declare(strict_types=1);

/**
 * Shared response contract for asynchronous admin form submissions.
 * Existing page requests continue to use their normal HTML/redirect flow.
 */
function cms_admin_is_ajax_request(): bool
{
    $requestedWith = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';

    return is_string($requestedWith)
        && strtolower($requestedWith) === 'xmlhttprequest'
        || is_string($accept) && str_contains(strtolower($accept), 'application/json');
}

/**
 * Send a predictable JSON response and stop the current request.
 *
 * Success: { ok: true, message: string, redirect?: string }
 * Failure: { ok: false, message: string, errors?: array }
 *
 * The message is intended for the shared save control, not an inline notice.
 */
function cms_admin_json_response(
    bool $ok,
    string $message,
    int $status = 200,
    array $extra = []
): never {
    // AJAX endpoints must never mix PHP warnings, notices or accidental template output
    // into the JSON contract. Keep the discarded output in the server log for diagnosis.
    $discardedOutput = '';
    while (ob_get_level() > 0) {
        $chunk = ob_get_clean();
        if (is_string($chunk) && $chunk !== '') $discardedOutput = $chunk . $discardedOutput;
    }
    if ($discardedOutput !== '' && trim($discardedOutput) !== '') {
        try {
            error_log('CMS AJAX response discarded unexpected output: ' . substr(strip_tags($discardedOutput), 0, 1200));
        } catch (Throwable) {
            // Diagnostics must not interfere with the JSON response.
        }
    }
    if (headers_sent()) {
        exit;
    }

    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');

    $payload = ['ok' => $ok, 'message' => $message] + $extra;
    try {
        echo json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
    } catch (JsonException) {
        http_response_code(500);
        echo '{"ok":false,"message":"پاسخ سرور قابل پردازش نیست."}';
    }

    exit;
}
