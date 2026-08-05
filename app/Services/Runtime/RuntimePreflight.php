<?php

declare(strict_types=1);

namespace App\Services\Runtime;

use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * ENG-578 (ADR-0024 §30, PRD Phase 0): the runtime-infra preconditions verifier.
 * Each precondition is one method returning a {@see PreflightCheck}; a thrown
 * error is captured as a FAIL rather than crashing the sweep, so one broken
 * dependency doesn't hide the state of the others. `all()` runs the ordered set.
 */
class RuntimePreflight
{
    /**
     * @return list<PreflightCheck>
     */
    public function all(bool $probe = false): array
    {
        return [
            $this->redis(),
            $this->phpredis(),
            $this->agentsQueue(),
            $this->filesDisk(),
            $this->webSearchKey($probe),
            $this->ffprobe(),
            $this->turnTimeouts(),
        ];
    }

    public function redis(): PreflightCheck
    {
        return $this->guard('redis', 'Redis reachable', function (): array {
            Redis::connection()->ping();

            return [PreflightCheck::PASS, 'PONG'];
        });
    }

    public function phpredis(): PreflightCheck
    {
        $client = (string) config('database.redis.client');
        if ($client !== 'phpredis') {
            return new PreflightCheck('phpredis', 'phpredis extension', PreflightCheck::WARN, "REDIS_CLIENT={$client} (phpredis recommended in prod)");
        }

        return extension_loaded('redis')
            ? new PreflightCheck('phpredis', 'phpredis extension', PreflightCheck::PASS, 'loaded')
            : new PreflightCheck('phpredis', 'phpredis extension', PreflightCheck::FAIL, 'REDIS_CLIENT=phpredis but the ext-redis OS extension is not installed');
    }

    public function agentsQueue(): PreflightCheck
    {
        $driver = (string) config('queue.connections.agents.driver');

        return $driver === 'redis'
            ? new PreflightCheck('agents_queue', 'Agents queue (background turns)', PreflightCheck::PASS, 'driver=redis, queue='.(string) config('queue.connections.agents.queue'))
            : new PreflightCheck('agents_queue', 'Agents queue (background turns)', PreflightCheck::FAIL, "driver={$driver} — background turns need a redis-backed 'agents' connection + a Horizon worker");
    }

    public function filesDisk(): PreflightCheck
    {
        return $this->guard('files_disk', 'Chat files disk (read/write)', function (): array {
            $disk = (string) config('agents.files.disk');
            $probe = 'healthcheck-'.Str::random(8).'.txt';

            Storage::disk($disk)->put($probe, 'ok');
            $readBack = Storage::disk($disk)->get($probe) === 'ok';
            Storage::disk($disk)->delete($probe);

            if (! $readBack) {
                return [PreflightCheck::FAIL, "disk '{$disk}' did not read back what was written"];
            }
            if ($disk === 'local' && app()->environment('production')) {
                return [PreflightCheck::WARN, "disk 'local' in production — set AGENTS_FILES_DISK to the object-storage bucket (ADR §23)"];
            }

            return [PreflightCheck::PASS, "disk '{$disk}' read/write ok"];
        });
    }

    public function webSearchKey(bool $probe = false): PreflightCheck
    {
        // The Laravel runtime's web_search backend is chosen by
        // agents.web.search_provider (default Brave; Gemini is the fallback), so
        // the precondition is whichever provider's key that resolves to. Check
        // the actual bound provider rather than assuming one vendor.
        $provider = (string) config('agents.web.search_provider');
        $label = 'Web search API key ('.ucfirst($provider !== '' ? $provider : 'default').')';
        $backend = app(\App\Services\AgentRuntime\Contracts\WebSearchProvider::class);

        if (! $backend->isConfigured()) {
            return new PreflightCheck('web_search', $label, PreflightCheck::FAIL, "the {$provider} web_search key is empty — the web_search tool is disabled (web_fetch is unaffected)");
        }
        if (! $probe) {
            return new PreflightCheck('web_search', $label, PreflightCheck::PASS, 'set (use --probe for a live call)');
        }

        // Probe the real bound backend end-to-end (a cheap 1-result search).
        return $this->guard('web_search', $label, function () use ($backend): array {
            $results = $backend->search('ping', 1);

            return [PreflightCheck::PASS, 'live call ok ('.count($results).' results)'];
        });
    }

    public function ffprobe(): PreflightCheck
    {
        // Any binary the runtime shells out to should be asserted RUNNABLE, not
        // merely present: a file that exists but cannot execute (mode 644, wrong
        // arch, missing shared object) passes a file-exists check and then fails
        // every call. WARN rather than FAIL — the runtime still serves; only the
        // feature that needs the binary degrades.
        //
        // Nothing in the kernel needs ffprobe; this stays as the worked example of
        // the check, and `agent.required_binaries` is the list to add yours to.
        $binary = (string) config('agent.ffprobe_path', 'ffprobe');

        try {
            $process = new Process([$binary, '-version']);
            $process->setTimeout(10);
            $process->run();
            $ok = $process->isSuccessful();
            $version = trim((string) strtok($process->getOutput(), "\n"));
        } catch (Throwable $e) {
            $ok = false;
            $version = $e->getMessage();
        }

        if ($ok) {
            return new PreflightCheck('ffprobe', 'ffprobe (creative video analysis)', PreflightCheck::PASS, $version !== '' ? $version : 'runnable');
        }

        return new PreflightCheck(
            'ffprobe',
            'ffprobe (creative video analysis)',
            PreflightCheck::WARN,
            "'{$binary}' not runnable — install ffmpeg (or set FFPROBE_PATH). Until then every competitor VIDEO teardown (why_it_works) fails closed and SILENTLY; image/carousel analysis is unaffected",
        );
    }

    public function turnTimeouts(): PreflightCheck
    {
        $wall = (int) config('agents.limits.chat_wall_seconds');
        $floor = $wall + 20;

        return new PreflightCheck(
            'timeouts',
            'Web-tier timeouts vs chat wall',
            PreflightCheck::WARN,
            "chat turns run up to {$wall}s in-request — confirm php-fpm request_terminate_timeout & nginx fastcgi_read_timeout >= {$floor}s (not visible from PHP)",
        );
    }

    /**
     * Run a check body, converting any thrown error into a FAIL result.
     *
     * @param  callable(): array{0: string, 1: string}  $body
     */
    private function guard(string $key, string $label, callable $body): PreflightCheck
    {
        try {
            [$status, $detail] = $body();

            return new PreflightCheck($key, $label, $status, $detail);
        } catch (Throwable $e) {
            return new PreflightCheck($key, $label, PreflightCheck::FAIL, $e->getMessage());
        }
    }
}
