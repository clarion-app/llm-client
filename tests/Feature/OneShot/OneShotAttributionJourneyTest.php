<?php

namespace Tests\Feature\OneShot;

use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\ValueObjects\RunEndState;
use ClarionApp\LlmClient\ValueObjects\RunKind;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\OneShot\Support\OneShotJourney;
use Tests\TestCase;

/**
 * A one-shot request made while another person is signed in belongs to the
 * user the request names, not to whoever is signed in.
 */
class OneShotAttributionJourneyTest extends TestCase
{
    use OneShotJourney;

    #[Test]
    public function the_run_belongs_to_the_named_user_not_the_signed_in_one(): void
    {
        config(['llm-client.run_trace.enabled' => true]);

        $signedIn = $this->makeUser('Signed In V');
        $this->actingAs($signedIn);

        $runsBefore = AgentRun::query()->pluck('id')->all();

        $result = $this->oneShot()->ask($this->request());

        $this->assertTrue(
            $result->succeeded(),
            'the request was answered: '.($result->failureKind?->value ?? '').' '.($result->reason ?? ''),
        );

        $newRuns = AgentRun::query()->whereNotIn('id', $runsBefore)->get();
        $this->assertCount(1, $newRuns, 'exactly one run was recorded for the request');

        $run = $newRuns->first();
        $this->assertSame(RunKind::SystemInitiated, $run->kind);
        $this->assertSame((string) $this->journeyUser->id, (string) $run->user_id);
        $this->assertNotSame((string) $signedIn->id, (string) $run->user_id);
        $this->assertNull($run->conversation_id);
        $this->assertSame(self::ONE_SHOT_SOURCE, $run->source);
        $this->assertSame(RunEndState::Completed, $run->end_state);

        $this->assertCount(1, $this->namedStandIn->requests(), 'S received the one request');
        $this->assertDecoyUntouched();
    }
}
