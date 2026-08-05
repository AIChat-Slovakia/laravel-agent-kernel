<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime;

/**
 * The in-process port of workspace/scripts/emit-csv.py (ADR-0024 §23) — the
 * fleet's only agent-authored output format. Output is byte-identical to
 * Python's csv.writer: comma-delimited, QUOTE_MINIMAL (quote only fields
 * containing a comma/quote/CR/LF, doubling embedded quotes), CRLF line
 * terminator. Empty input → header only.
 */
final class CsvEmitter
{
    /** @var list<string> */
    private const ROADMAP_HEADER = [
        'Variation ID', 'Concept', 'Platform', 'Format', 'Variation axis',
        'Hook', 'Body', 'CTA', 'Visual', 'Budget', 'Status',
    ];

    /** @var list<string> */
    private const SOCIALS_HEADER = [
        'Post ID', 'Version', 'Platform', 'Format', 'Angle', 'Angle source',
        'Objective', 'Audience', 'Hook', 'Copy', 'CTA', 'Brief', 'Status', 'Run date',
    ];

    /** @var list<array{0: string, 1: string}> scalar brief fields, in order */
    private const BRIEF_SCALARS = [
        ['objective', 'Objective'],
        ['platform_specs', 'Platform specs'],
        ['visual_direction', 'Visual direction'],
    ];

    /** @var list<array{0: string, 1: string}> list-valued brief fields, in order */
    private const BRIEF_LISTS = [
        ['asset_needs', 'Asset needs'],
        ['references', 'References'],
        ['guardrails', 'Guardrails'],
        ['accessibility', 'Accessibility'],
        ['claim_checks', 'Claim checks'],
        ['context_gaps', 'Context gaps'],
    ];

    /**
     * The Creative Testing Roadmap CSV (`Creative Tests` bucket). `$budget` is
     * the uniform run-level per-cell figure applied to every row.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function roadmap(array $rows, string $budget = ''): string
    {
        $out = $this->row(self::ROADMAP_HEADER);
        foreach ($rows as $v) {
            $out .= $this->row($this->roadmapRow((array) $v, $budget));
        }

        return $out;
    }

    /**
     * The social content plan CSV (`Social posts` bucket).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function socials(array $rows): string
    {
        $out = $this->row(self::SOCIALS_HEADER);
        foreach ($rows as $p) {
            $out .= $this->row($this->socialsRow((array) $p));
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $v
     * @return list<string>
     */
    private function roadmapRow(array $v, string $budget): array
    {
        $brief = is_array($v['brief'] ?? null) ? $v['brief'] : [];
        $copy = is_array($brief['copy'] ?? null) ? $brief['copy'] : [];

        return [
            $this->str($v['variation_id'] ?? ''),
            $this->str($v['parent_concept_id'] ?? ''),
            $this->str($v['platform'] ?? ''),
            $this->str($v['format'] ?? ''),
            $this->str($v['changed_axis'] ?? ''),
            $this->str($copy['hook'] ?? ''),
            $this->str($copy['body'] ?? ''),
            $this->str($copy['cta'] ?? ''),
            $this->str($brief['visual'] ?? ''),
            $budget,
            $this->str($v['status'] ?? ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function socialsRow(array $p): array
    {
        return [
            $this->str($p['post_id'] ?? ''),
            $this->str($p['version'] ?? ''),
            $this->str($p['platform'] ?? ''),
            $this->str($p['format'] ?? ''),
            $this->str($p['post_angle'] ?? ''),
            $this->str($p['angle_source'] ?? ''),
            $this->str($p['objective'] ?? ''),
            $this->str($p['audience'] ?? ''),
            $this->str($p['hook'] ?? ''),
            $this->renderCopy($p['script_or_copy'] ?? null),
            $this->str($p['cta'] ?? ''),
            $this->renderBrief($p['designer_brief'] ?? null),
            $this->str($p['status'] ?? ''),
            mb_substr($this->str($p['created_at'] ?? ''), 0, 10),
        ];
    }

    /** Flatten script_or_copy {caption, slides} to a readable multi-line cell. */
    private function renderCopy(mixed $sc): string
    {
        if (! is_array($sc)) {
            return $this->truthy($sc) ? $this->str($sc) : '';
        }
        $parts = [];
        if ($this->truthy($sc['caption'] ?? null)) {
            $parts[] = 'Caption: '.$this->str($sc['caption']);
        }
        $slides = is_array($sc['slides'] ?? null) ? $sc['slides'] : [];
        $i = 0;
        foreach ($slides as $slide) {
            $i++;
            if (is_array($slide)) {
                $text = implode(' | ', array_map(fn ($v): string => $this->str($v), array_filter($slide, fn ($v): bool => $this->truthy($v))));
            } else {
                $text = $this->str($slide);
            }
            if ($text !== '') {
                $parts[] = "Slide {$i}: {$text}";
            }
        }

        return implode("\n", $parts);
    }

    /** Flatten designer_brief to labelled lines (scalars then `; `-joined lists). */
    private function renderBrief(mixed $b): string
    {
        if (! is_array($b)) {
            return $this->truthy($b) ? $this->str($b) : '';
        }
        $lines = [];
        foreach (self::BRIEF_SCALARS as [$key, $label]) {
            if ($this->truthy($b[$key] ?? null)) {
                $lines[] = "{$label}: ".$this->str($b[$key]);
            }
        }
        foreach (self::BRIEF_LISTS as [$key, $label]) {
            $v = $b[$key] ?? null;
            if ($this->truthy($v)) {
                $lines[] = "{$label}: ".implode('; ', array_map(fn ($x): string => $this->str($x), (array) $v));
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Python truthiness for the values these fields carry: None/""/[]/0/False
     * are falsy — but "0" is TRUTHY (unlike PHP's bare boolean cast), so a
     * literal "0" cell is kept exactly as Python would.
     */
    private function truthy(mixed $v): bool
    {
        return $v !== null && $v !== '' && $v !== [] && $v !== false && $v !== 0 && $v !== 0.0;
    }

    private function str(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? 'True' : 'False'; // str(bool) parity, should the LLM emit one
        }

        return (string) $v;
    }

    /**
     * One CSV record + CRLF, QUOTE_MINIMAL over the fields.
     *
     * @param  list<string>  $fields
     */
    private function row(array $fields): string
    {
        return implode(',', array_map(fn (string $f): string => $this->field($f), $fields))."\r\n";
    }

    private function field(string $value): string
    {
        if (preg_match('/[",\r\n]/', $value) === 1) {
            return '"'.str_replace('"', '""', $value).'"';
        }

        return $value;
    }
}
