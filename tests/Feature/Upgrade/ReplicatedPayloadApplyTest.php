<?php

namespace Tests\Feature\Upgrade;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReplicatedPayloadsFixture;
use Tests\TestCase;

/**
 * A node receiving the payloads the Laravel 11 line published applies them
 * through the bridge's own command, datastream:new-block, and its models
 * then show each row exactly as it was published: inserted when absent,
 * updated when present.
 *
 * Today the command cannot apply a payload holding a JSON array or object
 * (array and vector casts): those are refused, with nothing written. They
 * are named in ReplicatedPayloadsFixture::APPLY_REFUSED, so a change to the
 * command that applies them, or refuses another, turns this test red until
 * the list is brought up to date.
 */
class ReplicatedPayloadApplyTest extends TestCase
{
    use RefreshDatabase;
    use ReplicatedPayloadsFixture;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow($this->payloadCaptureInstant());
        $this->recordingChain();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function each_payload_applies_and_reads_back_as_published_or_is_refused_as_today(): void
    {
        $this->insertPayloadParents();

        $outcome = $this->applyEveryPayload(self::APPLY_REFUSED, DB::getDefaultConnection());

        $this->assertCount(18, $outcome['applied'], 'eighteen payloads apply');
    }
}
