# clarion-app/llm-client

## Memory Scopes

The package provides four memory scopes for agents:

| Scope | Table | Retention | Eviction | Entry Cap |
|-------|-------|-----------|----------|-----------|
| Scratch | — | Cleared per turn | N/A | N/A |
| Short-term | — | Cleared on conversation end | N/A | N/A |
| Long-term | `llm_memory_entries` | Permanent | LRU eviction | Configurable cap |
| Episodic | `episodic_memories` | Configurable (`retention_days`) | Time-based cleanup | None |
| **Declarative** | `declarative_memories` | **Permanent** | **None** | **None** |

### Declarative Memory (Permanent Facts, Preferences, Rules)

The declarative scope stores explicit user-created facts, preferences, and behavioral rules that must be reliably available in every conversation. Unlike long-term (LRU-evicted) and episodic (time-expiring) scopes, declarative entries are **permanent by design**:

- **No retention config** — no `retention_days`, no expiration
- **No eviction** — no LRU, no cleanup command, no scheduled task
- **No entry cap** — deliberately unbounded (user-managed, expected to stay small)
- **Strict per-user scoping** — no cross-user access, no admin override
- **Confirmation gate** — agent-sourced writes require explicit user confirmation before persistence
- **Semantic conflict detection** — reworded restatements supersede existing entries in place
- **Immediate edit/delete** — edits and deletes take effect in the same and all later conversations

Entries record a `type` (`fact` | `preference` | `rule`) and `source` (provenance: `user_stated` | `agent_learned`).

#### Learned Patterns and Confidence

The store holds both user-stated entries and patterns learned on the user's behalf, in a single table (no parallel model). A learned pattern (`source = agent_learned`) carries a `confidence_level` — a nullable integer from 0 to 100 reflecting how much consistent evidence supports it:

- **`confidence_level` is `NULL` for user-stated entries** and set to 0–100 for learned patterns. Values outside 0–100 are rejected at the service layer.
- **User-stated always wins** — when a learned pattern semantically conflicts with a user-stated entry, the user-stated entry is never superseded. A higher-confidence learned pattern may supersede an older learned pattern; a lower-confidence one does not.
- **Editing a learned entry converts it** to `source = user_stated` and clears `confidence_level` to `NULL`.
- **Confidence is visible everywhere** — surfaced on recall, in every API response, and carried in the `ConfirmationRequiredException` payload so the confirmation prompt can show it.

`applyAgentWrite()` accepts an optional `$confidenceLevel` parameter; the confirmation gate still throws before any DB access when the write is not confirmed.

See `specs/041-declarative-memory-store/quickstart.md` for base API usage and `specs/046-learned-patterns-store/quickstart.md` for learned-pattern behavior verification.

## Running the workers

Long agent tasks run on queued jobs and on scheduled sweeps, so a production install needs the workers below and a
scheduler. Without them a task still starts, but it is not recovered when a process dies and its progress and
expiry notices are never sent.

### Queues and workers

| Queue | What runs on it | Workers |
|---|---|---|
| `http` | streamed agent steps (`AgentStreamStepJob`) | one or more; a streamed step holds its worker for the whole model call |
| `delegation-batches` | helper batch members (`RunDelegationBatchMemberJob`) | **at least two**, so a batch can run its members side by side and one worker dying does not stop the others |
| `default` | resume jobs (`ResumeInterruptedRunJob`, `ResumeConsensusRequestJob`) and, unless you move it, the progress status emission | one or more |
| `sequence-runs` | sequence stages | one |
| the progress queue (`llm-client.progress.queue`, env `LLM_CLIENT_PROGRESS_QUEUE`, default `default`) | `EmitRunProgressJob`, the per-run status message | the `default` worker is enough; give it its own worker if status messages lag behind long model calls |

Other queues (`managed-tasks`, `eval-runs`) need a worker only if you use those features. Example:

```bash
php artisan queue:work --queue=http
php artisan queue:work --queue=delegation-batches   # run this one twice
php artisan queue:work --queue=default
php artisan queue:work --queue=sequence-runs
```

### `retry_after` must exceed the stream job timeout

For the queue connection the workers use, `queue.connections.<conn>.retry_after` must be **greater than**
`llm-client.resume.stream_job_timeout_seconds` (default 600, env `LLM_CLIENT_RESUME_STREAM_JOB_TIMEOUT_SECONDS`).
If `retry_after` is shorter, the queue hands a still-running streamed step to a second worker once `retry_after`
has passed, and two workers run the same step. Check both values:

```bash
php artisan config:show queue.connections.database.retry_after
php artisan config:show llm-client.resume.stream_job_timeout_seconds
```

Replace `database` with your connection. Raise `retry_after` (or lower the timeout) until the first number is the
larger one. There is no boot warning for this rule.

### The scheduler

Recovery runs from scheduled sweeps: resuming interrupted runs, expiring unanswered questions, emitting progress,
and resolving abandoned runs. They only run while the Laravel scheduler runs, so add one cron line:

```cron
* * * * * cd /path/to/your/app && php artisan schedule:run >> /dev/null 2>&1
```

## One-shot model requests for other packages

Another package can send one single-turn request to exactly one named model server and model, and get the answer back, without a conversation. The whole public surface is four types: `Contracts\OneShotModelRequests` (resolved from the container), `ValueObjects\OneShotRequest`, `ValueObjects\OneShotResult` and `ValueObjects\OneShotFailureKind`.

```php
use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\ValueObjects\OneShotRequest;

$result = app(OneShotModelRequests::class)->ask(new OneShotRequest(
    userId: $user->id,
    source: 'project-portfolio',          // /^[a-z0-9-]{1,64}\z/
    serverId: $serverId,                  // llm_servers.id
    model: 'qwen2.5-7b-instruct',         // sent exactly as given
    instructions: 'Write one sentence describing this project.', // may be ''
    text: $facts,                         // non-empty
));

if ($result->succeeded()) {
    $description = $result->text;        // trimmed; $result->usageRecordId is set
} else {
    // $result->failureKind decides what to do; $result->reason is safe to show and store.
}
```

`ask()` never throws. What it guarantees:

1. **Exact target.** Only the named server is contacted, once, with the named model. No role assignment, default or fallback is consulted, and the request is never repeated or sent elsewhere.
2. **Shape.** A system message from the instructions (left out when empty) and one user message, formatted for the server's provider family (Anthropic gets the instructions as `system`). No tools, no streaming, no retry.
3. **Same connection path** as conversation work: the registered provider for the server's type, the stored address and key, and the per-provider time limit (`LLM_OPENAI_TIMEOUT`, `LLM_ANTHROPIC_TIMEOUT`, default 240 s). The caller cannot change it.
4. **No conversation** and no message is created.
5. **Recording.** Success means the answer was received *and* recorded: exactly one `usage_records` row with the user, `source`, `server_id` and `server_name` (as at write time), the requested model (cut to 128), tokens (estimated and flagged when not reported), cost by the existing pricing rules, and no conversation, agent or task. Only the user's `usage_summaries` and `cost_summaries` rows are incremented, so user and installation totals include it and conversation and agent totals do not. If the record cannot be written the result is `failed` and the answer is discarded. `GET usage-records/{id}` shows `source`, `server_id` and `server_name` (null on conversation records).
6. **Failures record nothing**: no usage, no summary, no reservation. A failure after admission leaves the request's system run closed `failed` with the fixed sentence.
7. **Spending ceilings** apply as to other system work: a reached stop-mode ceiling refuses before anything is sent; warn mode proceeds and warns once. Accepted properties: no reservation is placed (no conversation), so one request, or several in parallel jobs, can take spend past a stop ceiling before the next admission sees it; and the gate admits each user once per request or job, so later one-shot requests in the same job are not re-checked. Make one request per job, or accept this.
8. **Run trace.** With run tracing on (the default) each admitted request leaves one `system_initiated` run with no conversation and `source` set. Input refusals leave none.
9. **Ambient state.** The record never takes a `run_id` or `task_budget_id` from `Context`, and `Context` holds exactly what it held before when `ask()` returns, on failure too.
10. **Trust.** The calling package acts for `userId`; a signed-in user, if any, is ignored.

| Kind | Sentence |
|---|---|
| `invalid_request` | "No user was named for the request." / "The source name must be 1 to 64 lowercase letters, digits or hyphens." / "No model server was named for the request." / "No model was named for the request." / "The request text is empty." / "The named user does not exist." |
| `unknown_server` | "The named model server does not exist." |
| `spending_limit` | "A spending limit has been reached, so the request was not sent." |
| `unreachable` | "The model server could not be reached." |
| `timed_out` | "The model server did not answer in time." |
| `server_error` | "The model server refused or failed the request (HTTP {status})." |
| `unusable_answer` | "The model server's answer could not be used." |
| `failed` | "The model request could not be completed." |

The only interpolated value is the integer HTTP status; no server, Guzzle, cURL or PHP text ever reaches a sentence, a log line or the run trace. Two cases end in the generic `failed`: an Anthropic-typed server with no stored key (refused before anything is sent), and an answer whose usage record could not be written.

Existing behaviour, documented rather than changed:

- **Redirects.** A redirect from the named server is followed by the provider client exactly as for conversation work (Guzzle defaults: up to 5 hops, a 302 POST becomes a bodyless GET, `Authorization` is dropped across origins, but an Anthropic `x-api-key` header is kept). Point servers only at addresses you trust.
- **llama.cpp time limit.** llama.cpp-typed servers are fixed at 240 s: the key `llm-client.providers.llama.cpp.timeout` is unreachable through Laravel's dotted lookup, so `LLM_LLAMA_CPP_TIMEOUT` has no effect, for conversation work and one-shot requests alike.

## Development

### Framework versions

The package declares `laravel/framework ^11.50|^13.0`: live hosts still run Laravel 11, and the package must keep loading there. Its own test harness runs Laravel 13 (`orchestra/testbench` ^11.5, PHPUnit 11.5). Use nothing that exists only in Laravel 12 or 13 (for example `HasVersion4Uuids`, or `Context::remember`/`increment`/`scope`/`except`).

Install and update with `COMPOSER_ROOT_VERSION=dev-main`, because `clarion-app/backend` requires this package as `dev-main`:

```bash
COMPOSER_ROOT_VERSION=dev-main composer install --no-interaction --no-progress
COMPOSER_ROOT_VERSION=dev-main composer update --no-interaction
```

### Temporary http-queue override

`clarion-app/http-queue` still declares `illuminate/support` and `illuminate/queue` `^11.0|^12.0`, which makes Laravel 13 unresolvable. Until it allows Laravel 13 itself, `composer.json` carries a root-only `package` repository entry that redeclares `clarion-app/http-queue` `dev-main` at commit `5941d07ec5415b5348c7184a2b221dc8e0d9704f`, with the same autoload, service provider and `guzzlehttp/guzzle` constraint as the published package, and only the two illuminate constraints widened to `^11.0|^13.0`. Composer reads `repositories` only from the root package, so hosts, other packages and Packagist never see it and keep resolving the real http-queue. Remove the entry together with the http-queue change that widens its own constraint, not on its own; until then the harness tests the pinned commit, not http-queue's latest `main`.

## Testing

### Test Suites

The package maintains three test suites:

- **Unit** — Fast unit tests for individual classes.
- **Feature** — Feature-level tests with mocked dependencies.
- **Integration** — Assembled-system tests that exercise the full stack (container-resolved services, real database, scripted HTTP boundary) without mocks on `llm-client` classes.

### Running Tests

Three suites gate a change. Each runs past Composer's 300 s script timeout, hence the prefix:

```bash
# Fast suite (SQLite :memory:, excludes the real-* groups), about 11 minutes
COMPOSER_PROCESS_TIMEOUT=0 composer test

# Real database: starts and destroys its own mariadb:11.8 container (needs Docker);
# strict mode turns "no Docker" skips into failures
LLM_CLIENT_REAL_DB_STRICT=1 COMPOSER_PROCESS_TIMEOUT=0 composer test:real-db

# Real processes: real web, worker and scheduler processes with stand-in model and
# Telegram servers on the same throwaway database (needs Docker, posix, pcntl,
# proc_open, setsid and the sibling telegram-integration-backend), about 40 minutes
LLM_CLIENT_REAL_DB_STRICT=1 COMPOSER_PROCESS_TIMEOUT=0 composer test:real-process
```

When each suite must run, and the optional `test:real-docker` and `test:real-speckit-cli`, are listed in the clarion-app root's `.specify/memory/checks.md` (section `llm-client`), which is the authoritative list.

```bash
# Specific suite
./vendor/bin/phpunit --testsuite Integration

# Single test file
./vendor/bin/phpunit tests/Integration/ToolUseJourneyTest.php
```

### Integration Suite

The Integration suite verifies end-to-end behavior through the container-wired composition chain. One rule: **no mocks on `llm-client` classes** — the suite exercises real services through a scripted HTTP boundary. This catches wiring defects, missing service registrations, and integration failures that unit tests with mocks cannot detect.
