<?php

final class AIProviderSettings
{
    private $settings;

    public function __construct(array $overrides = [])
    {
        $this->settings = [
            'default_provider' => 'openai',
            'default_model' => 'gpt-6-luna',
            'max_retries' => 2,
            'timeout' => 60,
            'providers' => [
                'openai' => [
                    'enabled' => true,
                    'base_url' => 'https://api.openai.com/v1'
                ]
            ]
        ];
        require_once dirname(__DIR__, 3) . '/app/secret_store.php';
        $allowedFallbackModels = ['gpt-6-luna', 'gpt-5.4-mini', 'gpt-4o-mini'];
        $priorityModels = [];
        for ($i = 1; $i <= 3; $i++) {
            $candidate = trim((string) app_secret_get('openai_model_priority_' . $i));
            if ($candidate !== '' && in_array($candidate, $allowedFallbackModels, true) && !in_array($candidate, $priorityModels, true)) {
                $priorityModels[] = $candidate;
            }
        }
        if (!$priorityModels) {
            $priorityModels = ['gpt-6-luna', 'gpt-5.4-mini', 'gpt-4o-mini'];
        }
        $this->settings['model_priorities'] = $priorityModels;
        $this->settings['default_model'] = $priorityModels[0];
        $this->applyOverrides($overrides);
        // The model saved in the admin dashboard is authoritative for every text-AI task.
        // Per-feature defaults/overrides must never silently replace the global selection.
        if (!empty($this->settings['model_priorities'][0])) {
            $this->settings['default_model'] = $this->settings['model_priorities'][0];
        }
    }

    private function applyOverrides(array $overrides)
    {
        foreach ($overrides as $key => $value) {
            if ($key === 'providers' && is_array($value)) {
                foreach ($value as $name => $providerSettings) {
                    if (is_array($providerSettings) && isset($this->settings['providers'][$name])) {
                        $this->settings['providers'][$name] = array_merge($this->settings['providers'][$name], $providerSettings);
                    } else {
                        $this->settings['providers'][$name] = $providerSettings;
                    }
                }
            } elseif (array_key_exists($key, $this->settings)) {
                $this->settings[$key] = $value;
            }
        }
        $this->settings['max_retries'] = max(0, min((int) $this->settings['max_retries'], 3));
        $this->settings['timeout'] = max(5, min((int) $this->settings['timeout'], 180));
    }

    public function get($key, $default = null)
    {
        return array_key_exists($key, $this->settings) ? $this->settings[$key] : $default;
    }

    public function getProvider($name)
    {
        $name = strtolower(trim((string) $name));
        return isset($this->settings['providers'][$name]) ? $this->settings['providers'][$name] : null;
    }

    public function getProviderApiKey($name)
    {
        $provider = $this->getProvider($name);
        if (!is_array($provider) || empty($provider['enabled'])) {
            return null;
        }
        try {
            require_once dirname(__DIR__, 3) . '/app/secret_store.php';
            $secretName = $name === 'openai' ? 'openai_api_key' : $name . '_api_key';
            $savedKey = app_secret_get($secretName);
            return trim($savedKey) !== '' ? trim($savedKey) : null;
        } catch (Throwable $e) {
            error_log('[AI provider secret] ' . $e->getMessage());
            return null;
        }
    }

    public function all()
    {
        return $this->settings;
    }
}