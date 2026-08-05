<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Best-effort phone normalization for the optional onboarding phone field.
 *
 * The guiding rule is "never block the user over a phone value". We take the
 * country dial code the user picked plus whatever they typed, and try to produce
 * a clean E.164-ish string ("+15551234567"). If the result looks unusable we
 * fall back to storing a trimmed raw string rather than rejecting — the only way
 * this returns nothing is when the user typed no digits at all.
 */
final class PhoneNumber
{
    /** E.164 allows at most 15 digits; a real subscriber number has at least a few. */
    private const MIN_DIGITS = 7;

    private const MAX_DIGITS = 15;

    /**
     * Normalize a picked dial code + typed number into an E.164-ish string.
     *
     * Returns null when nothing usable was entered (no digits in the number).
     */
    public static function normalize(?string $dialCode, ?string $number): ?string
    {
        $nationalDigits = self::digits($number);

        // Nothing typed — the field was left blank.
        if ($nationalDigits === '') {
            return null;
        }

        // Drop a single leading trunk-prefix zero ("07911…" → "7911…") so it
        // isn't doubled onto the country code.
        if (str_starts_with($nationalDigits, '0')) {
            $nationalDigits = substr($nationalDigits, 1);
        }

        $dialDigits = self::digits($dialCode);
        $candidate = '+'.$dialDigits.$nationalDigits;

        $total = strlen($dialDigits) + strlen($nationalDigits);
        if ($total >= self::MIN_DIGITS && $total <= self::MAX_DIGITS) {
            return $candidate;
        }

        // Couldn't cleanly normalize (too short/long) — keep what the user gave
        // us verbatim rather than losing it. Prefix the dial code when present.
        $raw = trim((string) $dialCode).' '.trim((string) $number);

        return trim($raw);
    }

    /** Strip everything but ASCII digits. */
    private static function digits(?string $value): string
    {
        return preg_replace('/\D+/', '', (string) $value) ?? '';
    }
}
