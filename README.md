# Selzee - AI Creative Strategist

A SaaS platform that provisions, runs, and bills sandboxed **AI employees** — each one a dedicated VM running [OpenClaw](https://github.com/openclaw/openclaw) — that research an e-commerce brand's market and customers, turn the signal into testable ad concepts, and close the loop on what's converting. Built with Laravel 12, Vue 3, Inertia.js, and Tailwind CSS.

The platform itself is the **control plane**: it onboards users, brokers OAuth, mints per-agent LiteLLM keys, generates per-employee `openclaw.json`, provisions VMs on GCP, and meters LLM spend into a credit-based Stripe subscription. Day-to-day chat lives in Slack / Microsoft Teams — the dashboard is for setup, observability, and billing.

## Tech Stack

- **Backend:** Laravel 12, PHP 8.4, SQLite (dev) / Postgres (prod). Database queue.
- **Frontend:** Vue 3 + Inertia.js, Tailwind CSS, Vite, Polaris-Vue components (Shopify embed).
- **Auth:** Email + password (`SignupController` / `SigninController`), Slack OIDC (`SlackAuthController`), Magic links (`MagicLinkController`), Shopify session token (`ShopifyAuthController`).
- **Billing:** Laravel Cashier (Stripe) with a 19-tier credit ladder (`config/billing.php`, `app/Services/Billing/`).
- **LLM ingress:** All agent traffic flows through a hosted [LiteLLM](https://github.com/BerriAI/litellm) proxy at `lite-llm.on-forge.com` with a per-agent virtual key (`LiteLlmKeyService`).
- **Cloud:** GCP Compute Engine (`GcpService`, default) or Vultr (`VultrService`, legacy), behind the `CloudProvider` contract.
- **Observability:** GCP Cloud Logging (per-employee labels), Nightwatch APM, PostHog product analytics.
- **CI:** GitHub Actions (`.github/workflows/ci.yml`) — Pint, Larastan level 8, tests, smoke tests, security audit.

## Local Development

```bash
composer dev                       # full stack + Cloudflare tunnel (default)
composer dev-no-cloudflare-tunnel  # skip the tunnel (no OAuth / no live provisioning)
```

`bin/dev.sh` starts the named Cloudflare tunnel `dev-local` (which writes `FAM_API_URL=https://dev.selzee.com` to `.env`), waits for it, clears Laravel caches, and then runs `php artisan serve`, the queue worker (`queue:work database --queue=default,provisioning`), `php artisan pail`, Vite, the scheduler, and the tunnel under `npx concurrently`.

### Tunnel (`dev.selzee.com`)

A persistent named Cloudflare tunnel maps `https://dev.selzee.com` → `http://localhost:8000` and serves two purposes:

1. **OAuth redirect URI** — every provider (Slack, Shopify, Google, Meta, TikTok, Bing, Klaviyo, Notion, Pinterest, Microsoft) is configured with `dev.selzee.com` callbacks. OAuth callbacks land on the tunnel with no session cookie shared with `APP_URL`, so they authenticate via a short-lived **cache-based state token** and a Slack `auth/slack/exchange` handoff back to `APP_URL`.
2. **Instance API access** — locally-provisioned agent VMs need a public HTTPS URL to call back to `/api/instance/ready`, `/api/instance/usage`, `/api/employee/secrets`, etc.

Use `composer dev-no-cloudflare-tunnel` when you don't need OAuth or live agent VMs: it strips `FAM_API_URL` from `.env` and boots only `server`, `queue`, `logs`, `vite`, and `scheduler`. Slack OAuth callbacks and any provisioning that hits a real VM will fail in that mode.

### Setup

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
composer dev
```

Seeders: `AdminSeeder`, `BlueprintSeeder`, `DemoEmployeeSeeder` (via `DatabaseSeeder`).

## Configuration

The platform talks to a lot of third parties; `.env.example` is the canonical list. Highlights:

| Group | Vars | Purpose |
|---|---|---|
| **Stripe** | `STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`, `BILLING_PLAN_TIER_*_PRICE`, `BILLING_DEFAULT_PLAN`, `BILLING_STRIPE_PORTAL_CONFIGURATION_ID` | Subscriptions + customer portal. Run `php artisan billing:seed-tiers` to mint the 19 tiers and capture the price IDs. |
| **LiteLLM proxy** | `LITELLM_MASTER_KEY`, `LITELLM_BASE_URL`, `OPENCLAW_LITELLM_PROVISIONING`, `LITELLM_DEFAULT_DAILY_BUDGET`, `LITELLM_TIMEOUT_SECONDS` | The master key authenticates platform → proxy admin calls (mint/delete/block keys); per-agent virtual keys are minted on provision and never leave the VM they belong to. |
| **Platform LLM** | `GEMINI_API_KEY`, `PLATFORM_LLM_MODEL` (default `gemini-2.5-flash`) | Used by `BusinessAnalysis` pipeline — distinct from agent traffic. |
| **Cloud** | `CLOUD_PROVIDER` (`gcp`\|`vultr`), `GCP_PROJECT_ID`, `GCP_CREDENTIALS_PATH`, `GCP_ZONE`, `GCP_MACHINE_IMAGE` (default `openclaw-sandbox-v4`), `GCP_MACHINE_TYPE`, `GCP_NETWORK`, `VULTR_API_KEY`, `VULTR_PLAN`, `VULTR_SNAPSHOT_ID` | Cloud SDK creds. The `CloudProvider` binding in `AppServiceProvider` picks the implementation. |
| **OpenClaw** | `OPENCLAW_ENABLED`, `OPENCLAW_BUS_URL`, `OPENCLAW_BUS_API_KEY`, `OPENCLAW_GATEWAY_HOST` (forced to loopback), `OPENCLAW_GATEWAY_PORT`, `EMPLOYEE_WORKSPACE_BASE`, `FAM_API_URL` | Gateway endpoint + workspace layout. `FAM_API_URL` defaults to `https://claw.selzee.com` (prod) and is overwritten by `bin/tunnel.sh` locally. |
| **Integration OAuth** | `SLACK_*`, `GOOGLE_*` (+ `GOOGLE_ADS_DEVELOPER_TOKEN`), `MICROSOFT_*` (Outlook), `META_*`, `TIKTOK_*`, `BING_*` (+ `BING_DEVELOPER_TOKEN`, `BING_API_ENV`), `KLAVIYO_*`, `PINTEREST_*` (+ `PINTEREST_SANDBOX`), `MSTEAMS_*` | Per-provider client IDs / secrets. Notion uses runtime Dynamic Client Registration against `mcp.notion.com` — no env credentials needed. |
| **Platform-app tools** | `YOUTUBE_API_KEY`, `APIFY_TOKEN`, `SCRAPECREATORS_API_KEY`, `AGENT_PLATFORM_TOOL_PER_MINUTE` / `_PER_DAY` | Creative-research tools using platform-held credentials; per-(employee, provider) rate-limited. |
| **Outbound services** | `LOOPS_API_KEY` + `LOOPS_TRANSACTIONAL_ID` + `LOOPS_SIGNUP_LIST_ID` (transactional email), `POSTHOG_*`, `AIRTABLE_*` (CRM sync), `NIGHTWATCH_TOKEN`, `TELEGRAM_ALERTS_*` | One-way sinks. |
| **Toggles** | `BILLING_USAGE_SOURCE` (`gateway`\|`proxy` — see [`docs/billing/LLM_USAGE_TRACKING.md`](docs/billing/LLM_USAGE_TRACKING.md)), `FIRSTPROMOTER_ENABLED`, `FORCE_SQLITE_PREVIEW` | Feature switches. |

## Routing Overview

| File | Scope |
|---|---|
| `routes/web.php` | Public marketing + `/tools`, onboarding (v2 — Viktor 6-step), employees, integrations, billing, settings, admin, OAuth callbacks (public and authenticated). Stripe webhook is also here (signature-verified, no CSRF). |
| `routes/auth.php` | `/signup`, `/signin` (email+password / magic-link / Slack), email-verification, logout, Shopify session auth. |
| `routes/api.php` | VM → platform callbacks (`/instance/ready`, `/instance/error`, `/instance/usage`, `/instance/health`, `/instance/active-session`, `/instance/skills`, `/instance/workspace-files`), the **agent tools proxy** (`GET /agent/tools`, `POST /agent/tools/{tool}/{action}`), Slack events + interactivity, MS Teams Bot Framework webhook. |
| `routes/console.php` | Scheduled jobs (see below). |

### Middleware

- `EnsureOnboarded` — gates the main app on `users.onboarded_at` being set.
- `EnsureHasApiKey` — historical hold from the pre-LiteLLM era; all customers now use the platform-built-in LiteLLM proxy.
- `EnsureIsAdmin` — gates `/admin/*` (`users.is_admin`).
- `EnsureSubscribed` — gates checkout-locked surfaces.
- `AttachLogContext`, `HandleInertiaRequests` — cross-cutting.

### Scheduled jobs (`routes/console.php`)

| Frequency | Job / command |
|---|---|
| every minute | `SweepUnreachableEmployees` — marks employees whose VM-healthcheck push is overdue as `Unreachable` and fires alerts. |
| every 2 min | `ReplenishWarmPool` — maintains a configurable warm-VM pool (`CLOUD_WARM_POOL_SIZE`). |
| every 5 min | `CleanupStuckProvisioning` — auto-recovery for VMs frozen in `provisioning` / `bootstrapping`. |
| every minute (`proxy` mode) / daily (`gateway` mode) | `ReconcileLiteLlmSpend` — reconciles LiteLLM `/key/info` spend with platform credits. |
| daily 03:00 | `app:prune-agent-logs` — 14-day retention on observability tables. |

## Features

### Authentication

- **Email + password** — `RegisteredUserController`, `SignupController`, `SigninController`, `AuthenticatedSessionController`.
- **Slack OIDC** — primary path during onboarding. `SlackAuthController::{redirect,callback,exchange}`. The `exchange` route exists because OAuth lands on the dev tunnel but the user session lives on `APP_URL`; we hand off via a short-lived cache token.
- **Magic links** — `MagicLinkController`, `MagicLinkService`, `MagicLinkNotification`, `MagicLinkToken` model. Used for legacy passwordless accounts.
- **Shopify session auth** — `ShopifyAuthController` for the embedded Shopify-app flow.
- **Email verification** + standard password reset flows.

### Onboarding V2 ("Viktor Flow")

Six steps under `/onboarding` (`resources/js/Pages/Onboarding2/`), with one onboarding controller per provider (`app/Http/Controllers/Onboarding/`):

1. **Entry** (`StepEntry.vue`) — Slack OIDC sign-in.
2. **Install Bot** (`StepInstallBot.vue`) — install the Slack bot to the workspace. `SlackInstallController`.
3. **Survey** (`StepSurvey.vue`) — business profile questionnaire. `SurveyController`.
4. **Integrations** (`StepIntegrations.vue`) — connect any of: Shopify (OAuth or manual), GA4 / GSC / Google Ads / Gmail, Meta Ads, TikTok Ads, Bing Ads, Klaviyo, Judge.me (API key), Notion (hosted MCP via DCR), Pinterest, Outlook. Per-controller `Install*Controller`.
5. **Channel Access** (`StepChannelAccess.vue`) — pick which Slack channels the employee can read. `ChannelAccessController` + `JoinAllPublicChannels` job.
6. **Complete** (`StepComplete.vue`) — kicks off `EmployeeAutoProvisionService`, business-analysis pipeline, welcome flows.

After completion, the user is redirected into the main app at `/employees`.

### AI Employees

- **CRUD** — `AiEmployeeController`, 4-step create wizard (`Pages/Employees/Create.vue`).
- **Blueprints** — pre-configured templates (`Blueprint` model + `BlueprintSeeder`).
- **Lifecycle actions** — deploy / stop / restart via `EmployeeActionController`; backed by `ProvisionEmployee` / `SuspendEmployeeRuntime` / `ResumeEmployeeRuntime` / `DestroyEmployee` jobs.
- **Status polling** — `GET /employees/{employee}/status` is polled by the onboarding UI while the VM boots.
- **Brain viewer** — `EmployeeBrainController` reads/writes `SOUL.md`, `MEMORY.md`, `IDENTITY.md`, `USER.md`, `TOOLS.md`, `HEARTBEAT.md`, `AGENTS.md`, knowledge-base files in the agent workspace.
- **Model configuration** — per-employee model picker (GPT 5.4 default, Qwen 3.6 Plus, Claude Opus 4.6, Gemini 3.1 Pro), per-model thinking levels (`none|low|medium|high`), agent-wide reasoning visibility. Models served through the LiteLLM proxy — every customer gets every model without supplying their own key.
- **Receipts** — every agent tool call writes an `AgentToolLog` row with a stable `receipt_id` UUID; the agent's Slack footer links to `/employees/{id}/receipts/{receipt}` (also reachable via the short alias `/r/{receipt}`).
- **MS Teams setup** — hidden `/employees/{id}/channels/teams` (no nav link); `MsTeamsChannelController` issues a downloadable manifest.

### Free Tools (`/tools`) — public, no auth

`FreeToolController`, Blade views in `resources/views/tools/`. Used for SEO traffic:

- `/tools` — index
- `/tools/profit-margin-calculator` — profit margin, markup, break-even
- `/tools/roas-calculator` — return on ad spend
- `/tools/clv-calculator` — customer lifetime value
- `/tools/product-description-generator` — AI-powered descriptions (OpenAI `gpt-4o-mini` via `ProductDescriptionService`, throttled `10/min`)

### Marketing Pages

**All marketing pages MUST extend `resources/views/layouts/marketing.blade.php`** — the brutalist design system introduced with the 2026-06 landing rebuild, and the single source of truth for the site chrome (sticky header, footer, compiled `resources/css/marketing.css` via Vite, theme tokens in `tailwind.marketing.config.js`). Pages provide `@section('content')` plus optional `title`, `meta_description`, `robots`, `decoration` (gradient blobs + noise, overridable), and `@push('head')` / `@push('scripts')`. Do not introduce another layout or inline a custom nav/footer. CTAs use the two standard labels: "Get started for free" (→ `get-started`) and "Book a demo" (→ `config('marketing.demo_url')`).

**Legacy:** `resources/views/marketing/selzee-layout.blade.php` is the OLD selzee.com template. Pages still on it (legal, tools, SEO, help) are being migrated to the brutalist layout phase by phase (restyle roadmap, PRD #250); the old layout will be deleted when the migration completes. Do not build new pages on it.

- `/` (landing — also `/landing` redirect) — `MarketingPageController::landing`
- `/privacy`, `/terms`, `/data-deletion` — `MarketingPageController`
- `/help/{article}` — `HelpArticleController`, articles in `resources/views/help/` (Shopify / Klaviyo / Judge.me / Notion connect guides)

### Billing & Credits

Three currencies — Stripe USD → credits → token-cost USD:

- 19 Stripe subscription tiers from `$50 / 20K credits` to `$20K / 8M credits` (`config/billing.php`). Most are 400 credits/$ on the buy side; `tier_300` is a small sweetener.
- `CREDITS_DOLLAR_RATE` (default `0.0025`) is the burn rate — 1 credit = $0.0025 of real model cost. Combined with the buy rate, this sets gross margin (currently 0% = Viktor passthrough).
- `BillingService`, `CreditService`, `CreditAwardService`, `PlanCatalog`, `StripeWebhookHandler` (and the idempotent `ProcessedStripeEvent` log).
- `LlmUsageIngestor` + `ReconcileLiteLlmSpend` debit credits from the authoritative usage source (`BILLING_USAGE_SOURCE` env: `gateway` from the in-VM reporter, or `proxy` from the LiteLLM `/key/info` poll — `proxy` is current default, see [`docs/billing/LLM_USAGE_TRACKING.md`](docs/billing/LLM_USAGE_TRACKING.md)).
- `SendCreditBalanceAlert` notifies users when credits drop below thresholds.
- Full reference: [`docs/billing/CREDITS_AND_BILLING.md`](docs/billing/CREDITS_AND_BILLING.md).

### Integrations

Supported providers (`IntegrationProvider` enum, `app/Enums/IntegrationProvider.php`):

| Provider | Auth | Notes |
|---|---|---|
| Shopify | OAuth (Shopify App) or manual access token | `ShopifyTool`, `ShopifyManualInstallController`. |
| Google Analytics 4 | OAuth | `Ga4Tool`. Auto-select property via `IntegrationController::properties`. |
| Google Search Console | OAuth | `GscTool`. |
| Google Ads | OAuth + `GOOGLE_ADS_DEVELOPER_TOKEN` | `GoogleAdsTool`. |
| Gmail | OAuth | `GmailTool`. |
| Outlook | Microsoft Entra ID OAuth (multi-tenant) | `OutlookTool`, `OutlookInstallController`. |
| Klaviyo | OAuth | `KlaviyoTool`. |
| Judge.me | API key | `JudgemeTool`. |
| Meta Ads (FB/IG) | OAuth | `MetaAdsTool`. |
| TikTok Ads | OAuth (separate sandbox creds for tests) | `TikTokAdsTool`. |
| Bing Ads | Entra ID OAuth + Microsoft Advertising Developer Token (sandbox vs prod) | `BingAdsTool`. |
| Slack | OAuth (bot install) | Channels surface only — no agent tool; the agent talks via the gateway's Slack plugin. |
| Microsoft Teams | Azure Bot Framework (SingleTenant resource + multi-tenant App Reg) | Channels surface; webhook proxy in `MsTeamsEventController`. |
| Pinterest | OAuth (sandbox + prod modes) | `PinterestAdsTool`, `PinterestTrendsTool`. |
| Notion | OAuth via Notion's hosted MCP (Dynamic Client Registration RFC 7591, cached in `notion_mcp_clients`) | `NotionTool`, `NotionMcpRegistrationService`, `NotionMcpClient` support. |
| Trello | Trello `/1/authorize` token flow | `TrelloTool`, fragment-token callback relay, sync target support. |

Platform-app (credentials in `.env`, no per-user connect):

- **YouTube Data API** — trending Shorts + keyword search (`YouTubeTool`).
- **ScrapeCreators** — cross-platform ad libraries + social (`CreativeAdsTool`, `CreativeSocialTool`).
- **Apify** — shop.app + Amazon product scrapers (`ShopAppDiscoveryTool`, `AmazonDiscoveryTool`).
- **OpenAI Whisper** — inbound voice messages (`WhisperTool`).
- **OpenClaw runtime** — `CronTool` for scheduled tasks.

Per-(employee, provider) rate limits (`AGENT_PLATFORM_TOOL_PER_MINUTE/DAY`) apply to platform-app tools.

Each agent tool implements `App\Services\AgentTools\Contracts\AgentTool` with `name()`, `label()`, `provider()`, `actions()`, `actionPermissions()` (read/write), `execute()`, and `defaultSnapshotActions()` (recipes seeded into the KB at onboarding end).

#### Action read/write toggles

The integration detail page lets users disable individual actions per integration, or toggle all writes off with one switch. Action permissions come from each tool's `actionPermissions()` map; persisted in `integrations.disabled_actions`. Wiring in `IntegrationController::toggleAction` / `toggleWriteActions`.

### Queue Jobs (`app/Jobs/`)

Provisioning + lifecycle:

- `ProvisionEmployee` — main orchestrator. Two-phase pipeline: `CreateInstance` → `WaitForActive` → `WaitForBootstrapReady`.
- `ActivateEmployee` — post-bootstrap activation; sets `ONLINE`.
- `DestroyEmployee` — teardown.
- `CheckEmployeeHealth` — periodic health check.
- `CleanupStuckProvisioning` — every 5 min auto-recovery for stuck pipelines.
- `ReplenishWarmPool` — maintains the warm-instance pool.
- `SweepUnreachableEmployees` — every minute, marks employees `Unreachable` when VM healthchecks stop arriving.

Runtime control:

- `SuspendEmployeeRuntime` / `ResumeEmployeeRuntime` / `ResumeAllEmployeeRuntime` — credit-exhaustion suspend + post-payment resume.
- Model, thinking-level, and integration changes are applied **in-process**: model/thinking config are saved to `ai_employees` (read by the next turn, ENG-591), and the tool-capability view is a cache dropped by `IntegrationObserver` → `ToolsViewRenderer` on any integration change. No VM rollout, no queued job.

Onboarding + business intelligence:

- `RunBusinessAnalysisPipeline` (`app/BusinessAnalysis/`) — sequenced LLM-fed stages: `GuardAnalysisAlreadyDone`, `CollectIntegrations`, `CollectSop`, `CrawlCompanyWebsite`, `FetchSlackChannels`, `FetchSlackHistory`, `CollectIntegrationSnapshots`, `BuildLlmPrompt`, `CallLlm`, `SendSlackAnalysis`, `SendKnowledgeBaseToOpenClaw`, `PostGeneralChannelIntro`.
- `JoinAllPublicChannels` — Slack channel discovery + auto-join.
- `DeliverSlackWelcome`.
- `ProcessInboundSignup`.

Billing:

- `ReconcileLiteLlmSpend` — credit reconciliation (every 1 min in `proxy` mode, daily in `gateway` mode).
- `SendCreditBalanceAlert`.
- `SendLoopsEmailJob` — transactional email via Loops.

### Admin Panel (`/admin`, `EnsureIsAdmin`)

- Dashboard (`AdminController::index`).
- `POST /admin/reset-self` — wipe + reseed your own user (admin-only convenience).
- `POST /admin/credits/top-up` — credit top-up for any user.
- `POST /admin/slack/send` — admin Slack-message helper.
- **Per-employee observability** — `EmployeeHealthController` (health summary), `EmployeeObservabilityController` (tool-call timeline, sessions, errors, VM health, integrations overview), `EmployeeDebugController`.
- **Filebrowser proxy** — `EmployeeFilesController` mounts the agent VM's Filebrowser at `/admin/employees/{id}/files` (page) and `/admin/employees/{id}/files/_/*` (proxy). CSRF is excluded for the proxy catch-all in `bootstrap/app.php`.
- `OpenClawConfigController` — admin-only `GET /employees/{id}/openclaw-config` returns the generated config JSON for that employee (internal debugging surface).

## Architecture

### Directory Structure

| Path | Contents |
|---|---|
| `app/Actions/` | `ActivateAfterPaymentAction`. |
| `app/BusinessAnalysis/` | `BusinessAnalysisContext` + 12 pipeline stages. |
| `app/Console/Commands/` | `CloudCleanup`, `CloudList`, `CreateUser`, `LiteLlmCleanup`, `LiteLlmSmoke`, `ProvisionTest`, `PruneAgentLogs`, `ResetUser`, `SeedBillingTiers`, `SeedPinterestSandboxIntegration`, `UpdateEmployeeConfigs`. |
| `app/Contracts/` | `CloudProvider`, `OAuthInstallServiceContract`, `AgentTool` (under `Services/AgentTools/Contracts/`). |
| `app/DTOs/` | Data transfer objects. |
| `app/Enums/` | `EmployeeStatus`, `IntegrationProvider`, `ApiKeyProvider`, `HealthStatus`. |
| `app/Exceptions/` | Custom exceptions (`EmployeeProvisioningException`, etc.). |
| `app/Http/Controllers/` | Top-level controllers. Subdirectories: `Admin/`, `Api/` (VM callbacks + agent tools), `Auth/`, `Onboarding/`. |
| `app/Http/Middleware/` | `EnsureOnboarded`, `EnsureHasApiKey`, `EnsureIsAdmin`, `EnsureSubscribed`, `AttachLogContext`, `HandleInertiaRequests`. |
| `app/Http/Requests/`, `Resources/` | Form requests + API resources. |
| `app/Jobs/` | 21 queue jobs (see above). |
| `app/Logging/` | `LogContext`, `JobLogContextSubscriber`, `AddLabelsProcessor`, `Processors/` — propagates `employee_id`, `user_id`, `flow` into every log line. |
| `app/Models/` | 27 Eloquent models (AiEmployee, Integration, *Installation per provider, CreditTransaction, AgentToolLog, AgentHealthSnapshot, LlmUsageSnapshot, LiteLlmSpendSnapshot, NotionMcpClient, WarmInstance, MagicLinkToken, PlatformSetting, AdminAuditLog, etc.). |
| `app/Notifications/` | `MagicLinkNotification`. |
| `app/Observability/` | `CloudLogging`, `MetricsExplorer`, `NightwatchUrl`. |
| `app/Observers/` | `IntegrationObserver`. |
| `app/Policies/` | `AiEmployeePolicy`, `ApiKeyPolicy`. |
| `app/Provisioning/` | `ProvisioningContext`, `Stages/` (`CreateInstance`, `WaitForActive`, `WaitForBootstrapReady`, `EnableSlack`, `RegisterOnBus`), `Templates/` (cloud-init scripts: `active-session-reporter.sh`, `healthcheck.sh`, `report-usage.sh`, `openclaw-gateway-raw-stream.conf`, `ops-agent-config.yaml`). |
| `app/Services/` | Business logic — see breakdown below. |
| `bin/` | `dev.sh`, `tunnel.sh`, `smoke-test.sh`, `bench-provision.sh`, `check-gcp-firewall.sh`, `install-ops-agent.sh`, `apply-web-exec-preflight-patches.sh`, `diff-env.sh`. |
| `config/` | Laravel config + custom: `agent.php`, `billing.php`, `credits.php`, `nightwatch.php`, `observability.php`, `openclaw.php`, `admin.php`. |
| `database/migrations/` | 74 migrations; oldest 2026-02-13, latest 2026-05-20 (`notion_mcp_clients`). |
| `database/seeders/` | `AdminSeeder`, `BlueprintSeeder`, `DemoEmployeeSeeder`. |
| `docs/` | Architecture references — see below. |
| `resources/js/Pages/` | Inertia pages: `Admin/`, `Auth/`, `Billing/`, `Employees/` (with `Channels/`, `Integrations/`, plus `Brain.vue`, `Create.vue`, `Edit.vue`, `Index.vue`, `Show.vue`, `ModelConfiguration.vue`, `Receipt.vue`), `Onboarding2/` (6 steps), `Profile/`, `Settings/`, `Landing.vue`. |
| `resources/js/composables/` | `useEmployee.js`, `useIntegrations.ts`, `useOnboarding.ts`, `useOnboardingStorage.js`, `usePolling.js`. |
| `resources/workspace_content/` | **Source of truth for the agent-visible surface** (see [AGENTS.md](AGENTS.md)). `configs/openclaw.json` + `configs/auth-profiles.json`, `workspace/` (SOUL.md, IDENTITY.md, USER.md, TOOLS.md, AGENTS.md, knowledge-base/), `skills/` (connector skills `tool-<x>/` for built-in tools and `integration-<x>/` for user-connected integrations, plus workflow skills `task-<x>/`). Gateway-side scripts (fetch-secrets.sh, healthcheck.sh, report-usage.sh, active-session-reporter.sh) live in `app/Provisioning/Templates/` instead — they run as the `forge` user, outside the agent's workspace. |
| `resources/views/` | Blade for marketing, tools, help, auth errors. |
| `routes/` | `web.php`, `auth.php`, `api.php`, `console.php`. |
| `tests/` | Feature (60+), Unit, E2E (Playwright). |

### Services (`app/Services/`)

| Service | Purpose |
|---|---|
| `BillingService`, `Billing/StripeWebhookHandler`, `Billing/PlanCatalog`, `Billing/LlmUsageIngestor`, `Billing/CreditAwardService`, `Billing/IngestResult` | Stripe + credits ingestion pipeline. |
| `CreditService` | Credit debit/grant + alerting. |
| `LiteLlmKeyService` | Mints + rotates per-agent LiteLLM virtual keys via the master key. |
| `EmployeeAutoProvisionService` | Kicks off onboarding-complete provisioning + sequencing. |
| `EmployeeModelSwitcher`, `EmployeeRuntimeConfigSwitcher`, `EmployeeRuntimeDiagnosticsService`, `Runtime/EmployeeRuntimeController` | Update running VM config without redeploying. |
| `OpenClawService`, `OpenClawBootstrapper`, `OpenClawSecretService` | Build per-employee `openclaw.json` + cloud-init startup script + bus registration. |
| `NotionMcpRegistrationService` | Dynamic Client Registration against `mcp.notion.com`, cached in `notion_mcp_clients`. |
| `VultrService`, `GcpService` | Cloud SDKs (bound via `CloudProvider` contract). |
| `SlackAuthService`, `SlackOAuthService` | Slack OIDC + bot install. |
| `OAuthInstallService` | Generic OAuth install state, used by all `Install*Controller`. |
| `IntegrationService` | Owns `Integration` model + per-provider credential resolution. |
| `SecretIdMapper` | Maps `SecretRef` IDs (used inside agent tool calls) to platform-side credential records. |
| `ApiKeyValidator` | Validates user-provided API keys against each provider. |
| `MagicLinkService` | Magic-link token mint/verify. |
| `UserSignupService` | Side-effects on first signup (Loops list add, Airtable sync, credit bonus). |
| `ProductDescriptionService` | OpenAI `gpt-4o-mini` for the public free tool. |
| `AirtableService`, `LoopsService`, `TelegramAlertService` | One-way outbound sinks. |
| `Apify/ApifyClient`, `ScrapeCreators/ScrapeCreatorsClient` | API wrappers for creative-research tools. |
| `AgentTools/AgentToolService` + 20 `*Tool` classes + `Support/NotionMcpClient` | Backs the `POST /agent/tools/{tool}/{action}` proxy. |

### Cloud Provider Abstraction

`App\Contracts\CloudProvider` is implemented by:

- `GcpService` (recommended; `CLOUD_PROVIDER=gcp`)
- `VultrService` (legacy; `CLOUD_PROVIDER=vultr` — default in code but prod uses GCP)

Bound in `AppServiceProvider::register()`.

## AI Employee Provisioning

### Flow (current — see [AGENTS.md](AGENTS.md) for the full operational runbook)

1. `ProvisionEmployee` job mints an instance token + ephemeral hooks bearer token, resolves per-employee config, and creates a GCP VM from machine image `openclaw-sandbox-v4` with **GCP metadata** carrying: `instance-token`, `fam-api-url`, `model`, `litellm-config` (full `models.providers.litellm` block including the per-agent virtual key), `auth-profiles-json`, per-model thinking levels, reasoning visibility.
2. **Cloud-init startup script** (`OpenClawBootstrapper::buildCloudInitScript()`) reads metadata, writes `~/.openclaw/secret-provider.conf` (token + FAM_API_URL), unconditionally rewrites `~/.openclaw/agents/main/agent/auth-profiles.json` from metadata, jq-merges the inline `models` block into `~/.openclaw/openclaw.json`, updates the default model, fetches workspace files + skills from `/api/instance/workspace-files` and `/api/instance/skills`, installs the usage reporter (`/usr/local/bin/openclaw-usage-reporter.sh` + systemd timer), and triggers a gateway hot-reload.
3. `fetch-secrets.sh` (exec secret provider, outside the workspace) fetches Slack tokens + per-action credentials lazily from `POST /api/employee/secrets` when the agent needs them.
4. VM calls back `POST /api/instance/ready` → sets `gateway_url`, dispatches `ActivateEmployee` async.
5. `ActivateEmployee` sets status to `ONLINE`. **Total ~80s.**

### Employee States (`app/Enums/EmployeeStatus.php`)

```
draft → pending_payment → provisioning → bootstrapping → online
                                                          │
online → offline (stop) | provisioning (restart)         │
provisioning → error (on failure) → provisioning (retry)
offline → provisioning (deploy)
online → terminating (destroy)
```

Helper predicates: `canDeploy()`, `canRestart()`, `canStop()`, `isRunning()`.

### Health states (`app/Enums/HealthStatus.php`)

`ok` / `degraded` / `critical` / `unreachable`. Computed server-side from the structured checks payload the VM pushes every ~5 min via `/api/instance/health`. `unreachable` is set by `SweepUnreachableEmployees` when no report arrives within the staleness window.

### Where to debug (in order)

1. **GCP Cloud Logging** — primary surface. All gateway journald, raw LLM stream, bootstrap, and per-session conversation JSONL ship there with `labels.employee_id` and `labels.user_id` attached (14-day retention). Start here.
2. **Admin observability tab** — `/admin/employees/{id}/observability`. Tool-call timeline, sessions, errors, VM health, integrations overview.
3. **Bootstrap log on the VM** — `/var/log/fam-bootstrap.log` (as root).
4. **Gateway journald** — `journalctl --user -u openclaw-gateway` (as forge).

See [`docs/observability/debugging-agents.md`](docs/observability/debugging-agents.md) and [`docs/observability/diagnostic-agent.md`](docs/observability/diagnostic-agent.md) for query recipes. For reprovisioning + re-snapshotting the machine image, see [`docs/provisioning/reprovisioning.md`](docs/provisioning/reprovisioning.md).

## Testing

```bash
php artisan test
```

- Feature tests cover controllers, auth flows, provisioning stages, billing, business analysis pipeline, observability, agent tools, integrations.
- Unit tests cover billing services, runtime control, LiteLLM key service, plan catalog, logging, integrations.
- E2E (`tests/e2e/billing.spec.ts`) uses Playwright + the `__e2e/login` helper route (test env only).
- Integration tests behind `BING_SANDBOX_*` / `PINTEREST_*ACCESS_TOKEN` env vars hit the live sandbox APIs — leave blank to skip.

## CI Pipeline

`.github/workflows/ci.yml` runs on every PR to `main`:

1. PHP syntax check (parallel `php -l`)
2. Code style (Pint)
3. Static analysis (Larastan level 8)
4. Frontend build (`npm run build`)
5. Database migrations (SQLite)
6. Test suite (`php artisan test --coverage-clover`) + Codecov upload
7. Smoke test public routes (`bin/smoke-test.sh`)
8. Security audit (`composer audit`, non-fatal)

A separate `pr-preview.yml` workflow deploys PR preview environments.

## Documentation

Primary references in `docs/`:

| File | Topic |
|---|---|
| [`docs/provisioning/reprovisioning.md`](docs/provisioning/reprovisioning.md) | Reprovisioning agents + re-snapshotting the GCP machine image (the runbook). |
| [`docs/observability/debugging-agents.md`](docs/observability/debugging-agents.md), [`docs/observability/diagnostic-agent.md`](docs/observability/diagnostic-agent.md) | Cloud Logging queries + on-VM fallbacks. |
| [`docs/billing/LLM_USAGE_TRACKING.md`](docs/billing/LLM_USAGE_TRACKING.md) | How an LLM call becomes a credit debit; gateway vs proxy mode; OpenClaw 2026.5.5 SSE sanitizer bug. |
| [`docs/billing/CREDITS_AND_BILLING.md`](docs/billing/CREDITS_AND_BILLING.md) | Stripe → credits → tokens; the 19 tiers; burn-rate math. |
| [`docs/billing/LITELLM_KEY_PROVISIONING.md`](docs/billing/LITELLM_KEY_PROVISIONING.md) | Per-agent virtual-key minting + rotation. |
| [`docs/observability/GATEWAY_TESTING.md`](docs/observability/GATEWAY_TESTING.md) | Gateway-level test setup. |
| [`docs/observability/observability-qa.md`](docs/observability/observability-qa.md) | Observability acceptance tests. |
| [`AGENTS.md`](AGENTS.md) | Infra overview, machine-image contents, sandbox security model, SSH access, debugging recipes, source-of-truth file mapping. |
| [`DESIGN.md`](DESIGN.md) | Design language + UI principles. |
# laravel-agent-kernel
