<?php

declare(strict_types=1);

namespace App\Services\AgentKb;

use App\Models\AgentDocument;
use App\Models\AiEmployee;
use Illuminate\Database\Eloquent\Builder;

/**
 * Keyword search across an agent's knowledge-base documents (ADR-0027, which
 * replaced an earlier pgvector hybrid search — semantic search was dropped, and
 * nothing has missed it).
 *
 * Two lexical channels, same membership, different ranking:
 *
 *  - MySQL: InnoDB `MATCH(title, body) AGAINST(? IN BOOLEAN MODE)`, ranked by the
 *    FULLTEXT relevance score. Terms are joined OR-style with a trailing `*` for
 *    prefix recall — recall-first on purpose, since the agent is searching its own
 *    notes and would rather see a near miss than nothing.
 *  - Everything else (sqlite, in tests): a portable LIKE-per-term fallback so the
 *    suite runs without MySQL. Ranking degrades to newest-first; membership and
 *    filters are identical.
 *
 * ⚠️ The fallback means a passing test does NOT prove the MySQL path works. If you
 * change the query, exercise it against MySQL — the FULLTEXT index has to exist and
 * cover both columns, and a missing index fails as "no results", not as an error.
 *
 * Tenancy is enforced through the employee relation, so a tenant can never reach
 * another's documents.
 */
final class KbKeywordSearch
{
    /** Term cap: enough for a real question, few enough to keep the query bounded. */
    private const MAX_TERMS = 12;

    /**
     * @return array{returned: int, total: int, items: list<array{slug: string, title: string, excerpt: string}>}
     */
    public function searchDocuments(AiEmployee $employee, string $query, int $k = 10): array
    {
        $terms = $this->terms($query);
        if ($terms === []) {
            return ['returned' => 0, 'total' => 0, 'items' => []];
        }

        $base = $employee->agentDocuments();

        $builder = $base->getQuery();
        $connection = $builder->getConnection();
        $driver = $connection instanceof \Illuminate\Database\Connection ? $connection->getDriverName() : '';

        // WHERE first, so `total` is the full match count with no ORDER bindings to
        // confuse the aggregate, then ORDER for the k-capped page.
        $this->applyKeywordFilter($builder, $terms, $driver);
        $total = $base->count();
        $this->applyKeywordOrder($builder, $terms, $driver);

        $rows = $base->limit(max(1, $k))->get();

        $items = [];
        foreach ($rows as $document) {
            $items[] = [
                'slug' => $document->slug,
                'title' => $document->title,
                'excerpt' => $this->excerpt((string) $document->body, $terms),
            ];
        }

        return ['returned' => count($items), 'total' => $total, 'items' => $items];
    }

    /**
     * @param  Builder<AgentDocument>  $query
     * @param  list<string>  $terms
     */
    private function applyKeywordFilter(Builder $query, array $terms, string $driver): void
    {
        if ($driver === 'mysql') {
            $query->whereRaw('MATCH(title, body) AGAINST(? IN BOOLEAN MODE)', [$this->booleanQuery($terms)]);

            return;
        }

        $query->where(function (Builder $w) use ($terms): void {
            foreach ($terms as $term) {
                $needle = '%'.addcslashes($term, '%_\\').'%';
                $w->orWhereRaw('lower(title) like ?', [mb_strtolower($needle)])
                    ->orWhereRaw('lower(body) like ?', [mb_strtolower($needle)]);
            }
        });
    }

    /**
     * @param  Builder<AgentDocument>  $query
     * @param  list<string>  $terms
     */
    private function applyKeywordOrder(Builder $query, array $terms, string $driver): void
    {
        if ($driver === 'mysql') {
            $query->orderByRaw('MATCH(title, body) AGAINST(? IN BOOLEAN MODE) DESC', [$this->booleanQuery($terms)]);

            return;
        }

        $query->orderByDesc('updated_at')->orderByDesc('id');
    }

    /**
     * BOOLEAN MODE query: each term with a trailing `*` for prefix recall.
     *
     * @param  list<string>  $terms
     */
    private function booleanQuery(array $terms): string
    {
        return implode(' ', array_map(static fn (string $t): string => $t.'*', $terms));
    }

    /**
     * A short window of body text around the first matching term, so the agent can
     * judge relevance without a follow-up `kb_read` for every hit.
     *
     * @param  list<string>  $terms
     */
    private function excerpt(string $body, array $terms, int $radius = 160): string
    {
        $body = trim(preg_replace('/\s+/', ' ', $body) ?? $body);
        if ($body === '') {
            return '';
        }

        $at = false;
        foreach ($terms as $term) {
            $at = mb_stripos($body, $term);
            if ($at !== false) {
                break;
            }
        }

        // No term found in the body — the match was on the title. Lead with the
        // opening of the document, which is the useful thing to show in that case.
        if ($at === false) {
            return mb_substr($body, 0, $radius * 2).(mb_strlen($body) > $radius * 2 ? '…' : '');
        }

        $start = max(0, $at - $radius);
        $slice = mb_substr($body, $start, $radius * 2);

        return ($start > 0 ? '…' : '').$slice.($start + ($radius * 2) < mb_strlen($body) ? '…' : '');
    }

    /**
     * Extract searchable lexemes (alphanumeric, 2+ chars). Dropping punctuation is
     * what makes the FULLTEXT query injection-proof — the terms are rebuilt from
     * scratch rather than escaped.
     *
     * @return list<string>
     */
    private function terms(string $query): array
    {
        preg_match_all('/[a-z0-9]{2,}/i', $query, $matches);

        return array_slice(array_values(array_unique(array_map('mb_strtolower', $matches[0]))), 0, self::MAX_TERMS);
    }
}
