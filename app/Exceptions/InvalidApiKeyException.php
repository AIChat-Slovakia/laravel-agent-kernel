<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

final class InvalidApiKeyException extends Exception
{
    public static function validationFailed(string $provider, string $reason): self
    {
        return new self("API key validation failed for {$provider}: {$reason}");
    }

    public static function keyNotFound(string $provider): self
    {
        return new self("No API key found for provider: {$provider}");
    }

    public static function providerNotSupported(string $provider): self
    {
        return new self("Provider '{$provider}' is not supported.");
    }

    public static function keyExpired(string $provider): self
    {
        return new self("API key for {$provider} has expired or been revoked.");
    }

    public static function quotaExceeded(string $provider): self
    {
        return new self("API quota exceeded for {$provider}. Please check your usage limits.");
    }

    public static function permissionDenied(string $provider): self
    {
        return new self("API key for {$provider} lacks required permissions.");
    }

    public static function rateLimited(string $provider): self
    {
        return new self("Rate limit exceeded for {$provider} API. Please try again later.");
    }

    public static function networkError(string $provider, string $reason): self
    {
        return new self("Network error while validating {$provider} API key: {$reason}");
    }

    public static function from(string $message): self
    {
        return new self($message);
    }
}
