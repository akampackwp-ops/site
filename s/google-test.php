<?php

$url = 'https://www.googleapis.com/webmasters/v3/sites';

$ch = curl_init($url);

curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 20,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_HTTPHEADER => [
        'Accept: application/json'
    ]
]);

$response = curl_exec($ch);

echo 'HTTP: ' . curl_getinfo($ch, CURLINFO_HTTP_CODE) . '<br>';
echo 'cURL errno: ' . curl_errno($ch) . '<br>';
echo 'cURL Error: ' . curl_error($ch) . '<br>';
echo 'Response: ' . htmlspecialchars((string)$response);

curl_close($ch);