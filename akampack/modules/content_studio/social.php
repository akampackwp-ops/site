<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/social.php';

/* Producer-only compatibility helpers: no credential or schedule ownership. */
function content_studio_social_platforms(): array
{
    return cms_social_platforms();
}

function content_studio_social_enabled_channels(): array
{
    if (function_exists('content_studio_social_destination_enabled_channels')) {
        return content_studio_social_destination_enabled_channels();
    }
    cms_social_storage_bootstrap();
    return cms_social_enabled_channels();
}
