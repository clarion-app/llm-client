<?php

namespace ClarionApp\LlmClient\Services;

use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use Illuminate\Support\Facades\DB;

/**
 * Which tasks report their progress into a messaging conversation: a task a
 * person is waiting on, in the conversation the person is in. Not a task on
 * the web (it has its own live view), not a helper's run (the task it serves
 * speaks for it), not an unattended run (nobody to tell), not a
 * conversation that cannot be reached.
 */
class ProgressEligibility
{
    /**
     * The conversation the task's progress goes to, or null when it gets no
     * status message. An ended task is eligible only while its status
     * message has still to be closed.
     */
    public function conversationFor(AgentRun $run): ?Conversation
    {
        if (!config('llm-client.progress.enabled', true)) {
            return null;
        }

        $hasStatusMessage = null;
        if ($run->end_state === RunEndState::InProgress) {
            // eligible by state
        } elseif (!($hasStatusMessage = $this->hasStatusMessage($run))) {
            return null;
        }

        if (!$this->isRoot($run)) {
            return null;
        }

        $conversation = Conversation::find($run->conversation_id);
        if ($conversation === null && ($hasStatusMessage ?? $this->hasStatusMessage($run))) {
            // A conversation deleted after its status message was shown (the
            // deletion stops the task): that message must still be closed, so
            // the deleted conversation is still where it lives. No first
            // message is ever sent for one.
            $conversation = Conversation::withTrashed()->find($run->conversation_id);
        }
        if ($conversation === null || (string) ($conversation->channel ?? 'web') === 'web') {
            return null;
        }

        $options = is_array($run->resume_options) ? $run->resume_options : [];
        if (app(UserReachability::class)->refusal($conversation, !empty($options['unattended'])) !== null) {
            return null;
        }

        return $conversation;
    }

    private function hasStatusMessage(AgentRun $run): bool
    {
        return DB::table('agent_run_status_messages')->where('run_id', $run->id)->exists();
    }

    /**
     * A root run: resumed by its own driver, or (a run opened with resume
     * disabled has no driver) not named as any delegation's helper run.
     */
    private function isRoot(AgentRun $run): bool
    {
        $driver = $run->resume_driver;
        if ($driver === 'root') {
            return true;
        }
        if ($driver !== null && $driver !== '') {
            return false;
        }

        return !DB::table('agent_delegations')->where('helper_run_id', $run->id)->exists();
    }
}
