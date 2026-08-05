<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AiEmployee;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Mirror of `cloud:cleanup` for LiteLLM virtual keys: lists every per-agent
 * key on the proxy and deletes the ones whose alias has no live employee.
 *
 * Filters by alias prefix `agent-` so manually-created keys (the `vk-*`
 * helpers used for smoke testing the proxy) are never touched. Defaults to
 * dry-run; `--force` actually issues the deletes.
 */
final class LiteLlmCleanup extends Command
{
    protected $signature = 'litellm:cleanup
                            {--force : Actually delete keys (default is dry-run)}
                            {--dry-run : Explicitly run in dry-run mode (default behavior)}
                            {--prefix=agent- : Alias prefix to consider for cleanup}
                            {--page-size=100 : Keys per /key/list page (proxy hard-caps this at 100)}
                            {--allow-non-production : Permit --force outside production (see the shared-proxy warning below)}';

    protected $description = 'Delete orphaned LiteLLM virtual keys (proxy-side keys with no live ai_employees row)';

    private int $deletedKeys = 0;

    private int $errors = 0;

    public function handle(): int
    {
        $masterKey = (string) config('services.litellm.master_key');
        if ($masterKey === '') {
            $this->error('LITELLM_MASTER_KEY is not configured.');

            return self::FAILURE;
        }

        $dryRun = ! $this->option('force');
        $prefix = (string) $this->option('prefix');

        // The LiteLLM proxy is SHARED across environments — every developer's
        // local app mints `agent-<uuid>` keys on the same lite-llm host as
        // production. "Orphaned" is therefore only meaningful relative to the
        // database that owns the keys. Running --force from a local checkout
        // would classify every *live production* key as an orphan and delete
        // it, taking down LLM access for all prod agents. Only the production
        // app may prune by default.
        if (! $dryRun && ! app()->environment('production') && ! $this->option('allow-non-production')) {
            $this->error('Refusing to --force outside production: the LiteLLM proxy is shared across environments,');
            $this->error('so this database does not know about keys minted elsewhere and would delete live prod keys.');
            $this->line('Run the dry-run instead, or pass --allow-non-production if you are certain.');

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->warn('DRY RUN — no keys will be deleted. Use --force to delete.');
        } else {
            $this->warn('FORCE MODE — keys will be permanently deleted from the proxy.');
        }

        $this->newLine();
        $this->info("=== Untracked LiteLLM keys (prefix: {$prefix}) ===");

        $proxyKeys = $this->listProxyKeys($masterKey);
        if ($proxyKeys === null) {
            return self::FAILURE;
        }

        // We compare on alias rather than on key ciphertext — the platform
        // never sees the proxy's hashed `token` field, and the encrypted
        // `litellm_key` column requires per-row decryption. Aliases are
        // 1:1 with employee_id by construction (LiteLlmKeyService::aliasFor).

        // A zero-row employees table means we are almost certainly pointed at
        // the wrong (or a freshly migrated) database. Every agent key on the
        // proxy would look orphaned. Refuse rather than wipe the proxy.
        $employeeCount = AiEmployee::query()->count();

        if ($employeeCount === 0) {
            $this->error('Aborting: the ai_employees table is empty, so every proxy key would look orphaned.');
            $this->error('Check that this app is pointed at the database that owns these keys.');

            return self::FAILURE;
        }

        $liveAliasSet = [];

        // Protection follows the KEY, not the row.
        //
        // A row that holds a `litellm_key` contributes TWO protected aliases: the
        // stored column and the canonical `agent-<id>` form. Both are needed
        // because the column is only written alongside `litellm_key` and
        // EmployeeProvisioner skips re-minting whenever `litellm_key` is already
        // set — so a row that ever ends up with a key but a NULL alias can never
        // self-heal, and matching on the column alone would delete a *live*
        // agent's key.
        //
        // A row that holds NO key contributes no canonical alias, and that
        // exclusion is load-bearing: DestroyEmployee KEEPS the employee row (this
        // model has no soft deletes), only clears the three litellm columns, and
        // merely logs a warning when the proxy-side delete fails. Protecting
        // `agent-<id>` for every row shielded exactly the orphan this command
        // exists to reclaim — permanently, since the row never goes away.
        //
        // The presence test is done in SQL rather than per row because
        // `litellm_key` is an `encrypted` cast: reading it back through the model
        // would decrypt key material this command has no business touching.
        AiEmployee::query()
            ->whereNotNull('litellm_key')
            ->select(['id', 'litellm_key_alias'])
            ->cursor()
            ->each(function (AiEmployee $employee) use (&$liveAliasSet): void {
                $liveAliasSet['agent-'.$employee->id] = true;

                if (is_string($employee->litellm_key_alias) && $employee->litellm_key_alias !== '') {
                    $liveAliasSet[$employee->litellm_key_alias] = true;
                }
            });

        // A stored alias is protected whether or not the key column survived —
        // this is exactly what the command matched on before the canonical form
        // was added, and narrowing it here would be a separate behaviour change.
        AiEmployee::query()
            ->whereNotNull('litellm_key_alias')
            ->pluck('litellm_key_alias')
            ->each(function (?string $alias) use (&$liveAliasSet): void {
                if (is_string($alias) && $alias !== '') {
                    $liveAliasSet[$alias] = true;
                }
            });

        // Report both figures: they deliberately differ now (rows without a key
        // protect nothing), and collapsing them into one number is what made the
        // old line read as "every row is safe".
        $this->line(sprintf(
            '  %d employee row(s) scanned, %d alias(es) protected.',
            $employeeCount,
            count($liveAliasSet),
        ));

        $orphans = array_filter($proxyKeys, function (array $key) use ($prefix, $liveAliasSet): bool {
            $alias = (string) ($key['key_alias'] ?? '');

            return $alias !== ''
                && str_starts_with($alias, $prefix)
                && ! isset($liveAliasSet[$alias]);
        });

        if (count($orphans) === 0) {
            $this->line('  No orphaned keys found.');
            $this->newLine();
            $this->info('Summary: 0 key(s) deleted, 0 error(s). Reviewed '.count($proxyKeys).' proxy key(s).');

            return self::SUCCESS;
        }

        foreach ($orphans as $key) {
            $alias = (string) $key['key_alias'];
            $hashedToken = (string) ($key['token'] ?? '');
            $masked = (string) ($key['key_name'] ?? '???');
            $spend = (float) ($key['spend'] ?? 0);

            $this->line(sprintf('  %s  (%s, lifetime spend $%s)', $alias, $masked, number_format($spend, 4)));

            if ($dryRun) {
                $this->line('    -> Would delete from proxy');

                continue;
            }

            $this->deleteKey($masterKey, $alias, $hashedToken);
        }

        $this->newLine();
        $this->info(sprintf(
            'Summary: %d key(s) deleted, %d error(s). Reviewed %d proxy key(s).',
            $this->deletedKeys,
            $this->errors,
            count($proxyKeys),
        ));

        return $this->errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function listProxyKeys(string $masterKey): ?array
    {
        $baseUrl = rtrim((string) config('services.litellm.base_url'), '/');

        // The proxy hard-caps `size` at 100 and rejects anything larger with a
        // 422 — so every page must be fetched explicitly. Walk `total_pages`
        // to completion; a partial listing is dangerous in the *other*
        // direction too (unseen keys are simply never reviewed).
        $size = max(1, min(100, (int) $this->option('page-size')));
        $keys = [];
        $page = 1;
        $totalPages = 1;
        $totalCount = null;

        do {
            // /key/list returns hashed tokens + aliases for every key on the
            // proxy. No platform-side cache — the proxy is the source of truth.
            try {
                $response = Http::baseUrl($baseUrl)
                    ->withToken($masterKey)
                    ->acceptJson()
                    ->timeout(30)
                    ->get('/key/list', [
                        'return_full_object' => 'true',
                        'include_team_keys' => 'true',
                        'size' => $size,
                        'page' => $page,
                    ]);
            } catch (ConnectionException $e) {
                $this->error("  Failed to reach proxy: {$e->getMessage()}");
                $this->errors++;

                return null;
            }

            if (! $response->successful()) {
                $this->error("  /key/list page {$page} returned HTTP ".$response->status().': '.mb_substr($response->body(), 0, 200));
                $this->errors++;

                return null;
            }

            $payload = (array) $response->json();
            $pageKeys = array_values(array_filter((array) ($payload['keys'] ?? []), 'is_array'));
            $keys = array_merge($keys, $pageKeys);

            $totalPages = max(1, (int) ($payload['total_pages'] ?? 1));
            $totalCount ??= isset($payload['total_count']) ? (int) $payload['total_count'] : null;

            $page++;
        } while ($page <= $totalPages && $pageKeys !== []);

        // If the proxy's own tally disagrees with what we assembled, something
        // shifted mid-walk (or return_full_object was ignored for some rows).
        // Say so — a short listing silently shrinks the orphan set.
        if ($totalCount !== null && $totalCount !== count($keys)) {
            $this->warn("  Proxy reports {$totalCount} total keys but ".count($keys).' were listed across '.($page - 1).' page(s).');
        }

        return $keys;
    }

    private function deleteKey(string $masterKey, string $alias, string $hashedToken): void
    {
        // /key/delete accepts the hashed token in the `keys` array — the
        // master key is the bearer credential. LiteLlmKeyService::delete()
        // does the same against unhashed `sk-…` keys, but for cleanup we
        // only have the hashed form from /key/list.
        $baseUrl = rtrim((string) config('services.litellm.base_url'), '/');

        try {
            $response = Http::baseUrl($baseUrl)
                ->withToken($masterKey)
                ->acceptJson()
                ->asJson()
                ->timeout(15)
                ->post('/key/delete', ['keys' => [$hashedToken]]);
        } catch (ConnectionException $e) {
            $this->errors++;
            $this->error("    -> Connection failed: {$e->getMessage()}");
            Log::error("LiteLlmCleanup: connection failure deleting alias={$alias}: {$e->getMessage()}");

            return;
        }

        if ($response->successful() || $response->status() === 404) {
            $this->deletedKeys++;
            $this->line('    -> Deleted');
            Log::info("LiteLlmCleanup: deleted orphan key alias={$alias}");

            return;
        }

        $this->errors++;
        $this->error('    -> HTTP '.$response->status().': '.mb_substr($response->body(), 0, 200));
        Log::error("LiteLlmCleanup: delete failed alias={$alias} status={$response->status()}");
    }
}
