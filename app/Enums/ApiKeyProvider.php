<?php

declare(strict_types=1);

namespace App\Enums;

enum ApiKeyProvider: string
{
    case OPENAI = 'openai';
    case ANTHROPIC = 'anthropic';
    case DEEPSEEK = 'deepseek';
    case QWEN = 'qwen';
    case GEMINI = 'gemini';
    case LITELLM = 'litellm';

    /**
     * Get a human-readable label for the provider.
     */
    public function label(): string
    {
        return match ($this) {
            self::OPENAI => 'OpenAI',
            self::ANTHROPIC => 'Anthropic',
            self::DEEPSEEK => 'DeepSeek',
            self::QWEN => 'Qwen',
            self::GEMINI => 'Google Gemini',
            self::LITELLM => 'LiteLLM',
        };
    }

    /**
     * Get the API endpoint for the provider.
     */
    public function endpoint(): string
    {
        return match ($this) {
            self::OPENAI => 'https://api.openai.com',
            self::ANTHROPIC => 'https://api.anthropic.com',
            self::DEEPSEEK => 'https://api.deepseek.com',
            self::QWEN => 'https://dashscope-intl.aliyuncs.com/compatible-mode/v1',
            self::GEMINI => 'https://generativelanguage.googleapis.com/v1beta',
            self::LITELLM => 'https://lite-llm.on-forge.com',
        };
    }

    /**
     * Get the expected key format for the provider.
     */
    public function keyFormat(): string
    {
        return match ($this) {
            self::OPENAI => 'sk-...',
            self::ANTHROPIC => 'sk-ant-...',
            self::DEEPSEEK => 'sk-...',
            self::QWEN => 'sk-...',
            self::GEMINI => 'AIza...',
            self::LITELLM => 'sk-...',
        };
    }

    /**
     * Get CSS icon class for the provider.
     */
    public function iconClass(): string
    {
        return match ($this) {
            self::OPENAI => 'text-green-500',
            self::ANTHROPIC => 'text-orange-500',
            self::DEEPSEEK => 'text-blue-500',
            self::QWEN => 'text-purple-500',
            self::GEMINI => 'text-sky-500',
            self::LITELLM => 'text-indigo-500',
        };
    }

    /**
     * Check if this provider requires special validation.
     */
    public function requiresSpecialValidation(): bool
    {
        return match ($this) {
            self::OPENAI => false,
            self::ANTHROPIC => false,
            self::DEEPSEEK => true, // May need special handling
            self::QWEN => false,
            self::GEMINI => false,
            self::LITELLM => false,
        };
    }

    /**
     * Get all providers as an array of values.
     *
     * @return array<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Get all providers as a comma-separated string for validation.
     */
    public static function validationString(): string
    {
        return implode(',', self::values());
    }
}
