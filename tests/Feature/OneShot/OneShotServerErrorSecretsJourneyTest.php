<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\AgentRunAction;
use ClarionApp\LlmClient\Models\AgentRunStep;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use ClarionApp\LlmClient\ValueObjects\RunKind;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * Q-13, US4-3, SC-004: a model server that refuses or fails the request,
 * answering with a body that echoes the key it received, its own `Host` and a
 * long tail, gives `server_error` with the fixed sentence carrying only the
 * HTTP status. The request is sent once (no retry), nothing is recorded, and
 * no secret, address or body text reaches the result, the run trace or the
 * log.
 *
 * S is stored with an address carrying `user:pass@`. `ServerAddress` drops
 * userinfo before anything is sent (research R3), so the `user:pass` check
 * holds regardless; the key, `Host` and body checks are the meaningful ones.
 *
 * Mutation that must turn this red (T060): append the provider's
 * `getMessage()`, cut to 255, to the server-error sentence in
 * `OneShotFailures`.
 */
class OneShotServerErrorSecretsJourneyTest extends TestCase
{
    use OneShotJourney;

    private const USERINFO = 'user:pass';

    private const PAD = 2000;

    protected function setUp(): void
    {
        parent::setUp();

        config(['llm-client.run_trace.enabled' => true]);

        $this->updateNamedServer([
            'server_url' => 'http://'.self::USERINFO.'@127.0.0.1:'.$this->namedStandIn->port(),
            'token' => self::ONE_SHOT_TOKEN,
        ]);
    }

    public static function statuses(): array
    {
        return [
            'HTTP 500' => [500],
            'HTTP 401' => [401],
        ];
    }

    #[Test]
    #[DataProvider('statuses')]
    public function a_refusing_server_gives_server_error_with_no_secret_anywhere(int $status): void
    {
        $this->namedStandIn->scenario(['answer' => 'status', 'status' => $status, 'pad' => self::PAD]);

        $host = '127.0.0.1:'.$this->namedStandIn->port();
        $recordsBefore = UsageRecord::query()->count();
        $usageSummariesBefore = $this->tableSnapshot('usage_summaries');
        $costSummariesBefore = $this->tableSnapshot('cost_summaries');
        $runsBefore = AgentRun::query()->pluck('id')->all();

        $logLines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$logLines): void {
            $logLines[] = [
                'level' => $logged->level,
                'line' => $logged->message.' '.json_encode(
                    $logged->context,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR,
                ),
            ];
        });

        $result = $this->oneShot()->ask($this->request());

        // The stand-in really did echo the secrets: the test means something.
        $received = $this->namedStandIn->requests();
        $this->assertCount(1, $received, 'S received exactly one request (no retry)');
        $this->assertSame('POST', $received[0]['method']);
        $this->assertSame('Bearer '.self::ONE_SHOT_TOKEN, $received[0]['authorization']);
        $this->assertSame($host, $received[0]['host']);

        // The result.
        $expected = 'The model server refused or failed the request (HTTP '.$status.').';
        $this->assertFalse($result->succeeded());
        $this->assertSame(OneShotFailureKind::ServerError, $result->failureKind);
        $this->assertSame($expected, $result->reason);
        $this->assertNull($result->text);
        $this->assertNull($result->usageRecordId);
        $this->assertSafe('result reason', (string) $result->reason, $host);

        // Nothing recorded.
        $this->assertSame($recordsBefore, UsageRecord::query()->count(), 'a usage record was written');
        $this->assertSame($usageSummariesBefore, $this->tableSnapshot('usage_summaries'), 'usage_summaries changed');
        $this->assertSame($costSummariesBefore, $this->tableSnapshot('cost_summaries'), 'cost_summaries changed');

        // The run trace: one failed system run, closed with the same sentence.
        $newRuns = AgentRun::query()->whereNotIn('id', $runsBefore)->get();
        $this->assertCount(1, $newRuns, 'exactly one run was recorded for the request');
        $run = $newRuns->first();
        $this->assertSame(RunKind::SystemInitiated, $run->kind);
        $this->assertSame(self::ONE_SHOT_SOURCE, $run->source);
        $this->assertSame(RunEndState::Failed, $run->end_state);
        $this->assertSame($expected, $run->end_reason);
        $this->assertSafe('run end_reason', (string) $run->end_reason, $host);

        $steps = AgentRunStep::query()->where('run_id', $run->id)->get();
        $this->assertCount(1, $steps, 'the run has its one step');
        foreach ($steps as $step) {
            $this->assertSafe('step end_reason', (string) $step->end_reason, $host);
        }

        $actions = AgentRunAction::query()->where('run_id', $run->id)->get();
        $this->assertCount(1, $actions, 'the run has its one llm_request action');
        foreach ($actions as $action) {
            $this->assertNotNull($action->failure_reason, 'the action was closed as a failure');
            $this->assertSafe('action failure_reason', (string) $action->failure_reason, $host);
        }

        // The whole of every trace row, not just the named columns: no key or body text.
        foreach ([$run, ...$steps->all(), ...$actions->all()] as $row) {
            $serialised = json_encode($row->getAttributes(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $this->assertStringNotContainsString(self::ONE_SHOT_TOKEN, $serialised, 'the key reached a trace row');
            $this->assertStringNotContainsString('rejected key', $serialised, 'the body reached a trace row');
            $this->assertStringNotContainsString(str_repeat('x', 20), $serialised, 'the body tail reached a trace row');
            $this->assertStringNotContainsString(self::USERINFO, $serialised, 'userinfo reached a trace row');
        }

        // The log: the failure is logged (kind, no message), and no line leaks.
        $this->assertNotEmpty(
            array_filter($logLines, fn (array $l) => $l['level'] === 'warning' && str_contains($l['line'], 'server_error')),
            'the failure was logged as a warning carrying its kind: '.json_encode($logLines, JSON_UNESCAPED_SLASHES),
        );
        foreach ($logLines as $i => $logLine) {
            $this->assertSafe("log line {$i}", $logLine['line'], $host);
        }

        $this->assertDecoyUntouched();
    }

    /**
     * At most 255 characters, and none of the key, the address, the body or
     * the userinfo.
     */
    private function assertSafe(string $where, string $text, string $host): void
    {
        $this->assertLessThanOrEqual(255, mb_strlen($text), "{$where} is longer than 255 characters: {$text}");
        $this->assertStringNotContainsString(self::ONE_SHOT_TOKEN, $text, "{$where} carries the key");
        $this->assertStringNotContainsString('SECRET', $text, "{$where} carries part of the key");
        $this->assertStringNotContainsString($host, $text, "{$where} carries the server's Host");
        $this->assertStringNotContainsString('127.0.0.1', $text, "{$where} carries the server's address");
        $this->assertStringNotContainsString('rejected key', $text, "{$where} carries body text");
        $this->assertStringNotContainsString('standin_error', $text, "{$where} carries body text");
        $this->assertStringNotContainsString(str_repeat('x', 20), $text, "{$where} carries the body tail");
        $this->assertStringNotContainsString(self::USERINFO, $text, "{$where} carries the address userinfo");
    }

    /** Every row of the table, in a stable order, as plain arrays. */
    private function tableSnapshot(string $table): array
    {
        return DB::table($table)
            ->orderBy('id')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();
    }
}
