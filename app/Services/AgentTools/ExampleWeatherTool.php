<?php

declare(strict_types=1);

namespace App\Services\AgentTools;

use App\Enums\IntegrationProvider;
use App\Models\AiEmployee;
use App\Services\AgentTools\Contracts\AgentTool;
use App\Services\Billing\ToolUsageSink;
use Illuminate\Support\Facades\Http;

/**
 * A working integration tool, kept minimal on purpose. Copy this file to start a
 * new one; don't extend it.
 *
 * It exercises every part of the contract you will need:
 *
 *  - a credentialed provider (`example_weather`, an api_key integration), so the
 *    tool is invisible to an agent until its owner connects one;
 *  - both a read action and a write action, correctly classified in
 *    {@see actionPermissions()} — that classification is what the per-integration
 *    read-only toggle enforces, so a write mislabelled `read` is a real hole;
 *  - the `_meta` envelope AgentToolService reads for the audit row;
 *  - a metered call pushed to {@see ToolUsageSink} rather than returned in the
 *    result, which is what keeps usage attributed when this tool is called from
 *    inside another one.
 *
 * ## Three things that will bite you
 *
 * 1. **Register it.** Add the class to `config('tools.registered')`. A tool that
 *    exists but isn't listed is simply absent — nothing warns you.
 *
 * 2. **Return, don't throw, on upstream failure.** The agent parses your return
 *    value as JSON. An exception becomes an HTML error page, which reaches the
 *    model as unparseable garbage instead of "the call failed, try something else".
 *    AgentToolService catches connection errors for you; anything else is yours.
 *
 * 3. **Never echo credentials.** Responses are scrubbed against the agent's own
 *    credentials and `tools.scrubbed_config_secrets`, but the scrub only knows the
 *    secrets it has been told about. Don't put a key in a message.
 */
final class ExampleWeatherTool implements AgentTool
{
    public function __construct(private readonly ToolUsageSink $usage) {}

    public function name(): string
    {
        return 'example-weather';
    }

    public function label(): string
    {
        return 'Example Weather';
    }

    public function provider(): IntegrationProvider
    {
        return IntegrationProvider::EXAMPLE_WEATHER;
    }

    /** @return array<int, string> */
    public function actions(): array
    {
        return ['current_conditions', 'set_alert'];
    }

    /**
     * ⚠️ Keys must match {@see actions()} exactly, and every action must appear.
     * This map is the only thing standing between an agent in read-only mode and a
     * write it was not supposed to make.
     *
     * @return array<string, 'read'|'write'>
     */
    public function actionPermissions(): array
    {
        return [
            'current_conditions' => 'read',
            'set_alert' => 'write',
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $credentials
     * @return array<string, mixed>
     */
    public function execute(
        AiEmployee $employee,
        string $action,
        array $params,
        array $credentials,
    ): array {
        return match ($action) {
            'current_conditions' => $this->currentConditions($params, $credentials),
            'set_alert' => $this->setAlert($params, $credentials),
            // Unreachable in practice — AgentToolService already 404s an action
            // that isn't in actions(). Kept so the match is exhaustive rather than
            // silently returning null if that guard ever moves.
            default => ['error' => "Unsupported action [{$action}].", 'status' => 400],
        };
    }

    /**
     * Read-only recipes this tool considers a useful snapshot of the connected
     * account, run in declared order. Every action referenced MUST be 'read'.
     * Return [] to opt out — most tools should.
     *
     * @return list<array{action: string, params: array<string, mixed>|\Closure(array<string, array<string, mixed>>): (array<string, mixed>|null)}>
     */
    public function defaultSnapshotActions(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $credentials
     * @return array<string, mixed>
     */
    private function currentConditions(array $params, array $credentials): array
    {
        $location = trim((string) ($params['location'] ?? ''));
        if ($location === '') {
            return ['error' => 'A `location` is required.', 'status' => 422];
        }

        $response = Http::withToken((string) ($credentials['api_key'] ?? ''))
            ->timeout(15)
            ->get('https://api.example-weather.test/v1/current', ['q' => $location]);

        // One metered call happened whether or not it succeeded — the upstream
        // bills for the request, not the outcome.
        $this->usage->record('example-weather', units: 1, usd: 0.002, meta: ['endpoint' => 'current']);

        if ($response->failed()) {
            return [
                'error' => "Weather lookup failed for [{$location}].",
                'status' => $response->status(),
                '_meta' => $this->meta('GET', 'https://api.example-weather.test/v1/current', $response->status()),
            ];
        }

        return [
            'location' => $location,
            'conditions' => $response->json('current', []),
            '_meta' => $this->meta('GET', 'https://api.example-weather.test/v1/current', $response->status()),
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $credentials
     * @return array<string, mixed>
     */
    private function setAlert(array $params, array $credentials): array
    {
        $location = trim((string) ($params['location'] ?? ''));
        $threshold = $params['threshold_celsius'] ?? null;

        if ($location === '' || ! is_numeric($threshold)) {
            return ['error' => 'Both `location` and a numeric `threshold_celsius` are required.', 'status' => 422];
        }

        $response = Http::withToken((string) ($credentials['api_key'] ?? ''))
            ->timeout(15)
            ->post('https://api.example-weather.test/v1/alerts', [
                'location' => $location,
                'threshold_celsius' => (float) $threshold,
            ]);

        $this->usage->record('example-weather', units: 1, usd: 0.002, meta: ['endpoint' => 'alerts']);

        if ($response->failed()) {
            return [
                'error' => 'Could not create the alert.',
                'status' => $response->status(),
                '_meta' => $this->meta('POST', 'https://api.example-weather.test/v1/alerts', $response->status()),
            ];
        }

        return [
            'created' => true,
            'alert_id' => $response->json('id'),
            '_meta' => $this->meta('POST', 'https://api.example-weather.test/v1/alerts', $response->status()),
        ];
    }

    /**
     * The envelope AgentToolService strips off and writes to the audit row. It
     * never reaches the agent, so put diagnostics here rather than in the result.
     *
     * @return array<string, mixed>
     */
    private function meta(string $method, string $url, int $status): array
    {
        return ['method' => $method, 'target_url' => $url, 'status_code' => $status];
    }
}
