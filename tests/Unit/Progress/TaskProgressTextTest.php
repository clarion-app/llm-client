<?php

namespace Tests\Unit\Progress;

use ClarionApp\LlmClient\Services\TaskProgressText;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every progress word on every messaging channel comes from one class, over
 * the one progress array. The fixtures below are progress arrays in the shape
 * the progress view returns; the text is checked for what it says and, as
 * strictly, for what it must never say: a proportion, an identifier, an
 * argument, an end reason, provider text, a status code, a bot token.
 *
 * "Now" is 11:12:00 on 2026-12-01; the task started at 10:00:00.
 */
class TaskProgressTextTest extends TestCase
{
    private const NOW = '2026-12-01 11:12:00';

    private const RUN_ID = '0b6b7c5e-3d6f-4c0e-9a55-1c3a3f2b8e77';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function text(): TaskProgressText
    {
        return app(TaskProgressText::class);
    }

    /** A live, working task 1 h 12 min in, 37 steps done, nothing known of its structure. */
    private function progress(array $overrides = []): array
    {
        return array_replace_recursive([
            'run_id' => self::RUN_ID,
            'state' => 'working',
            'waiting_on' => null,
            'activity' => ['kind' => 'between_steps'],
            'steps_completed' => 37,
            'structure' => null,
            'remaining' => 'unknown',
            'started_at' => '2026-12-01T10:00:00.000000Z',
            'elapsed_ms' => 72 * 60 * 1000,
            'last_progress_at' => '2026-12-01T11:11:40.000000Z',
            'resume_count' => 0,
            'interrupted_at' => null,
            'next_attempt_at' => null,
            'end_detail' => null,
            'ended_at' => null,
            // Never to be printed: the progress view does not carry them, and the text must not read them if it did.
            'end_reason' => 'Provider said: secret-token-7731 rejected the call',
        ], $overrides);
    }

    private function runningTool(array $overrides = []): array
    {
        return $this->progress(array_replace_recursive([
            'activity' => [
                'kind' => 'running_tool',
                'label' => 'Run a command in the workspace',
                'started_at' => '2026-12-01T10:58:00.000000Z',
                'last_alive_at' => '2026-12-01T11:11:40.000000Z',
                'silent_since' => null,
            ],
        ], $overrides));
    }

    /** @return array<string, array<string, mixed>> one fixture for every state, detail and activity of the table */
    private function everyState(): array
    {
        $ended = ['ended_at' => '2026-12-01T11:12:00.000000Z', 'activity' => ['kind' => 'none']];

        return [
            'working' => $this->runningTool(),
            'working_silent' => $this->runningTool(['activity' => ['last_alive_at' => '2026-12-01T11:08:00.000000Z', 'silent_since' => '2026-12-01T11:08:00.000000Z']]),
            'question' => $this->progress(['state' => 'waiting_on_user', 'waiting_on' => 'question']),
            'question_stopped' => $this->progress(['state' => 'waiting_on_user', 'waiting_on' => 'question_stopped']),
            'confirmation' => $this->progress(['state' => 'waiting_on_user', 'waiting_on' => 'confirmation']),
            'budget_ceiling' => $this->progress(['state' => 'waiting_on_user', 'waiting_on' => 'budget_ceiling']),
            'waiting_provider_retry' => $this->progress(['state' => 'waiting_provider_retry', 'activity' => ['kind' => 'waiting_to_retry'], 'next_attempt_at' => '2026-12-01T11:14:00.000000Z']),
            'interrupted' => $this->progress(['state' => 'interrupted', 'interrupted_at' => '2026-12-01T11:10:00.000000Z']),
            'resuming' => $this->progress(['state' => 'resuming', 'resume_count' => 1]),
            'finished' => $this->progress(['state' => 'finished'] + $ended),
            'failed' => $this->progress(['state' => 'failed'] + $ended),
            'cancelled_user' => $this->progress(['state' => 'cancelled', 'end_detail' => 'user_stopped'] + $ended),
            'cancelled_budget' => $this->progress(['state' => 'cancelled', 'end_detail' => 'budget_stopped'] + $ended),
            'cancelled_defensive' => $this->progress(['state' => 'cancelled', 'end_detail' => null] + $ended),
        ];
    }

    private function firstLine(string $text): string
    {
        return explode("\n", $text)[0];
    }

    // ---------------------------------------------------------------
    // Line 1: the marker, and a headline for every state
    // ---------------------------------------------------------------

    #[Test]
    public function every_summary_starts_with_the_marker_and_the_states_headline(): void
    {
        $expected = [
            'working' => '⏳ Working',
            'working_silent' => '⏳ Working',
            'question' => '❓ Waiting for your answer',
            'question_stopped' => '⏹ Stopped — waiting for your answer',
            'confirmation' => '❓ Waiting for your confirmation',
            'budget_ceiling' => '❓ Waiting for your decision on this task\'s limits',
            'waiting_provider_retry' => '⏸ Waiting for the model service',
            'interrupted' => '⚠ Interrupted — will continue automatically',
            'resuming' => '↻ Resuming from where it left off',
            'finished' => '✔ Finished',
            'failed' => '✖ Stopped because of an error',
            'cancelled_user' => '⏹ Stopped by you',
            'cancelled_budget' => '⏹ Stopped at this task\'s limits',
            'cancelled_defensive' => '⏹ Stopped',
        ];

        foreach ($this->everyState() as $name => $progress) {
            $line = $this->firstLine($this->text()->summary($progress));
            $this->assertStringStartsWith('Task status', $line, "{$name}: the marker comes first");
            $this->assertStringContainsString($expected[$name], $line, "{$name}: its own symbol and headline");
        }
    }

    #[Test]
    public function every_states_first_line_differs_from_every_other_and_from_plain_working(): void
    {
        $lines = [];
        foreach ($this->everyState() as $name => $progress) {
            $lines[$name] = $this->firstLine($this->text()->summary($progress));
        }

        $this->assertSame($lines, array_unique($lines), 'no two states share a first line: '.json_encode($lines));
        $plain = $lines['working'];
        foreach ($lines as $name => $line) {
            if ($name !== 'working') {
                $this->assertNotSame($plain, $line, "{$name} must not read as plain working");
            }
        }
        foreach (['question', 'question_stopped', 'confirmation', 'budget_ceiling', 'waiting_provider_retry', 'interrupted', 'resuming', 'finished', 'failed', 'cancelled_user', 'cancelled_budget', 'cancelled_defensive'] as $name) {
            $this->assertStringNotContainsString('⏳', $lines[$name], "{$name} does not borrow the working symbol");
        }
    }

    #[Test]
    public function the_status_reply_and_the_final_summary_carry_the_marker_too(): void
    {
        foreach ($this->everyState() as $name => $progress) {
            $this->assertStringStartsWith('Task status', $this->text()->statusReply($progress, 0), "{$name}: status reply");
            $this->assertStringStartsWith('Task status', $this->text()->finalSummary($progress), "{$name}: final summary");
        }
    }

    // ---------------------------------------------------------------
    // The body
    // ---------------------------------------------------------------

    #[Test]
    public function a_running_action_says_what_it_is_how_long_it_has_run_and_when_it_was_last_active(): void
    {
        $text = $this->text()->summary($this->runningTool([
            'activity' => ['started_at' => '2026-12-01T10:58:00.000000Z', 'last_alive_at' => '2026-12-01T11:11:40.000000Z'],
        ]));

        $this->assertStringContainsString('Now: Run a command in the workspace', $text);
        $this->assertStringContainsString('14 min', $text, 'the running time of the action');
        $this->assertStringContainsString('20 s ago', $text, 'the last sign of activity');
    }

    #[Test]
    public function silence_is_stated_and_never_called_normal(): void
    {
        $text = $this->text()->summary($this->everyState()['working_silent']);

        $this->assertStringContainsString('No sign of activity since 4 min ago', $text);
        $this->assertStringContainsStringIgnoringCase('no sign of activity since', $this->firstLine($text));
        $this->assertStringNotContainsStringIgnoringCase('working normally', $text);
        $this->assertStringNotContainsStringIgnoringCase('normally', $text);
    }

    #[Test]
    public function done_so_far_counts_steps_and_names_the_structure_or_admits_it_is_unknown(): void
    {
        $structured = $this->text()->summary($this->progress([
            'structure' => ['kind' => 'stages', 'completed' => 2, 'total' => 5, 'label' => 'stage 3 of 5'],
            'remaining' => null,
        ]));
        $unknown = $this->text()->summary($this->progress());

        $this->assertStringContainsString('Done so far: 37 steps', $structured);
        $this->assertStringContainsString('stage 3 of 5', $structured);
        $this->assertStringNotContainsString('remaining work not known', $structured);
        $this->assertStringContainsString('Done so far: 37 steps', $unknown);
        $this->assertStringContainsString('remaining work not known', $unknown);
    }

    #[Test]
    public function a_structured_summary_never_carries_a_percentage(): void
    {
        $progress = $this->progress([
            'structure' => ['kind' => 'stages', 'completed' => 2, 'total' => 5, 'label' => 'stage 3 of 5'],
            'remaining' => null,
        ]);

        foreach ([$this->text()->summary($progress), $this->text()->finalSummary($progress), $this->text()->statusReply($progress, 0)] as $text) {
            $this->assertStringNotContainsString('%', $text);
        }
    }

    #[Test]
    public function elapsed_time_is_in_minutes_then_hours_and_minutes_with_the_resume_count(): void
    {
        $long = $this->text()->summary($this->progress());
        $short = $this->text()->summary($this->progress(['elapsed_ms' => 30 * 60 * 1000, 'started_at' => '2026-12-01T10:42:00.000000Z']));
        $once = $this->text()->summary($this->progress(['resume_count' => 1]));
        $many = $this->text()->summary($this->progress(['resume_count' => 3]));

        $this->assertStringContainsString('Running for 1 h 12 min', $long);
        $this->assertStringNotContainsString('resumed', $long);
        $this->assertStringContainsString('Running for 30 min', $short);
        $this->assertStringContainsString('resumed once', $once);
        $this->assertStringContainsString('resumed 3 times', $many);
    }

    #[Test]
    public function the_other_states_extra_lines_point_at_the_chat_and_never_repeat_the_question(): void
    {
        $this->assertStringContainsString('The question is in this chat.', $this->text()->summary($this->everyState()['question']));
        $this->assertStringContainsString('Answer the question in this chat to continue.', $this->text()->summary($this->everyState()['question_stopped']));
        $this->assertStringContainsString('The request is in this chat.', $this->text()->summary($this->everyState()['confirmation']));
        $this->assertStringContainsString('The choice is in this chat.', $this->text()->summary($this->everyState()['budget_ceiling']));
        $this->assertStringContainsString('Next try in 2 min', $this->text()->summary($this->everyState()['waiting_provider_retry']));
    }

    #[Test]
    public function a_failed_task_never_prints_its_end_reason_or_provider_text(): void
    {
        $failed = $this->everyState()['failed'];

        foreach ([$this->text()->summary($failed), $this->text()->finalSummary($failed), $this->text()->statusReply($failed, 0)] as $text) {
            $this->assertStringNotContainsString('secret-token-7731', $text);
            $this->assertStringNotContainsString('Provider said', $text);
            $this->assertStringContainsString('the details are in this chat', $text);
            $this->assertStringContainsString('Took 1 h 12 min', $text);
        }
    }

    // ---------------------------------------------------------------
    // Content rules
    // ---------------------------------------------------------------

    #[Test]
    #[DataProvider('everyStateName')]
    public function no_text_holds_an_identifier_a_status_code_a_link_a_proportion_or_a_token(string $name): void
    {
        $progress = $this->everyState()[$name];
        $progress['activity']['label'] = $progress['activity']['label'] ?? 'Run a command in the workspace';
        $texts = [
            $this->text()->summary($progress),
            $this->text()->finalSummary($progress),
            $this->text()->statusReply($progress, 2),
        ];
        if (in_array($progress['state'], ['finished', 'failed', 'cancelled'], true)) {
            $texts[] = $this->text()->nothingRunning($progress);
        }

        foreach ($texts as $text) {
            $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $text, 'no UUID');
            $this->assertStringNotContainsString(self::RUN_ID, $text);
            $this->assertStringNotContainsString('call_', $text);
            $this->assertStringNotContainsString('toolu_', $text);
            $this->assertStringNotContainsStringIgnoringCase('http', $text);
            $this->assertDoesNotMatchRegularExpression('/\b[1-5][0-9]{2}\b/', $text, 'no three-digit status code');
            $this->assertStringNotContainsString('%', $text);
            $this->assertStringNotContainsString('secret-token-7731', $text);
            $this->assertDoesNotMatchRegularExpression('/\d{6,}:[A-Za-z0-9_-]{10,}/', $text, 'no bot token');
            $this->assertLessThanOrEqual((int) config('llm-client.progress.max_summary_chars'), mb_strlen($text));
        }
    }

    /** @return array<string, array{0: string}> */
    public static function everyStateName(): array
    {
        $names = ['working', 'working_silent', 'question', 'question_stopped', 'confirmation', 'budget_ceiling', 'waiting_provider_retry',
            'interrupted', 'resuming', 'finished', 'failed', 'cancelled_user', 'cancelled_budget', 'cancelled_defensive'];

        return array_combine($names, array_map(fn ($n) => [$n], $names));
    }

    #[Test]
    public function a_long_label_is_cut_to_eighty_characters_and_the_whole_text_to_the_cap(): void
    {
        $label = str_repeat('abcdefghij', 60);
        $progress = $this->runningTool(['activity' => ['label' => $label]]);

        $text = $this->text()->summary($progress);

        $this->assertStringContainsString('…', $text);
        $this->assertStringNotContainsString(substr($label, 0, 81), $text, 'the label is cut to 80');
        $this->assertStringContainsString(substr($label, 0, 70), $text);

        config(['llm-client.progress.max_summary_chars' => 150]);
        $capped = $this->text()->summary($progress);
        $this->assertLessThanOrEqual(150, mb_strlen($capped), 'the cap of one summary is configurable');
        $this->assertStringStartsWith('Task status', $capped, 'the cap never removes the marker');
    }

    // ---------------------------------------------------------------
    // Quiescent states
    // ---------------------------------------------------------------

    #[Test]
    public function a_quiescent_summary_holds_no_value_that_depends_on_when_it_is_rendered(): void
    {
        $quiescent = ['question', 'question_stopped', 'confirmation', 'budget_ceiling', 'interrupted'];

        foreach ($quiescent as $name) {
            $progress = $this->everyState()[$name];
            $progress['last_progress_at'] = '2026-12-01T11:12:00.000000Z';
            $now = $this->text()->summary($progress);

            Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addMinutes(30));
            $later = $this->text()->summary($progress);
            Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));

            $this->assertSame($now, $later, "{$name}: rendering 30 minutes later gives the same text");
            $this->assertStringNotContainsString(' ago', $now, "{$name}: nothing relative to now");
            $this->assertStringNotContainsString('Now:', $now, "{$name}: no live action line");
            $this->assertStringContainsString('Worked for 1 h 12 min so far', $now, "{$name}: measured to the last recorded progress");
        }
    }

    #[Test]
    public function an_on_demand_reply_keeps_the_live_elapsed_time(): void
    {
        $progress = $this->everyState()['question'];
        $progress['last_progress_at'] = '2026-12-01T11:12:00.000000Z';

        $now = $this->text()->statusReply($progress, 0);
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addMinutes(30));
        $progress['elapsed_ms'] = 102 * 60 * 1000;
        $later = $this->text()->statusReply($progress, 0);

        $this->assertNotSame($now, $later);
        $this->assertStringContainsString('1 h 42 min', $later);
    }

    // ---------------------------------------------------------------
    // Cancelled while still closing, ended, final
    // ---------------------------------------------------------------

    #[Test]
    public function a_cancelled_task_that_is_still_closing_reads_stopped_with_the_live_time(): void
    {
        foreach ([['user_stopped', '⏹ Stopped by you'], ['budget_stopped', '⏹ Stopped at this task\'s limits'], [null, '⏹ Stopped']] as [$detail, $headline]) {
            $closing = $this->progress(['state' => 'cancelled', 'end_detail' => $detail, 'ended_at' => null, 'activity' => ['kind' => 'between_steps']]);
            $text = $this->text()->summary($closing);

            $this->assertStringContainsString($headline, $this->firstLine($text));
            $this->assertStringContainsString('Took 1 h 12 min', $text, 'the live elapsed time while it closes');
            if ($detail !== null) {
                $this->assertStringNotContainsString('⏳', $text);
            } else {
                $this->assertStringNotContainsString('by you', $text);
            }
        }
    }

    #[Test]
    public function the_final_summary_has_no_now_line_and_gives_the_total_time(): void
    {
        $text = $this->text()->finalSummary($this->progress(['state' => 'finished', 'activity' => ['kind' => 'none'], 'ended_at' => '2026-12-01T11:12:00.000000Z']));

        $this->assertStringNotContainsString('Now:', $text);
        $this->assertStringContainsString('✔ Finished', $text);
        $this->assertStringContainsString('Took 1 h 12 min', $text);
        $this->assertStringContainsString('37 steps', $text);
    }

    #[Test]
    public function a_status_reply_says_how_many_other_tasks_are_running(): void
    {
        $with = $this->text()->statusReply($this->runningTool(), 2);
        $without = $this->text()->statusReply($this->runningTool(), 0);

        $this->assertStringContainsString('2 other tasks are also running', $with);
        $this->assertStringNotContainsString('other task', $without);
    }

    #[Test]
    public function nothing_running_names_how_and_how_long_ago_the_last_task_ended(): void
    {
        $none = $this->text()->nothingRunning(null);
        $this->assertStringStartsWith('Task status', $none);
        $this->assertStringNotContainsString('ago', $none);

        $ended = fn (string $state, ?string $detail) => $this->progress(['state' => $state, 'end_detail' => $detail, 'ended_at' => '2026-12-01T09:42:00.000000Z', 'activity' => ['kind' => 'none']]);

        $finished = $this->text()->nothingRunning($ended('finished', null));
        $failed = $this->text()->nothingRunning($ended('failed', null));
        $stopped = $this->text()->nothingRunning($ended('cancelled', 'user_stopped'));

        $this->assertStringContainsStringIgnoringCase('finished', $finished);
        $this->assertStringContainsStringIgnoringCase('error', $failed);
        $this->assertStringContainsStringIgnoringCase('stopped', $stopped);
        foreach ([$finished, $failed, $stopped] as $text) {
            $this->assertStringStartsWith('Task status', $text);
            $this->assertStringContainsString('1 h 30 min ago', $text);
            $this->assertStringNotContainsString('secret-token-7731', $text);
            $this->assertStringNotContainsString('%', $text);
        }
    }

    // ---------------------------------------------------------------
    // Controls, phrases, units
    // ---------------------------------------------------------------

    #[Test]
    public function the_refresh_control_has_its_label_and_its_acknowledgements(): void
    {
        $this->assertSame('Refresh', $this->text()->refreshButton());
        $acknowledged = $this->text()->refreshAcknowledged();
        $neutral = $this->text()->refreshNeutral();
        $this->assertNotSame('', $acknowledged);
        $this->assertNotSame('', $neutral);
        $this->assertNotSame($acknowledged, $neutral);
        $this->assertStringNotContainsString('%', $acknowledged.$neutral);
    }

    #[Test]
    public function an_activity_phrase_for_each_kind(): void
    {
        $text = $this->text();

        $this->assertSame('Thinking (waiting for the model)', $text->activityPhrase(['kind' => 'waiting_for_model']));
        $this->assertSame('Run a command in the workspace', $text->activityPhrase(['kind' => 'running_tool', 'label' => 'Run a command in the workspace']));
        $this->assertSame('Waiting on helpers — 2 of 3 helpers finished', $text->activityPhrase(['kind' => 'waiting_on_helpers', 'label' => '2 of 3 helpers finished']));
        $this->assertSame('Waiting to try the model service again', $text->activityPhrase(['kind' => 'waiting_to_retry']));
        $this->assertSame('Between steps', $text->activityPhrase(['kind' => 'between_steps']));
    }

    #[Test]
    public function the_unit_helpers_say_seconds_minutes_and_hours_with_minutes(): void
    {
        $text = $this->text();
        $now = Carbon::now();

        $this->assertSame('20 s', $text->duration(20_000));
        $this->assertSame('14 min', $text->duration(14 * 60_000));
        $this->assertSame('1 h 12 min', $text->duration(72 * 60_000));
        $this->assertSame('20 s ago', $text->ago($now->copy()->subSeconds(20)));
        $this->assertSame('4 min ago', $text->ago($now->copy()->subMinutes(4)));
        $this->assertSame('1 h 30 min ago', $text->ago($now->copy()->subMinutes(90)));
        $this->assertStringContainsString('2 min', $text->in($now->copy()->addMinutes(2)));
        $this->assertStringStartsWith('in ', $text->in($now->copy()->addMinutes(2)));
    }

    #[Test]
    public function the_text_is_deterministic(): void
    {
        $progress = $this->runningTool();

        $this->assertSame($this->text()->summary($progress), $this->text()->summary($progress));
        $this->assertNotSame('', trim($this->text()->summary($progress)));
    }
}
