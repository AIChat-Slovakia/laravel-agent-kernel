<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * LiteLLM 429 — the per-key RPM/TPM/parallel caps tripped (services.litellm
 * default_rpm/default_tpm/default_parallel). Transient by design.
 */
final class LlmRateLimitedException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Your agent is sending requests too quickly — give it a moment and try again.');
    }
}
