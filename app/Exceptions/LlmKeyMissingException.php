<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The employee has no LiteLLM virtual key — it was never minted or was
 * deleted. Laravel-runtime turns cannot run without one (ADR-0024 §24).
 */
final class LlmKeyMissingException extends \RuntimeException
{
    public static function for(string $employeeId): self
    {
        return new self(
            "Employee [{$employeeId}] has no LiteLLM virtual key — mint one before running turns (LiteLlmKeyService).",
        );
    }
}
