<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ApiKeyValidator
{
    /**
     * Validate an API key for the specified provider.
     *
     * @param  string  $provider  The API provider (openai, anthropic, etc.)
     * @param  string  $key  The API key to validate
     * @return bool True if the key is valid and can make API calls
     */
    public function validate(string $provider, string $key): bool
    {
        return match ($provider) {
            'openai' => $this->validateOpenAI($key),
            'anthropic' => $this->validateAnthropic($key),
            default => false,
        };
    }

    /**
     * Fetch available models for a provider using the user's API key.
     *
     * @param  string  $provider  The API provider
     * @param  string  $key  The API key
     * @return array<int, array{id: string, name: string, provider: string}>
     */
    public function fetchModels(string $provider, string $key): array
    {
        return match ($provider) {
            'openai' => $this->fetchOpenAIModels($key),
            'anthropic' => $this->fetchAnthropicModels($key),
            default => [],
        };
    }

    /**
     * Fetch available models from OpenAI /v1/models endpoint.
     *
     * @return array<int, array{id: string, name: string, provider: string}>
     */
    private function fetchOpenAIModels(string $key): array
    {
        try {
            $response = Http::withToken($key)
                ->timeout(10)
                ->get('https://api.openai.com/v1/models');

            if (! $response->successful()) {
                return [];
            }

            $models = collect($response->json('data', []))
                ->pluck('id')
                ->filter(fn (string $id) => $this->isUsefulModel($id, 'openai'))
                ->map(fn (string $id) => [
                    'id' => $id,
                    'name' => $this->formatModelName($id),
                    'provider' => 'openai',
                ])
                ->sortBy('name')
                ->values()
                ->all();

            return $models;
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch OpenAI models', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Return known Anthropic models (Anthropic doesn't have a public /models endpoint).
     *
     * @return array<int, array{id: string, name: string, provider: string}>
     */
    private function fetchAnthropicModels(string $key): array
    {
        // Anthropic doesn't expose a models list endpoint, so we return known models
        // We verify the key is valid first
        if (! $this->validateAnthropic($key)) {
            return [];
        }

        return [
            ['id' => 'claude-opus-4', 'name' => 'Claude Opus 4', 'provider' => 'anthropic'],
            ['id' => 'claude-sonnet-4', 'name' => 'Claude Sonnet 4', 'provider' => 'anthropic'],
            ['id' => 'claude-haiku-3.5', 'name' => 'Claude Haiku 3.5', 'provider' => 'anthropic'],
        ];
    }

    /**
     * Filter out internal/embedding/whisper models — only keep chat-capable ones.
     */
    private function isUsefulModel(string $id, string $provider): bool
    {
        if ($provider !== 'openai') {
            return true;
        }

        // Include GPT, o-series reasoning models
        $patterns = [
            '/^gpt-/',
            '/^o[0-9]/',
            '/^chatgpt-/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $id)) {
                // Exclude known non-chat variants
                if (str_contains($id, 'instruct') || str_contains($id, 'realtime') || str_contains($id, 'audio') || str_contains($id, 'tts') || str_contains($id, 'whisper') || str_contains($id, 'embedding') || str_contains($id, 'search') || str_contains($id, 'davinci') || str_contains($id, 'babbage')) {
                    return false;
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Format a model ID into a human-readable name.
     */
    private function formatModelName(string $id): string
    {
        // Common formatting rules
        $name = str_replace('-', ' ', $id);
        $name = ucwords($name);

        // Fix specific patterns
        $name = (string) preg_replace('/^Gpt /', 'GPT-', $name);
        $name = str_replace('4o', '4o', $name);
        $name = (string) preg_replace('/^O(\d)/', 'o$1', $name);
        $name = (string) preg_replace('/^Chatgpt/', 'ChatGPT', $name);

        return $name;
    }

    /**
     * Validate an OpenAI API key by attempting to list models.
     *
     * @param  string  $key  The OpenAI API key
     * @return bool True if the key can successfully authenticate with OpenAI
     */
    public function validateOpenAI(string $key): bool
    {
        try {
            $response = Http::withToken($key)
                ->timeout(10)
                ->get('https://api.openai.com/v1/models', ['limit' => 1]);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning('OpenAI key validation failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Validate an Anthropic API key by attempting a minimal message request.
     *
     * @param  string  $key  The Anthropic API key
     * @return bool True if the key can successfully authenticate with Anthropic (not 401/403)
     */
    public function validateAnthropic(string $key): bool
    {
        try {
            $response = Http::withHeaders([
                'x-api-key' => $key,
                'anthropic-version' => '2023-06-01',
            ])
                ->timeout(10)
                ->post('https://api.anthropic.com/v1/messages', [
                    'model' => 'claude-sonnet-4-20250514',
                    'max_tokens' => 1,
                    'messages' => [['role' => 'user', 'content' => 'Hi']],
                ]);

            // 200 = valid, 401 = invalid key, anything else we check
            return $response->status() !== 401 && $response->status() !== 403;
        } catch (\Throwable $e) {
            Log::warning('Anthropic key validation failed', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
