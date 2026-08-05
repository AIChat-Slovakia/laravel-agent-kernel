<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Failure surface for LiteLlmKeyService. Carries the upstream HTTP status
 * so callers can branch on auth (401/403) vs. transient (5xx/timeout) vs.
 * already-gone (404 — treated as success by delete()).
 *
 * Never embed the master key or the per-agent virtual key in the message —
 * exception strings end up in logs and Sentry.
 */
final class LiteLlmKeyException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?string $endpoint = null,
        ?Throwable $cause = null,
    ) {
        parent::__construct($message, 0, $cause);
    }

    public static function mintFailed(int $status, string $body): self
    {
        return new self(
            "LiteLLM key mint failed (HTTP {$status}): ".self::truncate($body),
            httpStatus: $status,
            endpoint: '/key/generate',
        );
    }

    public static function deleteFailed(int $status, string $body): self
    {
        return new self(
            "LiteLLM key delete failed (HTTP {$status}): ".self::truncate($body),
            httpStatus: $status,
            endpoint: '/key/delete',
        );
    }

    public static function operationFailed(string $endpoint, int $status, string $body): self
    {
        return new self(
            "LiteLLM {$endpoint} failed (HTTP {$status}): ".self::truncate($body),
            httpStatus: $status,
            endpoint: $endpoint,
        );
    }

    /**
     * The proxy never answered — a connect or read timeout rather than a reply.
     *
     * Takes the transport exception, not its message, so the cause cannot be
     * dropped on the way through (ENG-1003): `Reliable::isTransient()` classifies
     * over the cause chain, and this is the one factory whose failure is transient
     * by definition. `httpStatus` stays null because there was no response — the
     * "transient (5xx/timeout)" branch this class advertises reads the chain now,
     * not the status.
     */
    public static function unreachable(string $endpoint, Throwable $cause): self
    {
        return new self(
            "LiteLLM {$endpoint} unreachable: {$cause->getMessage()}",
            httpStatus: null,
            endpoint: $endpoint,
            cause: $cause,
        );
    }

    private static function truncate(string $body): string
    {
        return mb_strlen($body) > 200 ? mb_substr($body, 0, 200).'…' : $body;
    }
}
