<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Models\AiEmployee;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Chat files for the laravel cohort (ADR-0024 §23): the object-storage
 * successor of SSHing uploads to a VM's media/inbound and catting generated
 * files back out. Everything lives under a per-employee prefix
 * (agents/{employee}/…) so a stored key is both a stable reference a turn's
 * tools can read and a tenancy fence — a reference outside the employee's own
 * prefix is refused.
 */
final class AgentFileStore
{
    public function disk(): Filesystem
    {
        return Storage::disk((string) config('agents.files.disk'));
    }

    /**
     * Store an inbound chat upload and return its storage key — the stable
     * reference the chat message carries and a turn's tools resolve.
     */
    public function storeInbound(AiEmployee $employee, UploadedFile $file): string
    {
        $key = $this->key($employee, (string) config('agents.files.inbound_prefix'), $file->getClientOriginalName() ?: 'file');
        $this->disk()->put($key, (string) file_get_contents($file->getRealPath()));

        return $key;
    }

    /**
     * Store agent-produced bytes for download and return the storage key
     * (the deliver_file surface — ENG-606).
     */
    public function storeOutbound(AiEmployee $employee, string $name, string $contents): string
    {
        $key = $this->key($employee, (string) config('agents.files.outbound_prefix'), $name);
        $this->disk()->put($key, $contents);

        return $key;
    }

    /** Whether a reference names a file that exists and belongs to the employee. */
    /**
     * Store long-lived KB media (e.g. a cached creator avatar, ENG-668) under
     * the employee's `media/` prefix. Unlike inbound/outbound, the name is
     * DETERMINISTIC (caller-derived) so a re-capture overwrites in place, and
     * the prefix sits outside {@see prune()}'s reach — media lives until the
     * row (or employee) does. Removed with everything else by {@see purge()}.
     */
    public function storeMedia(AiEmployee $employee, string $name, string $contents): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'file';
        $key = "agents/{$employee->id}/media/{$safe}";
        $this->disk()->put($key, $contents);

        return $key;
    }

    public function exists(AiEmployee $employee, string $reference): bool
    {
        $key = $this->resolve($employee, $reference);

        return $key !== null && $this->disk()->exists($key);
    }

    public function size(AiEmployee $employee, string $reference): int
    {
        $key = $this->requireKey($employee, $reference);

        return $this->disk()->size($key);
    }

    /** Read the bytes a reference points at (tenancy-checked). */
    public function get(AiEmployee $employee, string $reference): string
    {
        $key = $this->requireKey($employee, $reference);

        return (string) $this->disk()->get($key);
    }

    /**
     * A short-lived signed download URL for a reference — expiry independent of
     * the disk driver, so it works on local dev and object storage alike.
     */
    public function signedDownloadUrl(AiEmployee $employee, string $reference, ?int $ttlMinutes = null): string
    {
        $this->requireKey($employee, $reference); // fail early on a foreign/absent ref
        $ttl = $ttlMinutes ?? (int) config('agents.files.signed_url_ttl_minutes');

        return URL::temporarySignedRoute('employees.chat.file', now()->addMinutes($ttl), [
            'employee' => $employee->id,
            'path' => $reference,
        ]);
    }

    /**
     * Prune inbound + outbound files older than `retention_days` for an
     * employee (Pinned defaults: 90 days). Returns the count removed.
     */
    public function prune(AiEmployee $employee, ?int $days = null): int
    {
        $cutoff = Carbon::now()->subDays($days ?? (int) config('agents.files.retention_days'));
        $disk = $this->disk();
        $removed = 0;
        foreach ([config('agents.files.inbound_prefix'), config('agents.files.outbound_prefix')] as $prefix) {
            $base = "agents/{$employee->id}/{$prefix}";
            foreach ($disk->files($base) as $file) {
                if (Carbon::createFromTimestamp($disk->lastModified($file))->lessThan($cutoff)) {
                    $disk->delete($file);
                    $removed++;
                }
            }
        }

        return $removed;
    }

    /**
     * Remove every stored file for an employee — the whole per-employee prefix.
     * Used when the employee is destroyed (ENG-615): storage leaves no trace.
     */
    public function purge(AiEmployee $employee): void
    {
        $this->disk()->deleteDirectory("agents/{$employee->id}");
    }

    /**
     * Resolve a reference to a concrete disk key, or null if it doesn't belong
     * to this employee. The reference IS the key; we only assert the tenancy
     * prefix and reject path traversal.
     */
    public function resolve(AiEmployee $employee, string $reference): ?string
    {
        $reference = ltrim(trim($reference), '/');
        if ($reference === '' || str_contains($reference, '..')) {
            return null;
        }

        return str_starts_with($reference, "agents/{$employee->id}/") ? $reference : null;
    }

    private function requireKey(AiEmployee $employee, string $reference): string
    {
        $key = $this->resolve($employee, $reference);
        abort_if($key === null, 404, 'File not found.');

        return $key;
    }

    private function key(AiEmployee $employee, string $prefix, string $name): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'file';

        return "agents/{$employee->id}/{$prefix}/".Str::uuid().'-'.$safe;
    }
}
