<?php

namespace Tests\Unit\Upgrade;

use ClarionApp\Backend\Models\User;
use ClarionApp\LlmClient\Models\AgentQuestion;
use ClarionApp\LlmClient\Models\AgentRun;
use ClarionApp\LlmClient\Models\AgentRunResumeEvent;
use ClarionApp\LlmClient\Models\AgentRunStatusMessage;
use ClarionApp\LlmClient\Models\Conversation;
use ClarionApp\LlmClient\Models\McpConfirmationToken;
use ClarionApp\LlmClient\Models\McpSession;
use ClarionApp\LlmClient\Models\Message;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\Progress\RecordingProgressDelivery;
use Tests\Support\EmitsRunProgress;
use Tests\TestCase;

/**
 * The ids of the four records whose ids come from the framework's generator
 * keep the shape this package has always given them: a version-4 UUID whose
 * first 48 bits are the creation time in units of 10 µs (a "COMB" id), with
 * independent random bits after it. Ids the package builds itself keep their
 * own shape: random version 4 for runs, questions and the status message the
 * progress emitter writes, COMB for messages.
 *
 * No clock is frozen for the generators: neither reads Carbon's test clock,
 * so every time compared here is the system clock (microtime()).
 */
class OrderedUuidDecisionTest extends TestCase
{
    use RefreshDatabase;
    use EmitsRunProgress;

    /**
     * The package's migrations on this test's own in-memory database, with no
     * wrapping transaction: the run lease that holds the progress emitter's
     * tasks refuses to write inside one.
     */
    protected function refreshTestDatabase(): void
    {
        $this->artisan('migrate:fresh', $this->migrateFreshUsing());
        $this->app[\Illuminate\Contracts\Console\Kernel::class]->setArtisan(null);
    }

    private const VERSION_4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    /** Seconds either side of the create that a COMB time prefix may fall in. */
    private const WITHIN = 2.0;

    private const MANY = 1000;

    private const EQUAL_PREFIX_PAIRS = 200;

    private const LOOP_CAP = 200000;

    private ?McpSession $tokenSession = null;

    private ?Conversation $conversation = null;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array<string, array{class-string<Model>}> */
    public static function generatedKinds(): array
    {
        return [
            'run resume event' => [AgentRunResumeEvent::class],
            'run status message' => [AgentRunStatusMessage::class],
            'tool confirmation token' => [McpConfirmationToken::class],
            'tool session' => [McpSession::class],
        ];
    }

    #[Test]
    #[DataProvider('generatedKinds')]
    public function a_new_record_gets_a_version_4_id_whose_first_48_bits_are_its_creation_time(string $class): void
    {
        $before = microtime(true);
        $record = $this->createRecord($class);
        $after = microtime(true);

        $id = (string) $record->getKey();
        $this->assertTrue(Str::isUuid($id), "{$id} is a UUID");
        $this->assertMatchesRegularExpression(self::VERSION_4, $id, 'version nibble 4, RFC 4122 variant');
        $this->assertCombTime($id, $before, $after);
        $this->assertTrue(DB::table($record->getTable())->where('id', $id)->exists(), 'stored under that id');
    }

    #[Test]
    #[DataProvider('generatedKinds')]
    public function a_thousand_records_made_in_a_tight_loop_have_a_thousand_ids(string $class): void
    {
        $ids = [];
        for ($i = 0; $i < self::MANY; $i++) {
            $ids[] = (string) $this->createRecord($class)->getKey();
        }

        $this->assertCount(self::MANY, array_unique($ids));
        $this->assertSame(self::MANY, DB::table((new $class())->getTable())->count());
    }

    /**
     * Ids made within one 10 µs tick share their time prefix. Their remaining
     * 74 bits (version and variant left out) must be independent random
     * values, so over many such pairs the later id is sometimes greater and
     * sometimes less than the one before. A generator that counts upwards
     * within one tick gives only "greater".
     */
    #[Test]
    #[DataProvider('generatedKinds')]
    public function ids_sharing_a_time_prefix_carry_independent_random_bits(string $class): void
    {
        $model = new $class();
        $seen = [];
        $previous = null;
        $pairs = 0;
        $greater = 0;
        $less = 0;
        $made = 0;

        while ($pairs < self::EQUAL_PREFIX_PAIRS && $made < self::LOOP_CAP) {
            $id = (string) $model->newUniqueId();
            $made++;
            $seen[$id] = true;

            if ($previous !== null && self::prefix($id) === self::prefix($previous)) {
                $pairs++;
                $order = strcmp(self::randomBits($id), self::randomBits($previous));
                if ($order > 0) {
                    $greater++;
                } elseif ($order < 0) {
                    $less++;
                }
            }
            $previous = $id;
        }

        $this->assertGreaterThanOrEqual(self::EQUAL_PREFIX_PAIRS, $pairs, "only {$pairs} pairs with an equal time prefix in {$made} ids");
        $this->assertGreaterThan(0, $greater, "over {$pairs} equal-prefix pairs the later id's random bits were never greater");
        $this->assertGreaterThan(0, $less, "over {$pairs} equal-prefix pairs the later id's random bits were never less ({$greater} greater)");
        $this->assertCount($made, $seen, 'every id made is distinct');
    }

    #[Test]
    #[DataProvider('generatedKinds')]
    public function a_record_given_an_id_keeps_it(string $class): void
    {
        $known = '0f0e0d0c-0b0a-4908-8706-050403020100';

        $record = $this->createRecord($class, $known);

        $this->assertSame($known, (string) $record->getKey());
        $this->assertTrue(DB::table($record->getTable())->where('id', $known)->exists(), 'stored under the given id');
        $this->assertSame(1, DB::table($record->getTable())->count(), 'and under no other');
    }

    /** @return array<string, array{string}> */
    public static function selfBuiltRandomIds(): array
    {
        return [
            'agent run' => ['agentRun'],
            'agent question' => ['agentQuestion'],
            'status message written by the progress emitter' => ['emittedStatusMessage'],
        ];
    }

    #[Test]
    #[DataProvider('selfBuiltRandomIds')]
    public function ids_the_package_builds_at_random_stay_version_4_with_no_time_prefix(string $maker): void
    {
        $before = microtime(true);
        $first = $this->{$maker}(1)[0];
        $after = microtime(true);

        $this->assertTrue(Str::isUuid($first), "{$first} is a UUID");
        $this->assertMatchesRegularExpression(self::VERSION_4, $first, 'version nibble 4, RFC 4122 variant');
        $this->assertNoCombTime($first, $before, $after);

        $many = $this->{$maker}(self::MANY);
        $this->assertCount(self::MANY, array_unique($many), 'a thousand distinct ids');
        foreach ($many as $id) {
            $this->assertMatchesRegularExpression(self::VERSION_4, $id);
        }
    }

    #[Test]
    public function a_message_id_keeps_the_comb_shape(): void
    {
        $before = microtime(true);
        $first = $this->messages(1)[0];
        $after = microtime(true);

        $this->assertTrue(Str::isUuid($first), "{$first} is a UUID");
        $this->assertMatchesRegularExpression(self::VERSION_4, $first, 'version nibble 4, RFC 4122 variant');
        $this->assertCombTime($first, $before, $after);

        $this->assertCount(self::MANY, array_unique($this->messages(self::MANY)), 'a thousand distinct ids');
    }

    // ---------------------------------------------------------------
    // Records
    // ---------------------------------------------------------------

    /** @param class-string<Model> $class */
    private function createRecord(string $class, ?string $id = null): Model
    {
        $attributes = match ($class) {
            AgentRunResumeEvent::class => [
                'run_id' => (string) Str::uuid(),
                'kind' => 'takeover',
                'step_position' => 1,
                'attempt' => 1,
                'payload' => [],
            ],
            AgentRunStatusMessage::class => [
                'run_id' => (string) Str::uuid(),
                'conversation_id' => (string) Str::uuid(),
                'channel' => 'telegram',
                'mode' => AgentRunStatusMessage::MODE_EDIT,
            ],
            McpConfirmationToken::class => [
                'session_id' => $this->tokenSession()->id,
                'tool_name' => 'contacts.destroy',
                'arguments_hash' => hash('sha256', '{}'),
                'arguments_snapshot' => [],
                'expires_at' => Carbon::now()->addSeconds(300),
            ],
            McpSession::class => [
                'user_id' => (string) Str::uuid(),
                'protocol_version' => '2025-03-26',
            ],
        };

        if ($id === null) {
            return $class::create($attributes);
        }

        // A resume event's id is not mass assignable; it is given the way a
        // caller would have to give it.
        return (new $class())->isFillable('id')
            ? $class::create(['id' => $id] + $attributes)
            : $class::forceCreate(['id' => $id] + $attributes);
    }

    private function tokenSession(): McpSession
    {
        return $this->tokenSession ??= McpSession::create(['user_id' => (string) Str::uuid(), 'protocol_version' => '2025-03-26']);
    }

    private function conversation(): Conversation
    {
        return $this->conversation ??= Conversation::create([
            'user_id' => (string) User::factory()->create()->id,
            'title' => 'ids',
            'channel' => 'web',
        ]);
    }

    /** @return list<string> */
    private function agentRun(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = (string) AgentRun::create([
                'kind' => 'interactive',
                'user_id' => (string) Str::uuid(),
                'conversation_id' => (string) Str::uuid(),
                'end_state' => 'in_progress',
                'started_at' => Carbon::now(),
            ])->id;
        }

        return $ids;
    }

    /** @return list<string> */
    private function agentQuestion(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = (string) AgentQuestion::create([
                'conversation_id' => (string) Str::uuid(),
                'user_id' => (string) Str::uuid(),
                'paused_message_id' => (string) Str::uuid(),
                'tool_call_id' => 'call_'.$i,
                'channel' => 'web',
                'resume_mode' => 'sync',
                'question' => 'Which file?',
                'choices' => [],
                'state' => 'answered',
                'asked_at' => Carbon::now(),
                'expires_at' => Carbon::now()->addDay(),
            ])->id;
        }

        return $ids;
    }

    /**
     * Status messages as production makes them: a task in a messaging
     * conversation past its quiet period, and the emission job a queue
     * worker runs for it, which writes the row.
     *
     * @return list<string>
     */
    private function emittedStatusMessage(int $count): array
    {
        if ($this->progressOwner === null) {
            $this->setUpProgress();
            $this->registerProgressAdapter(new RecordingProgressDelivery('telegram'));
        }

        $runs = [];
        for ($i = 0; $i < $count; $i++) {
            $runs[] = $this->startMessagingRun();
        }
        $this->advance(60);

        $ids = [];
        foreach ($runs as $runId) {
            $this->emit($runId);
            $row = $this->statusRow($runId);
            $this->assertNotNull($row, 'precondition: the emitter wrote the status message');
            $ids[] = (string) $row->id;
        }

        return $ids;
    }

    /** @return list<string> */
    private function messages(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $ids[] = (string) Message::create([
                'conversation_id' => $this->conversation()->id,
                'content' => 'message '.$i,
                'role' => 'user',
                'user' => 'someone',
            ])->id;
        }

        return $ids;
    }

    // ---------------------------------------------------------------
    // Id shape
    // ---------------------------------------------------------------

    private function assertCombTime(string $id, float $before, float $after): void
    {
        $at = self::combSeconds($id);
        $this->assertGreaterThanOrEqual($before - self::WITHIN, $at, sprintf('%s: its time prefix reads %.5F, %.3F s before the create', $id, $at, $before - $at));
        $this->assertLessThanOrEqual($after + self::WITHIN, $at, sprintf('%s: its time prefix reads %.5F, %.3F s after the create', $id, $at, $at - $after));
    }

    private function assertNoCombTime(string $id, float $before, float $after): void
    {
        $at = self::combSeconds($id);
        $this->assertFalse(
            $at >= $before - self::WITHIN && $at <= $after + self::WITHIN,
            sprintf('%s: its first 48 bits read as the creation time (%.5F)', $id, $at),
        );
    }

    /** The first 48 bits, as hex. */
    private static function prefix(string $id): string
    {
        return substr(str_replace('-', '', $id), 0, 12);
    }

    /** The first 48 bits read as seconds since the epoch, in units of 10 µs. */
    private static function combSeconds(string $id): float
    {
        return hexdec(self::prefix($id)) / 100000;
    }

    /** The 74 bits after the prefix, without the version nibble and the two variant bits, as a bit string. */
    private static function randomBits(string $id): string
    {
        $bits = '';
        foreach (str_split(substr(str_replace('-', '', $id), 12)) as $digit) {
            $bits .= str_pad(base_convert($digit, 16, 2), 4, '0', STR_PAD_LEFT);
        }

        return substr($bits, 4, 12).substr($bits, 18);
    }
}
