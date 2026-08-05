<?php

declare(strict_types=1);

namespace App\Services\AgentTools\Support;

/**
 * The large-text tier of the leanness contract (ENG-695 / ENG-700): the third
 * tier beyond keep / offload-one-way. A body a tool may need to act on is
 * projected to a labeled {preview, chars, full_via} above a size threshold, and
 * rides whole below it. The model drills down by COPYING the pre-filled
 * `full_via` breadcrumb — a re-callable of the tool's OWN action with an offset
 * baked in — paged under the 32 KB capResult backstop so the cap never fires and
 * the model does no byte arithmetic. No storage, no LLM: previews are
 * structural/format-aware and always labeled, so nothing is ever silently cut.
 */
final class LargeTextProjection
{
    /** Bodies at or under this ride whole; above it, they project to a preview. */
    public const PREVIEW_THRESHOLD_BYTES = 6000;

    /** Byte budget for a structural-head preview when no upstream summary exists. */
    public const STRUCTURAL_HEAD_BYTES = 1500;

    /**
     * Bytes of body per drill-down page. Sized to sit UNDER the 32 KB capResult
     * backstop (config agents.limits.max_tool_result_bytes) even once wrapped in
     * the tool's result envelope — so paging never trips the last-resort cap.
     */
    public const FULL_PAGE_BYTES = 24000;

    /** Preview extraction strategies, chosen by the calling tool's body format. */
    public const FORMAT_TEXT = 'text';

    public const FORMAT_MARKDOWN = 'markdown';

    public const FORMAT_HTML = 'html';

    /**
     * Single-read projection of a body field.
     *
     * Returns null when the body is small enough to ride whole (the caller keeps
     * it inline), or the {preview, chars, full_via} projection when it is too
     * large — `full_via` is the breadcrumb to fetch the first full page.
     *
     * @param  callable(int $offset): mixed  $fullViaBuilder  builds the re-callable breadcrumb for a byte offset
     * @param  string|null  $upstreamPreview  a short upstream summary (Gmail snippet, Outlook bodyPreview) used verbatim when present
     * @param  string  $format  one of the FORMAT_* strategies for building a structural preview
     * @return array<string, mixed>|null
     */
    public static function project(string $body, callable $fullViaBuilder, ?string $upstreamPreview = null, string $format = self::FORMAT_TEXT): ?array
    {
        if (strlen($body) <= self::PREVIEW_THRESHOLD_BYTES) {
            return null;
        }

        return [
            'preview' => self::buildPreview($body, $upstreamPreview, $format),
            'chars' => mb_strlen($body),
            'full_via' => $fullViaBuilder(0),
        ];
    }

    /**
     * A labeled, LLM-free preview: the tool's own upstream summary when it has
     * one (already a faithful short form), else a format-aware structural preview
     * — a heading outline for markdown, a text lede for HTML, a head otherwise.
     */
    public static function buildPreview(string $body, ?string $upstreamPreview = null, string $format = self::FORMAT_TEXT): string
    {
        if ($upstreamPreview !== null && trim($upstreamPreview) !== '') {
            return trim($upstreamPreview);
        }

        return match ($format) {
            self::FORMAT_MARKDOWN => self::markdownOutline($body),
            self::FORMAT_HTML => self::htmlLede($body),
            default => self::structuralHead($body),
        };
    }

    /**
     * An HTML lede: script/style blocks removed, tags stripped, whitespace
     * collapsed, then a labeled head — the readable opening of the page instead
     * of a byte-for-byte head full of markup. No LLM.
     */
    private static function htmlLede(string $body): string
    {
        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $body) ?? $body;
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($text)));

        if ($text === '') {
            return self::structuralHead($body);
        }

        return self::structuralHead($text);
    }

    /**
     * One drill-down page of a full body: a bounded window starting at $offset,
     * plus `remaining_bytes` and the NEXT `full_via` (its offset pre-bumped) — or
     * `full_via: null` once the body is exhausted. The offset is a BYTE offset;
     * the window is sized under the backstop so the cap never fires and the model
     * copies the next breadcrumb without doing any byte arithmetic itself.
     *
     * @param  callable(int $nextOffset): mixed  $fullViaBuilder
     * @return array<string, mixed>
     */
    public static function page(string $body, int $offset, callable $fullViaBuilder): array
    {
        $total = strlen($body);
        $offset = max(0, $offset);
        $slice = mb_strcut($body, $offset, self::FULL_PAGE_BYTES);
        $consumedEnd = $offset + strlen($slice);
        $remaining = max(0, $total - $consumedEnd);

        return [
            'text' => $slice,
            'chars' => mb_strlen($body),
            'offset' => $offset,
            'remaining_bytes' => $remaining,
            'full_via' => $remaining > 0 ? $fullViaBuilder($consumedEnd) : null,
        ];
    }

    /**
     * A markdown heading outline: the document's shape (its ATX headings) rather
     * than its first bytes — a far higher-signal preview for a long doc. Falls
     * back to a structural head when the body carries no headings.
     */
    private static function markdownOutline(string $body): string
    {
        $headings = [];
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            if (preg_match('/^\s{0,3}#{1,6}\s+\S/', $line)) {
                $headings[] = trim($line);
            }
        }

        if ($headings === []) {
            return self::structuralHead($body);
        }

        $total = mb_strlen($body);

        return implode("\n", $headings)
            ."\n\n…[preview — outline of ".count($headings)." headings from {$total} chars; copy full_via to read the body]";
    }

    /**
     * A labeled structural head: the first slice of the body plus an honest
     * omission marker so the preview never reads as the whole thing. No LLM.
     */
    private static function structuralHead(string $body): string
    {
        $head = mb_strcut($body, 0, self::STRUCTURAL_HEAD_BYTES);
        $shown = mb_strlen($head);
        $total = mb_strlen($body);

        return rtrim($head)."\n\n…[preview — {$shown} of {$total} chars shown; copy full_via to read the rest]";
    }
}
