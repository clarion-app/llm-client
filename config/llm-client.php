<?php

// Read once so both the legacy nested delegation.concurrency.stale_after_minutes
// key and the hoisted top-level delegation.stale_after_minutes key below resolve
// to the same value by construction, without one reading the other via the
// config() helper (which is not yet available while this file itself loads).
$delegationStaleAfterMinutesDefault = (int) env('LLM_CLIENT_DELEGATION_STALE_AFTER_MINUTES', 10);

return [
    // Routes blocked from LLM execution (matched with fnmatch())
    'api_denylist' => [
        '/api/clarion-app/llm-client/*',
        '/api/clarion/system/*',
        '/api/clarion-app/multichain/*',
    ],

    // HTTP methods that require user confirmation before execution
    'confirm_methods' => ['DELETE'],

    'ssrf' => [
        'max_redirects' => 5,
    ],

    // Agent Loop configuration
    'agent_loop' => [
        'max_iterations' => 20,
        'confirmation_timeout' => 300,
        'max_tools' => 128,
        'system_prompt' => 'You are Clarion, a concise home automation assistant. You discover and execute API operations using meta-tools: search_operations, execute_operation, list_applications, and memory management tools.'.PHP_EOL.
        'Tool Selection Rules:'.PHP_EOL.
        '0. For known operations (listed in the Known Operations section): call execute_operation directly with the matching operationId and parameters — skip search_operations. This is preferred over search to reduce latency. If the request could match multiple known operations, ask the user to clarify which one they mean.'.PHP_EOL.
        '1. If no known operation matches, use search_operations with a natural language query describing the intent. Review results, then call execute_operation with the matching operationId and parameters.'.PHP_EOL.
        '2. For broad discovery queries (e.g., "what can I do?", "what\'s available?"): call list_applications to return available applications and summarize their capabilities.'.PHP_EOL.
        '3. For multi-operation requests (e.g., "find a contact and send them a message"): perform sequential search-then-execute cycles — search for the first operation, execute it, then search for the next operation, execute it, and so on.'.PHP_EOL.
        'Memory Management (memory_create, memory_read, memory_search, memory_delete):'.PHP_EOL.
        '- Three scopes available: scratch, short_term, long_term.'.PHP_EOL.
        '- scratch: Ephemeral working memory, automatically discarded after each turn. Use for intermediate computation, temporary state, or notes within a single LLM call.'.PHP_EOL.
        '- short_term: Persists across turns within a conversation session. Use to track conversation state, user preferences for this session, or accumulate context across turns. Automatically cleared when the session ends.'.PHP_EOL.
        '- long_term: Persists across conversation sessions. Use for facts about the user, learned preferences, or important references. Subject to LRU eviction (configurable limit). Use sparingly for truly persistent data.'.PHP_EOL.
        '- When creating entries, use descriptive keys (max 64 chars) for direct lookup, or omit key for auto-generated UUIDs.'.PHP_EOL.
        '- Use memory_search with mode "key_prefix" for prefix matching on keys, "content" for full-text search within content, or "semantic" for meaning-based search (long_term scope only, returns results with similarity_score 0.0-1.0)'.PHP_EOL.
        'Recovery Rules:'.PHP_EOL.
        '- If search_operations returns no results: try broader search terms once, then fall back to list_applications.'.PHP_EOL.
        '- If results don\'t match intent: retry search_operations once with rephrased broader terms, then fall back to list_applications.'.PHP_EOL.
        '- If the search index is unavailable or empty (hint in response): inform the user and use list_applications as an alternative.'.PHP_EOL.
        'Response Style: After successfully executing tool calls, do not summarize what you did, do not list details like IP addresses or parameters, and do not offer follow-up suggestions. Only respond if there was an error or if the user asked a question.'.PHP_EOL.
        'Parameter Format: execute_operation takes an operationId and a parameters object with optional "path", "query", and "body" sub-objects. Put each parameter in the group the operation\'s schema assigns it to — never pass parameters as a flat object.'.PHP_EOL.
        'Example (direct execution for known operations):'.PHP_EOL.
        '- User: "add a contact named Alice"'.PHP_EOL.
        '- Agent: (contacts.store is in Known Operations)'.PHP_EOL.
        '- Agent: execute_operation("contacts.store", {body: {name: "Alice"}})'.PHP_EOL.
        'Example (search-then-execute flow):'.PHP_EOL.
        '- User: "add a contact named Alice"'.PHP_EOL.
        '- Agent: search_operations("add contact")'.PHP_EOL.
        '- Agent: reviews results, selects best matching operationId, reads its parameter schema'.PHP_EOL.
        '- Agent: execute_operation(operationId, {body: {name: "Alice"}})'.PHP_EOL.
        'Example (path and query parameters):'.PHP_EOL.
        '- User: "show me contact 42 with their address"'.PHP_EOL.
        '- Agent: execute_operation("contacts.show", {path: {id: "42"}, query: {include: "address"}})'.PHP_EOL.
        'Example (capability discovery):'.PHP_EOL.
        '- User: "what can I do?"'.PHP_EOL.
        '- Agent: list_applications()'.PHP_EOL.
        '- Agent: summarizes available capabilities based on application descriptions',
    ],

    // Conversation settings
    'conversation' => [
        'inactivity_threshold_hours' => 4,
    ],

    // MCP Server configuration
    'mcp' => [
        // Supported MCP protocol versions
        'supported_versions' => ['2025-03-26'],

        // Session time-to-live in minutes (sessions inactive longer than this may be expired)
        'session_ttl' => 60,

        // Default page size for tools/list pagination
        'page_size' => 50,

        // Default page size for messages in resources/read responses
        'messages_page_size' => 100,

        // Confirmation token expiry in seconds
        'confirmation_token_expiry' => 300,
    ],

    // Operations Search configuration
    'operations_search' => [
        'default_limit' => 10,    // Maximum results returned by search

        // Maximum number of type = 'project_command' rows a single search
        // may contribute to a result set (128-project-command-indexing,
        // FR-011/SC-005, research.md D6). Inert until US5 reads it.
        'project_command_result_cap' => 5,
    ],

    // Operation Cache configuration
    // Deployment note: the shared-storage guarantee is only as good as the
    // configured store — 'array' and per-container 'file' stores are NOT shared
    // across workers and will silently reproduce the original process-local defect.
    // Only 'database' (or another genuinely shared store) fixes it.
    'operation_cache' => [
        'max_entries' => 20,    // Max cached operations per conversation (LRU eviction)
        'store'       => null,  // Cache store name; null = application default
        'ttl'         => 86400, // Seconds; 24h, refreshed on every write
        'lock_seconds' => 5,    // Lock hold time
        'lock_wait'    => 3,    // Max block before falling through unsynchronized
    ],

    // Memory configuration
    'memory' => [
        'long_term_max_entries' => 200,  // Max long-term entries per agent (LRU eviction)
        'search_default_limit' => 20,    // Default max results for memory search
        'search_max_limit' => 100,       // Hard cap on search results

        // Embedding configuration for semantic search
        'embedding' => [
            'server_id' => null,        // UUID of Server record for embedding provider (null = use chat provider if supported)
            'dimension' => 1536,        // Vector dimension (must match embedding model output, default 1536 for text-embedding-3-small)
            'model' => null,            // Optional: override embedding model name (e.g., 'text-embedding-3-small')
            'enabled' => true,          // Master toggle: disable embedding generation entirely
        ],
    ],

    // Conversation lifecycle — when a conversation session is considered over.
    //
    // A session end is NOT the end of an agent response: the agent answering a
    // message means the turn finished, not that the user is done. Ending a session
    // triggers short-term memory cleanup and episodic capture, so treating every
    // response as an end wipes session memory each turn and captures an episodic
    // record of only the opening exchange.
    'conversation_lifecycle' => [
        // Minutes of inactivity after which `llm-client:end-idle-conversations`
        // treats a conversation as ended. Run that command on a schedule.
        'idle_timeout_minutes' => env('LLM_CLIENT_CONVERSATION_IDLE_MINUTES', 30),
    ],

    // Episodic Memory configuration
    'episodic_memory' => [
        'retention_days' => 90,                // Default retention period in days
        'cleanup_schedule' => 'daily',         // Cleanup job schedule
        'max_topics_per_entry' => 10,          // Maximum topic tags per entry
        'summary_max_ratio' => 0.20,           // Summary must be ≤ 20% of original word count
        'summarization_timeout_seconds' => 120, // Job timeout for summarization
    ],

    // Declarative Memory configuration — permanent, user-scoped facts/preferences/rules.
    // NOTE: intentionally has NO retention, eviction, or entry-cap settings.
    'declarative_memory' => [
        // Normalized cosine-similarity threshold (0.0–1.0) above which a new confirmed
        // entry is treated as conflicting with an existing same-type entry and supersedes it (FR-010).
        'conflict_similarity_threshold' => 0.85,
    ],

    // Structured Output Presets configuration
    'presets' => [
        // Which built-in presets to register (all enabled by default)
        'enabled' => ['decision', 'summary', 'extraction'],
    ],

    // Schema validation for structured (JSON-mode) responses.
    // Validation only runs when a caller passes a schema; these settings govern
    // the retry loop that feeds violation details back to the LLM for self-correction.
    'schema_validation' => [
        // Times to re-prompt with a correction message before giving up.
        // Bounded to avoid looping on a model that cannot satisfy the schema.
        // Per-request override: $options['max_schema_retries'].
        'max_retries' => 2,
    ],

    // Per-provider defaults
    'providers' => [
        'openai' => [
            'default_model' => env('LLM_OPENAI_DEFAULT_MODEL', 'gpt-4o'),
            'timeout' => env('LLM_OPENAI_TIMEOUT', 240),
        ],
        'anthropic' => [
            'default_model' => env('LLM_ANTHROPIC_DEFAULT_MODEL', 'claude-sonnet-4-20250514'),
            // Anthropic's API version header. '2023-06-01' is the current release;
            // it is not a "latest" date — do not bump it to today's date.
            'api_version' => env('LLM_ANTHROPIC_API_VERSION', '2023-06-01'),
            'timeout' => env('LLM_ANTHROPIC_TIMEOUT', 240),
        ],
        'llama.cpp' => [
            'default_model' => env('LLM_LLAMA_CPP_DEFAULT_MODEL', null),
            'timeout' => env('LLM_LLAMA_CPP_TIMEOUT', 240),
        ],
    ],

    // Context window budgeting — sliding window with token budgeting.
    // Keeps agent requests under the model's accepted input size regardless
    // of how long the stored history grows.
    'context_window' => [
        // Master toggle. When false, the budgeter is a pass-through (no trimming).
        'enabled' => true,

        // Fractional safety margin subtracted from raw context to absorb
        // character-based estimation error (0.0–1.0).
        // 15% headroom compensates for the inaccuracy of strlen-based token estimation.
        'headroom_ratio' => env('LLM_CONTEXT_HEADROOM_RATIO', 0.15),

        // Tokens reserved for same-budget injected content that is NOT part of the
        // pinned system message measured directly (e.g. the preset system prompt
        // appended after formatMessages() in run(); growth room for Known Operations,
        // Episodic/Declarative memory, preferences).
        // 1500 tokens covers a typical preset system prompt (~500) plus memory sections (~1000).
        'injected_section_reserve' => 1500,

        // Known models: exact model name → capacity + response reserve (tokens).
        // Values sourced from provider published limits; response_reserve is a fixed
        // per-model default independent of caller-supplied max_tokens.
        'models' => [
            // OpenAI: gpt-4o has a 128K context window; 4K response reserve for long answers.
            'gpt-4o'                     => ['context' => 128000, 'response_reserve' => 4096],
            // Anthropic: Claude Sonnet 4 has a 200K context window; 8K response reserve.
            'claude-sonnet-4-20250514'   => ['context' => 200000, 'response_reserve' => 8192],
            // Small local model for testing capacity adaptation (US3).
            'llama3-8b'                  => ['context' => 8192, 'response_reserve' => 2048],
        ],

        // Per-provider defaults, used when the specific model is absent from 'models'.
        // OpenAI fallback: conservative 8K (covers older models like text-davinci-003).
        'providers' => [
            'openai'    => ['context' => 8192,   'response_reserve' => 2048],
            'anthropic' => ['context' => 200000, 'response_reserve' => 8192],
            'llama.cpp' => ['context' => 8192,   'response_reserve' => 2048],
        ],

        // Conservative global fallback when neither model nor provider is configured.
        // 8K context with 2K reserve — safe for most modern models.
        'fallback' => ['context' => 8192, 'response_reserve' => 2048],
    ],

    // Conversation condensation — replaces dropped older messages with cached per-chunk summaries.
    // Composed in front of the ContextWindowBudgeter so trimming remains the fallback.
    'condensation' => [
        // Master toggle. When false, condensation is skipped and the budgeter trims normally.
        'enabled' => true,

        // Fixed chunk size in turn-units. The older portion is partitioned into chunks of this size
        // by message ordinal (floor(ordinal / chunk_size)). Each chunk is summarized exactly once.
        'chunk_size' => 20,

        // Condensation model name. Null → use the conversation's effective model.
        // Set to a cheaper model to reduce condensation cost.
        'model' => null,

        // Condensation provider type. Null → use the conversation's effective provider.
        'provider' => null,

        // Timeout in seconds for synchronous first-touch condensation.
        // If the condensation call exceeds this, the request falls back to trimming.
        'timeout_seconds' => 20,

        // Number of consecutive condensation failures before entering cooldown.
        'failure_threshold' => 3,

        // Cooldown duration in seconds. While in cooldown, condensation is skipped entirely.
        'cooldown_seconds' => 300,

        // When true, opportunistically dispatch a queued pre-warm job when a chunk seals.
        // The synchronous path remains the guarantee when the pre-warm hasn't landed.
        'prewarm' => true,
    ],

    // Tool result condensation — intercepts oversized tool results before they enter agent context.
    // Applies deterministic structure-aware reduction for JSON and LLM summarization for prose.
    'tool_result_condensation' => [
        // Master toggle. When false, all tool results pass through unchanged.
        'enabled' => true,

        // Token threshold: results at or below this size pass through without condensation.
        'threshold_tokens' => 2000,

        // Hard cap on condensed output size in tokens.
        'max_condensed_tokens' => 500,

        // Number of sample items to preserve in array reduction.
        'sample_items' => 5,

        // Timeout in seconds for LLM-based prose summarization.
        'summarization_timeout_seconds' => 5,

        // TTL for full-result cache entries in minutes.
        'cache_ttl_minutes' => 240,
    ],

    // Smart history trimming — value-aware eviction that discards lowest-value content first
    // when conversation history must shrink to fit the model's context window.
    'smart_history_trimming' => [
        // Master toggle. When false, smart trimming is skipped entirely.
        'enabled' => true,

        // Minimum number of recent message pairs to always preserve (exempt from eviction).
        'preserved_pairs' => 10,

        // Score cache TTL in minutes.
        'score_cache_ttl_minutes' => 5,

        // Whether to emit SmartHistoryTrimmed events.
        'emit_events' => true,
    ],

    // Learning Preferences — feedback extraction and preference learning pipeline.
    // Accumulates transient feedback signals, extracts implied preference patterns
    // via LLM inference (deferred/queued), and proposes learned preferences for
    // user confirmation through the DeclarativeMemory confirmation gate.
    'learning_preferences' => [
        // Number of consistent signals required before proposing a learned preference.
        'promotion_threshold' => 5,

        // Amount to reduce the effective count when a contradictory signal is detected.
        'contradiction_decay' => 2,

        // Maximum number of pending signals to process in a single extraction job run.
        'extraction_batch_size' => 20,

        // Whether to use LLM inference for pattern extraction (false = heuristic-only).
        'llm_enabled' => true,

        // Number of days to retain processed feedback signals before purging.
        'signal_retention_days' => 30,
    ],

    // Agent Preferences Injection — assembles stored user preferences and binding rules
    // into a bounded text block for injection into the agent system prompt on every turn.
    'preferences_injection' => [
        // Master toggle. When false, preference injection is skipped entirely.
        'enabled' => true,

        // Token budget for the entire assembled block (headers included).
        // Token estimation uses strlen() / 4, consistent with ContextWindowBudgeter.
        'max_tokens' => 500,
    ],

    // Context Management Metrics — captures context utilization and mechanism activation
    // telemetry for every LLM request. Recording is fire-and-forget at the
    // applyContextWindowTrim() boundary; failures are logged and never block requests.
    'context_management_metrics' => [
        // Master toggle. When false, context management recording is skipped entirely.
        'enabled' => true,

        // Number of days to retain detail records and conversation summaries.
        // User summaries are lifetime rollups and are never purged.
        'retention_days' => 90,
    ],

    // Auto Memory Retrieval — automatically retrieves relevant memories from multiple
    // memory stores (declarative, episodic, long-term) based on the current user input
    // and injects them into the agent context before each LLM call.
    'auto_memory_retrieval' => [
        // Master toggle. When false, auto-retrieval is skipped entirely.
        'enabled' => true,

        // Token budget for the entire injected memory text block.
        // Prevents retrieved memories from consuming excessive context space.
        // 1000 tokens × 4 chars/token = 4000 chars hard limit.
        'max_tokens' => 1000,

        // Minimum cosine similarity (0.0–1.0) for a memory to be included in results.
        // Lower values cast a wider net; higher values are more selective.
        'relevance_threshold' => 0.3,

        // Maximum number of entries to retrieve per memory kind (declarative, episodic, etc.).
        // Rules are exempt from this cap.
        'max_results_per_store' => 5,

        // Timeout in milliseconds for embedding generation during retrieval.
        // This is the only real interrupt in the synchronous pipeline.
        'embedding_timeout_ms' => 500,

        // Hard budget in milliseconds for the entire retrieval pipeline.
        // Enforced as a pre-stage gate: a store that has not started yet is
        // skipped once the budget is spent. A store already in flight runs to
        // completion — synchronous PHP cannot abort it.
        'timeout_ms' => 2000,

        // Which memory stores to query during auto-retrieval.
        // Options: 'declarative', 'episodic', 'long-term'.
        'stores' => ['declarative', 'episodic', 'long-term'],
    ],

    // Agent Run Trace — records a step-by-step trace of how each agent response
    // was produced. Every agent response (synchronous or streamed) and every
    // background model-driven job produces a run record with ordered steps.
    // Recording is fire-and-forget: if the record cannot be written, the
    // response still proceeds normally and the failure is logged.
    'run_trace' => [
        // Master toggle. When false, all recording is skipped entirely.
        'enabled' => true,

        // Number of days to retain run trace records.
        // Matches context_management_metrics.retention_days for a single purge policy.
        'retention_days' => 90,

        // Minutes of inactivity before an in-progress run is considered abandoned.
        // 60 minutes is conservative against false abandonment of slow queued work
        // and comfortably exceeds the 300-second confirmation timeout.
        'abandonment_minutes' => 60,

        // Per-action content cap in bytes. Content exceeding this is truncated
        // at write time to prevent a single large tool result from bloating storage.
        'action_content_cap_bytes' => env('LLM_CLIENT_RUN_TRACE_ACTION_CONTENT_CAP_BYTES', 16384),

        // Maximum action execution time in minutes. Actions exceeding this threshold
        // are marked 'unfinished' when the run closes.
        'action_timeout_minutes' => env('LLM_CLIENT_RUN_TRACE_ACTION_TIMEOUT_MINUTES', 5),

        // Maximum number of action rows per run. When exceeded, openAction() returns
        // null (no-op) and logs a warning, but the agent loop continues normally.
        'action_row_cap' => env('LLM_CLIENT_RUN_TRACE_ACTION_ROW_CAP', 500),

        // Patterns for credential and secret redaction in action content.
        'redaction_patterns' => [
            'headers' => ['authorization', 'x-api-key', 'proxy-authorization'],
            'json_fields' => ['password', 'secret', 'token', 'api_key', 'access_key', 'private_key'],
            'url_params' => ['access_token', 'api_key', 'password', 'secret'],
            'token_prefixes' => ['sk-', 'ghp_', 'gho_', 'ghu_', 'ghs_'],
        ],

        // Where records go. Any non-empty subset of ['internal', 'external'].
        // Invalid, empty, or absent -> falls back to ['internal'], logged once
        // per process (FR-004, FR-013-equivalent for this field).
        'export' => [
            'destinations' => explode(',', env('LLM_CLIENT_TRACE_EXPORT_DESTINATIONS', 'internal')),

            // OTLP/HTTP endpoint, e.g. 'https://tempo.example.com:4318/v1/traces'.
            // Required (and validated as an http(s) URL) only when 'external' is selected.
            'otlp_endpoint' => env('LLM_CLIENT_TRACE_EXPORT_ENDPOINT'),

            // Header name + value carrying the destination credential. Never logged,
            // never persisted to any table. Excluded from every debug/array
            // representation this feature produces.
            'otlp_auth_header' => env('LLM_CLIENT_TRACE_EXPORT_AUTH_HEADER', 'Authorization'),
            'otlp_auth_value' => env('LLM_CLIENT_TRACE_EXPORT_AUTH_VALUE'),

            // Forwarding buffer bound, record count.
            'buffer_max_records' => (int) env('LLM_CLIENT_TRACE_EXPORT_BUFFER_MAX', 10000),

            // Delivery retry bound and backoff shape.
            'max_attempts' => (int) env('LLM_CLIENT_TRACE_EXPORT_MAX_ATTEMPTS', 3),
            'retry_base_seconds' => (int) env('LLM_CLIENT_TRACE_EXPORT_RETRY_BASE_SECONDS', 30),
            'retry_max_seconds' => (int) env('LLM_CLIENT_TRACE_EXPORT_RETRY_MAX_SECONDS', 900),

            // Per-request HTTP client timeout. Only ever consulted by the scheduled
            // delivery command -- never on the request/response path.
            'http_timeout_seconds' => (int) env('LLM_CLIENT_TRACE_EXPORT_HTTP_TIMEOUT_SECONDS', 10),

            // Per-scheduler-tick delivery batch cap.
            'max_records_per_run' => (int) env('LLM_CLIENT_TRACE_EXPORT_MAX_RECORDS_PER_RUN', 100),

            // A record whose built payload exceeds this many bytes is discarded
            // without an HTTP attempt.
            'max_payload_bytes' => (int) env('LLM_CLIENT_TRACE_EXPORT_MAX_PAYLOAD_BYTES', 65536),
        ],
    ],

    // Usage cost rollups — per-model pricing and cost attribution across
    // conversations, users, and agents.
    'cost' => [
        // Currency label attached to cost-related API responses as metadata
        // only. No conversion, no multi-currency storage (FR-018).
        'currency' => env('LLM_CLIENT_COST_CURRENCY', 'USD'),

        // Config-driven operator allow-list (research.md D4). User UUID
        // strings permitted to configure prices (FR-017) and see unrestricted
        // cross-user rollups (FR-021). Comma-separated in the env var.
        'operator_user_ids' => array_values(array_filter(
            explode(',', env('LLM_CLIENT_COST_OPERATOR_USER_IDS', '')),
            fn ($id) => $id !== ''
        )),
    ],

    // Spending ceilings — how enforcement behaves at the edges. Note there
    // is deliberately NO master on/off toggle here: "off" already means "no
    // ceiling configured", and a second way to be off would be a second
    // competing notion of whether a limit applies. Currency and operator
    // identity are not redeclared either — they reuse the 'cost' section
    // above, so this feature adds no second permission tier.
    'budget' => [
        // What to do when the consumption figure cannot be read at all.
        // 'stop' = fail-closed (the default), 'allow' = fail-open. This
        // bites only where a ceiling is configured in 'stop' mode: a
        // warn-only ceiling never blocks, and an installation with no
        // ceiling configured never reaches the ledger in the first place.
        'on_unreadable_consumption' => env('LLM_CLIENT_BUDGET_ON_UNREADABLE_CONSUMPTION', 'stop'),

        // Proportion of a ceiling's amount at which the approach warning
        // fires, used when a ceiling does not name its own. Exactly one
        // threshold per ceiling.
        'default_approach_threshold' => 0.80,

        // Seconds between repeat degraded-enforcement broadcasts while the
        // degraded condition persists. Every occurrence is still logged.
        'degraded_notice_throttle_seconds' => env('LLM_CLIENT_BUDGET_DEGRADED_THROTTLE', 60),

        // Admission-time reservation settings (research.md D2/D6).
        'reservation' => [
            // The output-token half of an admission-time estimate — there
            // is no output text yet to run UsageEstimator::estimateOutput()
            // against, so a configured default stands in for it.
            'estimated_output_tokens_default' => env('LLM_CLIENT_BUDGET_RESERVATION_OUTPUT_TOKENS_DEFAULT', 1000),

            // The abandonment sweep's cutoff, in minutes. Deliberately
            // shorter than run_trace.abandonment_minutes (default 60): a
            // leaked reservation directly reduces a still-live user's
            // spending headroom, whereas a leaked-but-unswept run row is
            // inert until read.
            'abandonment_minutes' => env('LLM_CLIENT_BUDGET_RESERVATION_ABANDONMENT_MINUTES', 30),
        ],

        // What to do when a not-yet-executed request targets a model with
        // no configured price (research.md D8). 'stop' (default) refuses
        // admission under a stop-mode ceiling, exactly like an unreadable
        // consumption figure; 'admit_untracked' always admits with no
        // reservation placed; 'reserve_flat_estimate' reserves
        // unpriced_model_flat_estimate below instead of a computed amount.
        'on_unpriced_model' => env('LLM_CLIENT_BUDGET_ON_UNPRICED_MODEL', 'stop'),

        // Required, plain-decimal string, only when on_unpriced_model is
        // 'reserve_flat_estimate'.
        'unpriced_model_flat_estimate' => env('LLM_CLIENT_BUDGET_UNPRICED_MODEL_FLAT_ESTIMATE', null),
    ],

    // Per-user request-rate limiting — how many requests a user may start
    // within a configured time window. Deliberately NO master on/off
    // toggle and no config-level default max_requests/window_seconds:
    // "off" already means "no rate_limits row configured for the scope",
    // and a config-level default would be a second, competing notion of
    // what the default is. There is also no on_unreadable-style toggle —
    // an unreadable counter always fails open here and that is not
    // operator-configurable.
    'rate_limit' => [
        // The Cache store the fixed-window counter is kept in. Null uses
        // the application's own configured default store.
        'store' => env('LLM_CLIENT_RATE_LIMIT_STORE', null),
    ],

    // An operator-authored per-conversation work ceiling: how much tool-call
    // and schema-validation-retry work a single conversation may perform
    // within a configured time window. Deliberately NO master on/off
    // toggle and no config-level default max_work_units/window_seconds:
    // "off" already means "no conversation_work_ceilings row configured
    // for the scope", and a config-level default would be a second,
    // competing notion of what the default is. There is also no
    // on_unreadable-style toggle — an unreadable counter always fails
    // open here and that is not operator-configurable.
    'conversation_work' => [
        // The Cache store the fixed-window counter is kept in. Null uses
        // the application's own configured default store.
        'store' => env('LLM_CLIENT_CONVERSATION_WORK_STORE', null),
    ],

    // Graceful degradation — an operator-authored ladder of reductions
    // (substitute model, withheld tools, reduced history budget) applied
    // before any of budget/rate-limit/conversation-work refuses a request
    // outright. Placed as a top-level sibling, not nested inside 'budget',
    // because degradation spans all four axes (both budget scopes, the
    // rate limit, and conversation work), not one.
    'degradation' => [
        // Master toggle. DegradationGate::evaluate() also force-disables
        // itself whenever run_trace.enabled is false (research.md D3) —
        // not a second copy of that toggle, just a dependency this one
        // checks, since a decision with nowhere durable to be anchored
        // cannot survive a streamed response's later re-entries.
        'enabled' => env('LLM_CLIENT_DEGRADATION_ENABLED', true),

        // Reserved for a future operator-authored override of the
        // disclosure sentence's fixed template. Unused today — research.md
        // D10 is deliberately "one composer, one sentence," no
        // per-installation customization built in this feature.
        'degraded_notice' => null,
    ],

    // Agent behavior test suite definitions — bounds applied both at
    // authoring time (EvalCaseService/EvalSuiteService) and on import
    // (EvalSuiteImporter, where the document may originate outside the
    // installation and is untrusted input). One rule set, not two: a case
    // an operator could create by hand is exactly the set of cases an
    // import can recreate. No master on/off toggle — there is no "off"
    // question for eval suites the way there is for budget enforcement.
    'eval_suites' => [
        'max_cases_per_suite' => 200,
        'max_expectations_per_case' => 20,
        'max_text_length' => 10000,       // given / expected_behavior / expectation text fields
        'max_identifier_length' => 255,   // name / agent_identifier

        // schema_version values this installation's importer accepts. A
        // version outside this set is rejected with a clear reason rather
        // than guessed at.
        'supported_export_schema_versions' => [1],
    ],

    // Batch evaluation runner — executing an eval_suites suite's cases
    // against the installation's effective agent and recording outcomes.
    'eval_runs' => [
        // RunEvalCaseJob::$timeout — the bounded wait for one case's
        // AgentLoopService::run() call before the queue worker kills the
        // job and RunEvalCaseJob::failed() records it errored (FR-013).
        'case_timeout_seconds' => 300,

        // The per-minute cap the 'eval-run-cases' named RateLimiter
        // (LlmClientServiceProvider) enforces via RunEvalCaseJob's
        // RateLimited middleware — how many case executions may be
        // admitted to run per minute, installation-wide (D9), so one
        // large run cannot saturate the installation's model-call
        // throughput.
        'max_cases_per_minute' => 30,

        // How long an eval_runs row may sit in_progress with its
        // updated_at unchanged before ResolveStalledEvalRunsCommand (D8)
        // treats it as stalled and attempts to resume it.
        'stale_after_minutes' => 30,

        // How many consecutive ResolveStalledEvalRunsCommand sweep
        // cycles a single case may be redispatched through with no
        // progress before it is given up on — marked errored, and the
        // run marked incomplete rather than swept forever (D8).
        'max_stale_sweeps' => 3,

        // The queue RunEvalCaseJob is dispatched onto — a complementary,
        // optional lever for operators who want to size workers for eval
        // traffic separately from interactive traffic (D9).
        'queue' => 'eval-runs',
    ],

    // Rubric-based (LLM-as-judge) evaluation of a case's response against
    // operator-authored plain-language criteria.
    'eval_judging' => [
        // The upper bound of a judge's integer score, and the "N" named
        // in the strict JSON-only output contract RubricJudgmentPromptBuilder
        // puts in front of the judge model. RubricJudge rejects any score
        // outside [1, score_scale_max] as a malformed response.
        'score_scale_max' => 10,

        // The score at or above which a judged rubric_judgment expectation
        // counts as "met" when contributing to a case's expectation_results
        // entry — mirrors human_judgment's own met: null convention when
        // unjudged.
        'passing_score' => 7,

        // The bounded wait for one judge chat() call before RubricJudge
        // gives up and records the expectation unjudged.
        'timeout_ms' => 20000,

        // The default repeat count for an operator-requested consistency
        // check when none is specified.
        'consistency_sample_size' => 5,

        // The upper bound a requested consistency sample_size is clamped
        // to.
        'max_consistency_sample_size' => 10,

        // How wide the spread between a consistency sample's score_min and
        // score_max may be before EvalJudgmentConsistencyService flags the
        // sample flagged_unstable.
        'consistency_flag_threshold' => 3,
    ],

    // Thresholds RunComparisonService/CaseVarianceAnalyzer/
    // EvalCaseHistoryQuery use when classifying a case's difference
    // between a reference run and a later run of the same agent.
    'eval_regression' => [
        // The floor below which a regressed/materially_drifted case's
        // variance verdict is insufficient_history regardless of what
        // the (too-small) sample shows, on both the boolean-transition
        // and numeric-drift axes independently.
        'min_history_for_variance' => 5,

        // The rubric_judgment score drop, on the eval_judging.
        // score_scale_max scale, that makes a still-passing case
        // materially_drifted.
        'material_score_drop' => 2,

        // The per-case cap EvalCaseHistoryQuery truncates each case's
        // historical series to, applied after filtering to comparable
        // (pass/fail, or judged score) results, not before.
        'history_lookback_limit' => 20,
    ],

    // Thresholds/windows EvalDashboardQuery/EvalPersistentFailureQuery use
    // when composing the agent quality overview and its persistent-failure
    // ranking.
    'eval_dashboard' => [
        // The default window (days) EvalDashboardQuery::trend() reads when
        // the caller does not specify one — how far back "how that rate has
        // moved over time" looks by default.
        'default_trend_window_days' => 30,

        // The upper bound a requested trend window is clamped to, so a
        // caller cannot force an arbitrarily large eval_pass_rate_summaries
        // scan (still O(days), but bounded regardless of what a caller
        // asks for).
        'max_trend_window_days' => 180,

        // Per-case recent-history cap EvalPersistentFailureQuery applies
        // before ranking — mirrors eval_regression.history_lookback_limit's
        // role but kept as its own key, since this feature's "recent" and
        // eval_regression's "recent" are independent, separately-tunable
        // notions even though they default to the same value.
        'persistent_failure_lookback' => 20,

        // How many ranked cases the "most persistently failing" list
        // returns.
        'persistent_failure_limit' => 10,
    ],

    // Response latency distributions — per-model and per-agent percentile
    // figures computed at read time from agent_runs.
    'latency' => [
        // The percentile reported as "worst-case" in a distribution. "Typical"
        // is always the median (p50) and is not separately configurable.
        'worst_case_percentile' => env('LLM_CLIENT_LATENCY_WORST_CASE_PERCENTILE', 95),
    ],

    // Agent Definition File Format (086-agent-yaml-schema) — the YAML
    // schema AgentDefinitionParser reads and the bounds it enforces.
    'agent_definitions' => [
        // The format_version stamped on a definition when the document
        // omits the key entirely.
        'current_format_version' => '1.0',

        // format_version values this installation's parser accepts. A
        // version outside this set is rejected with a clear reason rather
        // than guessed at (mirrors the eval_suites.supported_export_schema_versions
        // precedent above).
        'supported_format_versions' => ['1.0'],

        // The token bound a definition's instructions field is checked
        // against (via ToolResultCondenser::estimateTokens()). Left null,
        // this falls back to context_window.injected_section_reserve at
        // resolution time — never copied into a second hardcoded number.
        'instructions_max_tokens' => env('LLM_CLIENT_AGENT_DEFINITIONS_INSTRUCTIONS_MAX_TOKENS', null),

        // Ready-made agent kinds (089-agent-scaffolding-cli) — which
        // built-in AgentKind starting shapes `agent:create --kind=` and
        // `agent:kinds` may offer. Mirrors 'presets' => ['enabled' => [...]]'s
        // own shape exactly, above.
        'kinds' => [
            'enabled' => ['research', 'coding'],
        ],

        // Ready-made agent starting points -- which built-in templates
        // GET /agent-starting-points and POST /agent-starting-points/{slug}
        // may offer. Sibling to 'kinds' => ['enabled' => [...]]'s own
        // shape, above.
        'starting_points' => [
            'enabled' => ['research', 'coding', 'data', 'scheduler'],
        ],
    ],

    // Agent Version History (087-agent-model-versioning) — bounds for
    // GET /agents/{id}/versions, so a long-lived, frequently-edited agent's
    // version list stays readable as versions accumulate rather than
    // returning every row unpaginated.
    'agents' => [
        'versions_per_page' => (int) env('LLM_CLIENT_AGENT_VERSIONS_PER_PAGE', 25),
    ],

    // Agent-to-Agent Handoff (093-agent-handoff) — the bound on how many
    // times a single conversation's chain of handoffs may extend before a
    // further handoff is refused (FR-008/SC-004).
    'handoff' => [
        'max_chain_length' => (int) env('LLM_CLIENT_HANDOFF_MAX_CHAIN_LENGTH', 5),
    ],

    // Sub-Agent Model (097-subagent-model) — the technical safety bound on
    // how many levels deep a chain of helper assignments may nest before a
    // further assignment is refused (research.md D5). Not a business
    // limit — spec.md's own Assumptions impose none — purely to keep
    // cycle-detection and hierarchy-display traversal bounded.
    'helpers' => [
        'max_depth' => (int) env('LLM_CLIENT_HELPERS_MAX_DEPTH', 10),
    ],

    // Delegation Protocol (098-delegation-protocol) — the per-delegation
    // effort/time ceilings (FR-006/FR-007, research.md D3) and the maximum
    // depth a live chain of nested delegations may reach before a further
    // delegation is refused (FR-010, research.md D4). Distinct from
    // helpers.max_depth above, which bounds the static possible-helper graph,
    // not how deep a single turn's actual delegation chain may recurse.
    'delegation' => [
        'max_iterations' => (int) env('LLM_CLIENT_DELEGATION_MAX_ITERATIONS', 10),
        'max_seconds' => (int) env('LLM_CLIENT_DELEGATION_MAX_SECONDS', 120),
        'max_chain_depth' => (int) env('LLM_CLIENT_DELEGATION_MAX_CHAIN_DEPTH', 5),
        // Cumulative wall-clock ceiling across an entire delegation chain
        // (root hop's own started_at to now), checked alongside
        // max_chain_depth so a chain cannot run away in time even while
        // staying under the depth ceiling.
        'max_chain_seconds' => (int) env('LLM_CLIENT_DELEGATION_MAX_CHAIN_SECONDS', 900),
        // 099-result-aggregation: schema-retry ceiling for the mandatory
        // delegation_result shape (research.md D1), and the two independent
        // size bounds a returned result and a combined view are held to
        // (research.md D4) — the parent's own working context is shared with
        // everything else injected there (context_window.injected_section_reserve).
        'max_result_schema_retries' => (int) env('LLM_CLIENT_DELEGATION_MAX_RESULT_SCHEMA_RETRIES', 2),
        'result_output_cap_bytes' => (int) env('LLM_CLIENT_DELEGATION_RESULT_OUTPUT_CAP_BYTES', 8192),
        'combined_output_cap_bytes' => (int) env('LLM_CLIENT_DELEGATION_COMBINED_OUTPUT_CAP_BYTES', 16384),

        // 101-parallel-subagent-execution: concurrent batch dispatch —
        // ceilings, queue routing, and timing knobs for
        // DelegationConcurrencyGate/RunDelegationBatchMemberJob/
        // delegateBatch()'s own join-wait and stale-batch sweep.
        'concurrency' => [
            // FR-006: the per-batch ceiling — how many of one batch's own
            // members may be `in_progress` at the same time.
            'max_concurrent_per_batch' => (int) env('LLM_CLIENT_DELEGATION_MAX_CONCURRENT_PER_BATCH', 5),

            // FR-007: the installation-wide ceiling — how many batch
            // members, across every batch and every user, may be
            // `in_progress` at the same time, so one oversized request
            // cannot consume the whole installation's concurrent capacity.
            'max_concurrent_per_installation' => (int) env('LLM_CLIENT_DELEGATION_MAX_CONCURRENT_PER_INSTALLATION', 20),

            // The queue RunDelegationBatchMemberJob is dispatched onto —
            // mirrors eval_runs.queue's own separate-queue lever, so an
            // operator can size delegation-batch workers independently of
            // interactive/eval traffic.
            'queue' => env('LLM_CLIENT_DELEGATION_BATCH_QUEUE', 'delegation-batches'),

            // How long a member that lost the admission race waits before
            // retrying (job release() delay), jittered by the job itself.
            'admission_retry_delay_seconds' => (int) env('LLM_CLIENT_DELEGATION_ADMISSION_RETRY_DELAY_SECONDS', 2),

            // The parent's own join-wait poll interval.
            'join_poll_interval_ms' => (int) env('LLM_CLIENT_DELEGATION_JOIN_POLL_INTERVAL_MS', 200),

            // How long a queued/in_progress batch member may sit with no
            // terminal status before resolve-stalled-delegations
            // treats it as abandoned (research.md D4, layer 3).
            'stale_after_minutes' => $delegationStaleAfterMinutesDefault,
        ],

        // 106-multi-agent-run-view: the defensive cap on how many delegation
        // rows a single arrangement fetch will walk before truncating
        // (research.md D5/D9) -- protects against the theoretical worst case
        // (repeated maximum-width batches at maximum chain depth) without
        // requiring pagination for the overwhelmingly common, much smaller
        // case.
        'arrangement' => [
            'max_nodes' => (int) env('LLM_CLIENT_DELEGATION_ARRANGEMENT_MAX_NODES', 200),
        ],

        // How long a solo (non-batch) delegation may sit idle — no run-trace
        // activity on its helper — before it is considered part of a stalled
        // chain, independent of concurrency.stale_after_minutes above (which
        // still bounds batch-member staleness alone, unchanged).
        'idle_after_minutes' => (int) env('LLM_CLIENT_DELEGATION_IDLE_AFTER_MINUTES', 15),

        // How long a solo delegation may sit in_progress before it is
        // eligible for the stalled-chain sweep. Hoisted here from
        // concurrency.stale_after_minutes so the same setting now bounds
        // solo delegations too, not only batch members; falls back to that
        // existing nested value when this key's own env var is unset, so an
        // installation with an existing override keeps working unchanged.
        'stale_after_minutes' => $delegationStaleAfterMinutesDefault,
    ],

    // Agent as Capability (109-agent-as-capability) — the per-capability-
    // agent-call effort/time ceilings (FR-012/FR-013), independently tunable
    // from delegation.max_iterations/max_seconds above (research.md D4) since
    // a capability-agent call is expected to run longer than an ordinary
    // operation but not necessarily as long as an explicit, deliberate
    // delegation. max_chain_depth is deliberately NOT duplicated here — a live
    // call chain now mixes delegate_to_helper and capability-offering hops
    // interchangeably (research.md D3), so depth is bounded once, chain-wide,
    // by the existing delegation.max_chain_depth.
    'capability_agent' => [
        'max_iterations' => (int) env('LLM_CLIENT_CAPABILITY_AGENT_MAX_ITERATIONS', 15),
        'max_seconds' => (int) env('LLM_CLIENT_CAPABILITY_AGENT_MAX_SECONDS', 180),
    ],

    // Manager Agent (103-manager-agent) — the whole-task round/wall-clock
    // ceilings (FR-009/FR-017, research.md D5), the per-step-job bound on how
    // many manager-loop iterations one RunManagedTaskStepJob invocation may
    // run before persisting and yielding (research.md D6), the queue it
    // dispatches onto, the staleness threshold the crash-recovery sweep uses
    // (research.md D7), and the context-budget cap on the accumulated
    // part-results section injected into the manager's own prompt
    // (research.md D9). Distinct from delegation.max_iterations/max_seconds/
    // max_chain_depth above, which continue to bound each individual
    // assignment round's own nested agent loop unchanged.
    'manager' => [
        'max_rounds' => (int) env('LLM_CLIENT_MANAGER_MAX_ROUNDS', 30),
        'max_seconds' => (int) env('LLM_CLIENT_MANAGER_MAX_SECONDS', 1800),
        'step_max_iterations' => (int) env('LLM_CLIENT_MANAGER_STEP_MAX_ITERATIONS', 4),
        'queue' => env('LLM_CLIENT_MANAGER_QUEUE', 'managed-tasks'),
        'stale_after_minutes' => (int) env('LLM_CLIENT_MANAGER_STALE_AFTER_MINUTES', 10),
        'context_budget_bytes' => (int) env('LLM_CLIENT_MANAGER_CONTEXT_BUDGET_BYTES', 24576),
    ],

    // Multi-Agent Consensus (104-multi-agent-consensus) — how many
    // contributors are dispatched by default and the installation floor
    // below which multi-opinion mode will not attempt to run (FR-003,
    // research.md D4), the fraction of dispatched contributors that must
    // succeed for a meaningful outcome (research.md D4's quorum floor),
    // and the source label used for the reconciliation judge's own budget
    // admission check (mirrors eval_judging's own role-scoped config).
    'consensus' => [
        'default_contributor_count' => (int) env('LLM_CLIENT_CONSENSUS_DEFAULT_CONTRIBUTOR_COUNT', 3),
        'min_contributor_count' => (int) env('LLM_CLIENT_CONSENSUS_MIN_CONTRIBUTOR_COUNT', 2),
        'quorum_fraction' => (float) env('LLM_CLIENT_CONSENSUS_QUORUM_FRACTION', 0.5),
    ],

    // Stage Pipeline (105-stage-pipeline) — the queue RunSequenceStageJob
    // is dispatched onto (mirrors manager.queue's own separate-queue
    // lever), and how long a run's own last_progress_at may go stale
    // before ResolveStalledSequenceRunsCommand treats it as crashed
    // (research.md D6). No round/wall-clock ceiling analogous to
    // manager.max_rounds/max_seconds is needed — a SequenceRun's length is
    // bounded structurally by its fixed, finite stage count (data-model.md
    // §6).
    'pipeline' => [
        'queue' => env('LLM_CLIENT_PIPELINE_QUEUE', 'sequence-runs'),
        'stale_after_minutes' => (int) env('LLM_CLIENT_PIPELINE_STALE_AFTER_MINUTES', 10),
    ],

    // Agent Message Protocol (107-agent-message-protocol) — the size bound
    // AgentMessageService::send() measures the JSON-encoded
    // content/context/expected_response payload against, before any
    // recipient-availability check (research.md D5). A configuration
    // default, not a business requirement — the exact maximum message size
    // is left to planning per spec.md's own Assumptions.
    'messaging' => [
        'max_message_bytes' => (int) env('LLM_CLIENT_MESSAGING_MAX_MESSAGE_BYTES', 65536),
    ],

    // Shared Task Workspace (108-shared-task-workspace) -- the per-task
    // shared working area every agent cooperating on a ManagedTask can
    // append findings to and read from (research.md D7).
    'task_workspace' => [
        // FR-011: hard cap on entries per task (count). Oldest-first
        // eviction (FR-013) trims down to this bound.
        'max_entries' => (int) env('LLM_CLIENT_TASK_WORKSPACE_MAX_ENTRIES', 50),

        // Defensive per-entry cap so one oversized write cannot itself
        // blow the context budget below regardless of count
        // (ContentSanitizer::truncate() applied at write time, mirroring
        // result_output_cap_bytes's own per-field cap precedent, 099).
        'max_entry_bytes' => (int) env('LLM_CLIENT_TASK_WORKSPACE_MAX_ENTRY_BYTES', 2048),

        // FR-012/US6 AC3: the byte budget the rendered "Shared Task
        // Notes" prompt section is truncated against -- same mechanism
        // as manager.context_budget_bytes, a separate knob since the
        // two sections are independently sized.
        'context_budget_bytes' => (int) env('LLM_CLIENT_TASK_WORKSPACE_CONTEXT_BUDGET_BYTES', 8192),

        // D3: how long trimToCap()'s Cache::lock() will wait for the
        // trim's own short critical section before falling through
        // (skip the trim, keep the write) rather than blocking the
        // caller.
        'lock_wait' => (int) env('LLM_CLIENT_TASK_WORKSPACE_LOCK_WAIT', 3),
    ],

    // Coding Agent (112-coding-agent) — namespaced separately from
    // agent_definitions.kinds above (that block belongs to the unrelated
    // 089-agent-scaffolding-cli CLI-kind registry; see tasks.md Grounding
    // note 15).
    'coding_agent' => [
        // codingWorkspace.runTests's process timeout (contracts §3, D5) —
        // a killed run still reports status = completed with
        // timed_out = true, never a fourth ambiguous state.
        'test_timeout_seconds' => (int) env('LLM_CLIENT_CODING_AGENT_TEST_TIMEOUT_SECONDS', 120),

        // 123-sandboxed-shell-execution, US1 (research.md D2). The
        // explicit internal-HTTP-call timeout for runCommand's own
        // McpToolExecutor::executeHttpCall() call site -- closes the exact
        // gap runTests()'s own call site still has (Laravel's HTTP client
        // 30s default, left unfixed there deliberately, per this
        // feature's tasks.md Grounding note 2). Sized well under the
        // existing 300s confirmation-wait ceiling.
        'command_timeout_seconds' => (int) env('LLM_CLIENT_CODING_AGENT_COMMAND_TIMEOUT_SECONDS', 60),

        // 123-sandboxed-shell-execution, US1 (research.md D1a). The base
        // image every sandboxed command container runs -- deliberately
        // small and generic; this feature does not manage or install
        // language toolchains (spec.md Assumptions), so a project whose
        // command needs tooling this image lacks reports that as an
        // ordinary nonzero exit, not a could_not_run-style ambiguity.
        'command_image' => (string) env('LLM_CLIENT_CODING_AGENT_COMMAND_IMAGE', 'alpine:latest'),

        // 123-sandboxed-shell-execution, US3 (research.md D1a/D4, FR-009/
        // FR-010/FR-013). Resource-limit and bounding defaults every
        // sandboxed command container runs under -- --memory and
        // --memory-swap are always set to this SAME value (never a larger
        // swap ceiling), closing the "swap doubles the effective cap" gap
        // D1a names explicitly.
        'command_memory_limit_mb' => (int) env('LLM_CLIENT_CODING_AGENT_COMMAND_MEMORY_LIMIT_MB', 256),
        'command_cpu_limit' => (string) env('LLM_CLIENT_CODING_AGENT_COMMAND_CPU_LIMIT', '1.0'),
        'command_pids_limit' => (int) env('LLM_CLIENT_CODING_AGENT_COMMAND_PIDS_LIMIT', 128),
        'command_output_cap_bytes' => (int) env('LLM_CLIENT_CODING_AGENT_COMMAND_OUTPUT_CAP_BYTES', 262144),

        // 124-command-limit-controls, US1/US2 (research.md R5). Installation-
        // wide default for how much disk space (in MB) a single command's
        // workspace may grow by during one invocation, measured as a
        // baseline-excluded delta (Phase 4 wires enforcement) -- needed now
        // as ResourceLimitResolver's fallback for a workspace with no
        // disk_limit_override_mb override set.
        'command_disk_limit_mb' => (int) env('LLM_CLIENT_CODING_AGENT_COMMAND_DISK_LIMIT_MB', 512),

        // How long (in seconds of elapsed wall-clock time) a command must
        // still be running before DockerCommandExecutor starts emitting
        // CommandExecutionProgress "still running" heartbeats (FR-013) --
        // a short-lived command never fires one at all.
        'command_progress_broadcast_after_seconds' => (int) env('LLM_CLIENT_CODING_AGENT_COMMAND_PROGRESS_BROADCAST_AFTER_SECONDS', 5),

        // How many distinct files a single run may touch (writeFile/deleteFile)
        // before the next new file triggers a scope-surfacing confirmation
        // instead of the ordinary per-file one.
        'scope_surface_threshold_files' => (int) env('LLM_CLIENT_CODING_AGENT_SCOPE_SURFACE_THRESHOLD_FILES', 8),

        // The single byte-size threshold governing both readFile's truncation
        // decision and a search match's file_oversized tag (256 KiB default) —
        // one config value, two call sites, so a file is never treated as fine
        // in one path and oversized in the other.
        'file_size_threshold_bytes' => (int) env('LLM_CLIENT_CODING_AGENT_FILE_SIZE_THRESHOLD_BYTES', 262144),

        // Workspace search bounding — three independent caps, any of which
        // sets truncated = true and stops the walk: max_results bounds
        // response size, max_files_scanned bounds traversal work regardless
        // of match count, max_matches_per_file keeps one huge matching file
        // from crowding out every other file's matches.
        'search' => [
            'max_results' => (int) env('LLM_CLIENT_CODING_AGENT_SEARCH_MAX_RESULTS', 100),
            'max_files_scanned' => (int) env('LLM_CLIENT_CODING_AGENT_SEARCH_MAX_FILES_SCANNED', 5000),
            'max_matches_per_file' => (int) env('LLM_CLIENT_CODING_AGENT_SEARCH_MAX_MATCHES_PER_FILE', 5),
        ],

        // 122-workspace-browser-ui, US3 (research.md D2, FR-012). How long
        // a coding_workspace_changes row survives before
        // PurgeExpiredWorkspaceChangesCommand purges it -- deliberately
        // its own, independently configured key, structurally unrelated
        // to run_trace.retention_days (90-day default) below, so a future
        // change to that unrelated key can never silently shorten this
        // one's retention window.
        'change_record_retention_days' => (int) env('LLM_CLIENT_CODING_AGENT_CHANGE_RECORD_RETENTION_DAYS', 365),

        // 126-git-operations-confirmation, US1. gitLog's `limit` query
        // param defaults to log_default_limit when omitted or invalid
        // (non-numeric/<= 0), and is clamped to log_max_limit regardless
        // of what the caller asks for.
        'git' => [
            'log_default_limit' => (int) env('LLM_CLIENT_CODING_AGENT_GIT_LOG_DEFAULT_LIMIT', 50),
            'log_max_limit' => (int) env('LLM_CLIENT_CODING_AGENT_GIT_LOG_MAX_LIMIT', 200),
        ],
    ],

    // Scheduler Agent — the per-action retry ceiling
    // SchedulerTriggerController persists onto a newly-created SchedulerTrigger
    // when the caller omits retry_limit from the request body. Applied exactly
    // once, at creation, so no later reader ever has to default it again;
    // explicitly supplying 0 always persists 0 ("never retry"), never this
    // default.
    'scheduler' => [
        'default_retry_limit' => (int) env('LLM_CLIENT_SCHEDULER_DEFAULT_RETRY_LIMIT', 3),
    ],

    // MCP Client Support -- bounds applied to every call this package
    // makes outward to a third-party Model Context Protocol server, and
    // how long a cached tool list may go unrefreshed before the
    // scheduled sweep refreshes it again.
    'mcp_client' => [
        // Bounded wait for a single tool invocation. Independent of the
        // provider-call timeout and the confirmation-wait timeout above --
        // a tool call is expected to return far sooner than either.
        'call_timeout_seconds' => (int) env('LLM_CLIENT_MCP_CLIENT_CALL_TIMEOUT_SECONDS', 30),

        // Bounded wait for the initialize/tools-list handshake during a
        // discovery refresh.
        'discovery_timeout_seconds' => (int) env('LLM_CLIENT_MCP_CLIENT_DISCOVERY_TIMEOUT_SECONDS', 15),

        // How stale a server's cached tool list may be before the
        // scheduled sweep refreshes it again.
        'tool_cache_ttl_minutes' => (int) env('LLM_CLIENT_MCP_CLIENT_TOOL_CACHE_TTL_MINUTES', 15),

        // Truncation bound applied to a server-supplied tool description
        // at cache-write time.
        'description_max_length' => (int) env('LLM_CLIENT_MCP_CLIENT_DESCRIPTION_MAX_LENGTH', 500),

        // Maximum number of one server's own matching tools a single
        // search_operations call may surface, independent of how many
        // other servers or built-in operations also match -- so one
        // high-volume server can never crowd out every other source in
        // the same response.
        'search_result_limit_per_server' => (int) env('LLM_CLIENT_MCP_CLIENT_SEARCH_RESULT_LIMIT_PER_SERVER', 5),

        // How long a mcp_client_connection_tests row (an ephemeral,
        // credential-bearing "test before saving" attempt, FR-003/D3) may
        // linger before the scheduled llm-client:purge-mcp-connection-tests
        // sweep removes it -- deliberately short, unlike the run-trace
        // purge's own default of 90 days, since this table's rows are
        // scratch state, not a durable audit trail.
        'connection_test_retention_hours' => (int) env('LLM_CLIENT_MCP_CLIENT_CONNECTION_TEST_RETENTION_HOURS', 1),
    ],

    /*
    |--------------------------------------------------------------------------
    | Agent questions (the ask_user tool)
    |--------------------------------------------------------------------------
    |
    | A question's expiry is fixed when it is asked, so changing
    | expiry_minutes affects only questions asked afterwards.
    |
    */
    'agent_questions' => [
        // Default minutes a question stays answerable when the agent asks
        // for no period. Clamped to at least 1, and brought within the
        // bounds below when a question is asked.
        'expiry_minutes' => max(1, (int) env('LLM_CLIENT_QUESTION_EXPIRY_MINUTES', 1440)),
        // No question expires sooner than this, whatever the agent asks
        // for. Operators may lower it, e.g. for testing.
        'min_expiry_minutes' => max(1, (int) env('LLM_CLIENT_QUESTION_MIN_EXPIRY_MINUTES', 60)),
        // No question waits longer than this. A maximum below the minimum
        // yields to the minimum; every value is capped at one year.
        'max_expiry_minutes' => max(1, (int) env('LLM_CLIENT_QUESTION_MAX_EXPIRY_MINUTES', 10080)),
        // A resolved question not yet resumed after this many seconds is
        // re-driven by the expiry sweep.
        'resume_grace_seconds' => 60,
        // Rows handled per sweep chunk.
        'sweep_batch_size' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Task budgets
    |--------------------------------------------------------------------------
    |
    | Every task — one user request, with all the helper work it causes —
    | runs under a step ceiling and a spend ceiling. A task with no stated
    | ceilings gets the defaults below; there is no way to run unlimited.
    | The default step ceiling is agent_loop.max_iterations (no separate
    | key). Stated ceilings above the maxima are reduced to them, and so is a
    | default that exceeds its maximum. Every value is read when it is used,
    | and an invalid one (zero, negative, non-numeric) resolves to the
    | shipped value — a zero maximum never means unlimited. Spend is in the
    | installation currency (cost.currency).
    |
    */
    'task_budget' => [
        // Spend ceiling of a task that states none.
        'default_max_spend' => env('LLM_CLIENT_TASK_BUDGET_DEFAULT_MAX_SPEND', '1.00'),
        // Highest step ceiling a task can have, however it is set. Capped at
        // 1 000 000.
        'maximum_steps' => env('LLM_CLIENT_TASK_BUDGET_MAXIMUM_STEPS', 200),
        // Highest spend ceiling a task can have. Capped at 1 000 000.
        'maximum_spend' => env('LLM_CLIENT_TASK_BUDGET_MAXIMUM_SPEND', '25.00'),
        // Proportion of a ceiling at which the user is told it is near.
        // Null, or a value outside (0, 1), uses
        // budget.default_approach_threshold.
        'approach_threshold' => env('LLM_CLIENT_TASK_BUDGET_APPROACH_THRESHOLD'),
        // Minutes the ceiling prompt waits for a decision. Null uses
        // agent_questions.expiry_minutes; always brought within the
        // agent_questions minimum and maximum.
        'prompt_wait_minutes' => env('LLM_CLIENT_TASK_BUDGET_PROMPT_WAIT_MINUTES'),
        // Days a finished task's record is kept. Null uses
        // run_trace.retention_days.
        'retention_days' => null,
    ],

    // Resumable long tasks (spec 134, data-model.md §7). Master switch and
    // the lease/retry timing of the checkpoint-and-lease machinery.
    'resume' => [
        // Master switch; false writes no checkpoints and produces
        // legacy-shaped records (the tests' off switch).
        'enabled' => env('LLM_CLIENT_RESUME_ENABLED', true),
        // FR-004 detection window, which is also the base lease.
        'detection_window_seconds' => (int) env('LLM_CLIENT_RESUME_DETECTION_WINDOW_SECONDS', 300),
        // Consensus finish lease length (data model §1, resume design
        // "Lease length"). The lease is renewed during the join wait and
        // covers each bounded stretch, so it need not exceed the judge
        // call or the join wait. Defaults to the detection window.
        'consensus_finish_lease_seconds' => (int) env(
            'LLM_CLIENT_RESUME_CONSENSUS_FINISH_LEASE_SECONDS',
            (int) env('LLM_CLIENT_RESUME_DETECTION_WINDOW_SECONDS', 300)
        ),
        // Base lease for helper runs (research D9).
        'helper_lease_seconds' => 30,
        // Added to an action's bound when extending the lease.
        'lease_grace_seconds' => 60,
        // FR-019: stop unresumable when this many consecutive
        // interruptions occur without a step completing.
        'max_consecutive_interruptions' => 3,
        'provider_retry' => [
            // FR-022: delays between the five provider attempts.
            'delays_seconds' => [10, 30, 90, 180],
            // FR-022: cap on the retry window from the first failure.
            'max_window_seconds' => 600,
        ],
        // AgentStreamStepJob::$timeout.
        'stream_job_timeout_seconds' => (int) env('LLM_CLIENT_RESUME_STREAM_JOB_TIMEOUT_SECONDS', 600),
        // Queue for ResumeInterruptedRunJob / ResumeConsensusRequestJob.
        'queue' => 'default',
        // Queue for AgentStreamStepJob (today's http queue).
        'stream_queue' => 'http',
        // Operator-declared effect-free tool names (research D3).
        'effect_free_tools' => [],
        // D11: resume_options is bounded to this many bytes.
        'max_options_bytes' => 65536,
    ],

    // Progress on every channel: the status message a messaging-channel task
    // shows and the sign of life of a long single action.
    'progress' => [
        // Master switch for messaging progress; the web view is unaffected.
        'enabled' => (bool) filter_var(env('LLM_CLIENT_PROGRESS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        // A task that ends within this many seconds never shows a status message.
        'quiet_period_seconds' => (int) env('LLM_CLIENT_PROGRESS_QUIET_SECONDS', 60),
        // The status message is edited at most this often.
        'edit_interval_seconds' => (int) env('LLM_CLIENT_PROGRESS_EDIT_INTERVAL_SECONDS', 60),
        // On a channel that cannot edit, a new message is added at most this often.
        'append_interval_seconds' => (int) env('LLM_CLIENT_PROGRESS_APPEND_INTERVAL_SECONDS', 900),
        // A running action stamps its sign of life at most this often.
        'liveness_interval_seconds' => (int) env('LLM_CLIENT_PROGRESS_LIVENESS_SECONDS', 30),
        // No sign of life for this long reads as silence. Keep it below
        // resume.detection_window_seconds; a boot warning logs if not.
        'silence_threshold_seconds' => (int) env('LLM_CLIENT_PROGRESS_SILENCE_SECONDS', 180),
        // How long an ended task is still named when asked about.
        'recent_end_hours' => 24,
        // Emission claim length; must exceed the emit job's timeout (45 s).
        'claim_seconds' => 60,
        // Failed edits in a row before the task switches to new messages.
        'edit_failures_before_append' => 3,
        // Cap of one summary, in characters.
        'max_summary_chars' => 1000,
        // Queue of the emission job; a dedicated worker is recommended.
        'queue' => env('LLM_CLIENT_PROGRESS_QUEUE', 'default'),
    ],
];

