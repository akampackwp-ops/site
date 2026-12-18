<?php

require_once __DIR__ . '/OpenAIProvider.php';
require_once __DIR__ . '/AIProviderRouter.php';
require_once __DIR__ . '/AIProviderSettings.php';

final class AIProviderFactory
{
    public static function createRouter(array $overrides = [])
    {
        $settings = new AIProviderSettings($overrides);
        $providerName = strtolower(trim((string) $settings->get('default_provider', 'openai')));
        $providerSettings = $settings->getProvider($providerName);
        if (!is_array($providerSettings) || empty($providerSettings['enabled'])) {
            throw new RuntimeException('AI provider is disabled or not configured: ' . $providerName);
        }
        $apiKey = $settings->getProviderApiKey($providerName);
        if ($apiKey === null) {
            throw new RuntimeException('API key is not configured in dashboard settings for: ' . $providerName);
        }
        if ($providerName !== 'openai') {
            throw new RuntimeException('Unsupported AI provider: ' . $providerName);
        }
        $baseUrl = isset($providerSettings['base_url']) ? $providerSettings['base_url'] : 'https://api.openai.com/v1';
        $router = new AIProviderRouter(
            $providerName,
            $settings->get('max_retries', 2),
            $settings->get('default_model', 'gpt-6-luna'),
            (array) $settings->get('model_priorities', [])
        );
        $router->registerProvider(new OpenAIProvider($apiKey, $baseUrl, $settings->get('timeout', 60)));
        return $router;
    }
}