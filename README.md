# Laravel Agent Kernel

A reusable AI agent runtime built on [`laravel/ai`](https://github.com/laravel/ai): a
streaming turn loop, pluggable tools and skills, queue lanes with tenant-fair
admission, and turns that survive a browser refresh.

Extracted from a production application, with the product domain removed. Every
extension point ships as a contract plus one worked example.

> ## ⚠️ Status: work in progress — does not run yet
>
> This is an early public commit of an extraction still in progress. **It will not
> boot.** Known gaps, in the order they need fixing:
>
> - **No migrations.** The 144 incremental migrations from the source app were
>   removed; the ~20 consolidated replacements are not written yet, so there is no
>   schema at all.
> - **A handful of dead references remain** — some classes still import things that
>   were deleted with the product domain. Every PHP file parses, but the container
>   will not resolve everything.
> - **No tests.** The product suites were deleted rather than triaged, and the
>   runtime suite has not been ported. `phpunit.xml` is configured; `tests/` is empty.
> - **Dependencies not installed or verified** against the trimmed `composer.json` /
>   `package.json`. The frontend imports all resolve, but `npm run build` has not been
>   run.
>
> The architecture and the extension seams below are real, and the code implementing
> them is worth reading. What is missing is the last mile that makes it start.

## What this is

The runtime that turns a user message into a streamed, tool-using agent turn:

```
EmployeeChatController  →  AgentTurnJob      →  ChatTurnRunner  →  AgentTurnRunner
(SSE / poll / tail /       (lane, admission,    (SSE framing)      (the laravel/ai loop)
 stop / upload)             idempotency)                    │
                                        ┌───────────────────┼───────────────────┐
                                  ContextBuilder       ToolRegistry     LlmProviderFactory
```

Notable pieces:

- **Turns survive the browser.** A turn is produced server-side and streamed over
  SSE, reconciled by a poll, and *resumable* — reopening or refreshing a conversation
  attaches to a turn already in flight rather than showing a stalled spinner.
- **Queue lanes.** Five lanes, each its own worker pool, so a backlog in one cannot
  starve another. Jobs declare a lane and a reliability tier instead of hand-typing
  queue names; a global gate enforces that only transient *and* idempotent jobs
  retry.
- **A cache-stable prompt.** The system prompt is assembled as a byte-stable prefix
  plus a small dynamic tail, so providers can cache the prefix across a
  conversation's turns. Skill bodies and knowledge-base documents are never inlined —
  the prompt carries a menu and an index, and tools fetch bodies on demand.
- **Per-agent spend ceilings.** Each agent runs on its own LiteLLM virtual key with
  a daily budget, so the proxy refuses a runaway agent upstream of application code.

## Extension points

| You want to… | Do this |
|---|---|
| Add a tool the agent can call | Implement `Services\AgentTools\Contracts\AgentTool`, register it in `config/tools.php`. Template: `ExampleWeatherTool`. |
| Add a skill (a procedure) | Create `resources/workspace_content/skills/<name>/SKILL.md` with `name` + `description` frontmatter. Template: `example-task`. |
| Ground the agent in your own data | Implement `Services\Agent\Contracts\ContextSection`, register in `config/agents.php`. Template: `ExampleBrandSection`. |
| Meter or bill a turn | Bind your own `Contracts\TurnBiller`. Default records usage and charges nothing. |
| Change the agent's standing instructions | Edit `resources/workspace_content/workspace/*.md`. |

Each contract's docblock explains the constraints that are not obvious from the
signature — read them before implementing. Several exist because of specific
production failures, and say so.

## Requirements

- PHP 8.2+, MySQL, Redis
- A reachable [LiteLLM](https://github.com/BerriAI/litellm) proxy. The runtime talks
  to LiteLLM rather than to a model vendor directly; nothing runs a turn without it.

`kb_search` uses an InnoDB FULLTEXT index and silently degrades to `LIKE` matching on
sqlite — so a green test run on sqlite does not prove the real query works.

## Setup

Once the WIP items above are done:

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
# set LITELLM_BASE_URL + LITELLM_MASTER_KEY
php artisan migrate
npm run build
php artisan serve
php artisan horizon        # the five lane workers
php artisan schedule:work  # scheduled turns and the stale-turn reaper
```

`php artisan schedule:work` is not optional in anything resembling production: it
runs the reaper that settles turns stranded by a worker death, and the tick that
fires scheduled turns at all.

## Checks

There is no GitHub Actions workflow. `scripts/ci/remote-check.sh <commit>` runs the checks for one exact commit on
the team's remote Linux box (`ssh remote-mac`): composer install, `php -l`, Pint, Larastan, the frontend build,
migrate and `php artisan test` on sqlite, and `composer audit`. It exits 0 only when every check passes.

## License

MIT.
