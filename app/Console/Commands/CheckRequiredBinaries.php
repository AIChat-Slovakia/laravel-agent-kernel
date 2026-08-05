<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Assert on a schedule that every required external binary is present **and
 * runnable**. Exits non-zero when any is not, so a scheduler or CI step can act on
 * it; the binaries checked come from `config('agent.required_binaries')`.
 *
 * ## Why an assertion rather than an inferred failure rate
 *
 * `ffprobe` was absent on prod, so every reel teardown failed a 422 duration gate,
 * swallowed as best-effort, with **nothing in `failed_jobs`** — invisible until a
 * human noticed the feature had never worked. That failure mode produced no
 * statistics, so there was nothing for a rate-based detector to see. Asserting the
 * prerequisite exists is both cheaper and dramatically earlier than detecting the
 * statistical shape of its absence.
 *
 * ⚠️ "Runnable", not "on disk". This repo has shipped the present-but-not-executable
 * bug already: provisioned workspace scripts landed mode 644, so a file-exists check
 * passed while every invocation died with "Permission denied". So each binary is
 * actually executed.
 */
final class CheckRequiredBinaries extends Command
{
    protected $signature = 'agents:check-binaries';

    protected $description = 'Assert every required external binary is present and runnable (ENG-912); non-zero if any is not';

    /**
     * Long enough for a cold-cache exec on a loaded box, short enough that a hung
     * binary cannot wedge the scheduler.
     */
    private const PROBE_TIMEOUT_SECONDS = 10;

    public function handle(): int
    {
        /** @var array<string, string> $required */
        $required = (array) config('agent.required_binaries', []);

        $missing = 0;

        foreach ($required as $binary => $breaks) {
            $binary = (string) $binary;
            $failure = $this->probe($binary);

            if ($failure === null) {
                $this->line("  ok   {$binary}");

                continue;
            }

            $missing++;
            $this->error("  FAIL {$binary} — {$failure}");

            // The feature name is what turns "a binary is missing" into something an
            // operator can weigh against everything else on their plate.
            Log::error('required_binary_missing', [
                'binary' => $binary,
                'breaks' => (string) $breaks,
                'detail' => $failure,
                'effect' => 'that feature is failing closed and SILENTLY — no failed_jobs row is written',
            ]);
        }

        if ($missing > 0) {
            return self::FAILURE;
        }

        $this->info(count($required).' required binary/binaries present.');

        return self::SUCCESS;
    }

    /**
     * Null when the binary ran; otherwise why it did not.
     */
    private function probe(string $binary): ?string
    {
        try {
            // `-version` is understood by ffprobe/ffmpeg/chromium/php alike. A binary
            // that exists but cannot execute (mode 644, wrong arch, missing shared
            // object) fails here, which is the whole point.
            $process = new Process([$binary, '-version']);
            $process->setTimeout(self::PROBE_TIMEOUT_SECONDS);
            $process->run();

            if ($process->isSuccessful()) {
                return null;
            }

            // A non-zero exit with output is a binary that RAN and disliked the flag —
            // which still proves it is present and executable, and that is all this
            // assertion claims. Treating "unknown option" as missing would page for a
            // perfectly healthy dependency.
            $output = trim($process->getOutput().$process->getErrorOutput());
            if ($output !== '' && ! $this->looksUnavailable($output)) {
                return null;
            }

            return $output === '' ? 'exited '.$process->getExitCode().' with no output' : $output;
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    private function looksUnavailable(string $output): bool
    {
        $lower = strtolower($output);

        foreach (['not found', 'no such file', 'permission denied', 'cannot execute', 'exec format error'] as $tell) {
            if (str_contains($lower, $tell)) {
                return true;
            }
        }

        return false;
    }
}
