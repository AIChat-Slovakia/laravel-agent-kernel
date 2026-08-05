<?php

declare(strict_types=1);

namespace App\Services\Workspace;

use Illuminate\Support\Facades\Process;

/**
 * Git-backed access to resources/workspace_content/ on the platform repo.
 *
 * The "content version" is the git tree SHA of resources/workspace_content/ —
 * it changes only when shipped content changes, and `git archive <treeSha>`
 * reconstructs the exact tree for any past version (the BASE of a 3-way merge).
 *
 * The platform server is a git checkout, so these operations are reliable in
 * production. In environments without git / a clean checkout they return
 * null / false and callers degrade to "can't update in place — reprovision".
 *
 * Not final: the updater depends on it for git I/O, so tests subclass/mock it.
 */
class WorkspaceContentRepository
{
    /** Subtree, relative to the repo root, that gets shipped to VMs. */
    public const SUBPATH = 'resources/workspace_content';

    public function __construct(
        private readonly ?string $repoPath = null,
    ) {}

    private function repo(): string
    {
        return $this->repoPath ?? base_path();
    }

    /**
     * Current content version = tree SHA of resources/workspace_content at HEAD.
     */
    public function currentVersion(): ?string
    {
        $result = Process::path($this->repo())->timeout(10)->run([
            'git', 'rev-parse', 'HEAD:'.self::SUBPATH,
        ]);

        if (! $result->successful()) {
            return null;
        }

        $sha = trim($result->output());

        return $sha !== '' ? $sha : null;
    }

    /**
     * True if `git archive` can resolve this version (i.e. the object exists).
     */
    public function hasVersion(string $version): bool
    {
        return Process::path($this->repo())->timeout(10)
            ->run(['git', 'cat-file', '-e', $version.'^{tree}'])
            ->successful();
    }

    /**
     * Export a content version's tree into $destDir. The tree's top-level
     * entries (skills/, workspace/, configs/) land directly under $destDir.
     *
     * Returns false if the version can't be resolved or extraction fails.
     */
    public function export(string $version, string $destDir): bool
    {
        if (! is_dir($destDir) && ! @mkdir($destDir, 0755, true)) {
            return false;
        }

        // `git archive <tree>` streams a tar of that tree's contents; pipe into
        // tar -x. Run through a shell so the pipe is honoured.
        $repo = escapeshellarg($this->repo());
        $ver = escapeshellarg($version);
        $dest = escapeshellarg($destDir);

        $result = Process::timeout(30)->run(
            "git -C {$repo} archive {$ver} | tar -x -C {$dest}"
        );

        return $result->successful();
    }

    /**
     * Export a content version into $destDir, remapped to the VM workspace layout:
     * the repo's skills/ stays at skills/, the repo's workspace/* is hoisted to the
     * root (that's where it lives on the VM), and configs/ is dropped (baked into
     * the image, never in the tracked set). The result is directly comparable to a
     * tree pulled off ~/.openclaw/workspace.
     *
     * Returns false if the version can't be resolved or extraction fails.
     */
    public function exportTracked(string $version, string $destDir): bool
    {
        $staging = sys_get_temp_dir().'/ws-export-'.bin2hex(random_bytes(5));
        if (! $this->export($version, $staging)) {
            $this->rrmdir($staging);

            return false;
        }

        if (! is_dir($destDir) && ! @mkdir($destDir, 0755, true)) {
            $this->rrmdir($staging);

            return false;
        }

        // skills/ -> skills/
        if (is_dir($staging.'/skills')) {
            $this->copyTree($staging.'/skills', $destDir.'/skills');
        }
        // workspace/* -> root
        if (is_dir($staging.'/workspace')) {
            $this->copyTree($staging.'/workspace', $destDir);
        }

        $this->rrmdir($staging);

        return true;
    }

    private function copyTree(string $from, string $to): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        $prefixLen = strlen(rtrim($from, '/')) + 1;
        foreach ($it as $item) {
            $rel = substr($item->getPathname(), $prefixLen);
            $target = rtrim($to, '/').'/'.$rel;
            if ($item->isDir()) {
                @mkdir($target, 0755, true);
            } else {
                @mkdir(dirname($target), 0755, true);
                copy($item->getPathname(), $target);
            }
        }
    }

    private function rrmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
