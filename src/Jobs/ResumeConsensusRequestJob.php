<?php

namespace ClarionApp\LlmClient\Jobs;

use ClarionApp\LlmClient\Models\ConsensusRequest;
use ClarionApp\LlmClient\Services\ConsensusService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Finishes a multi-opinion request whose own process was lost while its
 * contributors were working: the detection sweep hands the request to one
 * of these, which reuses the contributors that finished, resumes the ones
 * that were interrupted, reconciles their answers once and posts the answer
 * to the conversation.
 *
 * The job carries the recovery token the sweep minted. Only the job whose
 * token still names the request claims it; a repeat delivery, or a job from
 * a build that carried no token, finds the claim lost and does nothing.
 *
 * `$tries = 1`: a second delivery would be a second, uncounted attempt; a
 * lost job is re-driven by the sweep once its lease has lapsed.
 */
class ResumeConsensusRequestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout;

    public function __construct(public readonly string $requestId, public readonly ?string $token = null)
    {
        $this->timeout = (int) config('llm-client.resume.stream_job_timeout_seconds', 600);
        $this->onQueue((string) config('llm-client.resume.queue', 'default'));
    }

    public function handle(ConsensusService $consensus): void
    {
        $request = ConsensusRequest::find($this->requestId);
        if ($request === null) {
            return;
        }

        if ($this->token === null) {
            Log::warning('ResumeConsensusRequestJob: a job without a recovery token was dropped', [
                'request_id' => $this->requestId,
            ]);

            return;
        }

        $lease = $consensus->finishLease();

        try {
            if (!$lease->claim($this->requestId, $this->token)) {
                return;
            }

            $request = ConsensusRequest::find($this->requestId) ?? $request;
            $max = (int) config('llm-client.resume.max_consecutive_interruptions', 3);

            if ((int) $request->finish_attempts > $max) {
                Log::warning('ResumeConsensusRequestJob: the request was ended after repeated interruptions', [
                    'request_id' => $this->requestId,
                    'attempts' => (int) $request->finish_attempts,
                ]);
                $consensus->endAfterRepeatedInterruptions($request);

                return;
            }

            $consensus->continueRequest($request);
        } catch (\Throwable $e) {
            Log::error('ResumeConsensusRequestJob: the request could not be finished', [
                'request_id' => $this->requestId,
                'error_class' => get_class($e),
            ]);
        }
    }
}
