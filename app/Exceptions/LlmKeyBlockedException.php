<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * LiteLLM refused the employee's virtual key with 401 "Key is blocked" —
 * the per-key budget backstop tripped (see services.litellm
 * default_daily_budget). User-legible: the agent is out of LLM budget, not
 * broken; the daily window or a top-up unblocks it.
 */
final class LlmKeyBlockedException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'Your agent hit its daily LLM budget cap and is paused until the window resets. '
            .'Top up credits or raise the cap to resume.',
        );
    }
}
