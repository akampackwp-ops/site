<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/secret_store.php';
return [
    'client_id' => app_secret_get('gsc_client_id', trim((string)getenv('GSC_CLIENT_ID'))),
    'client_secret' => app_secret_get('gsc_client_secret', trim((string)getenv('GSC_CLIENT_SECRET'))),
    'redirect_uri' => app_secret_get('gsc_redirect_uri', trim((string)getenv('GSC_REDIRECT_URI'))),
];
