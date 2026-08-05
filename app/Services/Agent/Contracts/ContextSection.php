<?php

declare(strict_types=1);

namespace App\Services\Agent\Contracts;

use App\Models\AiEmployee;

/**
 * A domain-specific block injected into the agent's system prompt, so a host app can
 * ground its agent in its own data without editing {@see \App\Services\Agent\ContextBuilder}.
 *
 * Register implementations in `config('agents.context_sections')`. They render in
 * declared order, immediately after SOUL and before IDENTITY — inside the
 * squeeze-protected head of the prompt, because domain grounding that gets trimmed
 * under budget pressure is worse than useless: the agent keeps its instructions and
 * loses the facts they refer to.
 *
 * ## Two rules
 *
 * 1. **Be stable across a conversation's turns.** The prefix is byte-stable so the
 *    provider can cache it. A section whose output changes every turn silently
 *    destroys that caching for the whole prompt, and you will see it as cost, not as
 *    a bug. Read from something that doesn't move mid-conversation.
 *
 * 2. **Return `''` when you know nothing.** The builder drops empty sections
 *    entirely. Do not emit a placeholder like "(unknown)" — a model reads that as a
 *    fact about the world rather than an absence of one, and will reason from it.
 *
 * Upstream, this seam was a hard-coded block that read the tenant's brand out of
 * its knowledge base and told the agent "this is the ONLY brand you represent" —
 * added because the agent had been picking up a competitor's name and marketing
 * that instead. That is the shape this is for: the one or two facts that, if the
 * agent guesses them, make every answer confidently wrong.
 */
interface ContextSection
{
    /** The section heading, upper-case by convention (e.g. 'BRAND'). */
    public function label(): string;

    /** The section body, or '' to omit the section entirely. */
    public function render(AiEmployee $employee): string;
}
