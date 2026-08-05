<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The closed vocabulary of integration providers an agent's tools can be gated on.
 *
 * `authType()` is the load-bearing method: it decides whether a tool backed by this
 * provider needs a per-agent connection at all.
 *
 *  - `platform_app` — credentials live in config, shared by every tenant. Tools on
 *    these providers are ALWAYS available; there is no "connect" UI and no
 *    per-agent row. Use it for anything you pay for centrally.
 *  - `oauth` — per-agent connection through an authorization-code flow. The tool is
 *    invisible until the agent's owner connects and the integration is active.
 *  - `api_key` — per-agent connection where the user pastes a key. Same gating as
 *    oauth, simpler flow.
 *
 * Two cases ship as working examples, one of each connected kind. Add your own and
 * fill in every match arm below — the matches are exhaustive on purpose, so a new
 * case is a compile-time reminder rather than a runtime surprise in the UI.
 */
enum IntegrationProvider: string
{
    /** An API-key integration: the user pastes a key, no OAuth dance. */
    case EXAMPLE_WEATHER = 'example_weather';

    /** An OAuth integration: authorization-code flow, refreshable token. */
    case EXAMPLE_CALENDAR = 'example_calendar';

    public function label(): string
    {
        return match ($this) {
            self::EXAMPLE_WEATHER => 'Example Weather',
            self::EXAMPLE_CALENDAR => 'Example Calendar',
        };
    }

    public function authType(): string
    {
        return match ($this) {
            self::EXAMPLE_WEATHER => 'api_key',
            self::EXAMPLE_CALENDAR => 'oauth',
        };
    }

    /**
     * Platform-level integrations: credentials live in config, not per-employee.
     * Tools backed by these providers are always available — no per-user "connect" UI.
     */
    public function isPlatformApp(): bool
    {
        return $this->authType() === 'platform_app';
    }

    public function description(): string
    {
        return match ($this) {
            self::EXAMPLE_WEATHER => 'Current conditions and forecasts for any location.',
            self::EXAMPLE_CALENDAR => 'Read and create calendar events on your behalf.',
        };
    }

    /**
     * Plain-language bullets describing what a connected agent can do with this
     * integration. Shown in the "What can this do?" help modal on the integrations
     * page — written for the person deciding whether to connect it, so describe
     * outcomes, not API actions or OAuth scope strings.
     *
     * @return array<int, string>
     */
    public function capabilities(): array
    {
        return match ($this) {
            self::EXAMPLE_WEATHER => [
                'Look up current conditions for a place you name',
                'Pull a multi-day forecast',
            ],
            self::EXAMPLE_CALENDAR => [
                'See what is on your calendar',
                'Create events once you have approved them',
            ],
        };
    }

    /** Tailwind text colour for this provider's icon in the integrations list. */
    public function iconClass(): string
    {
        return match ($this) {
            self::EXAMPLE_WEATHER => 'text-sky-500',
            self::EXAMPLE_CALENDAR => 'text-indigo-500',
        };
    }

    /**
     * @return array<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function validationString(): string
    {
        return implode(',', self::values());
    }

    /**
     * @return array<self>
     */
    public static function oauthProviders(): array
    {
        return array_filter(self::cases(), fn (self $p) => $p->authType() === 'oauth');
    }

    /**
     * @return array<self>
     */
    public static function apiKeyProviders(): array
    {
        return array_filter(self::cases(), fn (self $p) => $p->authType() === 'api_key');
    }

    /**
     * A chat channel rather than a data source — an inbound surface the agent can
     * be talked to through, not a tool it calls. None ship here.
     */
    public function isChannel(): bool
    {
        return false;
    }
}
