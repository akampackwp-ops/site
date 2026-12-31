<?php
declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/contact-submit.php');
if (!is_string($source)) {
    throw new RuntimeException('Unable to read contact form endpoint.');
}

$template = file_get_contents(dirname(__DIR__, 2) . '/theme/elem.html');
$templateFormCount = is_string($template)
    ? preg_match_all('/<form\\b[^>]*action="[^"]*contact-submit\\.php"[^>]*>[\\s\\S]*?<\\/form>/i', $template, $templateForms)
    : false;
$templateFormsHaveLocale = $templateFormCount === 3
    && count(array_filter(
        $templateForms[0],
        static fn (string $form): bool => strpos($form, 'name="_locale" value="fa"') !== false
    )) === 3;
$publishedContact = file_get_contents(dirname(__DIR__) . '/published/fa/ارتباط-با-ما/index.html');
$publishedContactPostsToEndpoint = is_string($publishedContact)
    && preg_match('/<form\\b[^>]*action="\\/contact-submit\\.php"/i', $publishedContact) === 1;

$checks = [
    'regional locale tags are accepted' => strpos($source, "[a-z]{2,3}(?:-[a-z0-9]{2,8})*") !== false,
    'regional locale tags are reduced to their primary language for messages' => strpos($source, "explode('-', \$locale, 2)[0]") !== false,
    'Persian remains the fallback locale' => strpos($source, "\$locale = 'fa';") !== false,
    'Persian response messages exist' => strpos($source, "'fa' => [") !== false,
    'English response messages exist' => strpos($source, "'en' => [") !== false,
    'Arabic response messages exist' => strpos($source, "'ar' => [") !== false,
    'French response messages exist' => strpos($source, "'fr' => [") !== false,
    'Russian response messages exist' => strpos($source, "'ru' => [") !== false,
    'Turkish response messages exist' => strpos($source, "'tr' => [") !== false,
    'Chinese response messages exist' => strpos($source, "'zh' => [") !== false,

    'POST is required' => strpos($source, "REQUEST_METHOD") !== false && strpos($source, "'POST'") !== false,
    'oversized request bodies are rejected' => strpos($source, "CONTENT_LENGTH") !== false && strpos($source, "16384") !== false,
    'honeypot submissions are silently accepted' => strpos($source, "\$_POST['_website']") !== false,
    'rate limiting is protected by an exclusive file lock' => strpos($source, "flock(\$rateHandle, LOCK_EX)") !== false,
    'rate limit is five attempts per ten minutes' => strpos($source, "count(\$attempts) >= 5") !== false && strpos($source, "\$now - 600") !== false,
    'submitted email addresses are validated' => strpos($source, "FILTER_VALIDATE_EMAIL") !== false,
    'contact recipient comes from site settings' => strpos($source, "contact_form_email") !== false,
    'HTML response messages are escaped' => strpos($source, "htmlspecialchars(\$message") !== false,
    'JSON responses encode Unicode safely' => strpos($source, "JSON_UNESCAPED_UNICODE") !== false,
    'mail failure returns an error response' => strpos($source, "if (!\$sent)") !== false,
    'reply-to uses the validated sender email' => strpos($source, "'Reply-To: ' . \$email") !== false,
    'all Persian theme contact forms submit an explicit locale' => $templateFormsHaveLocale,
    'contact endpoint derives locale from a same-origin page URL when the form has no locale field' =>
        strpos($source, 'HTTP_REFERER') !== false && strpos($source, 'HTTP_HOST') !== false
        && strpos($source, 'CMS_BASE_PATH') !== false,
    'contact endpoint recognizes every configured language family' =>
        strpos($source, "'fa', 'en', 'ar', 'fr', 'ru', 'tr', 'zh'") !== false,
    'published Persian contact form posts to the locale-aware endpoint' => $publishedContactPostsToEndpoint,
];

foreach ($checks as $label => $passed) {
    if (!$passed) {
        throw new RuntimeException('Contact form locale contract failed: ' . $label);
    }
}

echo 'Contact form locale source checks passed (' . count($checks) . " assertions).\\n";
