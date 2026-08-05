<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Folds the dashes models reach for into a plain ASCII hyphen.
 *
 * Every LLM in the fleet writes em dashes ("this — that") and en-dash ranges
 * ("3–5 posts") unprompted, and it reads as machine-written in the copy users
 * publish. Prompt-side bans don't hold (ItemDescriptionService asked for
 * "No em dashes" and still got them), so this is applied to the output instead.
 *
 * Called at each LLM client's decode point — the last place the model's own
 * words exist before the app treats them as data:
 *
 *   - {@see normalize()} for plain-text output (chat deltas, the `raw` string a
 *     client hands back when JSON-mode output won't parse).
 *   - {@see deep()} for a decoded JSON payload.
 *
 * Why deep() exists and folding the raw response body is NOT enough: in JSON
 * mode a model may emit its dash as a backslash-u escape rather than the literal
 * character, and an escape is invisible to a string replace over the serialized
 * body — it only becomes a dash once json_decode runs. Folding the raw text
 * alone left every JSON-mode caller unprotected against that. Folding the
 * decoded structure catches both spellings.
 *
 * deep() rewrites string VALUES only, never array keys: a key is a schema
 * field name, and renaming one would break the caller reading it.
 *
 * Write-time only. Rows generated before this shipped keep their dashes.
 */
final class Dashes
{
    /** U+2014 EM DASH, U+2013 EN DASH. */
    private const FOLDED = ["\u{2014}", "\u{2013}"];

    public static function normalize(string $text): string
    {
        return str_replace(self::FOLDED, '-', $text);
    }

    /**
     * Fold every string value in a decoded payload, at any depth. Non-string
     * scalars, null, and objects pass through untouched.
     */
    public static function deep(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::normalize($value);
        }

        if (is_array($value)) {
            return array_map(static fn (mixed $v): mixed => self::deep($v), $value);
        }

        return $value;
    }
}
