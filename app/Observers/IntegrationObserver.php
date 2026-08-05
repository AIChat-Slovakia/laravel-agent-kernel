<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Integration;
use App\Services\Agent\ToolsViewRenderer;

final class IntegrationObserver
{
    public function created(Integration $integration): void
    {
        $this->dispatchFor($integration);
    }

    /**
     * Dispatch only when the status column itself changed — skips routine
     * token-refresh saves that don't touch status.
     */
    public function updated(Integration $integration): void
    {
        if (! $integration->wasChanged('status')) {
            return;
        }

        $this->dispatchFor($integration);
    }

    public function deleted(Integration $integration): void
    {
        $this->dispatchFor($integration);
    }

    private function dispatchFor(Integration $integration): void
    {
        // The TOOLS view is generated in-process from the live tool surface —
        // just drop its cache so the next turn rebuilds it.
        app(ToolsViewRenderer::class)->forget($integration->aiEmployee);
    }
}
