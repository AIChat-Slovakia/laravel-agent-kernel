<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Lightweight, DOM-free HTML → readable text pass (ENG-750): pull the <title>,
 * drop the non-content elements (script/style/nav/header/footer/aside/…) and all
 * remaining tags, decode entities, and collapse whitespace. No DOM/JS, so it runs
 * identically in a tool call and in a pipeline (VM parity).
 *
 * Lifted verbatim from {@see \App\Services\AgentRuntime\Tools\WebFetchTool} so
 * the agent's web_fetch and the deterministic landing-page Source normalize a
 * page the SAME way — otherwise their snapshots would never diff stably.
 */
final class Readability
{
    /**
     * @return array{0: string, 1: string} [title, text]
     */
    public static function extract(string $html): array
    {
        $title = '';
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m) === 1) {
            $title = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5));
        }

        // Strip whole non-content elements (with their inner text).
        $body = preg_replace('/<(script|style|nav|header|footer|aside|noscript|svg)\b[^>]*>.*?<\/\1>/is', ' ', $html) ?? $html;
        $body = preg_replace('/<!--.*?-->/s', ' ', $body) ?? $body;
        // Block-level tags become newlines so paragraphs don't run together.
        $body = preg_replace('/<\/(p|div|section|article|li|h[1-6]|br)\s*>/i', "\n", $body) ?? $body;
        $text = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5);

        // Collapse runs of blank space; keep single newlines between blocks.
        $text = preg_replace('/[ \t\x{00a0}]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\n{2,}/', "\n", $text) ?? $text;
        $text = trim($text);

        return [$title, $text];
    }
}
