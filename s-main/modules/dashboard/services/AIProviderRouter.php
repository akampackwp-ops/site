<?php

require_once __DIR__ . '/AIProviderInterface.php';

final class AIProviderRouter
{
    private $providers = [];
    private $defaultProvider;
    private $defaultModel;
    private $maxRetries;
    private $modelPriorities = [];

    public function __construct($defaultProvider = 'openai', $maxRetries = 2, $defaultModel = 'gpt-6-luna', array $modelPriorities = [])
    {
        $this->defaultProvider = strtolower(trim((string) $defaultProvider));
        $this->defaultModel = trim((string) $defaultModel);
        $this->maxRetries = max(0, min((int) $maxRetries, 3));
        $this->modelPriorities = array_values(array_unique(array_filter(array_map('trim', $modelPriorities))));
        if (!$this->modelPriorities) {
            $this->modelPriorities = [$this->defaultModel];
        }
        $this->defaultModel = $this->modelPriorities[0];
    }

    public function registerProvider(AIProviderInterface $provider)
    {
        $name = strtolower(trim($provider->getName()));
        if ($name === '') {
            throw new InvalidArgumentException('Provider name cannot be empty.');
        }
        $this->providers[$name] = $provider;
        return $this;
    }

    public function setDefaultProvider($providerName)
    {
        $providerName = strtolower(trim((string) $providerName));
        if (!isset($this->providers[$providerName])) {
            throw new RuntimeException('Provider is not registered: ' . $providerName);
        }
        $this->defaultProvider = $providerName;
        return $this;
    }

    public function setDefaultModel($model)
    {
        $model = trim((string) $model);
        if ($model === '') {
            throw new InvalidArgumentException('Default model cannot be empty.');
        }
        $this->defaultModel = $model;
        return $this;
    }

    public function getAvailableProviders()
    {
        return array_keys($this->providers);
    }

    public function getStatus()
    {
        $status = [];
        foreach ($this->providers as $name => $provider) {
            $status[$name] = [
                'registered' => true,
                'name' => $provider->getName(),
                'is_default' => ($name === $this->defaultProvider)
            ];
        }
        return $status;
    }

    public function generate(array $messages, array $options = [])
    {
        if (empty($messages)) {
            throw new InvalidArgumentException('Messages cannot be empty.');
        }
        $providerName = isset($options['provider']) ? strtolower(trim((string) $options['provider'])) : $this->defaultProvider;
        if (!isset($this->providers[$providerName])) {
            throw new RuntimeException('Provider is not registered: ' . $providerName);
        }
        unset($options['provider']);
        $requestedModel = isset($options['model']) ? trim((string) $options['model']) : '';
        unset($options['model']);
        $singleAttempt = !empty($options['single_attempt']);
        unset($options['single_attempt']);
        if ($requestedModel !== '') {
            $modelsToTry = [$requestedModel];
        } else {
            $modelsToTry = $singleAttempt ? array_slice($this->modelPriorities, 0, 1) : $this->modelPriorities;
        }
        // Try the configured models in priority order. Only fail over for availability/network errors.
        $lastError = null;
        $attemptedModels = [];
        foreach ($modelsToTry as $model) {
            $attemptedModels[] = $model;
            $modelOptions = $options;
            $modelOptions['model'] = $model;

            $normalizedModel = strtolower($model);
            if (preg_match('/^gpt-(?:6(?:[.-]|$)|5\\.6(?:-|$))/', $normalizedModel)) {
                if (!isset($modelOptions['reasoning_effort']) || trim((string) $modelOptions['reasoning_effort']) === '') {
                    $modelOptions['reasoning_effort'] = 'medium';
                }
                if (strtolower((string) $modelOptions['reasoning_effort']) !== 'none') {
                    unset($modelOptions['temperature'], $modelOptions['top_p'], $modelOptions['top_logprobs'], $modelOptions['logprobs']);
                }
            }

            $retryDelays = $singleAttempt ? [] : [2, 4, 8, 15];
            $modelResult = null;
            for ($retryIndex = 0; $retryIndex <= count($retryDelays); $retryIndex++) {
                try {
                    $modelResult = $this->providers[$providerName]->generate($messages, $modelOptions);
                    if (is_array($modelResult) && strtolower(trim((string) ($modelResult['finish_reason'] ?? ''))) === 'length') {
                        throw new RuntimeException('Provider response was truncated; finish_reason=length; model=' . $model);
                    }
                    if (!is_array($modelResult) || !isset($modelResult['content']) || trim((string) $modelResult['content']) === '') {
                        throw new RuntimeException('Provider returned an empty result for model ' . $model);
                    }
                    break;
                } catch (Throwable $e) {
                    $lastError = $e;
                    if ($this->isRetryable($e) && $retryIndex < count($retryDelays)) {
                        $delay = $retryDelays[$retryIndex];
                        error_log('[AI retry] model=' . $model . ' attempt=' . ($retryIndex + 1) . ' wait=' . $delay . 's error=' . $e->getMessage());
                        usleep($delay * 1000000);
                        continue;
                    }
                    if ($this->isRetryable($e) || $this->isConnectionFailure($e)) {
                        throw new RuntimeException(
                            'AI_CONNECTION_UNAVAILABLE: اتصال موقتاً برقرار نیست؛ درخواست برای همان مدل پس از تلاش مجدد ناموفق شد و باید از صف دوباره اجرا شود.',
                            0,
                            $e
                        );
                    }
                    if ($this->isModelUnavailable($e)) {
                        if ($singleAttempt) throw $e;
                        error_log('[AI model fallback] ' . $model . ' unavailable: ' . $e->getMessage());
                        continue 2;
                    }
                    throw $e;
                }
            }
            if (!is_array($modelResult) || !isset($modelResult['content']) || trim((string) $modelResult['content']) === '') {
                throw new RuntimeException($singleAttempt ? 'AI_CONNECTION_UNAVAILABLE: مدل در یک درخواست پاسخ قابل استفاده نداد.' : 'AI_CONNECTION_UNAVAILABLE: مدل پس از تلاش‌های مجدد پاسخ قابل استفاده نداد.', 0, $lastError);
            }
            $result = $modelResult;
            $result['provider'] = $providerName;
            $result['model'] = $result['model'] ?? $model;
            $result['attempts'] = count($attemptedModels);
            $result['fallback_used'] = count($attemptedModels) > 1;
            $result['attempted_models'] = $attemptedModels;
            return $result;
        }

        if ($lastError && $this->isConnectionFailure($lastError)) {
            throw new RuntimeException(
                'AI_CONNECTION_UNAVAILABLE: در حال حاضر اتصال به سرویس هوش مصنوعی برقرار نیست. هیچ خروجی تولید نشد؛ لطفاً چند دقیقه دیگر دوباره تلاش کنید.',
                0,
                $lastError
            );
        }
        throw new RuntimeException(
            'AI_CONNECTION_UNAVAILABLE: در حال حاضر هیچ‌یک از مدل‌های اولویت‌بندی‌شده هوش مصنوعی پاسخ‌گو نیستند. هیچ خروجی ناقصی ثبت نشد؛ چند دقیقه دیگر دوباره تلاش کنید. (' . implode(', ', $attemptedModels) . ')',
            0,
            $lastError
        );
    }

    private function isModelUnavailable(Throwable $e)
    {
        if ($this->isConnectionFailure($e)) return true;
        $message = strtolower($e->getMessage());
        if (preg_match('/openai api error \\((404|408|409|425|429|500|502|503|504)\\)/i', $message)) return true;
        foreach (['model_not_found', 'model is not available', 'model unavailable', 'temporarily unavailable', 'overloaded', 'rate limit', 'finish_reason=length', 'did not contain text content', 'returned an empty result'] as $phrase) {
            if (strpos($message, $phrase) !== false) return true;
        }
        return false;
    }

    private function isConnectionFailure(Throwable $e)
    {
        $message = strtolower($e->getMessage());
        foreach (['connection failed', 'timed out', 'timeout', 'could not resolve host', 'could not connect', 'failed to connect', 'network is unreachable', 'connection refused', 'no route to host'] as $phrase) {
            if (strpos($message, $phrase) !== false) {
                return true;
            }
        }
        return false;
    }

    private function isRetryable(Throwable $e)
    {
        if ($this->isConnectionFailure($e)) return true;
        $message = strtolower($e->getMessage());
        return (bool) preg_match('/openai api error \\((408|409|425|429|500|502|503|504)\\)/i', $message);
    }
}
