<?php

declare(strict_types=1);

namespace App\Services\AgentTools\Contracts;

use App\Enums\IntegrationProvider;
use App\Models\AiEmployee;

interface AgentTool
{
    /** Tool name used in routes, e.g. 'shopify', 'klaviyo' */
    public function name(): string;

    /** Human-readable label */
    public function label(): string;

    /** The IntegrationProvider enum this tool requires */
    public function provider(): IntegrationProvider;

    /**
     * List of action names this tool supports.
     *
     * @return array<int, string>
     */
    public function actions(): array;

    /**
     * Read/write classification for each action returned by actions().
     * Keys must match actions() values exactly. Values must be 'read' or 'write'.
     * Used by the UI to render badges and the per-integration Read-only mode toggle.
     *
     * @return array<string, 'read'|'write'>
     */
    public function actionPermissions(): array;

    /**
     * Execute an action. Returns the response array to send to the agent.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $credentials
     * @return array<string, mixed>
     */
    public function execute(
        AiEmployee $employee,
        string $action,
        array $params,
        array $credentials,
    ): array;

    /**
     * Ordered list of read-only action recipes the tool considers a useful
     * business snapshot. Currently unconsumed (the AUTO-ONBOARDING snapshot
     * stage was removed); kept on the contract for the upcoming
     * dashboard-onboarding KB seeding, which will collect the same snapshots
     * platform-side. Each recipe is an array:
     *
     *   ['action' => 'name', 'params' => array | Closure]
     *
     * When 'params' is a Closure, it receives a map of prior step results
     * keyed by their action name and must return either the resolved params
     * array or null. Returning null skips this step (discovery yielded
     * nothing) without aborting later steps. This enables two-step recipes
     * like "list_properties then run_report on the first one".
     *
     * Recipes run in declared order. Return [] to opt out.
     *
     * Every action referenced MUST be 'read' in actionPermissions().
     *
     * @return list<array{action: string, params: array<string, mixed>|\Closure(array<string, array<string, mixed>>): (array<string, mixed>|null)}>
     */
    public function defaultSnapshotActions(): array;
}
