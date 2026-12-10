<?php

namespace ClarionApp\LlmClient;

use ClarionApp\HttpQueue\HandleHttpStreamResponse;
use ClarionApp\LlmClient\Exceptions\BudgetExceededException;
use ClarionApp\LlmClient\Exceptions\RateLimitExceededException;
use ClarionApp\LlmClient\Exceptions\SchemaValidationError;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\Message;
use ClarionApp\LlmClient\Services\AgentLoopService;
use ClarionApp\LlmClient\Services\SchemaValidator;
use ClarionApp\LlmClient\Events\UpdateOpenAIConversationResponseEvent;
use ClarionApp\LlmClient\Events\FinishOpenAIConversationResponseEvent;
use ClarionApp\LlmClient\Events\NewConversationMessageEvent;
use ClarionApp\LlmClient\Events\ToolExecutionEvent;
use ClarionApp\LlmClient\Events\ApiCallConfirmationRequiredEvent;
use ClarionApp\LlmClient\Services\ToolResultCondenser;
use ClarionApp\LlmClient\Services\MetricsRecorder;
use ClarionApp\LlmClient\Services\DegradationGate;
use ClarionApp\LlmClient\ValueObjects\DegradationDecision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AgentLoopStreamHandler extends HandleHttpStreamResponse
{
    public string $buffer = "";
    public string $reply = "";
    public ?Message $message = null;
    public array $toolCalls = [];
    private ?ToolResultCondenser $toolResultCondenser = null;
    private ?MetricsRecorder $metricsRecorder = null;
    private ?\ClarionApp\LlmClient\Services\RunTraceRecorder $runTraceRecorder = null;
    private string $attemptGroupId = '';
    private ?string $runId = null;
    private ?string $stepId = null;
    private ?string $actionId = null;
    private array $usage = [];

    public function __construct(
        ?ToolResultCondenser $toolResultCondenser = null,
        ?MetricsRecorder $metricsRecorder = null,
        ?\ClarionApp\LlmClient\Services\RunTraceRecorder $runTraceRecorder = null,
    ) {
        $this->toolResultCondenser = $toolResultCondenser;
        $this->metricsRecorder = $metricsRecorder;
        $this->runTraceRecorder = $runTraceRecorder;
    }

    /**
     * Reuse the step's partial row:
     * load the row the step already named and reset its content to empty
     * before the first delta, so the re-streamed reply updates that row
     * rather than creating a duplicate.
     */
    public function reusePartialMessage(string $messageId): void
    {
        $this->partialMessageChecked = true;

        $message = Message::find($messageId);
        if ($message === null) {
            return;
        }

        $this->message = $message;
        $this->message->update(['content' => '']);
    }

    /** Whether the payload's partial reply row has been looked up yet. */
    private bool $partialMessageChecked = false;

    /** Whether the stream carried its end marker (a finish reason or [DONE]). */
    private bool $streamCompleted = false;

    /**
     * Whether the stream handled so far ended properly: a stream cut off
     * without a finish reason or `[DONE]` is incomplete and must not be
     * finished as if the model's response were whole.
     */
    public function streamCompleted(): bool
    {
        return $this->streamCompleted;
    }

    /**
     * Prepare the handler for a resume:
     * set the run and step the resume continues and the attempt group, so
     * resumeToolCalls() can bracket its checkpoint writes and reuse the
     * step's own message row. The run id is read from the run's durable
     * state (the claim), never minted — a resume continues the same run.
     */
    public function resumeState(string $runId, string $stepId, string $attemptGroupId): void
    {
        $this->runId = $runId;
        $this->stepId = $stepId;
        $this->attemptGroupId = $attemptGroupId;
    }

    /**
     * Run a checkpoint or lease write. A checkpoint write cannot happen
     * inside a transaction, so when this handler runs inside one the write
     * is a no-op. In production these paths never run inside a transaction
     * (a queue job or request, transactionLevel 0), so the write runs; the
     * only in-transaction callers are a test's RefreshDatabase wrapping
     * transaction, for which the checkpoint is a no-op — those are
     * pre-checkpoint tests that never assert checkpoint state. (Deferring to
     * afterCommit does not work here: RefreshDatabase's transaction manager
     * runs an afterCommit callback immediately when only its own wrapping
     * transaction is open, so the write would still throw.)
     */
    private function checkpoint(callable $write): void
    {
        if (DB::transactionLevel() > 0) {
            return;
        }

        $write();
    }

    public function handle($content, $data, $seconds)
    {
        $parsedData = is_string($data) ? json_decode($data, true) : $data;
        $conversationId = $parsedData['conversation_id'] ?? null;

        $conversation = Conversation::find($conversationId);
        if (!$conversation) return;

        // A repeated call of a lost stream step reuses the step's partial
        // reply row: loaded once, its content reset before the
        // first delta, so the step never ends with a second row.
        if ($this->message === null && !$this->partialMessageChecked) {
            $this->partialMessageChecked = true;
            if (($parsedData['partial_message_id'] ?? null) !== null) {
                $this->reusePartialMessage((string) $parsedData['partial_message_id']);
            }
        }

        $this->buffer .= $content;

        // Log raw chunks for debugging
        // Log::debug('AgentLoopStreamHandler: raw chunk', ['content' => $content]);

        // Split on "\n\n" delimiters — complete SSE messages are terminated by blank lines
        $parts = explode("\n\n", $this->buffer);
        $this->buffer = array_pop($parts); // Keep last (possibly incomplete) part in buffer

        foreach ($parts as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') continue;
            if ($chunk === '[DONE]' || $chunk === 'data: [DONE]') {
                $this->streamCompleted = true;
                continue;
            }

            // Strip "data: " prefix if present
            if (str_starts_with($chunk, 'data: ')) {
                $chunk = substr($chunk, 6);
            }

            $json = json_decode($chunk, true);
            if ($json === null) continue;

            // Capture usage from whichever SSE chunk reports it (typically
            // the final chunk, alongside an empty choices array) — D4.
            if (isset($json['usage']) && $json['usage'] !== null) {
                $this->usage = (array) $json['usage'];
            }

            foreach ($json['choices'] ?? [] as $choice) {
                if (($choice['finish_reason'] ?? null) !== null) {
                    $this->streamCompleted = true;
                }
                $delta = $choice['delta'] ?? [];

                // Handle text content deltas
                if (isset($delta['content'])) {
                    if ($this->message === null) {
                        $this->message = Message::create([
                            'conversation_id' => $conversation->id,
                            'responseTime' => 0,
                            'user' => $conversation->character,
                            'role' => 'assistant',
                            'content' => '',
                        ]);
                        event(new NewConversationMessageEvent($conversationId, $this->message->id));

                        // Record time-to-first-visible-output (074-latency-metrics
                        // FR-002/US1): this is the first assistant message row and
                        // the first broadcast the frontend receives for this
                        // response -- literally "first visible output." The
                        // handler is instantiated with `new` by the http-queue
                        // job (not container-resolved), so runTraceRecorder is
                        // lazily resolved here the same way finish() already does.
                        if ($this->runTraceRecorder === null) {
                            try {
                                $this->runTraceRecorder = app(\ClarionApp\LlmClient\Services\RunTraceRecorder::class);
                            } catch (\Throwable $e) {
                                $this->runTraceRecorder = null;
                            }
                        }
                        if ($this->runTraceRecorder !== null) {
                            $this->runTraceRecorder->recordFirstOutput($parsedData['run_id'] ?? $this->runId);
                        }

                        // The step names this partial row as soon as the
                        // first content delta arrives, so its final write
                        // updates this row rather than creating a duplicate.
                        // No lease guard, no state change — a partial row
                        // is progress.
                        if (($parsedData['step_id'] ?? null) !== null) {
                            $stepId = $parsedData['step_id'];
                            $messageId = $this->message->id;
                            $this->checkpoint(fn () => app(\ClarionApp\LlmClient\Services\RunCheckpoint::class)->recordPartialMessage($stepId, $messageId));
                        }
                    }

                    $this->reply .= $delta['content'];
                    event(new UpdateOpenAIConversationResponseEvent($conversationId, $this->message->id, $this->reply));
                }

                // Handle tool_calls deltas
                if (isset($delta['tool_calls'])) {
                    foreach ($delta['tool_calls'] as $toolCallDelta) {
                        $index = $toolCallDelta['index'] ?? 0;

                        // Initialize this tool call slot if needed
                        if (!isset($this->toolCalls[$index])) {
                            $this->toolCalls[$index] = [
                                'id' => $toolCallDelta['id'] ?? '',
                                'type' => $toolCallDelta['type'] ?? 'function',
                                'function' => [
                                    'name' => $toolCallDelta['function']['name'] ?? '',
                                    'arguments' => '',
                                ],
                            ];
                        } else {
                            // Update existing: accumulate arguments
                            if (isset($toolCallDelta['id'])) {
                                $this->toolCalls[$index]['id'] = $toolCallDelta['id'];
                            }
                            if (isset($toolCallDelta['function']['name'])) {
                                $this->toolCalls[$index]['function']['name'] = $toolCallDelta['function']['name'];
                            }
                        }

                        if (isset($toolCallDelta['function']['arguments'])) {
                            $this->toolCalls[$index]['function']['arguments'] .= $toolCallDelta['function']['arguments'];
                        }
                    }
                }
            }
        }
    }

    public function finish($data, $seconds)
    {
        // This iteration's usage is stamped with the conversation's task; the
        // slot is restored afterwards, never left set for unrelated work.
        $previousTaskBudgetId = \Illuminate\Support\Facades\Context::get('task_budget_id');

        try {
            $this->finishIteration($data, $seconds);
        } finally {
            if ($previousTaskBudgetId === null) {
                \Illuminate\Support\Facades\Context::forget('task_budget_id');
            } else {
                \Illuminate\Support\Facades\Context::add('task_budget_id', $previousTaskBudgetId);
            }
        }
    }

    private function finishIteration($data, $seconds): void
    {
        $parsedData = is_string($data) ? json_decode($data, true) : $data;
        $conversationId = $parsedData['conversation_id'] ?? null;
        $iteration = $parsedData['iteration'] ?? 1;

        // Read run_id and step_id from payload (contracts §3.1).
        // A pre-feature payload has no run_id — mint a fresh run instead.
        $this->runId = $parsedData['run_id'] ?? null;
        $this->stepId = $parsedData['step_id'] ?? null;
        $this->actionId = $parsedData['action_id'] ?? null;

        $conversation = Conversation::find($conversationId);
        if (!$conversation) return;

        // Ensure we have a runTraceRecorder (resolve from container if not injected).
        if ($this->runTraceRecorder === null) {
            try {
                $this->runTraceRecorder = app(\ClarionApp\LlmClient\Services\RunTraceRecorder::class);
            } catch (\Throwable $e) {
                $this->runTraceRecorder = null;
            }
        }

        // Generate attempt group ID for this turn (if not already set)
        if ($this->attemptGroupId === '') {
            $this->attemptGroupId = (string) \Illuminate\Support\Str::uuid();
        }

        // If no run_id was provided in the payload, mint a fresh run (contracts §3.3).
        if ($this->runId === null && $this->runTraceRecorder !== null) {
            $this->runId = $this->runTraceRecorder->openRun(
                \ClarionApp\LlmClient\ValueObjects\RunKind::Interactive,
                (string) $conversation->user_id,
                $conversation->id,
                streamed: true,
                model: $conversation->model,
                agentId: $conversation->character ?? $conversation->id,
            );
            // C0: the freshly-minted run is checkpointed (stream, driven by
            // root — the payload had no run id, so this is a plain
            // interactive stream whose run the handler itself opened).
            if ($this->runId !== null) {
                $runId = $this->runId;
                $this->checkpoint(fn () => app(\ClarionApp\LlmClient\Services\RunCheckpoint::class)->openRun($runId, \ClarionApp\LlmClient\ValueObjects\ResumeMode::Stream, \ClarionApp\LlmClient\ValueObjects\ResumeDriver::Root, []));
            }
            // If we minted a run but have no step_id, open one now.
            if ($this->runId !== null && $this->stepId === null) {
                $this->stepId = $this->runTraceRecorder->openStep(
                    $this->runId,
                    null,
                    $this->attemptGroupId,
                );
                // C1: the step is checkpointed (its loop iteration, its
                // fresh checkpoint).
                if ($this->stepId !== null) {
                    $runId = $this->runId;
                    $stepId = $this->stepId;
                    $this->checkpoint(fn () => app(\ClarionApp\LlmClient\Services\RunCheckpoint::class)->openStep($runId, $stepId, $iteration));
                }
            }
        }

        // The ambient Context 'run_id' slot must be correct for THIS
        // iteration's own executeMetaTool() dispatch (handleToolCalls(),
        // below) -- in particular DelegationService::delegate()'s first
        // line reads it as Delegation.parent_run_id (098-delegation-
        // protocol, FR-012). openRun() above already sets it as a side
        // effect on the run-opening iteration, but a CONTINUATION
        // iteration (run_id read from the payload, never minted here)
        // would otherwise leave it unset -- each streaming iteration is
        // plausibly a separate process/job invocation, so a prior
        // iteration's own ambient state cannot be assumed to still be
        // set. Set unconditionally, regardless of which branch resolved
        // $this->runId; closeRun() (every exit path below) already clears
        // this slot in its own finally block, so no corresponding forget
        // is needed here.
        if ($this->runId !== null) {
            \Illuminate\Support\Facades\Context::add('run_id', $this->runId);
        }
        if ($conversation->active_task_budget_id !== null) {
            \Illuminate\Support\Facades\Context::add('task_budget_id', $conversation->active_task_budget_id);
        }

        // Record LLM usage metrics for the final chunk (fire-and-forget, never throws)
        // Streaming responses may have usage in the final SSE chunk
        if ($this->metricsRecorder !== null) {
            $providerUsage = $this->usage;

            // Only rebuild the input payload when the provider omitted usage and
            // input tokens must be estimated — avoids the cost on the common path.
            $inputText = '';
            if (empty($providerUsage) || empty($providerUsage['prompt_tokens'])) {
                try {
                    $messages = app(AgentLoopService::class)->buildMessagesPayload($conversation);
                    $inputText = implode("\n", array_map(
                        fn ($m) => is_string($m['content'] ?? null) ? $m['content'] : '',
                        $messages
                    ));
                } catch (\Throwable $e) {
                    $inputText = '';
                }
            }

            // A conversation whose server is gone has no provider type; the
            // usage is still recorded, and the reply still goes on.
            try {
                $providerType = $conversation->effectiveProviderType?->value;
            } catch (\Throwable $e) {
                $providerType = null;
            }

            $this->metricsRecorder->recordUsage(
                conversationId: $conversation->id,
                userId: (string) $conversation->user_id,
                attemptGroupId: $this->attemptGroupId,
                providerUsage: $providerUsage,
                inputText: $inputText,
                outputText: $this->reply,
                model: $conversation->model,
                providerType: $providerType,
                agentId: $conversation->character ?: null,
            );
        }

        // Close LLM request action before tool processing.
        if ($this->actionId !== null && $this->runTraceRecorder !== null) {
            try {
                $this->runTraceRecorder->closeAction(
                    $this->actionId,
                    \ClarionApp\LlmClient\ValueObjects\ActionOutcome::Success,
                    null,
                    json_encode(['reply_length' => strlen($this->reply)]),
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to close LLM request action in finish()', [
                    'action_id' => $this->actionId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // C2: the model response is recorded — its content, every call
        // marked not started with its label, the provider-attempt count
        // reset, and the lease renewed. Done before the tool calls are
        // handled and before the final reply is persisted, so the
        // checkpoint names what the model said either way.
        if ($this->stepId !== null) {
            $stepId = $this->stepId;
            $reply = $this->reply;
            $calls = array_values($this->toolCalls);
            $this->checkpoint(fn () => app(\ClarionApp\LlmClient\Services\RunCheckpoint::class)->recordModelResponse($stepId, $reply, $calls));
        }

        // If we have tool calls to execute
        if (!empty($this->toolCalls)) {
            // The step is closed inside handleToolCalls(), once it is known whether
            // this round resolved or suspended for a confirmation — a suspended step
            // stays open across the pause so its duration covers the human wait.
            $this->handleToolCalls($conversation, $iteration);
            return;
        }

        Log::info('AgentLoopStreamHandler: finish called', [
            'conversation_id' => $conversationId,
            'iteration' => $iteration,
            'has_tool_calls' => !empty($this->toolCalls),
            'tool_calls_count' => count($this->toolCalls),
            'reply_length' => strlen($this->reply),
        ]);

        // Plain text response — save and finish
        if ($this->message === null) return;

        // Validate accumulated response against schema if configured
        $schema = $parsedData['schema'] ?? null;
        if ($schema !== null && !empty($schema)) {
            $validator = new SchemaValidator();
            try {
                $validated = $validator->validate($this->reply, $schema);
                // Use the validated content (re-encoded as JSON)
                $this->reply = json_encode($validated);
            } catch (SchemaValidationError $e) {
                Log::warning('Schema validation failed for streaming response', [
                    'conversation_id' => $conversationId,
                    'error' => $e->getMessage(),
                    'violations' => $e->getViolations(),
                ]);
                // For streaming, we log the warning but don't block the response
                // (no retry mechanism for streaming responses)
            }
        }

        // A reduced response is disclosed here, the same point this method
        // already amends $this->reply for schema compliance, right before
        // it is persisted (085-graceful-degradation, research.md D10).
        // forRun() reads back the decision frozen at this response's own
        // admission — never re-evaluates standing (FR-006/SC-003).
        $degradationDecision = app(DegradationGate::class)->forRun($this->runId);
        $degradationBlock = null;
        if ($degradationDecision->outcome === DegradationDecision::OUTCOME_REDUCED) {
            $disclosure = $degradationDecision->composeDisclosure();
            if ($disclosure !== null) {
                $this->reply = $disclosure.' '.$this->reply;
            }
            $degradationBlock = $degradationDecision->toDisclosureArray();
        }

        // A routing decision, if any is still undisclosed, is announced
        // here — after the degradation block and before the handoff
        // block, mirroring run()'s/resumeSync()'s own insertion verbatim
        // (102-router-pattern, US2, contracts §6's ordering).
        $routingDisclosure = app(AgentLoopService::class)->composeRoutingDisclosure($conversation);
        if ($routingDisclosure !== null) {
            $this->reply = $routingDisclosure.' '.$this->reply;
        }

        // A handoff, if any is still undisclosed, is announced here —
        // after the degradation block so it prepends last, landing first
        // in the final string (093-agent-handoff, US2, contracts §2's own
        // ordering; mirrors run()'s/resumeSync()'s own wiring verbatim).
        $handoffDisclosure = app(AgentLoopService::class)->composeHandoffDisclosure($conversation);
        if ($handoffDisclosure !== null) {
            $this->reply = $handoffDisclosure.' '.$this->reply;
        }

        // A delegation, if any happened during this run, is announced
        // last of all three prepends -- landing first in the final string
        // (098-delegation-protocol, research.md D7), completing the
        // degradation, then handoff, then delegation stacking order.
        // Mirrors run()'s own equivalent wiring verbatim.
        $delegationDisclosure = app(AgentLoopService::class)->composeDelegationDisclosure($this->runId);
        if ($delegationDisclosure !== null) {
            $this->reply = $delegationDisclosure.' '.$this->reply;
        }

        $this->message->content = $this->reply;
        $this->message->responseTime = $seconds;
        if ($degradationBlock !== null) {
            $this->message->tool_data = array_merge($this->message->tool_data ?? [], [
                'degradation' => $degradationBlock,
            ]);
        }
        $this->message->save();

        // Close the step and run for the plain-reply branch.
        $this->closeCurrentStep(\ClarionApp\LlmClient\ValueObjects\RunEndState::Completed);
        $this->closeRun(
            \ClarionApp\LlmClient\ValueObjects\RunEndState::Completed,
            $this->message->id,
        );

        event(new FinishOpenAIConversationResponseEvent($conversationId, $this->reply));

        $conversation->update(['is_processing' => false]);

        // Generate title on first conversation exchange (requires a server)
        if ($conversation->title === null && $conversation->server_id !== null) {
            $titleRequest = new OpenAIGenerateConversationTitleRequest($conversation);
            $titleRequest->sendGenerateConversationTitle();
        }

        // Check for unprocessed messages (FR-015)
        $this->checkForUnprocessedMessages($conversation);
    }

    /**
     * Record a confirmation pause on this turn's assistant message. Results of
     * the calls that already ran earlier in the batch are kept, and every
     * call after the paused one is answered as not executed, so resuming only
     * adds the paused call's result.
     *
     * The top-level action_id stays unset on the streamed path, exactly as
     * before; the execute_operation branch carries it inside the pending
     * confirmation instead.
     *
     * @param  list<array<string, mixed>>  $toolResults
     */
    private function storePausedTurn(array $pendingConfirmation, string $pausedToolCallId, array $toolResults, int $iteration): void
    {
        $this->message->update([
            'content' => $this->reply ?: '',
            'tool_data' => ['tool_calls' => $this->toolCalls],
        ]);

        app(\ClarionApp\LlmClient\Services\PausedTurnWriter::class)->pause(
            $this->message,
            \ClarionApp\LlmClient\ValueObjects\PauseKind::Confirmation,
            $pendingConfirmation,
            new \ClarionApp\LlmClient\ValueObjects\PausedTurnContext(
                pausedToolCallId: $pausedToolCallId,
                pendingToolResults: $toolResults,
                iteration: $iteration,
                runId: $this->runId,
                stepId: $this->stepId,
                actionId: null,
            ),
        );
    }

    /**
     * Pause this turn on an `ask_user` call: store the turn's tool calls on
     * its assistant message and open the question, which records the pause,
     * shows and delivers the question, and suspends the call's action.
     * Nothing further is dispatched until the question is resolved.
     *
     * The turn's assistant text has already been streamed to the user as
     * this message, so it is not repeated above the question.
     *
     * Returns null when the run is suspended, otherwise the tool result to
     * give the call instead (the question was refused or could not be
     * opened).
     *
     * @param  array<string, mixed>  $marker  the normalized question
     * @param  list<array<string, mixed>>  $toolResults  results of the calls
     *   already executed in this batch
     */
    private function openQuestion(
        Conversation $conversation,
        array $marker,
        string $toolCallId,
        ?string $toolActionId,
        array $toolResults,
        int $iteration,
    ): ?string {
        $this->message->update([
            'content' => $this->reply ?: '',
            'tool_data' => ['tool_calls' => $this->toolCalls],
        ]);

        try {
            $opened = app(\ClarionApp\LlmClient\Services\AgentQuestionService::class)->open(
                new \ClarionApp\LlmClient\ValueObjects\OpenQuestionRequest(
                    conversation: $conversation,
                    request: \ClarionApp\LlmClient\ValueObjects\AskUserRequest::fromMarker($marker),
                    runId: $this->runId,
                    stepId: $this->stepId,
                    actionId: $toolActionId,
                    pausedMessage: $this->message,
                    toolCallId: $toolCallId,
                    resumeMode: \ClarionApp\LlmClient\ValueObjects\OpenQuestionRequest::RESUME_STREAM,
                    preamble: null,
                    pendingToolResults: $toolResults,
                    iteration: $iteration,
                ),
            );
        } catch (\Throwable $e) {
            Log::error('AgentLoopStreamHandler: could not open the question', [
                'conversation_id' => $conversation->id,
                'tool_call_id' => $toolCallId,
                'error' => $e->getMessage(),
            ]);

            return json_encode(['error' => 'The question could not be asked: '.$e->getMessage()]);
        }

        if ($opened instanceof \ClarionApp\LlmClient\ValueObjects\QuestionRefusal) {
            return $opened->toToolResult();
        }

        return null;
    }

    private function handleToolCalls(Conversation $conversation, int $iteration): void
    {
        $conversationId = $conversation->id;
        $agentLoopService = app(AgentLoopService::class);

        // Create or reuse the assistant message for this tool call turn
        if ($this->message === null) {
            $this->message = Message::create([
                'conversation_id' => $conversationId,
                'responseTime' => 0,
                'user' => $conversation->character,
                'role' => 'assistant',
                'content' => $this->reply ?: '',
            ]);
            event(new NewConversationMessageEvent($conversationId, $this->message->id));

            // A turn made only of tool calls streamed no text, so no partial
            // row names this one yet. Name it now: a resume of this step
            // reuses the row instead of opening a second one.
            if ($this->stepId !== null) {
                $stepId = $this->stepId;
                $messageId = $this->message->id;
                $this->checkpoint(fn () => app(\ClarionApp\LlmClient\Services\RunCheckpoint::class)->recordPartialMessage($stepId, $messageId));
            }
        }

        $toolResults = [];
        // Named explicitly so a registry tool can never shadow them; ask_user
        // in particular must always reach the loop's own handler.
        $metaToolNames = ['list_applications', 'execute_operation', 'search_operations', 'ask_user'];
        $registry = app(\ClarionApp\LlmClient\Services\McpToolRegistry::class);

        // Resolved once, before the loop below — the whole batch uses one
        // frozen decision, never re-evaluated per tool call
        // (085-graceful-degradation, FR-006/SC-003).
        $degradationDecision = app(DegradationGate::class)->forRun($this->runId);

        // Iterated by position, not by key: this array is accumulated under
        // whatever index each streamed delta declared, so its keys are the
        // provider's, not necessarily 0..n-1. The mid-batch stop below slices
        // by offset, and a key that is not its own position would make that
        // slice answer the wrong tool calls — leaving a real one unanswered,
        // the single state the synthesized results exist to prevent.
        foreach (array_values($this->toolCalls) as $tcIndex => $toolCall) {
            $toolName = $toolCall['function']['name'] ?? '';
            $arguments = json_decode($toolCall['function']['arguments'] ?? '{}', true) ?: [];
            $toolCallId = $toolCall['id'] ?? '';

            // Checked before every individual tool-call execution, not just
            // between iterations, so a single LLM turn requesting a large
            // batch of tool calls can be stopped mid-batch. Every tool call
            // from this point on — including the current one — is given a
            // synthesized tool_result rather than left unanswered.
            $workDecision = app(\ClarionApp\LlmClient\Services\ConversationWorkGate::class)->evaluate($conversationId);
            if ($workDecision->isStop()) {
                foreach (array_slice($this->toolCalls, $tcIndex) as $unexecutedCall) {
                    $toolResults[] = [
                        'tool_call_id' => $unexecutedCall['id'] ?? '',
                        'content' => \ClarionApp\LlmClient\ValueObjects\ConversationWorkDecision::UNEXECUTED_TOOL_RESULT,
                    ];
                }

                $this->handleWorkCeilingReached($conversation, $workDecision, $toolResults);

                return;
            }

            // See the identical check in AgentLoopService::run()'s own
            // tool-call loop (085-graceful-degradation, research.md D6):
            // beside, never inside, the ConversationWorkGate check above.
            if (in_array($toolName, $degradationDecision->withheldTools, true)) {
                foreach (array_slice($this->toolCalls, $tcIndex) as $unexecutedCall) {
                    $toolResults[] = [
                        'tool_call_id' => $unexecutedCall['id'] ?? '',
                        'content' => DegradationDecision::UNEXECUTED_TOOL_RESULT,
                    ];
                }

                $this->handleWithheldToolRefusal($conversation, $degradationDecision, $toolResults);

                return;
            }

            // Open ToolInvocation action for this tool call.
            $toolActionId = null;
            if ($this->runTraceRecorder !== null && $this->stepId !== null) {
                $toolActionId = $this->runTraceRecorder->openAction(
                    $this->stepId,
                    \ClarionApp\LlmClient\ValueObjects\ActionType::ToolInvocation,
                    $toolName,
                    $this->attemptGroupId,
                    null,
                    $toolCallId,
                );
            }

            // The step the funnel brackets this call in; null when the run
            // is not checkpointed (the tool still runs, unbracketed).
            $checkpointStepRef = ($this->runId !== null && $this->stepId !== null)
                ? new \ClarionApp\LlmClient\ValueObjects\StepRef($this->runId, $this->stepId, $iteration)
                : null;

            Log::info('AgentLoopStreamHandler: executing tool', [
                'tool' => $toolName,
                'arguments' => $arguments,
                'iteration' => $iteration,
            ]);

            event(new ToolExecutionEvent($conversationId, $toolName, 'executing'));

            // Non-meta tools: resolve via McpToolRegistry and check for confirmation
            $result = null;
            if (!in_array($toolName, $metaToolNames, true)) {
                $toolDef = $registry->findTool($toolName);
                if ($toolDef && !empty($toolDef['_meta'])) {
                    $meta = $toolDef['_meta'];
                    $method = $meta['method'] ?? '';

                    // destructive operations require user confirmation
                    if (strtoupper($method) === 'DELETE' || strtoupper($method) === 'PUT' || strtoupper($method) === 'PATCH') {
                        $pendingConfirmation = [
                            'tool_name' => $toolName,
                            'operationId' => $meta['operationId'] ?? null,
                            'method' => $method,
                            'path' => $meta['path'] ?? null,
                            'arguments' => $arguments,
                            'expires_at' => now()->addSeconds(config('llm-client.agent_loop.confirmation_timeout', 300))->toIso8601String(),
                        ];

                        $this->storePausedTurn($pendingConfirmation, $toolCallId, $toolResults, $iteration);

                        event(new ApiCallConfirmationRequiredEvent(
                            $conversationId,
                            $this->message->id,
                            $method,
                            $meta['path'] ?? '',
                            $arguments,
                            $toolName
                        ));

                        // Close tool action as awaiting_confirmation before suspend.
                        if ($toolActionId !== null && $this->runTraceRecorder !== null) {
                            try {
                                $this->runTraceRecorder->closeAction(
                                    $toolActionId,
                                    \ClarionApp\LlmClient\ValueObjects\ActionOutcome::AwaitingConfirmation,
                                );
                            } catch (\Throwable $e) {
                                Log::warning('Failed to mark tool action as awaiting_confirmation', [
                                    'action_id' => $toolActionId,
                                    'error' => $e->getMessage(),
                                ]);
                            }
                        }

                        return; // Suspend for confirmation
                    }

                    // Safe read operations — execute via McpToolExecutor
                    $toolExecutor = app(\ClarionApp\LlmClient\Services\McpToolExecutor::class);
                    $session = \ClarionApp\LlmClient\Models\McpSession::where('user_id', $conversation->user_id)->first();
                    if (!$session) {
                        $session = \ClarionApp\LlmClient\Models\McpSession::create([
                            'user_id' => $conversation->user_id,
                            'protocol_version' => '2025-03-26',
                        ]);
                    }
                    if ($checkpointStepRef !== null) {
                        $result = app(\ClarionApp\LlmClient\Services\CheckpointedToolExecutor::class)->execute(
                            $checkpointStepRef,
                            $toolCall,
                            fn () => json_encode($toolExecutor->executeTool($toolName, $arguments, $session)),
                            $toolActionId,
                            $conversation,
                        );
                        app(\ClarionApp\LlmClient\Services\CheckpointedToolExecutor::class)->recordCompleted($checkpointStepRef, $toolCallId, json_decode($result, true));
                    } else {
                        $execResult = $toolExecutor->executeTool($toolName, $arguments, $session);
                        $result = json_encode($execResult);
                    }
                }
            }

            // Meta tools or unresolved non-meta tools: fall through to executeMetaTool
            if ($result === null) {
                if ($checkpointStepRef !== null) {
                    $result = app(\ClarionApp\LlmClient\Services\CheckpointedToolExecutor::class)->execute(
                        $checkpointStepRef,
                        $toolCall,
                        fn () => $agentLoopService->executeMetaTool($toolName, $arguments, $conversation, $this->runId),
                        $toolActionId,
                        $conversation,
                    );
                } else {
                    $result = $agentLoopService->executeMetaTool($toolName, $arguments, $conversation, $this->runId);
                }

                // Check if execute_operation needs confirmation
                $decoded = json_decode($result, true);

                // A valid ask_user call: open the question and suspend. A
                // refused one (e.g. a question is already pending) gives its
                // refusal as this call's result and the batch continues.
                if (is_array($decoded) && !empty($decoded[AgentLoopService::REQUIRES_USER_INPUT])) {
                    $refusal = $this->openQuestion($conversation, $decoded, $toolCallId, $toolActionId, $toolResults, $iteration);

                    if ($refusal === null) {
                        // The question was opened: the call is paused (C6),
                        // not completed with the marker as its result.
                        if ($checkpointStepRef !== null) {
                            app(\ClarionApp\LlmClient\Services\CheckpointedToolExecutor::class)->recordPaused($checkpointStepRef, $toolCallId);
                        }

                        return; // Suspended until the question is resolved
                    }

                    $result = $refusal;
                    $decoded = json_decode($result, true);
                }
                if (is_array($decoded) && !empty($decoded['__requires_confirmation'])) {
                    // Read back the same way the synchronous
                    // run()/resumeSync() pause-construction does —
                    // 'api_call' is the existing default fallback,
                    // 'scope_surface' a new value alongside it.
                    $confirmationType = $decoded['confirmation_type'] ?? 'api_call';

                    $pendingConfirmation = [
                        'tool_name' => $confirmationType === 'declarative_memory' ? 'propose_declarative_memory' : 'execute_operation',
                        'confirmation_type' => $confirmationType,
                        'operationId' => $decoded['operationId'] ?? null,
                        'method' => $decoded['method'] ?? null,
                        'path' => $decoded['path'] ?? null,
                        'arguments' => $decoded['parameters'] ?? [],
                        'expires_at' => now()->addSeconds(config('llm-client.agent_loop.confirmation_timeout', 300))->toIso8601String(),
                        // 112-coding-agent (US1, data-model.md §6): lets
                        // AgentLoopService::resume() resolve the exact
                        // ToolInvocation action this confirmation paused
                        // once approved/declined — mirrors the synchronous
                        // run()/resumeSync() pair's existing action_id
                        // round-trip (T029b/T029c), which the streaming
                        // pause never carried until now.
                        'action_id' => $toolActionId,
                    ];

                    if ($confirmationType === 'scope_surface') {
                        $pendingConfirmation['files_touched_so_far'] = $decoded['files_touched_so_far'] ?? [];
                        $pendingConfirmation['would_add'] = $decoded['would_add'] ?? null;
                        $pendingConfirmation['threshold'] = $decoded['threshold'] ?? null;
                    }

                    if ($confirmationType === 'declarative_memory') {
                        // The declarative-memory proposal carries no
                        // operationId/method/path — resume()'s
                        // declarative_memory branch reads type/content/
                        // existingId, so carry them the same way the
                        // synchronous pause-construction does.
                        $pendingConfirmation['type'] = $decoded['type'] ?? '';
                        $pendingConfirmation['content'] = $decoded['content'] ?? '';
                        $pendingConfirmation['existingId'] = $decoded['existingId'] ?? null;
                    }

                    $this->storePausedTurn($pendingConfirmation, $toolCallId, $toolResults, $iteration);

                    // The api_call confirmation event is specific to the
                    // operation confirmations (which carry method/path); a
                    // declarative-memory pause has neither, so fire only
                    // when the method is present.
                    if (($decoded['method'] ?? null) !== null) {
                        event(new ApiCallConfirmationRequiredEvent(
                            $conversationId,
                            $this->message->id,
                            $decoded['method'],
                            $decoded['path'] ?? null,
                            $decoded['parameters'] ?? [],
                            'execute_operation'
                        ));
                    }

                    // Close tool action as awaiting_confirmation before suspend.
                    if ($toolActionId !== null && $this->runTraceRecorder !== null) {
                        try {
                            $this->runTraceRecorder->closeAction(
                                $toolActionId,
                                \ClarionApp\LlmClient\ValueObjects\ActionOutcome::AwaitingConfirmation,
                            );
                        } catch (\Throwable $e) {
                            Log::warning('Failed to mark tool action as awaiting_confirmation', [
                                'action_id' => $toolActionId,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }

                    // The confirmation pauses the call (C6), not completes
                    // it with the marker as its result.
                    if ($checkpointStepRef !== null) {
                        app(\ClarionApp\LlmClient\Services\CheckpointedToolExecutor::class)->recordPaused($checkpointStepRef, $toolCallId);
                    }

                    return; // Suspend for confirmation
                }

                // C4: only a call that actually ran is completed (a pause
                // marker returned above, so this is reached only for an
                // executed call).
                if ($checkpointStepRef !== null) {
                    app(\ClarionApp\LlmClient\Services\CheckpointedToolExecutor::class)->recordCompleted($checkpointStepRef, $toolCallId, $decoded);
                }
            }

            // Condense tool result if oversized (T054a: ContextReshape brackets)
            $reshapeActionId = null;
            if ($this->runTraceRecorder !== null && $toolActionId !== null) {
                $reshapeActionId = $this->runTraceRecorder->openAction(
                    $this->stepId,
                    \ClarionApp\LlmClient\ValueObjects\ActionType::ContextReshape,
                    'condense_tool_result',
                    $this->attemptGroupId,
                    $toolActionId,
                );
            }
            $toolResultEntry = $this->condenseToolResult($result, $conversationId, $toolName);
            if ($reshapeActionId !== null && $this->runTraceRecorder !== null) {
                try {
                    $this->runTraceRecorder->closeAction(
                        $reshapeActionId,
                        \ClarionApp\LlmClient\ValueObjects\ActionOutcome::Success,
                        null,
                        json_encode([
                            'original_tokens' => $toolResultEntry['original_tokens'] ?? null,
                            'condensed_tokens' => $toolResultEntry['condensed_tokens'] ?? null,
                            'method' => $toolResultEntry['method'] ?? null,
                        ]),
                    );
                } catch (\Throwable $e) {
                    Log::warning('Failed to close context_reshape action', [
                        'action_id' => $reshapeActionId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $toolResults[] = [
                'tool_call_id' => $toolCallId,
                'content' => $toolResultEntry['content'],
            ] + array_filter($toolResultEntry, fn ($k) => in_array($k, ['reference_id', 'original_tokens', 'condensed_tokens', 'method', 'condensed']), ARRAY_FILTER_USE_KEY);

            event(new ToolExecutionEvent($conversationId, $toolName, 'completed'));

            // Record tool invocation metrics (fire-and-forget, never throws).
            // Success/failure derived from the tool result: meta tools signal
            // failure with a JSON payload containing an "error" key.
            $toolError = null;
            if ($this->metricsRecorder !== null) {
                $resultDecoded = json_decode($result, true);
                $toolError = (is_array($resultDecoded) && isset($resultDecoded['error']))
                    ? (string) $resultDecoded['error']
                    : null;

                $this->metricsRecorder->recordToolInvocation(
                    conversationId: $conversation->id,
                    userId: (string) $conversation->user_id,
                    attemptGroupId: $this->attemptGroupId,
                    toolName: $toolName,
                    success: $toolError === null,
                    failureCategory: $toolError === null ? null : \ClarionApp\LlmClient\ValueObjects\ToolFailureCategory::fromErrorMessage($toolError),
                    agentId: $conversation->character ?: null,
                );
            }

            // Close ToolInvocation action.
            if ($toolActionId !== null && $this->runTraceRecorder !== null) {
                try {
                    $outcome = $toolError === null
                        ? \ClarionApp\LlmClient\ValueObjects\ActionOutcome::Success
                        : \ClarionApp\LlmClient\ValueObjects\ActionOutcome::Failure;
                    // Feature 111 (US1): record the page/text envelope (JSON) as
                    // the action content so the consulted-source manifest
                    // (RunTraceQuery::consultedSourcesForRun(), contracts §3) can
                    // read source.url back. The streaming path is the one a live
                    // research conversation takes, so it must record the envelope
                    // exactly as AgentLoopService::run()/resumeSync() do — the
                    // manifest is empty for the whole run otherwise.
                    $actionContent = ($toolName === 'execute_operation'
                        && ($arguments['operationId'] ?? '') === AgentLoopService::PAGE_TEXT_OPERATION_ID)
                        ? $result
                        : null;
                    // A refused ask is a failed call in the run record,
                    // whatever the metrics recorder made of its result.
                    $refusedAsk = $toolName === 'ask_user'
                        ? \ClarionApp\LlmClient\ValueObjects\QuestionRefusal::fromToolResult(json_decode($result, true))
                        : null;
                    if ($refusedAsk !== null) {
                        $outcome = \ClarionApp\LlmClient\ValueObjects\ActionOutcome::Failure;
                        $toolError = $refusedAsk->actionFailureReason();
                        $actionContent = $refusedAsk->snapshot($arguments, now());
                    }
                    $this->runTraceRecorder->closeAction(
                        $toolActionId,
                        $outcome,
                        $toolError,
                        $actionContent,
                    );
                } catch (\Throwable $e) {
                    Log::warning('Failed to close tool_invocation action', [
                        'action_id' => $toolActionId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // Store tool calls and results in message tool_data
        $toolData = [
            'tool_calls' => $this->toolCalls,
            'tool_results' => $toolResults,
            'iteration' => $iteration,
            'pending_confirmation' => null,
        ];

        $this->message->update([
            'content' => $this->reply ?: '',
            'tool_data' => $toolData,
        ]);

        // The round resolved without suspending — close its step. The next
        // iteration's step is opened by dispatchStreamRequest().
        $this->closeCurrentStep(\ClarionApp\LlmClient\ValueObjects\RunEndState::Completed);

        // If all tool calls were successful execute_operation calls that
        // changed something, finish the conversation — no need for a summary
        // response from the LLM. A read goes on to the next iteration.
        $agentLoopService = app(AgentLoopService::class);
        if ($agentLoopService->allExecuteOperationsSucceeded($this->toolCalls, $toolResults, $conversation->id)) {
            // The response ends here, so the run ends here too — matching the
            // synchronous path's equivalent exit (FR-005, FR-008).
            $this->closeRun(
                \ClarionApp\LlmClient\ValueObjects\RunEndState::Completed,
                $this->message->id,
            );

            event(new FinishOpenAIConversationResponseEvent($conversationId, ''));
            $conversation->update(['is_processing' => false]);
            $this->checkForUnprocessedMessages($conversation);
            return;
        }

        // Dispatch next iteration (requires a server for the LLM API call).
        // Carry the run_id forward so the same run continues across iterations.
        if ($conversation->server_id !== null) {
            // The hand-off: mint the next dispatch id and release the lease
            // so the next worker's claim is the only way to take the run
            // over. A LeaseLost means this process no longer holds the lease
            // (another worker took the run over): it stops here, starting
            // nothing more. With run tracing off there is no run row to hand
            // off.
            if ($this->runId !== null) {
                $runId = $this->runId;
                $superseded = false;
                $this->checkpoint(function () use ($runId, &$superseded) {
                    try {
                        app(\ClarionApp\LlmClient\Services\RunLease::class)->handOff($runId);
                    } catch (\ClarionApp\LlmClient\Exceptions\LeaseLost $e) {
                        $superseded = true;
                        Log::warning('AgentLoopStreamHandler: hand-off failed (lease lost); this worker stops', [
                            'run_id' => $runId,
                        ]);
                    }
                });
                if ($superseded) {
                    return;
                }
            }
            $agentLoopService->start($conversation, $iteration + 1, $this->runId);
        } else {
            // No server to continue against: the run stops here rather than
            // staying in progress until the abandonment sweep finds it.
            $this->closeRun(
                \ClarionApp\LlmClient\ValueObjects\RunEndState::StoppedEarly,
                null,
                'No server configured to continue the agent loop',
            );
            $conversation->update(['is_processing' => false]);
        }
    }

    /**
     * Resume the open step's tool batch from a plan. Built from
     * handleToolCalls()'s body:
     * each recorded call is answered by its disposition — a completed call
     * reuses its result (never re-run), a not-started or effect-free call
     * runs again through the funnel (site T9), and a started effectful
     * call with no outcome is given the outcome-unknown result and marked
     * outcome_unknown in the checkpoint. The step's assistant message is
     * written reusing the step's own row,
     * the step is committed (C5) and closed, and the run hands off to the
     * next iteration exactly like finish().
     *
     * The handler must be prepared first (resumeState()); the run id is
     * read from the run's durable state, never minted — a resume
     * continues the same run.
     *
     * @param array<string, \ClarionApp\LlmClient\ValueObjects\CallDisposition> $dispositions
     * @param array{content: ?string, tool_calls: list<array<string, mixed>>} $assistant
     */
    public function resumeToolCalls(Conversation $conversation, int $iteration, array $dispositions, array $assistant): void
    {
        $conversationId = $conversation->id;
        $agentLoopService = app(AgentLoopService::class);

        // Ensure we have a runTraceRecorder (resolve from container if not injected).
        if ($this->runTraceRecorder === null) {
            try {
                $this->runTraceRecorder = app(\ClarionApp\LlmClient\Services\RunTraceRecorder::class);
            } catch (\Throwable $e) {
                $this->runTraceRecorder = null;
            }
        }

        // The ambient Context 'run_id' slot must be correct for this
        // resume's own tool execution (the same reason finishIteration()
        // sets it unconditionally).
        if ($this->runId !== null) {
            \Illuminate\Support\Facades\Context::add('run_id', $this->runId);
        }
        if ($conversation->active_task_budget_id !== null) {
            \Illuminate\Support\Facades\Context::add('task_budget_id', $conversation->active_task_budget_id);
        }

        // The batch the resume answers is the checkpointed model response;
        // the pause/ceiling helpers below read $this->toolCalls, so set it
        // to the same calls.
        $this->toolCalls = array_values($assistant['tool_calls'] ?? []);

        // Reuse the step's own message row: the step's message_id
        // names the partial row the interrupted stream opened. Never a
        // second row. A FinishToolBatch resume always has one (C2 recorded
        // the model response, which means the stream opened a row), but a
        // missing row is created, matching handleToolCalls()'s own
        // create-or-reuse.
        if ($this->message === null) {
            $messageId = null;
            if ($this->runId !== null && $this->stepId !== null) {
                $messageId = DB::table('agent_run_steps')
                    ->where('run_id', $this->runId)
                    ->where('id', $this->stepId)
                    ->value('message_id');
            }
            if ($messageId !== null) {
                $this->message = Message::find($messageId);
            }
        }
        if ($this->message === null) {
            // Placed at the moment the model's response was recorded, so a
            // message the user posted during the interruption stays after
            // the turn it followed and is still picked up as unprocessed.
            $this->message = Message::create(array_filter([
                'conversation_id' => $conversationId,
                'responseTime' => 0,
                'user' => $conversation->character,
                'role' => 'assistant',
                'content' => $assistant['content'] ?? '',
                'created_at' => !empty($assistant['recorded_at']) ? \Illuminate\Support\Carbon::parse($assistant['recorded_at']) : null,
            ], fn ($value) => $value !== null));
            event(new NewConversationMessageEvent($conversationId, $this->message->id));
        }

        // The model content the checkpoint recorded is the step's visible
        // reply (the streamed partial, if any, was already written to this
        // row by the interrupted stream).
        if (($assistant['content'] ?? null) !== null) {
            $this->reply = (string) $assistant['content'];
        }

        $toolResults = [];
        // Named explicitly so a registry tool can never shadow them; ask_user
        // in particular must always reach the loop's own handler.
        $metaToolNames = ['list_applications', 'execute_operation', 'search_operations', 'ask_user'];
        $registry = app(\ClarionApp\LlmClient\Services\McpToolRegistry::class);
        $taskResumeText = app(\ClarionApp\LlmClient\Services\TaskResumeText::class);

        // Resolved once, before the loop below — the whole batch uses one
        // frozen decision, never re-evaluated per tool call.
        $degradationDecision = app(DegradationGate::class)->forRun($this->runId);

        // The step the funnel brackets each (re)run call in; null when the
        // run is not checkpointed (the tool still runs, unbracketed).
        $checkpointStepRef = ($this->runId !== null && $this->stepId !== null)
            ? new \ClarionApp\LlmClient\ValueObjects\StepRef($this->runId, $this->stepId, $iteration)
            : null;

        foreach (array_values($this->toolCalls) as $tcIndex => $toolCall) {
            $toolName = $toolCall['function']['name'] ?? '';
            $arguments = json_decode($toolCall['function']['arguments'] ?? '{}', true) ?: [];
            $toolCallId = $toolCall['id'] ?? '';

            // Checked before every individual tool-call execution, not just
            // between iterations, so a single LLM turn requesting a large
            // batch of tool calls can be stopped mid-batch. Every tool call
            // from this point on — including the current one — is given a
            // synthesized tool_result rather than left unanswered.
            $workDecision = app(\ClarionApp\LlmClient\Services\ConversationWorkGate::class)->evaluate($conversationId);
            if ($workDecision->isStop()) {
                foreach (array_slice($this->toolCalls, $tcIndex) as $unexecutedCall) {
                    $toolResults[] = [
                        'tool_call_id' => $unexecutedCall['id'] ?? '',
                        'content' => \ClarionApp\LlmClient\ValueObjects\ConversationWorkDecision::UNEXECUTED_TOOL_RESULT,
                    ];
                }

                $this->handleWorkCeilingReached($conversation, $workDecision, $toolResults);

                return;
            }

            // See the identical check in AgentLoopService::run()'s own
            // tool-call loop: beside, never inside, the ConversationWorkGate check above.
            if (in_array($toolName, $degradationDecision->withheldTools, true)) {
                foreach (array_slice($this->toolCalls, $tcIndex) as $unexecutedCall) {
                    $toolResults[] = [
                        'tool_call_id' => $unexecutedCall['id'] ?? '',
                        'content' => DegradationDecision::UNEXECUTED_TOOL_RESULT,
                    ];
                }

                $this->handleWithheldToolRefusal($conversation, $degradationDecision, $toolResults);

                return;
            }

            $disposition = $dispositions[$toolCallId]
                ?? new \ClarionApp\LlmClient\ValueObjects\CallDisposition(\ClarionApp\LlmClient\ValueObjects\CallDispositionKind::Execute);

            // Open a ToolInvocation action for the calls this resume runs
            // (Execute/Rerun). A Reuse or OutcomeUnknown call's action was
            // already closed by the interrupted attempt — the resume records
            // only what it does now.
            $toolActionId = null;
            if (in_array($disposition->kind, [
                \ClarionApp\LlmClient\ValueObjects\CallDispositionKind::Execute,
                \ClarionApp\LlmClient\ValueObjects\CallDispositionKind::Rerun,
            ], true) && $this->runTraceRecorder !== null && $this->stepId !== null) {
                $toolActionId = $this->runTraceRecorder->openAction(
                    $this->stepId,
                    \ClarionApp\LlmClient\ValueObjects\ActionType::ToolInvocation,
                    $toolName,
                    $this->attemptGroupId,
                    null,
                    $toolCallId,
                );
            }

            $result = null;

            switch ($disposition->kind) {
                case \ClarionApp\LlmClient\ValueObjects\CallDispositionKind::Reuse:
                    // The call already ran before the interruption; its
                    // result is reused as-is (the exact entry the step's
                    // message or checkpoint holds), never re-run.
                    $entry = $disposition->result;
                    if (!is_array($entry) || !isset($entry['tool_call_id'])) {
                        $entry = ['tool_call_id' => $toolCallId, 'content' => ''];
                    }
                    $toolResults[] = $entry;
                    break;

                case \ClarionApp\LlmClient\ValueObjects\CallDispositionKind::Execute:
                case \ClarionApp\LlmClient\ValueObjects\CallDispositionKind::Rerun:
                    Log::info('AgentLoopStreamHandler: executing tool (resumed)', [
                        'tool' => $toolName,
                        'arguments' => $arguments,
                        'iteration' => $iteration,
                    ]);

                    event(new ToolExecutionEvent($conversationId, $toolName, 'executing'));

                    // Non-meta tools: resolve via McpToolRegistry and check
                    // for confirmation.
                    if (!in_array($toolName, $metaToolNames, true)) {
                        $toolDef = $registry->findTool($toolName);
                        if ($toolDef && !empty($toolDef['_meta'])) {
                            $meta = $toolDef['_meta'];
                            $method = $meta['method'] ?? '';

                            // destructive operations require user confirmation
                            if (strtoupper($method) === 'DELETE' || strtoupper($method) === 'PUT' || strtoupper($method) === 'PATCH') {
                                $pendingConfirmation = [
                                    'tool_name' => $toolName,
                                    'operationId' => $meta['operationId'] ?? null,
                                    'method' => $method,
                                    'path' => $meta['path'] ?? null,
                                    'arguments' => $arguments,
                                    'expires_at' => now()->addSeconds(config('llm-client.agent_loop.confirmation_timeout', 300))->toIso8601String(),
                                ];

                                $this->storePausedTurn($pendingConfirmation, $toolCallId, $toolResults, $iteration);

                                event(new ApiCallConfirmationRequiredEvent(
                                    $conversationId,
                                    $this->message->id,
                                    $method,
                                    $meta['path'] ?? '',
                                    $arguments,
                                    $toolName
                                ));

                                // Close tool action as awaiting_confirmation before suspend.
                                if ($toolActionId !== null && $this->runTraceRecorder !== null) {
                                    try {
                                        $this->runTraceRecorder->closeAction(
                                            $toolActionId,
                                            \ClarionApp\LlmClient\ValueObjects\ActionOutcome::AwaitingConfirmation,
                                        );
                                    } catch (\Throwable $e) {
                                        Log::warning('Failed to mark resumed tool action as awaiting_confirmation', [
                                            'action_id' => $toolActionId,
                                            'error' => $e->getMessage(),
                                        ]);
                                    }
                                }

                                // The confirmation pauses the call (C6), not
                                // completes it with the marker as its result.
                                if ($checkpointStepRef !== null) {
                                    app(\ClarionApp\LlmClient\Services\CheckpointedToolExecutor::class)->recordPaused($checkpointStepRef, $toolCallId);
                                }

                                return; // Suspend for confirmation
                            }

                            // Safe read operations — execute via McpToolExecutor
                            $toolExecutor = app(\ClarionApp\LlmClient\Services\McpToolExecutor::class);
                            $session = \ClarionApp\LlmClient\Models\McpSession::where('user_id', $conversation->user_id)->first();
                            if (!$session) {
                                $session = \ClarionApp\LlmClient\Models\McpSession::create([
                                    'user_id' => $conversation->user_id,
                                    'protocol_version' => '2025-03-26',
                                ]);
                            }
                            if ($checkpointStepRef !== null) {
                                $result = app(\ClarionApp\LlmClient\Services\CheckpointedToolExecutor::class)->execute(
                                    $checkpointStepRef,
                                    $toolCall,
                                    fn () => json_encode($toolExecutor->executeTool($toolName, $arguments, $session)),
                                    $toolActionId,
                                    $conversation,
                                );
                                app(\ClarionApp\LlmClient\Services\CheckpointedToolExecutor::class)->recordCompleted($checkpointStepRef, $toolCallId, json_decode($result, true));
                            } else {
                                $execResult = $toolExecutor->executeTool($toolName, $arguments, $session);
                                $result = json_encode($execResult);
                            }
                        }
                    }

                    // Meta tools or unresolved non-meta tools: fall through
                    // to executeMetaTool.
                    if ($result === null) {
                        if ($checkpointStepRef !== null) {
                            $result = app(\ClarionApp\LlmClient\Services\CheckpointedToolExecutor::class)->execute(
                                $checkpointStepRef,
                                $toolCall,
                                fn () => $agentLoopService->executeMetaTool($toolName, $arguments, $conversation, $this->runId),
                                $toolActionId,
                                $conversation,
                            );
                        } else {
                            $result = $agentLoopService->executeMetaTool($toolName, $arguments, $conversation, $this->runId);
                        }

                        // Check if execute_operation needs confirmation
                        $decoded = json_decode($result, true);

                        // A valid ask_user call: open the question and
                        // suspend. A refused one gives its refusal as this
                        // call's result and the batch continues.
                        if (is_array($decoded) && !empty($decoded[AgentLoopService::REQUIRES_USER_INPUT])) {
                            $refusal = $this->openQuestion($conversation, $decoded, $toolCallId, $toolActionId, $toolResults, $iteration);

                            if ($refusal === null) {
                                // The question was opened: the call is paused
                                // (C6), not completed with the marker as its
                                // result.
                                if ($checkpointStepRef !== null) {
                                    app(\ClarionApp\LlmClient\Services\CheckpointedToolExecutor::class)->recordPaused($checkpointStepRef, $toolCallId);
                                }

                                return; // Suspended until the question is resolved
                            }

                            $result = $refusal;
                            $decoded = json_decode($result, true);
                        }
                        if (is_array($decoded) && !empty($decoded['__requires_confirmation'])) {
                            // Read back the same way the synchronous
                            // run()/resumeSync() pause-construction does —
                            // 'api_call' is the existing default fallback,
                            // 'scope_surface' a new value alongside it.
                            $confirmationType = $decoded['confirmation_type'] ?? 'api_call';

                            $pendingConfirmation = [
                                'tool_name' => $confirmationType === 'declarative_memory' ? 'propose_declarative_memory' : 'execute_operation',
                                'confirmation_type' => $confirmationType,
                                'operationId' => $decoded['operationId'] ?? null,
                                'method' => $decoded['method'] ?? null,
                                'path' => $decoded['path'] ?? null,
                                'arguments' => $decoded['parameters'] ?? [],
                                'expires_at' => now()->addSeconds(config('llm-client.agent_loop.confirmation_timeout', 300))->toIso8601String(),
                                'action_id' => $toolActionId,
                            ];

                            if ($confirmationType === 'scope_surface') {
                                $pendingConfirmation['files_touched_so_far'] = $decoded['files_touched_so_far'] ?? [];
                                $pendingConfirmation['would_add'] = $decoded['would_add'] ?? null;
                                $pendingConfirmation['threshold'] = $decoded['threshold'] ?? null;
                            }

                            if ($confirmationType === 'declarative_memory') {
                                $pendingConfirmation['type'] = $decoded['type'] ?? '';
                                $pendingConfirmation['content'] = $decoded['content'] ?? '';
                                $pendingConfirmation['existingId'] = $decoded['existingId'] ?? null;
                            }

                            $this->storePausedTurn($pendingConfirmation, $toolCallId, $toolResults, $iteration);

                            // The api_call confirmation event is specific to
                            // the operation confirmations (which carry
                            // method/path); a declarative-memory pause has
                            // neither, so fire only when the method is
                            // present.
                            if (($decoded['method'] ?? null) !== null) {
                                event(new ApiCallConfirmationRequiredEvent(
                                    $conversationId,
                                    $this->message->id,
                                    $decoded['method'],
                                    $decoded['path'] ?? null,
                                    $decoded['parameters'] ?? [],
                                    'execute_operation'
                                ));
                            }

                            // Close tool action as awaiting_confirmation before suspend.
                            if ($toolActionId !== null && $this->runTraceRecorder !== null) {
                                try {
                                    $this->runTraceRecorder->closeAction(
                                        $toolActionId,
                                        \ClarionApp\LlmClient\ValueObjects\ActionOutcome::AwaitingConfirmation,
                                    );
                                } catch (\Throwable $e) {
                                    Log::warning('Failed to mark resumed tool action as awaiting_confirmation', [
                                        'action_id' => $toolActionId,
                                        'error' => $e->getMessage(),
                                    ]);
                                }
                            }

                            // The confirmation pauses the call (C6), not
                            // completes it with the marker as its result.
                            if ($checkpointStepRef !== null) {
                                app(\ClarionApp\LlmClient\Services\CheckpointedToolExecutor::class)->recordPaused($checkpointStepRef, $toolCallId);
                            }

                            return; // Suspend for confirmation
                        }

                        // C4: only a call that actually ran is completed (a
                        // pause marker returned above, so this is reached
                        // only for an executed call).
                        if ($checkpointStepRef !== null) {
                            app(\ClarionApp\LlmClient\Services\CheckpointedToolExecutor::class)->recordCompleted($checkpointStepRef, $toolCallId, $decoded);
                        }
                    }

                    // Condense the (re)run result, exactly as
                    // handleToolCalls() does.
                    $toolResultEntry = $this->condenseToolResult($result, $conversationId, $toolName);
                    $toolResults[] = [
                        'tool_call_id' => $toolCallId,
                        'content' => $toolResultEntry['content'],
                    ] + array_filter($toolResultEntry, fn ($k) => in_array($k, ['reference_id', 'original_tokens', 'condensed_tokens', 'method', 'condensed'], ARRAY_FILTER_USE_KEY));

                    event(new ToolExecutionEvent($conversationId, $toolName, 'completed'));
                    break;

                case \ClarionApp\LlmClient\ValueObjects\CallDispositionKind::OutcomeUnknown:
                case \ClarionApp\LlmClient\ValueObjects\CallDispositionKind::ResolveDurable:
                    // A started call with no outcome (effectful, or a
                    // durable call not yet resolved from its own record):
                    // it was not run again. The agent is told the outcome
                    // is unknown and will check before repeating it; the
                    // checkpoint records the call outcome_unknown. A durable
                    // call is never repeated blindly — the same safe
                    // default.
                    $label = $taskResumeText->actionLabel($toolName, $arguments);
                    $toolResults[] = [
                        'tool_call_id' => $toolCallId,
                        'content' => $taskResumeText->outcomeUnknownToolResult($label),
                        'outcome_unknown' => true,
                    ];
                    if ($checkpointStepRef !== null) {
                        $stepId = $checkpointStepRef->stepId;
                        $this->checkpoint(fn () => app(\ClarionApp\LlmClient\Services\RunCheckpoint::class)->markOutcomeUnknown($stepId, $toolCallId));
                    }
                    break;
            }

            // Close the ToolInvocation action for a (re)run call.
            if ($toolActionId !== null && $this->runTraceRecorder !== null) {
                try {
                    $this->runTraceRecorder->closeAction(
                        $toolActionId,
                        \ClarionApp\LlmClient\ValueObjects\ActionOutcome::Success,
                    );
                } catch (\Throwable $e) {
                    Log::warning('Failed to close resumed tool action', [
                        'action_id' => $toolActionId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // Store tool calls and results in message tool_data — the step's
        // assistant message, reusing the step's own row.
        $toolData = [
            'tool_calls' => $this->toolCalls,
            'tool_results' => $toolResults,
            'iteration' => $iteration,
            'pending_confirmation' => null,
        ];

        $this->message->update([
            'content' => $this->reply ?: '',
            'tool_data' => $toolData,
        ]);

        // The round resolved without suspending — close its step. The next
        // iteration's step is opened by dispatchStreamRequest().
        $this->closeCurrentStep(\ClarionApp\LlmClient\ValueObjects\RunEndState::Completed);

        // If all tool calls were successful execute_operation calls that
        // changed something, finish the conversation — no need for a summary
        // response from the LLM. A read goes on to the next iteration.
        if ($agentLoopService->allExecuteOperationsSucceeded($this->toolCalls, $toolResults, $conversation->id)) {
            // The response ends here, so the run ends here too — matching the
            // synchronous path's equivalent exit.
            $this->closeRun(
                \ClarionApp\LlmClient\ValueObjects\RunEndState::Completed,
                $this->message->id,
            );

            event(new FinishOpenAIConversationResponseEvent($conversationId, ''));
            $conversation->update(['is_processing' => false]);
            $this->checkForUnprocessedMessages($conversation);
            return;
        }

        // Dispatch next iteration (requires a server for the LLM API call).
        // Carry the run_id forward so the same run continues across iterations.
        if ($conversation->server_id !== null) {
            // The hand-off: mint the next dispatch id and release the lease
            // so the next worker's claim is the only way to take the run
            // over. A LeaseLost means this process no longer holds the lease
            // (another worker took the run over): it stops here, starting
            // nothing more. With run tracing off there is no run row to hand
            // off.
            if ($this->runId !== null) {
                $runId = $this->runId;
                $superseded = false;
                $this->checkpoint(function () use ($runId, &$superseded) {
                    try {
                        app(\ClarionApp\LlmClient\Services\RunLease::class)->handOff($runId);
                    } catch (\ClarionApp\LlmClient\Exceptions\LeaseLost $e) {
                        $superseded = true;
                        Log::warning('AgentLoopStreamHandler: hand-off failed (lease lost); this worker stops', [
                            'run_id' => $runId,
                        ]);
                    }
                });
                if ($superseded) {
                    return;
                }
            }
            $agentLoopService->start($conversation, $iteration + 1, $this->runId, resumed: true);
        } else {
            // No server to continue against: the run stops here rather than
            // staying in progress until the abandonment sweep finds it.
            $this->closeRun(
                \ClarionApp\LlmClient\ValueObjects\RunEndState::StoppedEarly,
                null,
                'No server configured to continue the agent loop',
            );
            $conversation->update(['is_processing' => false]);
        }
    }

    /**
     * A conversation work ceiling was reached mid-batch. Closes out the
     * response — the visible assistant message, the step/run closed
     * stopped_early, the finish event, is_processing cleared — with the
     * message's tool_data carrying the mixed real/synthesized tool_results
     * the caller already built (§3.3), and the reason naming the work
     * ceiling.
     */
    private function handleWorkCeilingReached(
        Conversation $conversation,
        \ClarionApp\LlmClient\ValueObjects\ConversationWorkDecision $workDecision,
        array $toolResults,
    ): void {
        $content = $workDecision->reason ?? '';

        if ($this->message === null) {
            $this->message = Message::create([
                'conversation_id' => $conversation->id,
                'responseTime' => 0,
                'user' => $conversation->character,
                'role' => 'assistant',
                'content' => $content,
            ]);
            event(new NewConversationMessageEvent($conversation->id, $this->message->id));
        }

        $this->message->update([
            'content' => $content,
            'tool_data' => [
                'tool_calls' => $this->toolCalls,
                'tool_results' => $toolResults,
                'pending_confirmation' => null,
            ],
        ]);

        // Close the step and run as stopped_early.
        $this->closeCurrentStep(
            \ClarionApp\LlmClient\ValueObjects\RunEndState::StoppedEarly,
            $workDecision->reason,
        );
        $this->closeRun(
            \ClarionApp\LlmClient\ValueObjects\RunEndState::StoppedEarly,
            null,
            $workDecision->reason,
        );

        event(new FinishOpenAIConversationResponseEvent($conversation->id, $content));
        $conversation->update(['is_processing' => false]);
    }

    /**
     * A withheld-tool call was attempted mid-batch. Mirrors
     * handleWorkCeilingReached()'s exact close-out sequence — the visible
     * assistant message, the step/run closed stopped_early, the finish
     * event, is_processing cleared — with a distinct refusal message and a
     * distinct `code` in the eventual JSON response
     * (085-graceful-degradation, research.md D6, contracts §4).
     */
    private function handleWithheldToolRefusal(
        Conversation $conversation,
        DegradationDecision $decision,
        array $toolResults,
    ): void {
        $content = $decision->composeWithheldToolRefusal();

        if ($this->message === null) {
            $this->message = Message::create([
                'conversation_id' => $conversation->id,
                'responseTime' => 0,
                'user' => $conversation->character,
                'role' => 'assistant',
                'content' => $content,
            ]);
            event(new NewConversationMessageEvent($conversation->id, $this->message->id));
        }

        $this->message->update([
            'content' => $content,
            'tool_data' => [
                'tool_calls' => $this->toolCalls,
                'tool_results' => $toolResults,
                'pending_confirmation' => null,
            ],
        ]);

        // Close the step and run as stopped_early.
        $this->closeCurrentStep(
            \ClarionApp\LlmClient\ValueObjects\RunEndState::StoppedEarly,
            $content,
        );
        $this->closeRun(
            \ClarionApp\LlmClient\ValueObjects\RunEndState::StoppedEarly,
            null,
            $content,
        );

        event(new FinishOpenAIConversationResponseEvent($conversation->id, $content));
        $conversation->update(['is_processing' => false]);
    }

    private function checkForUnprocessedMessages(Conversation $conversation): void
    {
        $latestUserMessage = Message::where('conversation_id', $conversation->id)
            ->where('role', 'user')
            ->latest('created_at')
            ->first();

        // A question notice (an expiry notice, or the one telling a user their
        // reply came after a question expired on its assumption) is written
        // by the system, not by the agent answering anyone: it never counts
        // as a reply. Otherwise a reply typed while a run continued on an
        // assumed answer would be hidden by the notice posted right after it
        // and never handled.
        $latestAssistantMessage = Message::where('conversation_id', $conversation->id)
            ->where('role', 'assistant')
            ->latest('created_at')
            ->cursor()
            ->first(fn (Message $message) => !(is_array($message->tool_data)
                && in_array($message->tool_data['kind'] ?? null, \ClarionApp\LlmClient\Services\AgentQuestionService::SYSTEM_NOTICE_KINDS, true)));

        if ($latestUserMessage && $latestAssistantMessage &&
            $latestUserMessage->created_at > $latestAssistantMessage->created_at) {
            $agentLoopService = app(AgentLoopService::class);

            try {
                $agentLoopService->start($conversation);
            } catch (BudgetExceededException $e) {
                // start()'s second call site, and the only one with no request
                // boundary above it: this runs inside the stream handler's own
                // queue job, mints a new run, and is therefore correctly gated
                // — but nobody is awaiting a 402 here, so an escaping exception
                // would surface only as a failed job. The gate has already
                // recorded the refusal; this catch is what turns "failed job"
                // into "recorded stop", leaving is_processing false and the
                // user's message genuinely unprocessed until the period resets
                // or the ceiling is raised.
                //
                // Deliberately NOT applied to the continuation call in
                // handleToolCalls(): that path carries the open run id and is
                // never gated in the first place.
                Log::info('AgentLoopStreamHandler: unprocessed message not started, spending ceiling reached', [
                    'conversation_id' => $conversation->id,
                    'reason' => $e->getMessage(),
                ]);
            } catch (RateLimitExceededException $e) {
                // Same reasoning, second refusal type: nobody is awaiting a
                // 429 here either, so this turns a failed job into a
                // recorded, logged stop rather than an uncaught exception.
                Log::info('AgentLoopStreamHandler: unprocessed message not started, rate limit reached', [
                    'conversation_id' => $conversation->id,
                    'reason' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Condense a tool result if it exceeds the configured token threshold.
     */
    private function condenseToolResult(string $result, string $conversationId, string $toolName = 'unknown'): array
    {
        if (!$this->toolResultCondenser || !config('llm-client.tool_result_condensation.enabled', false)) {
            return ['content' => $result];
        }

        $condensed = $this->toolResultCondenser->condense($conversationId, $toolName, $result);

        return [
            'content' => $condensed['content'],
            'reference_id' => $condensed['reference_id'] ?? null,
            'original_tokens' => $condensed['original_tokens'] ?? null,
            'condensed_tokens' => $condensed['condensed_tokens'] ?? null,
            'method' => $condensed['method'] ?? null,
            'condensed' => $condensed['condensed'] ?? false,
        ];
    }

    /**
     * Close the current step if one is open. Never throws (delegates to recorder).
     */
    private function closeCurrentStep(
        \ClarionApp\LlmClient\ValueObjects\RunEndState $endState,
        ?string $reason = null,
    ): void {
        // C5: a completed step is committed — its message id, its results
        // stripped (they live on the message), and the consecutive
        // interruption count reset. A stopped/failed step is not
        // committed: it is not progress a resume skips over.
        if ($endState === \ClarionApp\LlmClient\ValueObjects\RunEndState::Completed
            && $this->stepId !== null
            && $this->message !== null) {
            $runId = $this->runId;
            $stepId = $this->stepId;
            $messageId = $this->message->id;
            $this->checkpoint(fn () => app(\ClarionApp\LlmClient\Services\RunCheckpoint::class)->commitStep($runId, $stepId, $messageId));
        }

        if ($this->runTraceRecorder !== null && $this->stepId !== null) {
            $this->runTraceRecorder->closeStep($this->stepId, $endState, $reason);
        }
    }

    /**
     * Close the current run if one is open. Links the reply message if provided.
     * Never throws (delegates to recorder).
     */
    private function closeRun(
        \ClarionApp\LlmClient\ValueObjects\RunEndState $endState,
        ?string $replyMessageId = null,
        ?string $reason = null,
    ): void {
        if ($this->runTraceRecorder !== null && $this->runId !== null) {
            $this->runTraceRecorder->closeRun($this->runId, $endState, $reason, $replyMessageId);
        }
    }
}
