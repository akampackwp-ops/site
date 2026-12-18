<?php

require_once __DIR__ . '/AIProviderInterface.php';

final class OpenAIProvider implements AIProviderInterface
{
    private $apiKey;
    private $baseUrl;
    private $timeout;

    private function resolveOpenAiHost(): array
    {
        $host = 'api.openai.com';
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $resolve = [];
        foreach (is_array($records) ? $records : [] as $record) {
            $ip = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
            if ($ip === '') continue;
            $flags = (strpos($ip, ':') !== false ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4)
                | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
            if (!filter_var($ip, FILTER_VALIDATE_IP, $flags)) {
                throw new RuntimeException('OpenAI API hostname resolved to a non-public IP.');
            }
            $resolve[] = $host . ':443:' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip);
        }
        $resolve = array_values(array_unique($resolve));
        if (!$resolve) throw new RuntimeException('OpenAI API public IP could not be verified.');
        return $resolve;
    }

    public function __construct($apiKey, $baseUrl = 'https://api.openai.com/v1', $timeout = 60)
    {
        $apiKey = trim((string) $apiKey);
        if ($apiKey === '') {
            throw new InvalidArgumentException('OpenAI API key is required.');
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is not enabled.');
        }
        $baseUrl = trim((string) $baseUrl);
        $parts = parse_url($baseUrl);
        if (!is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== 'api.openai.com'
            || (int) ($parts['port'] ?? 443) !== 443
            || rtrim((string) ($parts['path'] ?? ''), '/') !== '/v1'
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            throw new InvalidArgumentException('OpenAI base URL must be the official HTTPS API endpoint.');
        }
        $this->apiKey = $apiKey;
        $this->baseUrl = 'https://api.openai.com/v1';
        $this->timeout = max(5, min((int) $timeout, 180));
    }

    public function getName()
    {
        return 'openai';
    }

    public function generate(array $messages, array $options = [])
    {
        if (empty($messages)) {
            throw new InvalidArgumentException('Messages cannot be empty.');
        }
        $model = isset($options['model']) ? trim((string) $options['model']) : '';
        if ($model === '') {
            throw new InvalidArgumentException('An OpenAI model must be specified.');
        }
        $payload = ['model' => $model, 'messages' => $messages];
        if (isset($options['response_format']) && is_array($options['response_format'])) {
            $payload['response_format'] = $options['response_format'];
        }
        if (isset($options['temperature'])) {
            $payload['temperature'] = (float) $options['temperature'];
        }
        if (isset($options['reasoning_effort']) && in_array($options['reasoning_effort'], ['minimal', 'low', 'medium', 'high'], true)) {
            $payload['reasoning_effort'] = $options['reasoning_effort'];
        }
        if (isset($options['max_completion_tokens'])) {
            $payload['max_completion_tokens'] = (int) $options['max_completion_tokens'];
        } elseif (isset($options['max_tokens'])) {
            $payload['max_completion_tokens'] = (int) $options['max_tokens'];
        }

        $response = '';
        $maxResponseBytes = 5 * 1024 * 1024;
        $responseTooLarge = false;
        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($payloadJson) > 10 * 1024 * 1024) {
            throw new RuntimeException('OpenAI request payload exceeded the configured 10 MB limit.');
        }
        $resolve = $this->resolveOpenAiHost();
        $ch = curl_init($this->baseUrl . '/chat/completions');
        if ($ch === false) {
            throw new RuntimeException('Could not initialize the OpenAI connection.');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => $resolve,
            CURLOPT_MAXFILESIZE => $maxResponseBytes,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->apiKey
            ],
            CURLOPT_POSTFIELDS => $payloadJson,
            CURLOPT_WRITEFUNCTION => static function ($curl, $chunk) use (&$response, &$responseTooLarge, $maxResponseBytes) {
                $length = strlen($chunk);
                if (strlen($response) + $length > $maxResponseBytes) {
                    $responseTooLarge = true;
                    return 0;
                }
                $response .= $chunk;
                return $length;
            }
        ]);
        $ok = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($responseTooLarge || stripos($curlError, 'file size') !== false) {
            throw new RuntimeException('OpenAI response exceeded the configured 5 MB limit.');
        }
        if ($ok !== true) {
            throw new RuntimeException('OpenAI connection failed: ' . $curlError);
        }
        $data = json_decode($response, true);
        if (!is_array($data)) {
            throw new RuntimeException('OpenAI returned an invalid JSON response.');
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            $message = isset($data['error']['message']) ? $data['error']['message'] : 'Unknown API error';
            throw new RuntimeException('OpenAI API error (' . $httpCode . '): ' . $message);
        }
        if (!isset($data['choices'][0]['message']['content']) || !is_string($data['choices'][0]['message']['content'])) {
            $finishReason = (string) ($data['choices'][0]['finish_reason'] ?? 'unknown');
            throw new RuntimeException('OpenAI response did not contain text content; finish_reason=' . $finishReason . '; model=' . (string) ($data['model'] ?? $model) . '; request_id=' . (string) ($data['id'] ?? 'unknown'));
        }
        $content = $data['choices'][0]['message']['content'];
        $finishReason = (string) ($data['choices'][0]['finish_reason'] ?? 'unknown');
        if (trim($content) === '') {
            throw new RuntimeException('OpenAI returned empty text content; finish_reason=' . $finishReason . '; model=' . (string) ($data['model'] ?? $model) . '; completion_tokens=' . (string) ($data['usage']['completion_tokens'] ?? 'unknown') . '; request_id=' . (string) ($data['id'] ?? 'unknown'));
        }
        return [
            'provider' => $this->getName(),
            'model' => isset($data['model']) ? $data['model'] : $model,
            'content' => $content,
            'finish_reason' => $finishReason,
            'usage' => isset($data['usage']) && is_array($data['usage']) ? $data['usage'] : [],
            'request_id' => isset($data['id']) ? $data['id'] : null
        ];
    }
}