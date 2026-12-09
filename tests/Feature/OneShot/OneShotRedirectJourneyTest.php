<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Contracts\ProviderType;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\UsageRecord;
use ClarionApp\LlmClient\Services\OneShotFailures;
use ClarionApp\LlmClient\ValueObjects\OneShotFailureKind;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\Fixtures\OneShotStandIn\OneShotStandIn;
use Tests\TestCase;

/**
 * A redirect issued by the named server S is followed by the existing provider
 * client exactly as for conversation work (research R11): the POST to S
 * becomes one bodyless GET to the redirect target R (a third stand-in, neither
 * S nor the decoy D), R refuses it with 405, and the one-shot reports that as
 * a server error, records nothing and sends nothing more. An OpenAI-typed S's
 * bearer key is dropped on the cross-origin hop; an Anthropic-typed S's
 * `x-api-key` is forwarded. The latter is asserted as the documented existing
 * behaviour: tightening redirects must turn it red on purpose and update R11
 * and API guarantee 1 with it.
 */
class OneShotRedirectJourneyTest extends TestCase
{
    use OneShotJourney;

    private OneShotStandIn $redirectTarget;

    protected function setUp(): void
    {
        parent::setUp();

        config(['llm-client.run_trace.enabled' => true]);
        $this->redirectTarget = $this->startStandIn(['answer' => 'text', 'text' => 'R should never answer this.']);
    }

    #[Test]
    public function an_openai_typed_server_redirect_reaches_r_once_without_body_or_bearer_key(): void
    {
        $this->useNamedServerType(ProviderType::OpenAI);
        $this->namedStandIn->scenario([
            'answer' => 'redirect',
            'status' => 302,
            'location' => $this->redirectTarget->url().'/v1/chat/completions',
        ]);

        $target = $this->askAndAssertRedirectFailure('/v1/chat/completions');

        $this->assertNull($target['authorization'], 'the bearer key travelled to the redirect target');
        $this->assertNull($target['x_api_key']);
    }

    #[Test]
    public function an_anthropic_typed_server_redirect_reaches_r_once_and_forwards_the_api_key(): void
    {
        $this->useNamedServerType(ProviderType::Anthropic);
        $this->namedStandIn->scenario([
            'answer' => 'redirect',
            'status' => 302,
            'location' => $this->redirectTarget->url().'/v1/messages',
        ]);

        $target = $this->askAndAssertRedirectFailure('/v1/messages');

        $this->assertNull($target['authorization']);
        // Documented existing behaviour (R11, API guarantee 1): Guzzle drops
        // only `Authorization` and `Cookie` on a cross-origin hop, so the
        // Anthropic key header is forwarded. Red here means redirects were
        // tightened: update R11 and guarantee 1 together with this assertion.
        $this->assertSame(
            self::ONE_SHOT_TOKEN,
            $target['x_api_key'],
            'the x-api-key header was not forwarded to R; if redirects were tightened on purpose, update R11 and API guarantee 1',
        );
    }

    /**
     * Ask, then check what every server saw and what was recorded. Returns
     * the one request R received.
     *
     * @return array<string, mixed>
     */
    private function askAndAssertRedirectFailure(string $path): array
    {
        $recordsBefore = UsageRecord::query()->count();
        $runsBefore = AgentRun::query()->pluck('id')->all();
        $usageSummariesBefore = $this->tableSnapshot('usage_summaries');
        $costSummariesBefore = $this->tableSnapshot('cost_summaries');

        $result = $this->oneShot()->ask($this->request());

        $sentToNamed = $this->namedStandIn->requests();
        $this->assertCount(1, $sentToNamed, 'S should receive exactly one request: '.json_encode($sentToNamed, JSON_UNESCAPED_SLASHES));
        $this->assertSame('POST', $sentToNamed[0]['method']);
        $this->assertSame($path, $sentToNamed[0]['path']);
        $this->assertSame(self::ONE_SHOT_MODEL, $sentToNamed[0]['model']);

        $sentToTarget = $this->redirectTarget->requests();
        $this->assertCount(1, $sentToTarget, 'R should receive exactly one request: '.json_encode($sentToTarget, JSON_UNESCAPED_SLASHES));
        $target = $sentToTarget[0];
        $this->assertSame('GET', $target['method'], 'the redirected POST did not become a GET');
        $this->assertSame($path, $target['path']);
        $this->assertSame(0, $target['body_length'], 'the redirected request carried a body');
        $this->assertNull($target['messages']);

        $this->assertDecoyUntouched();

        $this->assertFalse($result->succeeded(), 'a redirected request was reported as answered');
        $this->assertSame(
            OneShotFailureKind::ServerError,
            $result->failureKind,
            'wrong kind: '.($result->failureKind?->value ?? 'none').' '.json_encode($result->reason),
        );
        $this->assertSame(OneShotFailures::serverError(405), $result->reason);
        $this->assertSame(
            'The model server refused or failed the request (HTTP 405).',
            $result->reason,
        );
        $this->assertNull($result->text);
        $this->assertNull($result->usageRecordId);

        $this->assertSame($recordsBefore, UsageRecord::query()->count(), 'usage was recorded for a failed request');
        $this->assertSame($usageSummariesBefore, $this->tableSnapshot('usage_summaries'), 'usage_summaries changed');
        $this->assertSame($costSummariesBefore, $this->tableSnapshot('cost_summaries'), 'cost_summaries changed');

        $newRuns = AgentRun::query()->whereNotIn('id', $runsBefore)->get();
        $this->assertCount(1, $newRuns, 'exactly one run was recorded for the request');
        $run = $newRuns->first();
        $this->assertSame(RunEndState::Failed, $run->end_state);
        $this->assertSame(OneShotFailures::serverError(405), $run->end_reason);

        return $target;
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
