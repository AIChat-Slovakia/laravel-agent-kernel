<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\LiteLlmKeyException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Reads the proxy's request log (`LiteLLM_SpendLogs`) over HTTP (ENG-895).
 *
 * ## Why this exists
 *
 * `/key/info` reports a dollar `spend`, and on a `chatgpt/*` route that number is
 * permanently `0.0` — there are no prices in LiteLLM's cost map for
 * subscription-backed models and it defaults to zero **silently**. No warning, no
 * null, just a plausible-looking `0.0`.
 *
 * That matters more than mis-billing: LLM cost is currently the platform's proxy
 * for whether an agent is doing anything at all, because message telemetry reads
 * empty in prod. A silent `0.0` makes every agent look idle.
 *
 * Token counts, unlike dollars, are real on every route. So reconciliation reads
 * tokens here and prices them locally from `billing.model_pricing` — which makes
 * the local price table the single cost authority, on metered and flat-rate
 * routes alike. That is deliberately NOT a branch on which upstream answered: a
 * branch would be a second reader of the same fact and would drift.
 *
 * ## Two reads, both verified live 2026-07-30
 *
 * - `GET /spend/logs?api_key=…` — per-key rows. **The plaintext key works**; the
 *   proxy hashes it internally, and the rows come back carrying the hash. That is
 *   what makes this usable from here at all, since we store the plaintext and
 *   never see LiteLLM's hash.
 * - `GET /spend/logs/ui?start_date=…&end_date=…` — window-wide rows, which is
 *   what the spill detector needs.
 *
 * Each row carries `total_tokens`, `spend`, `model` (the DEPLOYMENT, e.g.
 * `azure/gpt-5.4`), `model_group` (the public name, e.g. `gpt-5.4`),
 * `custom_llm_provider` and `startTime`. The deployment-vs-group distinction is
 * the whole basis of the spill detector: a seat-served call and an
 * Azure-fallback call share one `model_group` and differ only here.
 */
final class LiteLlmSpendLog
{
    /**
     * Rows per page from the window-wide endpoint.
     *
     * 🚨 **100 is the proxy's SERVER-SIDE HARD CAP, not a tuning choice.**
     * `/spend/logs/ui` answers anything larger with
     * `422 {"type":"less_than_equal","loc":["query","page_size"],"ctx":{"le":100}}`.
     * This constant was `1000`, so **every** live read threw and the spill
     * detector — whose entire job is noticing that the seat stopped paying —
     * could not fire at all in production (ENG-942). Do not raise it.
     *
     * The same cap was already learned and pinned for `/key/list` in
     * {@see \App\Console\Commands\LiteLlmCleanup}, which clamps to 100 with a test
     * naming the 422. It is a property of the PROXY, so it applies to every
     * paginated endpoint on it — not of whichever call site happened to hit it
     * first. Measured 2026-08-01 against litellm 1.94.0.
     */
    private const PAGE_SIZE = 100;

    /**
     * Hard cap on pages walked in one call, so a runaway log cannot hang the
     * daily job. Hitting it is reported rather than swallowed — a silently
     * truncated window would understate a spill.
     *
     * 25 pages × 100 rows = 2,500 rows per window. Measured 2026-08-01: a real
     * 24h window is **719 rows across 8 pages**, so this carries ~3.5×. It stopped
     * being ~35× when PAGE_SIZE was corrected downward, which is why the number is
     * recorded against a measurement rather than left as a round guess.
     */
    private const MAX_PAGES = 25;

    /**
     * Usage for one virtual key since $since, from the proxy's own log.
     *
     * `spend` is returned alongside the tokens deliberately: the caller compares
     * the two, and "the proxy says $0 but logged tokens" is the invariant that
     * would have caught the subscription-route zero before anyone researched it.
     *
     * @return array{total_tokens: int, spend: float, tokens_by_model: array<string, int>, rows: int}
     */
    public function usageForKey(string $key, CarbonImmutable $since): array
    {
        $rows = $this->get('/spend/logs', ['api_key' => $key]);

        $totalTokens = 0;
        $spend = 0.0;
        $byModel = [];
        $counted = 0;

        foreach ($rows as $row) {
            if (! is_array($row) || ! $this->startedOnOrAfter($row, $since)) {
                continue;
            }

            $tokens = (int) ($row['total_tokens'] ?? 0);
            // `model` is the deployment (azure/gpt-5.4), which is what should be
            // priced: it names the upstream that actually served the call.
            $model = (string) ($row['model'] ?? '');

            $totalTokens += $tokens;
            $spend += (float) ($row['spend'] ?? 0.0);
            $counted++;

            if ($model !== '') {
                $byModel[$model] = ($byModel[$model] ?? 0) + $tokens;
            }
        }

        return [
            'total_tokens' => $totalTokens,
            'spend' => round($spend, 6),
            'tokens_by_model' => $byModel,
            'rows' => $counted,
        ];
    }

    /**
     * Tokens served for $modelGroup in [$from, $to], keyed by
     * `custom_llm_provider`. The spill detector's whole input.
     *
     * Rows with an empty provider are dropped: a FAILED request logs with
     * `model_group` and `custom_llm_provider` both blank and zero tokens
     * (observed live), so counting them would let a burst of failures read as a
     * spill onto an unknown upstream.
     *
     * @return array{by_provider: array<string, int>, rows: int, truncated: bool}
     */
    public function tokensByProvider(string $modelGroup, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $byProvider = [];
        $counted = 0;
        $truncated = true;

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $payload = $this->get('/spend/logs/ui', [
                'start_date' => $from->utc()->format('Y-m-d H:i:s'),
                'end_date' => $to->utc()->format('Y-m-d H:i:s'),
                'page' => $page,
                'page_size' => self::PAGE_SIZE,
            ]);

            // `/spend/logs/ui` wraps rows in `data`; the plain `/spend/logs` form
            // returns a bare list. Accept both so the two reads share this method.
            $rows = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

            // `/spend/logs/ui` reports its own pagination (`total`, `total_pages`,
            // `total_is_capped`), which is authoritative where counting rows is only
            // an inference — a page that happens to come back exactly PAGE_SIZE long
            // otherwise costs an extra round trip to discover it was the last.
            // `total_is_capped` is the proxy telling us IT truncated, which is a
            // different fact from us running out of pages and must not be lost.
            $totalPages = isset($payload['total_pages']) ? (int) $payload['total_pages'] : null;
            $cappedAtSource = (bool) ($payload['total_is_capped'] ?? false);

            if ($rows === []) {
                $truncated = $cappedAtSource;
                break;
            }

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if ((string) ($row['model_group'] ?? '') !== $modelGroup) {
                    continue;
                }

                $provider = (string) ($row['custom_llm_provider'] ?? '');
                if ($provider === '') {
                    continue;
                }

                $byProvider[$provider] = ($byProvider[$provider] ?? 0) + (int) ($row['total_tokens'] ?? 0);
                $counted++;
            }

            if ($totalPages !== null ? $page >= $totalPages : count($rows) < self::PAGE_SIZE) {
                $truncated = $cappedAtSource;
                break;
            }
        }

        return ['by_provider' => $byProvider, 'rows' => $counted, 'truncated' => $truncated];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function startedOnOrAfter(array $row, CarbonImmutable $since): bool
    {
        $startedAt = $row['startTime'] ?? null;
        if (! is_string($startedAt) || $startedAt === '') {
            return false;
        }

        try {
            return CarbonImmutable::parse($startedAt)->utc()->greaterThanOrEqualTo($since);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<mixed>
     */
    private function get(string $endpoint, array $query): array
    {
        $masterKey = (string) config('services.litellm.master_key');
        if ($masterKey === '') {
            throw LiteLlmKeyException::operationFailed($endpoint, 0, 'LITELLM_MASTER_KEY is not configured.');
        }

        $base = rtrim((string) config('services.litellm.base_url'), '/');

        try {
            $response = Http::withToken($masterKey)
                ->timeout(60)
                ->get($base.$endpoint, $query);
        } catch (ConnectionException $e) {
            throw LiteLlmKeyException::unreachable($endpoint, $e);
        }

        if (! $response->successful()) {
            throw LiteLlmKeyException::operationFailed($endpoint, $response->status(), (string) $response->body());
        }

        return (array) $response->json();
    }
}
