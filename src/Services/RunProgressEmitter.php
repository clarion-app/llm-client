<?php

namespace ClarionApp\LlmClient\Services;

use ClarionApp\LlmClient\Contracts\PresentsProgress;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\AgentRunStatusMessage;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Support\RecordableReason;
use ClarionApp\LlmClient\ValueObjects\ChannelProgressCapabilities;
use ClarionApp\LlmClient\ValueObjects\ProgressDecision;
use ClarionApp\LlmClient\ValueObjects\ProgressDelivery;
use ClarionApp\LlmClient\ValueObjects\ProgressPresentation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Shows a task's progress on its messaging channel, at most as often as the
 * limits allow, however many workers and resumes the task has seen.
 *
 * The limits live on the task's status row, and an emission holds a claim on
 * that row while it reads the progress, decides and talks to the channel, so
 * two workers never both emit and every decision is made against the row as
 * the last emission left it. The emitter writes only to
 * `agent_run_status_messages`: never to a run, step, action, message,
 * question, budget or conversation.
 *
 * Resolved afresh for every use: the call count of one emission is its own,
 * so an emission started from inside another's channel call cannot disturb it.
 */
class RunProgressEmitter
{
    /**
     * Most channel calls one emission makes, repeat included. The queue
     * worker's alarm kills the process without running any handler, so an
     * emission must finish inside the job's timeout whatever the channel does.
     */
    public const MAX_ADAPTER_CALLS = 3;

    private int $calls = 0;

    public function __construct(
        private readonly ProgressEligibility $eligibility,
        private readonly ProgressEmissionPolicy $policy,
        private readonly RunProgressQuery $query,
        private readonly TaskProgressText $text,
        private readonly ConversationChannelRegistry $channels,
    ) {
    }

    public function emit(string $runId, bool $forced = false): ?ProgressDelivery
    {
        $this->calls = 0;

        $first = $this->pass($runId, $forced);
        if ($first === null) {
            return null;
        }

        $result = $first['delivery'];

        // A change that landed while this emission held the claim belongs to
        // this emission: the job that met the claim has gone, so repeat once.
        if (!$forced && !$first['finalized'] && $this->currentState($runId) !== $first['state']) {
            $second = $this->pass($runId, false);
            if ($second !== null && $second['delivery'] !== null) {
                $result = $second['delivery'];
            }
        }

        return $result;
    }

    /**
     * One claim, read, decide, deliver, record. Null when the task gets no
     * status message, the row is closed, or another emission holds it.
     *
     * @return array{delivery: ?ProgressDelivery, state: string, finalized: bool}|null
     */
    private function pass(string $runId, bool $forced): ?array
    {
        $run = AgentRun::find($runId);
        if ($run === null) {
            return null;
        }

        $conversation = $this->eligibility->conversationFor($run);
        if ($conversation === null) {
            return null;
        }

        $adapter = $this->channels->for((string) $conversation->channel);
        if ($adapter === null) {
            return null;
        }
        $capabilities = $adapter instanceof PresentsProgress ? $adapter->progressCapabilities() : ChannelProgressCapabilities::none();

        $row = AgentRunStatusMessage::where('run_id', $runId)->first();
        if ($row === null) {
            if (!$this->firstMessageDue($run)) {
                return null;
            }
            $this->createRow($run, $conversation, $capabilities);
        } elseif ($row->finalized_at !== null) {
            return null;
        }

        $token = $this->claim($runId);
        if ($token === null) {
            return null;
        }

        try {
            return $this->emitUnderClaim($runId, $token, $conversation, $adapter, $capabilities, $forced);
        } catch (\Throwable $e) {
            $this->release($runId, $token);

            throw $e;
        }
    }

    /**
     * @return array{delivery: ?ProgressDelivery, state: string, finalized: bool}
     */
    private function emitUnderClaim(
        string $runId,
        string $token,
        Conversation $conversation,
        object $adapter,
        ChannelProgressCapabilities $capabilities,
        bool $forced,
    ): array {
        $run = AgentRun::findOrFail($runId);
        $row = AgentRunStatusMessage::where('run_id', $runId)->firstOrFail();
        $progress = $this->query->forRun($run);
        $state = (string) ($progress['state'] ?? 'working');
        $signature = $this->policy->signature($progress);

        $decision = $this->policy->decide($row, $progress, now(), $forced, $capabilities);

        if ($decision->kind === ProgressDecision::NONE) {
            $this->release($runId, $token);

            return ['delivery' => null, 'state' => $state, 'finalized' => false];
        }

        $out = [
            'messages' => 0,
            'edits' => 0,
            'failures' => 0,
            'reason' => null,
            'ref' => false,   // false: leave the reference as it is
            'consecutive' => (int) $row->consecutive_edit_failures,
            'mode' => $row->mode,
            'moved' => false,
            'finalized' => false,
        ];
        $delivery = null;
        $threshold = max(1, (int) config('llm-client.progress.edit_failures_before_append', 3));

        switch ($decision->kind) {
            case ProgressDecision::FINALIZE_SILENT:
                $out['finalized'] = true;
                break;

            case ProgressDecision::FINALIZE_EDIT:
                $delivery = $this->edit($conversation, $adapter, (string) $row->message_ref, $decision->text, $runId, $state, true);
                if ($delivery !== null) {
                    $this->applyFinalEdit($out, $delivery);
                }
                break;

            case ProgressDecision::SEND:
                $delivery = $this->send($conversation, $adapter, $capabilities, $decision->text, $runId, $state);
                if ($delivery !== null) {
                    $this->applySend($out, $delivery);
                }
                break;

            case ProgressDecision::EDIT:
                if (!$adapter instanceof PresentsProgress || $row->message_ref === null) {
                    $delivery = $this->send($conversation, $adapter, $capabilities, $decision->text, $runId, $state);
                    if ($delivery !== null) {
                        $this->applySend($out, $delivery);
                    }
                    break;
                }

                $delivery = $this->edit($conversation, $adapter, (string) $row->message_ref, $decision->text, $runId, $state, false);
                if ($delivery === null) {
                    break;
                }
                if ($delivery->kind === ProgressDelivery::NOT_EDITABLE) {
                    // Not a failure of the channel: the message is gone. The
                    // old reference is dropped and one replacement is sent;
                    // the edit is never retried.
                    $out['ref'] = null;
                    $delivery = $this->send($conversation, $adapter, $capabilities, $decision->text, $runId, $state);
                    if ($delivery !== null) {
                        $this->applySend($out, $delivery);
                    }
                } else {
                    $this->applyEdit($out, $delivery, $threshold);
                }
                break;
        }

        // A status message sent as the task ended must not read "working"
        // after the reply: close it at once.
        if ($decision->kind !== ProgressDecision::FINALIZE_EDIT
            && $delivery !== null
            && $delivery->kind === ProgressDelivery::SENT
            && $out['messages'] > 0) {
            $this->closeIfEnded($out, $run, $conversation, $adapter, $capabilities, $runId);
        }

        if ($forced) {
            $out['moved'] = false;
        }

        $this->record($row, $token, $out, $state, $signature, $forced, $decision->kind !== ProgressDecision::FINALIZE_SILENT && $out['moved']);

        return ['delivery' => $delivery, 'state' => $state, 'finalized' => $out['finalized']];
    }

    /**
     * The status message that was just sent is edited into the final summary
     * when the task has ended meanwhile.
     *
     * @param  array<string, mixed>  $out
     */
    private function closeIfEnded(array &$out, AgentRun $run, Conversation $conversation, object $adapter, ChannelProgressCapabilities $capabilities, string $runId): void
    {
        $fresh = $this->query->forRun(AgentRun::findOrFail($runId));
        if (!ProgressEmissionPolicy::isTerminal($fresh)) {
            return;
        }

        if (!$capabilities->canEdit || !$adapter instanceof PresentsProgress || !is_string($out['ref']) || $out['ref'] === '') {
            $out['finalized'] = true;

            return;
        }

        $closing = $this->edit(
            $conversation,
            $adapter,
            $out['ref'],
            $this->fit($this->text->finalSummary($fresh), $capabilities),
            $runId,
            (string) ($fresh['state'] ?? 'finished'),
            true,
        );

        if ($closing !== null) {
            $this->applyFinalEdit($out, $closing);
        }
    }

    // ---------------------------------------------------------------
    // Channel calls (at most MAX_ADAPTER_CALLS per emission)
    // ---------------------------------------------------------------

    /** Null when the emission has used up its channel calls. */
    private function send(Conversation $conversation, object $adapter, ChannelProgressCapabilities $capabilities, string $text, string $runId, string $state): ?ProgressDelivery
    {
        if ($this->calls >= self::MAX_ADAPTER_CALLS) {
            return null;
        }
        $this->calls++;

        try {
            if ($adapter instanceof PresentsProgress) {
                return $adapter->sendProgress($conversation, new ProgressPresentation($text, $runId, true, false, $state));
            }

            $result = $adapter->deliver($conversation, $text);

            return $result->delivered
                ? ProgressDelivery::sent()
                : ProgressDelivery::failed($result->failureReason ?? 'the channel did not deliver the message');
        } catch (\Throwable $e) {
            return ProgressDelivery::failed(get_class($e).': '.$e->getMessage());
        }
    }

    private function edit(Conversation $conversation, object $adapter, string $ref, ?string $text, string $runId, string $state, bool $final): ?ProgressDelivery
    {
        if ($this->calls >= self::MAX_ADAPTER_CALLS) {
            return null;
        }
        if (!$adapter instanceof PresentsProgress) {
            return ProgressDelivery::notEditable('the channel cannot edit a message');
        }
        $this->calls++;

        try {
            return $adapter->editProgress($conversation, $ref, new ProgressPresentation((string) $text, $runId, !$final, $final, $state));
        } catch (\Throwable $e) {
            return ProgressDelivery::failed(get_class($e).': '.$e->getMessage());
        }
    }

    // ---------------------------------------------------------------
    // Outcomes
    // ---------------------------------------------------------------

    /** @param array<string, mixed> $out */
    private function applySend(array &$out, ProgressDelivery $delivery): void
    {
        if ($delivery->kind === ProgressDelivery::SENT) {
            $out['messages']++;
            $out['ref'] = $delivery->messageRef === null ? null : AgentRunStatusMessage::cut($delivery->messageRef, AgentRunStatusMessage::MESSAGE_REF_MAX);
            $out['consecutive'] = 0;
            $out['moved'] = true;

            return;
        }

        $this->fail($out, $delivery);
    }

    /** @param array<string, mixed> $out */
    private function applyEdit(array &$out, ProgressDelivery $delivery, int $threshold): void
    {
        if ($delivery->kind === ProgressDelivery::EDITED || $delivery->kind === ProgressDelivery::UNCHANGED) {
            if ($delivery->kind === ProgressDelivery::EDITED) {
                $out['edits']++;
            }
            $out['consecutive'] = 0;
            $out['moved'] = true;

            return;
        }

        $this->fail($out, $delivery);
        $out['consecutive']++;
        if ($out['consecutive'] >= $threshold) {
            // For good: the mode never goes back to editing.
            $out['mode'] = AgentRunStatusMessage::MODE_APPEND;
        }
    }

    /**
     * The closing edit ends the row whatever came of it: no new message is
     * ever sent once the task is over.
     *
     * @param array<string, mixed> $out
     */
    private function applyFinalEdit(array &$out, ProgressDelivery $delivery): void
    {
        if ($delivery->kind === ProgressDelivery::EDITED) {
            $out['edits']++;
        } elseif ($delivery->kind !== ProgressDelivery::UNCHANGED) {
            $this->fail($out, $delivery);
        }
        $out['finalized'] = true;
    }

    /** @param array<string, mixed> $out */
    private function fail(array &$out, ProgressDelivery $delivery): void
    {
        $out['failures']++;
        $out['reason'] = AgentRunStatusMessage::cut(
            RecordableReason::of($delivery->failureReason ?? 'the channel reported a failure'),
            AgentRunStatusMessage::FAILURE_REASON_MAX,
        );
    }

    /**
     * The one write that ends an emission: it clears the claim and applies
     * the outcome, and only for the holder of the claim.
     *
     * @param array<string, mixed> $out
     */
    private function record(AgentRunStatusMessage $row, string $token, array $out, string $state, string $signature, bool $forced, bool $moved): void
    {
        $now = now()->format('Y-m-d H:i:s.u');

        $changes = [
            'claim_token' => null,
            'claimed_until' => null,
            'updated_at' => $now,
            'mode' => $out['mode'],
            'consecutive_edit_failures' => min(255, (int) $out['consecutive']),
        ];
        if ($out['messages'] > 0) {
            $changes['messages_sent'] = DB::raw('messages_sent + '.(int) $out['messages']);
        }
        if ($out['edits'] > 0) {
            $changes['edits'] = DB::raw('edits + '.(int) $out['edits']);
        }
        if ($out['ref'] !== false) {
            $changes['message_ref'] = $out['ref'];
        }
        if ($out['failures'] > 0) {
            $changes['failures'] = DB::raw('failures + '.(int) $out['failures']);
            $changes['last_failure_reason'] = $out['reason'];
            $changes['last_failure_at'] = $now;
        }
        if ($forced && ($out['messages'] > 0 || $out['edits'] > 0)) {
            $changes['last_refreshed_at'] = $now;
        }
        if ($moved) {
            $changes['last_state'] = AgentRunStatusMessage::cut($state, AgentRunStatusMessage::STATE_MAX);
            $changes['last_signature'] = $signature;
            $changes['last_emitted_at'] = $now;
        }
        if ($out['finalized']) {
            $changes['finalized_at'] = $now;
        }

        DB::table('agent_run_status_messages')
            ->where('run_id', $row->run_id)
            ->where('claim_token', $token)
            ->update($changes);
    }

    // ---------------------------------------------------------------
    // The row and its claim
    // ---------------------------------------------------------------

    /**
     * The first message is due once the task has run for the quiet period and
     * is neither waiting on the user (the question is the message) nor over.
     */
    private function firstMessageDue(AgentRun $run): bool
    {
        if ($run->started_at === null) {
            return false;
        }

        $elapsed = (float) now()->format('U.u') - (float) $run->started_at->format('U.u');
        if ($elapsed < (int) config('llm-client.progress.quiet_period_seconds', 60)) {
            return false;
        }

        $progress = $this->query->forRun($run);

        return ($progress['state'] ?? null) !== 'waiting_on_user' && !ProgressEmissionPolicy::isTerminal($progress);
    }

    private function createRow(AgentRun $run, Conversation $conversation, ChannelProgressCapabilities $capabilities): void
    {
        $now = now()->format('Y-m-d H:i:s.u');

        DB::table('agent_run_status_messages')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'run_id' => (string) $run->id,
            'conversation_id' => (string) $conversation->id,
            'channel' => AgentRunStatusMessage::cut((string) $conversation->channel, AgentRunStatusMessage::CHANNEL_MAX),
            'mode' => $capabilities->canEdit ? AgentRunStatusMessage::MODE_EDIT : AgentRunStatusMessage::MODE_APPEND,
            'messages_sent' => 0,
            'edits' => 0,
            'consecutive_edit_failures' => 0,
            'failures' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** One conditional UPDATE: the token on success, null when another emission holds the row or it is closed. */
    private function claim(string $runId): ?string
    {
        $token = (string) Str::uuid();
        $now = now();
        $nowStamp = $now->format('Y-m-d H:i:s.u');
        $until = $now->copy()->addSeconds((int) config('llm-client.progress.claim_seconds', 60))->format('Y-m-d H:i:s.u');

        $won = DB::table('agent_run_status_messages')
            ->where('run_id', $runId)
            ->whereNull('finalized_at')
            ->where(function ($query) use ($nowStamp) {
                $query->whereNull('claimed_until')->orWhere('claimed_until', '<', $nowStamp);
            })
            ->update(['claim_token' => $token, 'claimed_until' => $until]);

        return $won > 0 ? $token : null;
    }

    private function release(string $runId, string $token): void
    {
        DB::table('agent_run_status_messages')
            ->where('run_id', $runId)
            ->where('claim_token', $token)
            ->update(['claim_token' => null, 'claimed_until' => null]);
    }

    private function currentState(string $runId): ?string
    {
        $run = AgentRun::find($runId);

        return $run === null ? null : (string) ($this->query->forRun($run)['state'] ?? '');
    }

    private function fit(string $text, ChannelProgressCapabilities $capabilities): string
    {
        $max = $capabilities->maxChars;

        return $max !== null && $max > 0 && mb_strlen($text) > $max ? mb_substr($text, 0, $max) : $text;
    }
}
