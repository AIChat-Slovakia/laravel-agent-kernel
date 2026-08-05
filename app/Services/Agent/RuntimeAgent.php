<?php

declare(strict_types=1);

namespace App\Services\Agent;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

/**
 * The in-process employee agent (ADR-0024 §1): instructions come from
 * ContextBuilder, history from chat_messages (app-owned — deliberately NOT
 * RemembersConversations, ADR §8), tools from the per-agent registry (R3;
 * the loop tolerates zero tools until then).
 *
 * One named class rather than Laravel\Ai\agent(): the fake/testing story
 * (RuntimeAgent::fake()) and the queued path both key on the class name.
 */
final class RuntimeAgent implements Agent, Conversational, HasTools
{
    use Promptable;

    /**
     * @param  list<\Laravel\Ai\Messages\Message>  $history
     * @param  list<\Laravel\Ai\Contracts\Tool>  $tools
     */
    public function __construct(
        private readonly string $instructions = '',
        private readonly array $history = [],
        private readonly array $tools = [],
        private readonly ?int $maxSteps = null,
    ) {}

    /**
     * SDK-side step ceiling (belt to the runner's own visible-failure
     * counter — the SDK stops gracefully, the runner throws first).
     */
    public function maxSteps(): ?int
    {
        return $this->maxSteps;
    }

    public function instructions(): string
    {
        return $this->instructions;
    }

    public function messages(): iterable
    {
        return $this->history;
    }

    public function tools(): iterable
    {
        return $this->tools;
    }
}
