<?php

namespace ClarionApp\LlmClient\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Who is finishing a multi-opinion request, and for how long.
 *
 * A finisher holds the request from the moment its row exists until its
 * terminal write; every stretch of work between two renewals is bounded and
 * the renewal that starts a stretch sets the lease to cover that bound, so a
 * live finisher is never taken over. A finisher that dies is found once its
 * lease lapses; the sweep then mints a recovery token, and the job that
 * carries it claims the request. The terminal write itself goes through
 * finishUnderLease(), which writes only while the holder is still this
 * process: a finisher that was superseded writes nothing.
 *
 * Bound per process (per scope): the nonce names this instance, and a worker
 * resets it between jobs, so two jobs never share a holder.
 */
class ConsensusFinishLease
{
    /** Added to a stretch's own bound when a renewal covers it. */
    public const MARGIN_SECONDS = 10;

    private const TIME_FORMAT = 'Y-m-d H:i:s.u';

    private string $nonce;

    /** @var array<string, true> requests whose lease this process lost */
    private array $lost = [];

    /** @var array<string, CarbonInterface> when each request's lease was last written by this process */
    private array $lastWritten = [];

    public function __construct()
    {
        $this->nonce = (string) Str::uuid();
    }

    public function nonce(): string
    {
        return $this->nonce;
    }

    /** `W`: how long a lease lasts when nothing says otherwise. */
    public function leaseSeconds(): int
    {
        $default = (int) config('llm-client.resume.detection_window_seconds', 300);

        return max(1, (int) config('llm-client.resume.consensus_finish_lease_seconds', $default));
    }

    /** The lease columns of a request created by this process: held from the start. */
    public function bornHeld(): array
    {
        return [
            'finish_holder' => $this->nonce,
            'finish_lease_expires_at' => $this->until($this->leaseSeconds()),
        ];
    }

    /** Records that this process wrote the lease of a request it just created. */
    public function created(string $id): void
    {
        $this->lastWritten[$id] = now();
    }

    /** The one place the batch is named: only while this process still holds the request. */
    public function nameBatch(string $id, ?string $batchId): bool
    {
        $won = DB::table('consensus_requests')
            ->where('id', $id)
            ->where('finish_holder', $this->nonce)
            ->whereNull('batch_id')
            ->whereNull('completed_at')
            ->update([
                'batch_id' => $batchId,
                'finish_lease_expires_at' => $this->until($this->leaseSeconds()),
            ]) === 1;

        $this->note($id, $won);

        return $won;
    }

    /**
     * Called on every poll of a join wait; renews at most every
     * max(1, floor(W / 3)) seconds. A loss marks the request lost for this
     * process and stops renewing. Never throws.
     */
    public function heartbeat(string $id): void
    {
        try {
            if (isset($this->lost[$id])) {
                return;
            }

            $every = max(1, (int) floor($this->leaseSeconds() / 3));
            $last = $this->lastWritten[$id] ?? null;
            if ($last !== null && now()->diffInSeconds($last, true) < $every) {
                return;
            }

            $this->renew($id);
        } catch (\Throwable $e) {
            Log::warning('ConsensusFinishLease: a heartbeat could not be written', [
                'request_id' => $id,
                'error_class' => get_class($e),
            ]);
        }
    }

    /** Whether this process lost the request's lease (a renewal or heartbeat found another holder). */
    public function isLost(string $id): bool
    {
        return isset($this->lost[$id]);
    }

    /**
     * Mints a recovery token for a request whose finisher is gone, or null
     * when another process won (or the request is not stalled). Exactly one
     * caller wins per stall: the predicate re-reads the holder and the
     * attempt count the caller saw.
     */
    public function mintRecovery(string $id, ?string $seenHolder, int $seenAttempts): ?string
    {
        $token = (string) Str::uuid();
        $now = now();

        $query = DB::table('consensus_requests')
            ->where('id', $id)
            ->whereIn('status', ['in_progress', 'single_contributor_fallback'])
            ->whereNull('completed_at')
            ->where('finish_attempts', $seenAttempts);

        if ($seenHolder !== null) {
            $query->where('finish_holder', $seenHolder)
                ->where('finish_lease_expires_at', '<', $now->format(self::TIME_FORMAT));
        } else {
            // A request created before leases existed: it has no holder, so
            // it is stalled once the join's own bound and the detection
            // window have both passed since it began.
            $query->whereNull('finish_holder')
                ->where('started_at', '<', $now->copy()->subSeconds($this->preUpgradeSeconds())->format(self::TIME_FORMAT));
        }

        $won = $query->update([
            'finish_holder' => $token,
            'finish_lease_expires_at' => $this->until($this->leaseSeconds()),
            'finish_attempts' => DB::raw('finish_attempts + 1'),
        ]) === 1;

        return $won ? $token : null;
    }

    /** `J + D`: how old a holder-less request must be before it is taken over. */
    public function preUpgradeSeconds(): int
    {
        return $this->joinBound() + (int) config('llm-client.resume.detection_window_seconds', 300);
    }

    /** `J`: the join's own bound for one synchronous helper call. */
    public function joinBound(): int
    {
        return (int) config('llm-client.delegation.max_seconds', 120) + DelegationService::JOIN_WAIT_GRACE_SECONDS;
    }

    /** The job that carries a minted token becomes the holder. False when the token was superseded. */
    public function claim(string $id, string $token): bool
    {
        $won = DB::table('consensus_requests')
            ->where('id', $id)
            ->where('finish_holder', $token)
            ->whereNull('completed_at')
            ->update([
                'finish_holder' => $this->nonce,
                'finish_lease_expires_at' => $this->until($this->leaseSeconds()),
            ]) === 1;

        $this->note($id, $won);

        return $won;
    }

    /**
     * Renews the lease to cover the stretch of work that follows:
     * `now + max(W, coveringSeconds + margin)`. False means another process
     * holds the request now: the caller stops and writes nothing.
     */
    public function renew(string $id, ?int $coveringSeconds = null): bool
    {
        if (isset($this->lost[$id])) {
            return false;
        }

        $seconds = $this->leaseSeconds();
        if ($coveringSeconds !== null) {
            $seconds = max($seconds, $coveringSeconds + self::MARGIN_SECONDS);
        }

        $won = DB::table('consensus_requests')
            ->where('id', $id)
            ->where('finish_holder', $this->nonce)
            ->whereNull('completed_at')
            ->update(['finish_lease_expires_at' => $this->until($seconds)]) === 1;

        $this->note($id, $won);

        return $won;
    }

    /**
     * Runs the terminal write only while this process still holds the
     * request, in one transaction that locks the row first; releases the
     * lease with it. Returns false, having written nothing, when it does not.
     *
     * @param \Closure(): void $write posts the answer (if any) and saves the terminal state
     */
    public function finishUnderLease(string $id, \Closure $write): bool
    {
        $won = DB::transaction(function () use ($id, $write): bool {
            $held = DB::table('consensus_requests')
                ->where('id', $id)
                ->where('finish_holder', $this->nonce)
                ->lockForUpdate()
                ->value('id');
            if ($held === null) {
                return false;
            }

            $write();

            DB::table('consensus_requests')
                ->where('id', $id)
                ->update(['finish_holder' => null, 'finish_lease_expires_at' => null]);

            return true;
        });

        if (!$won) {
            $this->lost[$id] = true;
            Log::info('ConsensusFinishLease: the request was taken over by another finisher; nothing was written', [
                'request_id' => $id,
            ]);
        }

        return $won;
    }

    private function note(string $id, bool $held): void
    {
        if ($held) {
            $this->lastWritten[$id] = now();
        } else {
            $this->lost[$id] = true;
        }
    }

    private function until(int $seconds): string
    {
        return now()->addSeconds($seconds)->format(self::TIME_FORMAT);
    }
}
