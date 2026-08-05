<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\IntegrationProvider;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\AiEmployee
 */
final class AiEmployeeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'status' => $this->status,
            'model' => $this->model,
            'is_internal' => $this->is_internal,
            // Cohort marker (ENG-623) — the frontend hides VM lifecycle controls
            // (deploy/stop/restart) for the in-process cohort.
            'runtime' => $this->runtime,
            'ip_address' => $this->ip_address,
            'is_online' => $this->isOnline(),
            'last_health_check' => $this->last_health_check,
            'health_failures' => $this->health_failures,
            'runtime_suspended_at' => $this->runtime_suspended_at?->toISOString(),
            'runtime_suspend_reason' => $this->runtime_suspend_reason,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),

            // Relationships
            'blueprint' => new BlueprintResource($this->whenLoaded('blueprint')),
            'user' => new UserResource($this->whenLoaded('user')),
            'activity_logs' => $this->whenLoaded('activityLogs', fn () => ActivityLogResource::collection($this->activityLogs)->resolve()),

            // Sensitive data only for owner/admin
            'slack_connected' => $this->integrations()
                ->where('provider', IntegrationProvider::SLACK)
                ->where('is_active', true)
                ->exists(),

            // Connected Slack workspace name — only when integrations are
            // eager-loaded (e.g. the employees index), to avoid an N+1.
            'slack_workspace' => $this->whenLoaded('integrations', fn () => $this->integrations
                ->first(fn ($i) => $i->provider === IntegrationProvider::SLACK && $i->is_active)
                ?->external_account_name),

            // LLM usage (from one-to-one EmployeeLlmUsage)
            'llm_usage' => $this->whenLoaded('llmUsage', function () {
                /** @var \App\Models\EmployeeLlmUsage|null $usage */
                $usage = $this->llmUsage;
                if (! $usage) {
                    return null;
                }

                // 1 credit = $X (config('credits.dollar_rate'), default 0.0025).
                // Credits used = period dollar spend / dollar_rate. Whole-credit
                // floor matches the Billing page presentation format.
                $dollarRate = (float) config('credits.dollar_rate', 0.0025);
                $periodCostUsd = (float) $usage->current_period_cost_usd;
                $periodCreditsUsed = $dollarRate > 0
                    ? (int) floor($periodCostUsd / $dollarRate)
                    : 0;

                return [
                    'total_cost' => $usage->total_cost,
                    'input_tokens' => $usage->input_tokens,
                    'output_tokens' => $usage->output_tokens,
                    'call_count' => $usage->call_count,
                    'usage_limit' => $usage->usage_limit,
                    'usage_percent' => $usage->usagePercent(),
                    'period_cost_usd' => $periodCostUsd,
                    'period_credits_used' => $periodCreditsUsed,
                    'period_started_at' => $usage->current_period_started_at?->toISOString(),
                    'last_debited_cost_usd' => (float) $usage->last_debited_cost_usd,
                    'synced_at' => $usage->synced_at?->toISOString(),
                ];
            }),
            'server_id' => $this->when($this->canViewSensitiveData($request), $this->server_id),
            'cloud_instance_id' => $this->when($this->canViewSensitiveData($request), $this->cloud_instance_id),
            'cloud_provider' => $this->when($this->canViewSensitiveData($request), $this->cloud_provider),
            'tailscale_ip' => $this->when($this->canViewSensitiveData($request), $this->tailscale_ip),
            'config' => $this->when($this->canViewSensitiveData($request), $this->config),
            'channels' => $this->when($this->canViewSensitiveData($request), $this->channels),
            'permissions' => $this->when($this->canViewSensitiveData($request), $this->permissions),
        ];
    }

    /**
     * Check if the current user can view sensitive data for this employee.
     */
    private function canViewSensitiveData(Request $request): bool
    {
        $user = $request->user();

        return $user && (
            $user->is_admin ||
            $this->user_id === $user->id
        );
    }
}
