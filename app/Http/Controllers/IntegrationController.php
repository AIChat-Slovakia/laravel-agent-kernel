<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\IntegrationProvider;
use App\Http\Requests\StoreIntegrationRequest;
use App\Models\AiEmployee;
use App\Models\Integration;
use App\Services\AgentTools\AgentToolService;
use App\Services\IntegrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The per-agent integrations page: connect, disconnect, and control which of a
 * connected tool's actions the agent may call.
 *
 * One generic OAuth callback ({@see handleProviderCallback}) serves every oauth
 * provider. Upstream there was a hand-written callback method per vendor — a dozen of
 * them, each re-implementing state checking slightly differently. That is where
 * inconsistent security lives. Keep the single path unless a provider genuinely
 * cannot use it, and then give it its own route rather than branching this one.
 */
final class IntegrationController extends Controller
{
    public function __construct(
        private readonly IntegrationService $service,
        private readonly AgentToolService $toolService,
    ) {}

    public function index(Request $request, AiEmployee $employee): Response
    {
        $this->authorize('view', $employee);

        // Connectable providers only: channels live elsewhere, and platform_apps are
        // credentialed from config, so there is nothing for a user to connect.
        $visibleProviders = collect(IntegrationProvider::cases())
            ->filter(fn (IntegrationProvider $p) => ! $p->isChannel() && ! $p->isPlatformApp());

        /** @var \Illuminate\Database\Eloquent\Collection<int, Integration> $integrations */
        $integrations = $employee->integrations()
            ->whereIn('provider', $visibleProviders->map(fn (IntegrationProvider $p) => $p->value)->toArray())
            ->get();

        $availableProviders = $visibleProviders
            ->map(function (IntegrationProvider $p) {
                // Read-only is DERIVED from the backing tool's action permissions,
                // never hand-authored, so the badge cannot claim something different
                // from what the agent is actually able to do.
                $tool = $this->toolService->findToolByProvider($p);
                $permissions = $tool ? $tool->actionPermissions() : [];
                $readOnly = $permissions !== []
                    && ! in_array('write', array_values($permissions), true);

                return [
                    'value' => $p->value,
                    'label' => $p->label(),
                    'auth_type' => $p->authType(),
                    'description' => $p->description(),
                    'icon_class' => $p->iconClass(),
                    'read_only' => $readOnly,
                    'capabilities' => $p->capabilities(),
                ];
            })->values();

        return Inertia::render('Employees/Integrations/Index', [
            'employee' => $employee,
            'integrations' => $integrations->map(function (Integration $i) {
                $tool = $this->toolService->findToolByProvider($i->provider);

                return [
                    'id' => $i->id,
                    'provider' => $i->provider->value,
                    'provider_label' => $i->provider->label(),
                    'auth_type' => $i->auth_type,
                    'is_active' => $i->is_active,
                    'status' => $i->status,
                    'error_message' => $i->error_message,
                    'masked_credential' => $i->masked_credential,
                    'external_account_name' => $i->external_account_name,
                    'is_expired' => $i->is_expired,
                    'needs_refresh' => $this->service->needsRefresh($i),
                    'connected_at' => $i->connected_at?->toISOString(),
                    'available_actions' => $tool ? $tool->actions() : [],
                    'action_permissions' => $tool ? $tool->actionPermissions() : [],
                    'disabled_actions' => $i->disabled_actions ?? [],
                ];
            }),
            'availableProviders' => $availableProviders,
        ]);
    }

    /** Connect an api_key provider. */
    public function store(StoreIntegrationRequest $request, AiEmployee $employee): RedirectResponse
    {
        $this->authorize('update', $employee);

        $validated = $request->validated();
        $provider = IntegrationProvider::from($validated['provider']);

        $this->service->connectApiKey($employee, $provider, $validated['api_key']);

        return back()->with('success', $provider->label().' connected successfully.');
    }

    public function destroy(Request $request, AiEmployee $employee, Integration $integration): RedirectResponse
    {
        $this->authorize('delete', $integration);

        $label = $integration->provider->label();
        $this->service->disconnect($integration);

        return back()->with('success', $label.' disconnected.');
    }

    /** Start an OAuth flow — redirects the browser to the provider. */
    public function redirectToProvider(Request $request, AiEmployee $employee, string $provider): RedirectResponse
    {
        $this->authorize('update', $employee);

        $providerEnum = IntegrationProvider::tryFrom($provider);
        abort_if($providerEnum === null, 404, 'Unknown integration provider.');

        return redirect()->away($this->service->initiateOAuth($employee, $providerEnum));
    }

    /**
     * The single OAuth callback, for every oauth provider.
     *
     * Which agent this belongs to comes from the cached `state`, not from the URL —
     * see {@see IntegrationService::handleOAuthCallback()}. A provider-reported error
     * arrives as a query parameter rather than an exception, so it is surfaced with
     * the provider's own reason instead of collapsing into a generic failure.
     */
    public function handleProviderCallback(Request $request, string $provider): RedirectResponse
    {
        $providerEnum = IntegrationProvider::tryFrom($provider);
        abort_if($providerEnum === null, 404, 'Unknown integration provider.');

        if ($request->filled('error')) {
            return redirect()
                ->route('employees.index')
                ->with('error', $providerEnum->label().' connection was cancelled: '.$request->string('error'));
        }

        $integration = $this->service->handleOAuthCallback($providerEnum, $request->query());

        return redirect()
            ->route('employees.integrations.index', $integration->ai_employee_id)
            ->with('success', IntegrationService::flashMessageFor([$integration], $providerEnum->label()));
    }

    /** Force a token refresh, then report what the provider actually said. */
    public function refresh(Request $request, AiEmployee $employee, Integration $integration): RedirectResponse
    {
        $this->authorize('update', $integration);

        $this->service->refreshToken($integration);

        return $this->service->validate($integration->refresh())
            ? back()->with('success', $integration->provider->label().' is connected.')
            : back()->with('error', $integration->error_message ?? 'That integration could not be verified.');
    }

    /**
     * Enable or disable one action of a connected integration.
     *
     * The action is validated against the tool's `actions()` rather than accepted as
     * free text, so a typo cannot write a disabled-action entry that matches nothing
     * and therefore protects nothing while reading as if it does.
     */
    public function toggleAction(Request $request, AiEmployee $employee, Integration $integration): RedirectResponse
    {
        $this->authorize('update', $integration);

        $tool = $this->toolService->findToolByProvider($integration->provider);
        abort_unless($tool !== null, 404, 'No tool registered for this integration.');

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in($tool->actions())],
            'enabled' => ['required', 'boolean'],
        ]);

        $disabled = collect($integration->disabled_actions ?? []);
        $disabled = $validated['enabled']
            ? $disabled->reject(fn ($a) => $a === $validated['action'])
            : $disabled->push($validated['action'])->unique();

        $integration->update(['disabled_actions' => $disabled->values()->all()]);

        $verb = $validated['enabled'] ? 'enabled' : 'disabled';

        return back()->with('success', "Action '{$validated['action']}' {$verb}.");
    }

    /**
     * Read-only mode: disable (or re-enable) every action the tool classifies as a
     * write, in one switch.
     *
     * Turning it OFF re-enables only writes. Reads the user disabled individually
     * stay disabled — a bulk toggle that quietly undid unrelated per-action choices
     * would be a worse surprise than the one it saves.
     */
    public function toggleWriteActions(Request $request, AiEmployee $employee, Integration $integration): RedirectResponse
    {
        $this->authorize('update', $integration);

        $tool = $this->toolService->findToolByProvider($integration->provider);
        abort_unless($tool !== null, 404, 'No tool registered for this integration.');

        $validated = $request->validate([
            'read_only' => ['required', 'boolean'],
        ]);

        $writeActions = collect($tool->actionPermissions())
            ->filter(fn ($perm) => $perm === 'write')
            ->keys();

        $disabled = collect($integration->disabled_actions ?? []);

        $disabled = $validated['read_only']
            ? $disabled->merge($writeActions)->unique()
            : $disabled->reject(fn ($a) => $writeActions->contains($a));

        $integration->update(['disabled_actions' => $disabled->values()->all()]);

        return back()->with('success', $validated['read_only']
            ? 'Read-only mode enabled.'
            : 'Write actions enabled.');
    }
}
