<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\Services\OneShotFailures;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\OneShotRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * A request that names no user, a bad source, no server, no model or no text,
 * or a user or server that does not exist (soft-deleted counts as absent), is
 * refused before anything happens: the fixed sentence of the first rule it
 * breaks, in one order (all input rules: user id, source, server id, model,
 * text; then the user exists; then the server exists), with no request to any
 * server, no run and no usage.
 */
class OneShotInputRefusalJourneyTest extends TestCase
{
    use OneShotJourney;

    private const UNKNOWN_USER = '@unknown-user';

    private const DELETED_USER = '@deleted-user';

    private const UNKNOWN_SERVER = '@unknown-server';

    private const DELETED_SERVER = '@deleted-server';

    protected function setUp(): void
    {
        parent::setUp();

        config(['llm-client.run_trace.enabled' => true]);
        $this->namedStandIn->scenario([
            'answer' => 'text',
            'text' => 'A tidy summary.',
            'input_tokens' => 120,
            'output_tokens' => 30,
        ]);
    }

    /**
     * Each case: the request fields to change, the expected kind and the
     * expected sentence (by `OneShotFailures` method name).
     */
    public static function refusals(): array
    {
        return [
            'empty user id' => [['userId' => ''], 'invalid_request', 'noUser'],
            'unknown user' => [['userId' => self::UNKNOWN_USER], 'invalid_request', 'userNotFound'],
            'soft-deleted user' => [['userId' => self::DELETED_USER], 'invalid_request', 'userNotFound'],
            'empty source' => [['source' => ''], 'invalid_request', 'invalidSource'],
            'source with capitals' => [['source' => 'Project'], 'invalid_request', 'invalidSource'],
            'source with underscore' => [['source' => 'a_b'], 'invalid_request', 'invalidSource'],
            'source of 65 characters' => [['source' => str_repeat('a', 65)], 'invalid_request', 'invalidSource'],
            'source with a trailing newline' => [['source' => "project-portfolio\n"], 'invalid_request', 'invalidSource'],
            'empty server id' => [['serverId' => ''], 'invalid_request', 'noServer'],
            'unknown server' => [['serverId' => self::UNKNOWN_SERVER], 'unknown_server', 'unknownServer'],
            'soft-deleted server' => [['serverId' => self::DELETED_SERVER], 'unknown_server', 'unknownServer'],
            'empty model' => [['model' => ''], 'invalid_request', 'noModel'],
            'whitespace model' => [['model' => " \t\n "], 'invalid_request', 'noModel'],
            'empty text' => [['text' => ''], 'invalid_request', 'emptyText'],
            'whitespace-only text' => [['text' => " \n\t  \n"], 'invalid_request', 'emptyText'],
        ];
    }

    /**
     * Requests breaking two rules at once: the sentence is the one of the
     * rule that comes first in the check order.
     */
    public static function checkOrder(): array
    {
        return [
            'empty user id and bad source' => [['userId' => '', 'source' => 'Project'], 'invalid_request', 'noUser'],
            'bad source and empty server id' => [['source' => 'a_b', 'serverId' => ''], 'invalid_request', 'invalidSource'],
            'empty server id and empty model' => [['serverId' => '', 'model' => ''], 'invalid_request', 'noServer'],
            'empty model and empty text' => [['model' => ' ', 'text' => ''], 'invalid_request', 'noModel'],
            'unknown user and bad source' => [['userId' => self::UNKNOWN_USER, 'source' => 'Project'], 'invalid_request', 'invalidSource'],
            'unknown user and empty text' => [['userId' => self::UNKNOWN_USER, 'text' => ' '], 'invalid_request', 'emptyText'],
            'unknown server and empty text' => [['serverId' => self::UNKNOWN_SERVER, 'text' => ''], 'invalid_request', 'emptyText'],
            'unknown user and unknown server' => [['userId' => self::UNKNOWN_USER, 'serverId' => self::UNKNOWN_SERVER], 'invalid_request', 'userNotFound'],
            'soft-deleted user and soft-deleted server' => [['userId' => self::DELETED_USER, 'serverId' => self::DELETED_SERVER], 'invalid_request', 'userNotFound'],
        ];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function a_bad_request_is_refused_with_its_sentence_before_anything_happens(array $changes, string $kind, string $sentence): void
    {
        $this->assertRefused($changes, $kind, $sentence);
    }

    #[Test]
    #[DataProvider('checkOrder')]
    public function the_first_broken_rule_in_the_check_order_names_the_refusal(array $changes, string $kind, string $sentence): void
    {
        $this->assertRefused($changes, $kind, $sentence);
    }

    public static function acceptedSources(): array
    {
        return [
            'project-portfolio' => ['project-portfolio'],
            '64 characters' => [str_repeat('a', 30).'-'.str_repeat('0', 33)],
        ];
    }

    #[Test]
    #[DataProvider('acceptedSources')]
    public function a_valid_source_is_accepted_and_the_request_is_sent(string $source): void
    {
        $this->assertLessThanOrEqual(64, strlen($source));

        $result = $this->oneShot()->ask($this->request(source: $source));

        $this->assertTrue(
            $result->succeeded(),
            'the source '.json_encode($source).' was refused: '.($result->failureKind?->value ?? '').' '.($result->reason ?? ''),
        );
        $this->assertSame('A tidy summary.', $result->text);
        $this->assertCount(1, $this->namedStandIn->requests(), 'S received the one request');
        $this->assertDecoyUntouched();
    }

    private function assertRefused(array $changes, string $kind, string $sentence): void
    {
        $request = $this->buildRequest($changes);
        $expectedKind = OneShotFailureKind::from($kind);
        $expectedSentence = OneShotFailures::{$sentence}();

        $recordsBefore = UsageRecord::query()->count();
        $runsBefore = AgentRun::query()->count();
        $usageSummariesBefore = $this->tableSnapshot('usage_summaries');
        $costSummariesBefore = $this->tableSnapshot('cost_summaries');

        $result = $this->oneShot()->ask($request);

        $this->assertFalse($result->succeeded(), 'a refused request was reported as answered');
        $this->assertSame(
            $expectedKind,
            $result->failureKind,
            'wrong kind: '.($result->failureKind?->value ?? 'none').' '.json_encode($result->reason),
        );
        $this->assertSame($expectedSentence, $result->reason);
        $this->assertNull($result->text);
        $this->assertNull($result->usageRecordId);

        $this->assertSame([], $this->namedStandIn->requests(), 'S was contacted for a refused request');
        $this->assertDecoyUntouched();
        $this->assertSame($runsBefore, AgentRun::query()->count(), 'a run was opened for a refused request');
        $this->assertSame($recordsBefore, UsageRecord::query()->count(), 'usage was recorded for a refused request');
        $this->assertSame($usageSummariesBefore, $this->tableSnapshot('usage_summaries'), 'usage_summaries changed');
        $this->assertSame($costSummariesBefore, $this->tableSnapshot('cost_summaries'), 'cost_summaries changed');
    }

    /** The journey request with the given fields changed; markers become real ids. */
    private function buildRequest(array $changes): OneShotRequest
    {
        $userId = $changes['userId'] ?? null;
        if ($userId === self::UNKNOWN_USER) {
            $userId = (string) Str::uuid();
        } elseif ($userId === self::DELETED_USER) {
            $deleted = $this->makeUser('Deleted User');
            $deleted->delete();
            $this->assertSoftDeleted($deleted);
            $userId = (string) $deleted->id;
        }

        $serverId = $changes['serverId'] ?? null;
        if ($serverId === self::UNKNOWN_SERVER) {
            $serverId = (string) Str::uuid();
        } elseif ($serverId === self::DELETED_SERVER) {
            $this->namedServer->delete();
            $this->assertSoftDeleted($this->namedServer);
            $serverId = (string) $this->namedServer->id;
        }

        return $this->request(
            userId: $userId,
            source: $changes['source'] ?? self::ONE_SHOT_SOURCE,
            serverId: $serverId,
            model: $changes['model'] ?? self::ONE_SHOT_MODEL,
            text: $changes['text'] ?? self::ONE_SHOT_TEXT,
        );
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
