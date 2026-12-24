<?php
declare(strict_types=1);

/*
 * Copy this file to config.php for a fresh local installation.
 * Never commit config.php: it contains per-site secrets and paths.
 * Keep private_path outside the public document root.
 */
return [
    'site_name' => 'My Website',
    'site_id' => 'REPLACE-WITH-UUIDV4', // Replace with a unique lowercase UUIDv4; never reuse another site's ID.
    'installation_id' => 'REPLACE-WITH-ANOTHER-UUIDV4', // Unique per installed copy; rotate when cloning/staging.
    'brand_reference_folder' => 'your-site/docs-brand', // Repository-relative folder containing the active site's README.md
    'site_origin' => '', // Canonical origin, e.g. https://example.com
    'base_path' => '', // URL prefix when installed below the domain root, e.g. /cms
    'private_path' => '/absolute/path/outside/document-root/site-storage',
    'db' => [
        'host' => '127.0.0.1',
        'name' => 'database_name',
        'user' => 'database_user',
        'password' => 'replace-with-a-unique-secret',
    ],
];
