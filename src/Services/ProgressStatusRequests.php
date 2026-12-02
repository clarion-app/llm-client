<?php

namespace ClarionApp\LlmClient\Services;

use ClarionApp\LlmClient\Contracts\ProgressStatusRequests as ProgressStatusRequestsContract;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\AgentRunStatusMessage;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Answers a user who asks, at any time, what state their task is in, and
 * redraws a task's status message on request.
 *
 * Both read recorded state only: nothing here starts, touches or answers
 * anything, and the reply to a conversation that is absent, someone else's or
 * simply idle is one and the same, so it cannot be used to find out about
 * another user's work.
 */
class ProgressStatusRequests implements ProgressStatusRequestsContract
{
    public function __construct(
        private readonly RunTraceQuery $runs,
        private readonly RunProgressQuery $progress,
        private readonly TaskProgressText $text,
    ) {
    }

    /**
     * The reply to a status request. With a conversation id, that
     * conversation when the caller owns it; without one, the channel is the
     * scope and the caller's conversation holding the newest task in
     * progress is answered, with a note of how many others are running.
     *
     * @return array{content: string, conversation_id: ?string, in_progress: bool}
     */
    public function reply(string $userId, string $channel, ?string $conversationId): array
    {
        $scope = $this->rootRuns($userId);

        if ($conversationId !== null && $conversationId !== '') {
            $owned = Conversation::where('id', $conversationId)->where('user_id', $userId)->exists();
            if (!$owned) {
                return $this->nothing(null);
            }
            $scope->where('agent_runs.conversation_id', $conversationId);
        } else {
            $scope->join('conversations', 'conversations.id', '=', 'agent_runs.conversation_id')
                ->where('conversations.user_id', $userId)
                ->where('conversations.channel', $channel)
                ->whereNull('conversations.deleted_at');
        }

        $running = (clone $scope)
            ->where('agent_runs.end_state', RunEndState::InProgress->value)
            ->orderByDesc('agent_runs.started_at')
            ->get(['agent_runs.id', 'agent_runs.conversation_id']);

        if ($running->isNotEmpty()) {
            $chosen = AgentRun::find($running->first()->id);
            if ($chosen !== null) {
                $others = $running->count() - 1;

                return [
                    'content' => $this->text->statusReply($this->progress->forRun($chosen), $others),
                    'conversation_id' => (string) $chosen->conversation_id,
                    'in_progress' => true,
                ];
            }
        }

        $endedId = (clone $scope)
            ->where('agent_runs.end_state', '!=', RunEndState::InProgress->value)
            ->whereNotNull('agent_runs.ended_at')
            ->orderByDesc('agent_runs.ended_at')
            ->value('agent_runs.id');
        $ended = $endedId === null ? null : AgentRun::find($endedId);
        $window = (int) config('llm-client.progress.recent_end_hours', 24);
        if ($ended === null || $ended->ended_at === null || $ended->ended_at->lessThan(Carbon::now()->subHours($window))) {
            return $this->nothing(null);
        }

        return $this->nothing($this->progress->forRun($ended), (string) $ended->conversation_id);
    }

    public function refresh(string $userId, string $runId): string
    {
        try {
            $run = $this->runs->findRun($userId, $runId);
            if ($run === null) {
                return $this->text->refreshNeutral();
            }

            $row = AgentRunStatusMessage::where('run_id', $run->id)->first();
            if ($row === null || $row->finalized_at === null) {
                app(RunProgressEmitter::class)->emit((string) $run->id, true);
            }

            // Ended for progress (a stopped task whose run is still closing
            // included): the acknowledgement names the ending.
            $progress = $this->progress->forRun(AgentRun::find($run->id) ?? $run);
            if (ProgressEmissionPolicy::isTerminal($progress)) {
                return $this->text->refreshEnded((string) ($progress['state'] ?? 'finished'));
            }

            return $this->text->refreshAcknowledged();
        } catch (\Throwable $e) {
            Log::warning('ProgressStatusRequests: a refresh failed', ['run_id' => $runId, 'error' => get_class($e)]);

            return $this->text->refreshFailed();
        }
    }

    /** Root runs of the user: resumed by their own driver, or (no driver recorded) not named as any delegation's helper run. */
    private function rootRuns(string $userId): Builder
    {
        return AgentRun::query()
            ->where('agent_runs.user_id', $userId)
            ->where(function ($query) {
                $query->where('agent_runs.resume_driver', 'root')
                    ->orWhere(function ($legacy) {
                        $legacy->where(fn ($none) => $none->whereNull('agent_runs.resume_driver')->orWhere('agent_runs.resume_driver', ''))
                            ->whereNotExists(function ($helper) {
                                $helper->select(DB::raw('1'))
                                    ->from('agent_delegations')
                                    ->whereColumn('agent_delegations.helper_run_id', 'agent_runs.id');
                            });
                    });
            });
    }

    /** @return array{content: string, conversation_id: ?string, in_progress: bool} */
    private function nothing(?array $lastEnded, ?string $conversationId = null): array
    {
        return [
            'content' => $this->text->nothingRunning($lastEnded),
            'conversation_id' => $conversationId,
            'in_progress' => false,
        ];
    }
}
