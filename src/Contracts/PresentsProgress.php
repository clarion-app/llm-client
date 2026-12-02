<?php

namespace ClarionApp\LlmClient\Contracts;

use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\ValueObjects\ChannelProgressCapabilities;
use ClarionApp\LlmClient\ValueObjects\ProgressDelivery;
use ClarionApp\LlmClient\ValueObjects\ProgressPresentation;

/**
 * Implemented, alongside ConversationChannelDelivery, by a channel adapter
 * that can show a task's progress as one status message it keeps current.
 * An adapter that does not implement it is a channel that cannot edit: it
 * is given each progress text as a plain delivery.
 *
 * Same rules as ConversationChannelDelivery::deliver(): MUST NOT persist
 * conversation messages, MUST NOT throw (failures are returned), SHOULD
 * send without a notification sound, MUST keep the text within its own
 * length limit, and MUST return within its own timeout (the emitter makes at
 * most three calls in one run of its job, so one call may take at most a
 * third of the time the job has).
 */
interface PresentsProgress
{
    /** What this channel can present. Read at each emission (so configuration changes apply). */
    public function progressCapabilities(): ChannelProgressCapabilities;

    /**
     * Send a new status message. A control (the refresh button) is attached
     * only when `$presentation->withControl` and the channel supports
     * controls.
     */
    public function sendProgress(Conversation $conversation, ProgressPresentation $presentation): ProgressDelivery;

    /**
     * Replace the text of the status message `$messageRef` names, which an
     * earlier `sendProgress()` returned. A `final` presentation also removes
     * the control.
     */
    public function editProgress(Conversation $conversation, string $messageRef, ProgressPresentation $presentation): ProgressDelivery;
}
