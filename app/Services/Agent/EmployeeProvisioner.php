<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Enums\EmployeeStatus;
use App\Models\AiEmployee;
use App\Services\AgentKb\KbTemplateSeeder;
use App\Services\AgentRuntime\WorkspaceFileSeeder;
use App\Services\LiteLlmKeyService;
use Throwable;

/**
 * Provisions a laravel-cohort employee entirely on the platform (ADR-0024
 * §26/§27/§33): mint the per-agent LiteLLM key, seed the workspace files
 * (ENG-590) and the central KB templates (ENG-614), then flip the status to
 * online. There is NO cloud instance, SSH, bootstrap wait, or warm pool — the
 * whole path is DB rows + a single LiteLLM mint, so it completes in seconds.
 *
 * Status model: draft → pending_payment → provisioning → online (+ error on a
 * seed failure). `bootstrapping` never occurs for this cohort. The operation is
 * idempotent — re-running never re-mints a key or duplicates rows.
 */
final class EmployeeProvisioner
{
    public function __construct(
        private readonly LiteLlmKeyService $liteLlmKeys,
        private readonly WorkspaceFileSeeder $workspaceFiles,
        private readonly KbTemplateSeeder $kbTemplates,
    ) {}

    public function provision(AiEmployee $employee): AiEmployee
    {
        $employee->forceFill([
            'runtime' => AiEmployee::RUNTIME_LARAVEL,
            'kb_store' => 'central',
            'status' => EmployeeStatus::PROVISIONING,
        ])->save();

        try {
            $this->mintKey($employee);
            $this->workspaceFiles->seed($employee);
            $this->kbTemplates->seed($employee);
        } catch (Throwable $e) {
            $employee->update(['status' => EmployeeStatus::ERROR]);

            throw $e;
        }

        $employee->update(['status' => EmployeeStatus::ONLINE]);

        return $employee->refresh();
    }

    /**
     * Mint the per-agent virtual key, unless one is already present (idempotent
     * re-provision). The LiteLLM proxy is the only network call in the path.
     */
    private function mintKey(AiEmployee $employee): void
    {
        if (is_string($employee->litellm_key) && $employee->litellm_key !== '') {
            return;
        }

        $minted = $this->liteLlmKeys->mint($employee);

        $employee->update([
            'litellm_key' => $minted['key'],
            'litellm_key_alias' => $minted['key_alias'],
            'litellm_key_minted_at' => now(),
        ]);
    }
}
