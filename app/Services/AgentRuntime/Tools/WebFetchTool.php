<?php

declare(strict_types=1);

namespace App\Services\AgentRuntime\Tools;

use App\Contracts\DeclaresSideEffects;
use App\Contracts\PresentsEntities;
use App\Services\AgentRuntime\SsrfGuard;
use App\Services\AgentRuntime\WebFetchBudget;
use App\Services\AgentTools\Support\LargeTextProjection;
use App\Support\Readability;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;

/**
 * web_fetch (ADR-0024 §39): HTTP GET a known URL and return readable text.
 *
 * A plain server-side GET plus readability extraction. Three pieces of governance
 * ride along, and each exists for a reason:
 *
 *  - a per-turn budget, so one turn cannot spend itself crawling;
 *  - an SSRF guard, because the URL comes from model output and will eventually be
 *    a link-shortener pointing at your metadata endpoint;
 *  - a host denylist, for sites better served by a purpose-built tool.
 *
 * ⚠️ A plain GET cannot read JS-only or bot-blocked pages, and the failure is
 * quiet: you get a 200 and a nearly empty extraction, which reaches the model as
 * "this page says almost nothing" rather than "this page could not be read". If
 * that matters for your sources, put a headless renderer in front of the raw fetch
 * below — upstream did exactly that, keeping the raw GET as the fallback so the
 * tool never hard-depended on the renderer being configured.
 *
 * Read only — no side effects, safe to auto-retry.
 */
final class WebFetchTool implements DeclaresSideEffects, PresentsEntities, Tool
{
    private string $lastTitle = '';

    private string $lastUrl = '';

    public function name(): string
    {
        return 'web_fetch';
    }

    public function description(): string
    {
        return 'web_fetch: GET a specific known URL and return its readable text + title. '
            .'For "search the web" tasks use web_search first, then fetch a result URL. '
            .'GET only; up to 8 open-web fetches per turn.';
    }

    public function handle(ToolRequest $request): string
    {
        $url = trim((string) ($request['url'] ?? ''));
        if ($url === '') {
            return 'Refused: url is required.';
        }

        // Denylist first (TOOLS.md:270-283): these never work — point the agent
        // at the platform tool instead, before spending budget or a request.
        if (($message = $this->denylistMessage($url)) !== null) {
            return $message;
        }

        // SSRF hygiene.
        if (($blocked = app(SsrfGuard::class)->blockReason($url)) !== null) {
            return $blocked;
        }

        // Per-turn budget (TOOLS.md §1): open-web fetches only. A drill
        // (`_full_offset` set) is a CONTINUATION of one already-budgeted fetch —
        // paging a long page must not burn the breadth budget, or large docs
        // would become un-drillable once the budget runs out (ENG-700).
        $isDrill = ($request['_full_offset'] ?? null) !== null;
        if (! $isDrill) {
            $budget = app(WebFetchBudget::class);
            if ($budget->exhausted()) {
                return 'Web fetch budget reached ('.(int) config('agents.web.fetch_budget')
                    .'/turn). Write the reply from what you already have.';
            }
            $budget->consume();
        }

        try {
            $response = Http::withHeaders(['User-Agent' => (string) config('agents.web.user_agent')])
                ->timeout((int) config('agents.web.fetch_timeout_seconds'))
                ->get($url);
        } catch (\Throwable $e) {
            return 'Web fetch failed: '.$e->getMessage();
        }

        if ($response->failed()) {
            return 'Web fetch failed ('.$response->status().').';
        }

        $html = $response->body();

        $this->lastUrl = $url;
        [$title, $text] = $this->extract($html);
        $this->lastTitle = $title;

        // Large-text tier (ENG-700/ENG-695): a long page is NOT blind-chopped.
        // Its native id is the URL, so the model drills the full text by
        // re-calling web_fetch with a pre-filled `_full_offset` breadcrumb, paged
        // under the 32 KB backstop — no stash, no model-side byte math.
        $fullVia = fn (int $offset): array => ['url' => $url, '_full_offset' => $offset];
        $head = ['url' => $url, 'title' => $title];

        if (($offset = $request['_full_offset'] ?? null) !== null) {
            // Drill: return the paged window for this offset.
            return (string) json_encode($head + LargeTextProjection::page($text, (int) $offset, $fullVia), JSON_UNESCAPED_SLASHES);
        }

        // First read: preview + full_via when large, else the whole text inline.
        $projection = LargeTextProjection::project($text, $fullVia);

        return (string) json_encode(
            $projection === null ? $head + ['text' => $text] : $head + $projection,
            JSON_UNESCAPED_SLASHES,
        );
    }

    /** The denylist refusal for a URL's host, or null when the host is allowed. */
    private function denylistMessage(string $url): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return null;
        }
        foreach ((array) config('agents.web.denylist') as $entry) {
            $suffix = strtolower((string) ($entry['suffix'] ?? ''));
            if ($suffix !== '' && ($host === $suffix || str_ends_with($host, '.'.$suffix))) {
                return (string) ($entry['message'] ?? 'That host is not fetchable from here.');
            }
        }

        return null;
    }

    /**
     * Lightweight readability pass, shared with the deterministic landing-page
     * Source ({@see \App\Support\Readability}) so a tool fetch and a pipeline
     * fetch normalize a page identically. No blind length cap (ENG-700): a long
     * page is handled by the large-text tier in handle() — preview + paged
     * drill-down — not a silent chop that dropped the tail for good.
     *
     * @return array{0: string, 1: string} [title, text]
     */
    private function extract(string $html): array
    {
        return Readability::extract($html);
    }

    public function hasSideEffects(): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<array{label: string, url?: string}>
     */
    public function toEntities(array $result): array
    {
        $title = $this->lastTitle !== '' ? $this->lastTitle : ($this->lastUrl !== '' ? $this->lastUrl : null);
        if ($title === null) {
            return [];
        }
        $entity = ['label' => mb_substr($title, 0, 200)];
        if ($this->lastUrl !== '') {
            $entity['url'] = $this->lastUrl;
        }

        return [$entity];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'url' => $schema->string()
                ->description('The absolute http(s) URL to fetch (GET).')
                ->required(),
            '_full_offset' => $schema->integer()
                ->description('Internal paging cursor — do not set by hand. When a long page is previewed, copy the `full_via` breadcrumb the tool returns to read the next window in full.'),
        ];
    }
}
