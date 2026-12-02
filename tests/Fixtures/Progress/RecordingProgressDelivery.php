<?php

namespace Tests\Fixtures\Progress;

use ClarionApp\LlmClient\Contracts\ConversationChannelDelivery;
use ClarionApp\LlmClient\Contracts\PresentsProgress;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\ValueObjects\ChannelProgressCapabilities;
use ClarionApp\LlmClient\ValueObjects\DeliveryResult;
use ClarionApp\LlmClient\ValueObjects\ProgressDelivery;
use ClarionApp\LlmClient\ValueObjects\ProgressPresentation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A channel adapter that can present task progress, for Feature and Unit
 * tests. It sends nothing anywhere: it records every call it is given (a
 * progress send, a progress edit, a plain delivery) with the clock at that
 * moment and the transaction depth, and answers each from a script.
 *
 * It implements the two contracts exactly as declared and nothing else. The
 * outcome of the next call comes from the front of the script (a delivery
 * result, a closure that produces one, or a throwable to throw); an empty
 * script means success: a send returns a fresh reference "ref-N", an edit
 * returns "edited".
 *
 * Register it with ConversationChannelRegistry under whichever channel name
 * the test drives.
 */
class RecordingProgressDelivery implements ConversationChannelDelivery, PresentsProgress
{
    /**
     * @var list<array{kind: string, conversation_id: string, ref: ?string, text: string, presentation: ?ProgressPresentation, at: Carbon, transaction_level: int}>
     */
    public array $calls = [];

    /**
     * Called with (kind, ref) at the start of every progress call (kind is
     * "send" or "edit"), before the scripted answer is taken: for a test that
     * needs to do something while the emitter is inside the adapter.
     */
    public ?\Closure $onCall = null;

    /** @var list<ProgressDelivery|\Closure|\Throwable> */
    private array $script = [];

    private int $refs = 0;

    public function __construct(
        private string $channelName = 'telegram',
        private ?ChannelProgressCapabilities $capabilities = null,
    ) {
        $this->capabilities ??= new ChannelProgressCapabilities(true, true, 4000);
    }

    public function channel(): string
    {
        return $this->channelName;
    }

    public function progressCapabilities(): ChannelProgressCapabilities
    {
        return $this->capabilities;
    }

    public function sendProgress(Conversation $conversation, ProgressPresentation $presentation): ProgressDelivery
    {
        $this->record('send', $conversation, null, $presentation->text, $presentation);

        return $this->answer('send', null) ?? ProgressDelivery::sent('ref-'.(++$this->refs));
    }

    public function editProgress(Conversation $conversation, string $messageRef, ProgressPresentation $presentation): ProgressDelivery
    {
        $this->record('edit', $conversation, $messageRef, $presentation->text, $presentation);

        return $this->answer('edit', $messageRef) ?? ProgressDelivery::edited();
    }

    public function deliver(Conversation $conversation, string $text): DeliveryResult
    {
        $this->record('deliver', $conversation, null, $text, null);

        return DeliveryResult::ok();
    }

    /** Queue the outcomes of the next calls, in order (each is consumed by one progress call). */
    public function script(ProgressDelivery|\Closure|\Throwable ...$outcomes): self
    {
        array_push($this->script, ...$outcomes);

        return $this;
    }

    /** @return list<array<string, mixed>> */
    public function sends(): array
    {
        return $this->ofKind('send');
    }

    /** @return list<array<string, mixed>> */
    public function edits(): array
    {
        return $this->ofKind('edit');
    }

    /** @return list<array<string, mixed>> */
    public function delivers(): array
    {
        return $this->ofKind('deliver');
    }

    /** @return list<array<string, mixed>> */
    public function progressCalls(): array
    {
        return array_values(array_filter($this->calls, fn (array $call) => $call['kind'] !== 'deliver'));
    }

    /** @return array<string, mixed>|null */
    public function lastCall(): ?array
    {
        return $this->calls === [] ? null : $this->calls[array_key_last($this->calls)];
    }

    /** @return list<array<string, mixed>> */
    private function ofKind(string $kind): array
    {
        return array_values(array_filter($this->calls, fn (array $call) => $call['kind'] === $kind));
    }

    private function record(string $kind, Conversation $conversation, ?string $ref, string $text, ?ProgressPresentation $presentation): void
    {
        $this->calls[] = [
            'kind' => $kind,
            'conversation_id' => (string) $conversation->id,
            'ref' => $ref,
            'text' => $text,
            'presentation' => $presentation,
            'at' => Carbon::now(),
            'transaction_level' => DB::transactionLevel(),
        ];
    }

    private function answer(string $kind, ?string $ref): ?ProgressDelivery
    {
        if ($this->onCall !== null) {
            ($this->onCall)($kind, $ref);
        }

        if ($this->script === []) {
            return null;
        }

        $next = array_shift($this->script);
        if ($next instanceof \Throwable) {
            // Deliberately breaks the contract's "MUST NOT throw", to prove
            // the emitter treats a throwing adapter as a failed one.
            throw $next;
        }

        return $next instanceof \Closure ? $next($kind, $ref) : $next;
    }
}
