<?php

declare(strict_types=1);

namespace App\Services\KnowledgeBase;

/**
 * Section-surgery primitives for the knowledge base markdown, shared by the
 * onboarding seeder (which writes brand facts in) and the Brand page
 * parser/writer (which reads them back and rewrites them). Keeping both
 * directions on one helper is what lets the round-trip be provably faithful:
 * the reader for a shape is the inverse of the writer for that shape.
 */
final class MarkdownSurgeon
{
    /**
     * Fill `- **Label:** …` (same-line value only; any hint lines after it
     * survive).
     *
     * A blank value is a no-op unless `$allowEmpty` — the seeder calls this
     * unconditionally for bullets whose answer may be missing, so wiping on
     * blank would blank the template's own guidance for every unanswered field.
     * Only the Brand page's writer passes `$allowEmpty`, where an emptied input
     * is a deliberate clear (ADR-0043 §6.1).
     */
    public function fillBullet(string $content, string $label, string $value, bool $allowEmpty = false): string
    {
        if ($value === '' && ! $allowEmpty) {
            return $content;
        }

        $pattern = '/^(- \*\*'.preg_quote($label, '/').':\*\*).*$/mu';
        $replacement = $value === '' ? '$1' : '$1 '.str_replace('$', '\$', $value);

        return preg_replace($pattern, $replacement, $content, 1) ?? $content;
    }

    /**
     * Fill a `- **Label:**` bullet, creating it at the end of `$heading`'s
     * section when the document doesn't carry it at all.
     *
     * Brands provisioned before a bullet existed in the template have no anchor
     * for {@see fillBullet} to rewrite, so the write silently no-ops and the
     * fact can never be set (ENG-832). The presence check is document-wide
     * because both readers scan the whole document — a bullet found anywhere is
     * the one that will be read — while the insert goes end-of-section, the same
     * placement {@see appendToSection} produces. Idempotent: a second call fills
     * the bullet the first one created rather than adding another.
     */
    public function upsertBullet(string $content, string $label, string $value, string $heading, bool $allowEmpty = false): string
    {
        if ($this->hasBullet($content, $label)) {
            return $this->fillBullet($content, $label, $value, $allowEmpty);
        }

        // Nothing to anchor and nothing to record — don't litter the document
        // with an empty bullet just because a card was saved.
        if ($value === '') {
            return $content;
        }

        return $this->appendToSection($content, $heading, '- **'.$label.':** '.$value);
    }

    /** Does the document carry a `- **Label:**` bullet at all (filled or not)? */
    public function hasBullet(string $content, string $label): bool
    {
        return preg_match('/^- \*\*'.preg_quote($label, '/').':\*\*/mu', $content) === 1;
    }

    /**
     * The same-line value of a `- **Label:**` bullet. Returns '' when the bullet
     * is absent, empty, or holds a placeholder rather than a value.
     */
    public function readBullet(string $content, string $label): string
    {
        $pattern = '/^- \*\*'.preg_quote($label, '/').':\*\*(.*)$/mu';
        if (preg_match($pattern, $content, $m) !== 1) {
            return '';
        }
        $value = trim($m[1]);

        return self::isPlaceholderValue($value) ? '' : $value;
    }

    /**
     * Is this label's same-line content a placeholder rather than a real value?
     *
     * Three kinds reach a live document: the template's own `_(hint)_` guidance,
     * `(unknown)` — what {@see \App\Services\Workspace\WorkspacePlaceholders}
     * substitutes for a fact it couldn't resolve — and an unsubstituted
     * `{token}`, which `KbTemplateSeeder` leaves behind when it writes the raw
     * template. All three are non-empty strings, so a reader that only checks
     * for '' hands them downstream as the brand's answer.
     *
     * Shared with {@see \App\ConceptPipeline\Support\MarkdownFields} so the two
     * readers of this one line shape cannot drift (ENG-855).
     */
    public static function isPlaceholderValue(string $value): bool
    {
        $value = trim($value);

        return $value === ''
            || (str_starts_with($value, '_(') && str_ends_with($value, ')_'))
            || mb_strtolower($value) === '(unknown)'
            || preg_match('/^\{[A-Za-z0-9_]+\}$/', $value) === 1;
    }

    /** Replace everything between `$heading` and the next `## ` (or EOF). */
    public function replaceSectionBody(string $content, string $heading, string $body): string
    {
        return $this->replaceBetweenHeadings($content, $heading, null, $body);
    }

    public function replaceBetweenHeadings(string $content, string $start, ?string $end, string $body): string
    {
        $startPos = strpos($content, $start);
        if ($startPos === false) {
            return $content;
        }
        $afterStart = $startPos + strlen($start);

        $endPos = $end !== null ? strpos($content, $end, $afterStart) : false;
        if ($endPos === false) {
            $endPos = preg_match('/^## /m', $content, $m, PREG_OFFSET_CAPTURE, $afterStart)
                ? $m[0][1]
                : strlen($content);
        }

        return substr($content, 0, $afterStart)."\n\n".$body."\n\n".substr($content, $endPos);
    }

    /** The trimmed body between `$heading` and the next `## ` (or `$end`/EOF). */
    public function readSectionBody(string $content, string $heading, ?string $end = null): string
    {
        $startPos = strpos($content, $heading);
        if ($startPos === false) {
            return '';
        }
        $afterStart = $startPos + strlen($heading);

        $endPos = $end !== null ? strpos($content, $end, $afterStart) : false;
        if ($endPos === false) {
            $endPos = preg_match('/^## /m', $content, $m, PREG_OFFSET_CAPTURE, $afterStart)
                ? $m[0][1]
                : strlen($content);
        }

        return trim(substr($content, $afterStart, $endPos - $afterStart));
    }

    /**
     * List items from a section body — lines like `- item` or `1. item`, with a
     * leading `**Label:** ` bold prefix stripped. Empty items are dropped, so a
     * template's blank `1.\n2.\n3.` scaffold reads as no items.
     *
     * @return list<string>
     */
    public function readListItems(string $body): array
    {
        $items = [];
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            if (preg_match('/^\s*(?:[-*]|\d+\.)\s+(.*)$/u', $line, $m) !== 1) {
                continue;
            }
            $item = trim(preg_replace('/^\*\*[^:]+:\*\*\s*/u', '', trim($m[1])) ?? trim($m[1]));
            if ($item !== '') {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * The trimmed cells of every data row of the table that follows `$heading`,
     * as a list of column arrays. Empty rows (all cells blank) are dropped.
     *
     * @return list<list<string>>
     */
    public function readTableRows(string $content, string $heading, string $headerRow): array
    {
        $sectionPos = strpos($content, $heading);
        if ($sectionPos === false) {
            return [];
        }
        $headerPos = strpos($content, $headerRow, $sectionPos);
        if ($headerPos === false) {
            return [];
        }
        // Skip the header line and the `| --- |` separator line.
        $afterHeader = strpos($content, "\n", $headerPos + strlen($headerRow) + 1);
        if ($afterHeader === false) {
            return [];
        }
        $rest = substr($content, $afterHeader + 1);

        $rows = [];
        foreach (preg_split('/\r?\n/', $rest) ?: [] as $line) {
            $t = trim($line);
            if (! str_starts_with($t, '|')) {
                break; // table ends at the first non-row line
            }
            // Strip exactly one boundary pipe each side — keep empty edge cells.
            $t = substr($t, 1);
            if (str_ends_with($t, '|')) {
                $t = substr($t, 0, -1);
            }
            $cells = array_map('trim', explode('|', $t));
            if (implode('', $cells) === '') {
                continue;
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    /** Replace the data rows of the table that follows `$heading`. */
    public function replaceTableRows(string $content, string $heading, string $headerRow, string $rows): string
    {
        $sectionPos = strpos($content, $heading);
        if ($sectionPos === false) {
            return $content;
        }
        $headerPos = strpos($content, $headerRow, $sectionPos);
        if ($headerPos === false) {
            return $content;
        }
        $afterHeader = strpos($content, "\n", $headerPos + strlen($headerRow) + 1);
        if ($afterHeader === false) {
            return $content;
        }
        $afterHeader++;

        $rest = substr($content, $afterHeader);
        $rest = preg_replace('/^(\|.*\n?)*/', '', $rest) ?? $rest;

        return substr($content, 0, $afterHeader).($rows === '' ? '' : $rows."\n").$rest;
    }

    /**
     * Insert a section at end-of-file, or replace its body if it already exists
     * (so a repair rerun rewrites rather than duplicates). `$heading` is a full
     * `## …` line.
     */
    public function upsertSection(string $content, string $heading, string $body): string
    {
        if (str_contains($content, $heading)) {
            return $this->replaceSectionBody($content, $heading, $body);
        }

        return rtrim($content)."\n\n".$heading."\n\n".$body."\n";
    }

    /** Append a block to the end of a section (before the next `## ` heading). */
    public function appendToSection(string $content, string $heading, string $block): string
    {
        $startPos = strpos($content, $heading);
        if ($startPos === false) {
            return $content;
        }
        $afterStart = $startPos + strlen($heading);

        $endPos = preg_match('/^## /m', $content, $m, PREG_OFFSET_CAPTURE, $afterStart)
            ? $m[0][1]
            : strlen($content);

        return rtrim(substr($content, 0, $endPos))."\n".$block."\n\n".substr($content, $endPos);
    }

    /** Column count of a `| a | b | c |` header row. */
    public function tableWidth(string $headerRow): int
    {
        return count(array_map('trim', explode('|', trim($headerRow, " \t|"))));
    }

    /** Remove `_(hint)_` template-placeholder runs (may span lines). */
    public function stripPlaceholders(string $body): string
    {
        return trim(preg_replace('/_\(.*?\)_/su', '', $body) ?? $body);
    }

    /** Is there still an unfilled `_(hint)_` template placeholder in the body? */
    public function hasPlaceholderHint(string $body): bool
    {
        return preg_match('/_\(.*?\)_/su', $body) === 1;
    }

    /** Does the body contain real prose that isn't just list items / placeholders? */
    public function hasNonListProse(string $body): bool
    {
        foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            // List rows and italic template hints don't count as prose.
            if (preg_match('/^(?:[-*]|\d+\.)\s*/u', $line) === 1) {
                continue;
            }
            if (str_starts_with($line, '_') && str_ends_with($line, '_')) {
                continue;
            }

            return true;
        }

        return false;
    }
}
