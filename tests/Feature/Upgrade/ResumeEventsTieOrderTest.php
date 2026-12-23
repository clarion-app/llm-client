<?php

namespace Tests\Feature\Upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\AgentRunResumeEvent;
use ClarionApp\LlmClient\Services\ResumeEventLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\LegacyIdsFixture;
use Tests\TestCase;

/**
 * GET agent-runs/{id}/resume-events lists a run's events by the time they
 * were written and, between events written at the same stored time, by id.
 * An event whose id was made on Laravel 11 sits among events written now
 * exactly where that rule puts it, and an event's id never moves it past an
 * event with a different time.
 */
class ResumeEventsTieOrderTest extends TestCase
{
    use RefreshDatabase;
    use LegacyIdsFixture;

    private User $owner;

    private string $runId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['llm-client.run_trace.enabled' => true]);
        Carbon::setTestNow($this->legacyCaptureInstant());

        $this->insertLegacyRows(['users', 'conversations', 'agent_runs']);
        $this->owner = User::findOrFail($this->legacyIds()['user_id']);
        $this->runId = $this->legacyIds()['run_id'];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return list<string> the listed ids, in order */
    private function listedIds(): array
    {
        $response = $this->actingAs($this->owner, 'api')
            ->getJson("/api/clarion-app/llm-client/agent-runs/{$this->runId}/resume-events")
            ->assertStatus(200);

        return array_column($response->json('data'), 'id');
    }

    /** Write an event the way the resumer does, at the frozen now(), and return its id. */
    private function recordNow(int $attempt): string
    {
        $before = AgentRunResumeEvent::where('run_id', $this->runId)->pluck('id')->all();
        app(ResumeEventLog::class)->record($this->runId, 'provider_retry_scheduled', 3, $attempt, ['reason' => 'timeout']);

        return (string) AgentRunResumeEvent::where('run_id', $this->runId)->whereNotIn('id', $before)->sole()->id;
    }

    private function storedCreatedAt(string $id): string
    {
        return (string) DB::table('agent_run_resume_events')->where('id', $id)->value('created_at');
    }

    #[Test]
    public function events_written_at_the_same_time_are_listed_by_id_whatever_line_made_the_id(): void
    {
        $fixture = $this->legacyRow('agent_run_resume_events');
        $this->insertLegacyRows(['agent_run_resume_events']);

        $now = [$this->recordNow(1), $this->recordNow(2), $this->recordNow(3)];

        foreach ($now as $id) {
            $this->assertSame($fixture['created_at'], $this->storedCreatedAt($id), 'precondition: written at the same stored time as the Laravel 11 event');
        }

        $tie = array_merge([$fixture['id']], $now);
        $expected = $tie;
        sort($expected, SORT_STRING);

        $this->assertSame($expected, $this->listedIds());
    }

    #[Test]
    public function events_written_at_different_times_follow_their_time_even_when_a_later_events_id_sorts_first(): void
    {
        $fixture = $this->legacyRow('agent_run_resume_events');
        $this->insertLegacyRows(['agent_run_resume_events']);
        $tie = [$fixture['id'], $this->recordNow(1), $this->recordNow(2)];
        sort($tie, SORT_STRING);

        // Written a minute earlier, with an id made now: it sorts after every
        // Laravel 11 id but is listed first.
        Carbon::setTestNow($this->legacyCaptureInstant()->subMinute());
        $earlier = $this->recordNow(3);

        // Written a minute later, with the oldest Laravel 11 id of all: it
        // sorts before every other id but is listed last.
        $oldestId = $this->legacyIds()['kinds']['AgentRunResumeEvent']['ids'][0]['id'];
        $later = array_merge($fixture, [
            'id' => $oldestId,
            'attempt' => 4,
            'created_at' => $this->legacyCaptureInstant()->addMinute()->format('Y-m-d H:i:s'),
        ]);
        DB::table('agent_run_resume_events')->insert($later);

        $this->assertLessThan(0, strcmp($oldestId, $tie[0]), 'precondition: the later event\'s id sorts first');
        $this->assertGreaterThan(0, strcmp($earlier, $tie[count($tie) - 1]), 'precondition: the earlier event\'s id sorts last');

        $this->assertSame(array_merge([$earlier], $tie, [$oldestId]), $this->listedIds());
    }
}
