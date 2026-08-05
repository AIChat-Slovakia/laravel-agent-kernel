<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;

/**
 * The ONE reader of which models a given user may choose (ENG-890).
 *
 * Locked decision 3 of the Codex-seat migration is **hide in the UI, keep the
 * plumbing**: the platform runs on one pinned model, but every other model stays
 * in `config/billing.php`, in the per-agent LiteLLM key allowlist and in the
 * pricing map — so an agent can still be moved off the seat when it throttles.
 * This class is where "customers stop choosing" is expressed.
 *
 * Why one class rather than a filter in the controller plus a rule in each
 * FormRequest: the page and the validator must narrow together. Two readers of
 * the pinned model drift, and then the page offers what the validator rejects —
 * a failure mode this repo has already paid for.
 *
 * The admin branch is not a convenience. Keeping the other models configured but
 * unreachable would be a retained capability with no operator path, i.e. an
 * inert seam: before this, no admin route and no artisan command could flip an
 * agent onto a hidden model. Admins keep the full picker, so the escape hatch is
 * exercised through the same code customers use.
 */
final class SelectableModels
{
    /**
     * The models to offer $user, in `config('billing.models')` order.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function forUser(?User $user): array
    {
        /** @var array<int, array<string, mixed>> $models */
        $models = (array) config('billing.models', []);

        if ($user?->is_admin) {
            return array_values($models);
        }

        $pinned = (string) config('agents.default_model');

        $offered = array_values(array_filter(
            $models,
            fn (array $model): bool => ($model['id'] ?? null) === $pinned,
        ));

        // A pin that matches nothing in billing.models would otherwise hand every
        // surface an EMPTY picker and make the validator reject every value —
        // a misconfiguration that looks like a broken page. Fall back to the
        // full list so the platform stays usable, loudly wrong rather than
        // silently dead. PinnedModelPickerTest asserts the pin does resolve.
        return $offered !== [] ? $offered : array_values($models);
    }

    /**
     * Just the ids — what `Rule::in()` needs.
     *
     * @return array<int, string>
     */
    public static function idsForUser(?User $user): array
    {
        return array_values(array_map(
            static fn (array $model): string => (string) $model['id'],
            self::forUser($user),
        ));
    }
}
