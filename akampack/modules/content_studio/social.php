<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/social.php';

/* Backward-compatible function names for the producer module. Storage and
 * encryption are now owned by the destination CMS core. */
function content_studio_social_secret_key(): string { return cms_social_secret_key(); }
function content_studio_social_encrypt(string $plain): array { return cms_social_encrypt($plain); }
function content_studio_social_decrypt(array $box): string { return cms_social_decrypt($box); }
function content_studio_social_connections_path(): string { return cms_social_connections_path(); }
function content_studio_social_connections_read(): array { cms_social_storage_bootstrap(); return cms_social_connections_read(); }
function content_studio_social_platforms(): array { return cms_social_platforms(); }
function content_studio_social_connections_save(array $input): void { cms_social_storage_bootstrap(); cms_social_connections_save($input); }
function content_studio_social_connections_summary(): array { cms_social_storage_bootstrap(); return cms_social_connections_summary(); }
function content_studio_social_enabled_channels(): array { if (function_exists('content_studio_social_destination_enabled_channels')) return content_studio_social_destination_enabled_channels(); cms_social_storage_bootstrap(); return cms_social_enabled_channels(); }

function content_studio_social_schedule_path(): string { return cms_social_schedule_path(); }
function content_studio_social_schedule_read(): array { cms_social_storage_bootstrap(); return cms_social_schedule_read(); }
function content_studio_social_schedule_save(array $input): array { cms_social_storage_bootstrap(); return cms_social_schedule_save($input); }
function content_studio_social_schedule_next_slot(): string { cms_social_storage_bootstrap(); return cms_social_schedule_next_slot(); }
