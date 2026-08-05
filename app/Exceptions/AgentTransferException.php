<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

final class AgentTransferException extends Exception
{
    public static function sameAccount(string $email): self
    {
        return new self("Agent already belongs to '{$email}'.");
    }

    public static function retiredRuntime(string $agentId, string $runtime): self
    {
        return new self("Agent '{$agentId}' is on the retired '{$runtime}' runtime and cannot be transferred.");
    }
}
