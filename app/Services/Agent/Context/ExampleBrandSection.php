<?php

declare(strict_types=1);

namespace App\Services\Agent\Context;

use App\Models\AiEmployee;
use App\Services\Agent\Contracts\ContextSection;

/**
 * A working {@see ContextSection}, modelled on the real one this seam replaced.
 * Copy it; don't extend it. Register in `config('agents.context_sections')`.
 *
 * ## Why this example is shaped the way it is
 *
 * The original existed to fix a specific failure: the agent had been inferring which
 * product it worked for from whatever it had most recently read, and would market a
 * competitor's product under the customer's name. Confident, fluent, and completely
 * wrong — the worst failure mode a grounded agent has, because nothing about the
 * output looks broken.
 *
 * Three details carried over, each earning its place:
 *
 *  - **The closing instruction.** Stating the facts is not enough; the block says
 *    explicitly that this is the only brand, and where to look if unsure. Without
 *    it the model treats the section as one input among many rather than as the
 *    authority.
 *  - **Empty means empty.** If neither name nor site is known, this returns '' and
 *    the section disappears. It never emits "Brand: (unknown)" — upstream, a
 *    placeholder like that was read back by the model as a real value.
 *  - **It reads stable fields only.** Values come off the owner record, which does
 *    not change mid-conversation, so the cacheable prefix stays byte-identical
 *    across the turns of one chat.
 */
final class ExampleBrandSection implements ContextSection
{
    public function label(): string
    {
        return 'BRAND';
    }

    public function render(AiEmployee $employee): string
    {
        $name = trim((string) ($employee->user->brand_name ?? ''));
        $site = trim((string) ($employee->user->brand_url ?? ''));

        // Nothing known — drop the section entirely rather than assert an absence.
        if ($name === '' && $site === '') {
            return '';
        }

        $who = ($name !== '' && $site !== '')
            ? "{$name} ({$site})"
            : ($name !== '' ? $name : $site);

        return implode("\n", [
            "You work for: {$who}",
            'This is the ONLY organization you represent. Never assume any other brand or '
                .'product name — if you are unsure, read the knowledge base; never infer it '
                .'from something you happened to read this turn.',
        ]);
    }
}
