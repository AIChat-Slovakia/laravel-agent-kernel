<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use App\Contracts\DeclaresSideEffects;
use App\Contracts\PresentsEntities;
use App\Models\AiEmployee;
use App\Services\Agent\AgentFileStore;
use App\Services\AgentTools\AgentToolService;
use App\Services\AgentTools\Contracts\AgentTool;
use App\Services\AgentTools\Contracts\ProjectsForModel;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;

/**
 * The SDK bridge for the 47 existing AgentTool classes (ADR-0024 §5/§12):
 * one SDK tool per integration tool, action-dispatched exactly like the VM
 * proxy was ({action, params}) — the skill corpus already speaks that shape.
 * Execution goes straight through AgentToolService::executeAction, so every
 * platform guard (disabled actions, throttles, Apify/image billing
 * preflights, credential resolution + scrubbing, proxy logging) rides along
 * unchanged. Errors come back as tool TEXT so the model can adapt mid-turn.
 */
final class AgentToolAdapter implements DeclaresSideEffects, PresentsEntities, Tool
{
    /**
     * The most recent FULL execute() result on this adapter instance, cached so
     * the card/entity channel reads the full data even when the model-facing
     * result was projected down (ENG-696/ENG-694 A2). One adapter instance backs
     * both handle() and toEntities() for a tool within a turn (ToolRegistry
     * builds it once; AgentTurnRunner registers that same instance as the
     * presenter), and tool calls run sequentially — so the last full result is
     * the one toEntities() is being asked to present. Null before the first
     * call (or on a replayed event with no live handle()), where toEntities()
     * falls back to the decoded result it was handed.
     *
     * @var array<string, mixed>|null
     */
    private ?array $lastFullResult = null;

    public function __construct(
        private readonly AgentTool $tool,
        private readonly AiEmployee $employee,
        private readonly AgentToolService $service,
        private readonly ?string $sessionId = null,
    ) {}

    public function name(): string
    {
        return $this->tool->name();
    }

    public function description(): string
    {
        return $this->tool->label().'. Actions: '.implode(', ', $this->tool->actions())
            .'. Parameter shapes are documented in the matching capability reference (load_skill).';
    }

    public function handle(ToolRequest $request): string
    {
        $action = (string) $request['action'];
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];

        try {
            $result = $this->service->executeAction(
                $this->employee,
                $this->tool->name(),
                $action,
                $this->hydrateFileParams($params),
                sourceIp: 'runtime',
                sessionId: $this->sessionId,
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return 'Tool error ('.$e->getStatusCode().'): '.($e->getMessage() ?: 'request refused.');
        } catch (\Throwable $e) {
            return 'Tool error: '.$e->getMessage();
        }

        // Keep the FULL result for the card/entity channel (ENG-696): toEntities()
        // reads this, not the projected model string, so dropping a render-only
        // field from the model result never blanks the card.
        $this->lastFullResult = $result;

        // Leanness contract (ENG-691/ENG-693): the model sees the tool's
        // PROJECTED result — heavy / render-only fields (signed media URLs,
        // thumbnails, raw payloads) trimmed out. A tool that doesn't declare
        // ProjectsForModel is the identity projection. The FULL $result is kept
        // for the card/entity channel + server-side stash (wired in 693-b), so
        // projecting away a field for the model never blanks the card.
        $modelResult = $this->tool instanceof ProjectsForModel
            ? $this->tool->projectForModel($result, $action)
            : $result;

        $json = (string) json_encode($modelResult, JSON_UNESCAPED_SLASHES);

        $this->warnIfOverSoftBudget($json, $action);

        return $this->capResult($json, $action);
    }

    /**
     * Leanness soft budget (ENG-697): warn — well below the 32 KB hard cap — when
     * a model-facing result is fatter than a lean projection should be. Unlike
     * capResult this does NOT alter the result; it is the early signal that a
     * tool needs a (better) projectForModel before its growth turns into a
     * hard-cap truncation. A lean tool never trips it; 0 disables the check.
     */
    private function warnIfOverSoftBudget(string $json, string $action): void
    {
        $soft = (int) config('agents.limits.tool_result_soft_budget_bytes', 8000);
        if ($soft <= 0 || strlen($json) <= $soft) {
            return;
        }

        Log::warning('AgentToolAdapter — model-facing result over soft budget', [
            'tool' => $this->tool->name(),
            'action' => $action,
            'employee_id' => $this->employee->id,
            'session_id' => $this->sessionId,
            'bytes' => strlen($json),
            'soft_budget_bytes' => $soft,
        ]);
    }

    /**
     * Last-resort byte cap on a single tool result. The PRIMARY mechanism for
     * keeping a result inside the turn's context window is now per-tool
     * projection (ProjectsForModel::projectForModel, applied in handle()): a
     * heavy tool returns only the model-facing fields, so a well-behaved tool
     * never reaches this cap. This backstop stays as the net for a tool that
     * hasn't been made lean yet (2026-07-15 incident: tiktok-discovery returned
     * raw upstream API dumps at ~2.5 MB/call, which accumulated across a
     * multi-step research turn until Azure rejected a later generation with
     * `context_length_exceeded`, dead-ending the turn). Anything above the cap
     * collapses to a lean, VALID JSON notice — a head sample plus an explicit
     * "narrow your query" signal — instead of the blob, and logs a warning so
     * the un-projected tool gets fixed. In normal operation it should not fire.
     */
    private function capResult(string $json, string $action): string
    {
        $max = (int) config('agents.limits.max_tool_result_bytes', 32000);
        if ($max <= 0 || strlen($json) <= $max) {
            return $json;
        }

        // NEVER silent: a truncation means a tool handed back more than a turn can
        // hold, which is a projection bug in that tool (it should return only the
        // fields the model needs — see CreatorSourcingTool::slimCreatorForModel).
        // This last-resort byte-cap keeps the turn alive, but the warning is the
        // signal to go make the tool lean so the cap stops firing.
        Log::warning('AgentToolAdapter — tool result truncated at the hard byte cap.', [
            'tool' => $this->tool->name(),
            'action' => $action,
            'employee_id' => $this->employee->id,
            'session_id' => $this->sessionId,
            'original_bytes' => strlen($json),
            'cap_bytes' => $max,
        ]);

        // Keep a small head so the model still sees the shape/first rows, then a
        // clear instruction. The head is a fraction of the cap so the whole notice
        // stays well under it.
        $head = mb_strcut($json, 0, (int) min($max / 4, 8000));

        return (string) json_encode([
            'truncated' => true,
            'original_bytes' => strlen($json),
            'cap_bytes' => $max,
            'note' => 'This tool returned more data than fits the turn context and was truncated. '
                .'Re-run with a narrower query, fewer items, or a tighter filter to get complete, usable results — '
                .'do not rely on the partial sample below.',
            'head_sample' => $head,
        ], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Resolve chat-upload references to real files (ADR-0024 §23). A param
     * whose string value is one of THIS employee's storage keys
     * (agents/{id}/…) is a file the user attached; hydrate it into an
     * UploadedFile so file-consuming tools (WhisperTool, …) read the bytes
     * exactly as they did from the VM's media/inbound. Non-reference strings
     * pass through untouched, so the tenancy-prefixed keys are unambiguous.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function hydrateFileParams(array $params): array
    {
        $store = app(AgentFileStore::class);
        foreach ($params as $key => $value) {
            if (! is_string($value) || $store->resolve($this->employee, $value) === null || ! $store->exists($this->employee, $value)) {
                continue;
            }
            $bytes = $store->get($this->employee, $value);
            $tmp = tempnam(sys_get_temp_dir(), 'agentfile');
            file_put_contents($tmp, $bytes);
            // Strip the "{uuid}-" storage prefix to recover the user's filename.
            $name = preg_replace('/^[0-9a-f-]{36}-/i', '', basename($value)) ?: basename($value);
            $params[$key] = new UploadedFile($tmp, $name, null, null, true);
        }

        return $params;
    }

    /**
     * Write-capable tools are side-effecting (ADR §4). Conservative: the
     * action is only known at handle() time, so ANY write action marks the
     * whole tool — a failed turn that touched it never auto-retries.
     */
    public function hasSideEffects(): bool
    {
        return in_array('write', $this->tool->actionPermissions(), true);
    }

    public function toEntities(array $result): array
    {
        // Present from the FULL execute() result (cached in handle()), not the
        // projected model view AgentTurnRunner decodes and passes in — otherwise
        // a tool that projects heavy render fields (avatar, thumbnail, media URL)
        // out of the model result would blank its card (ENG-696/ENG-694 A2). The
        // fallback keeps replayed events (no live handle() on this instance) and
        // non-projecting tools behaving exactly as before.
        $full = $this->lastFullResult ?? $result;

        return EntityCaps::apply(EntityPresenters::for($this->tool->name(), $full));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()
                ->description('One of: '.implode(', ', $this->tool->actions()))
                ->required(),
            'params' => $schema->object()
                ->description('Action-specific parameters (see the capability reference).'),
        ];
    }
}
