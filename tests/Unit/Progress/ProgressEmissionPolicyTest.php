<?php

namespace Tests\Unit\Progress;

use ClarionApp\LlmClient\Models\AgentRunStatusMessage;
use ClarionApp\LlmClient\Services\ProgressEmissionPolicy;
use ClarionApp\LlmClient\ValueObjects\ChannelProgressCapabilities;
use ClarionApp\LlmClient\ValueObjects\ProgressDecision;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The one pure decision of progress emission: given a task's status-message
 * row, the progress view, the clock, whether a refresh was asked for and what
 * the channel can do, what to do now. Every row of the decision table, in
 * order, in both modes, with and without an adapter that presents progress.
 *
 * The clock is 12:00:00 on 2026-12-01; the quiet-period and interval values
 * are the defaults (edit every 60 s, append every 900 s).
 */
class ProgressEmissionPolicyTest extends TestCase
{
    private const NOW = '2026-12-01 12:00:00';

    private const KINDS = ['none', 'send', 'edit', 'finalize_edit', 'finalize_silent'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        config(['llm-client.progress.edit_interval_seconds' => 60, 'llm-client.progress.append_interval_seconds' => 900]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function policy(): ProgressEmissionPolicy
    {
        return app(ProgressEmissionPolicy::class);
    }

    private function presenting(): ChannelProgressCapabilities
    {
        return new ChannelProgressCapabilities(true, true, 4000);
    }

    private function deliverOnly(): ChannelProgressCapabilities
    {
        return ChannelProgressCapabilities::none();
    }

    /** A live, working task an hour and twelve minutes in. */
    private function progress(array $overrides = []): array
    {
        return array_replace_recursive([
            'run_id' => '0b6b7c5e-3d6f-4c0e-9a55-1c3a3f2b8e77',
            'state' => 'working',
            'waiting_on' => null,
            'activity' => ['kind' => 'running_tool', 'label' => 'Run a command in the workspace', 'started_at' => '2026-12-01T11:50:00.000000Z', 'last_alive_at' => '2026-12-01T11:59:40.000000Z', 'silent_since' => null],
            'steps_completed' => 37,
            'structure' => null,
            'remaining' => 'unknown',
            'started_at' => '2026-12-01T10:48:00.000000Z',
            'elapsed_ms' => 72 * 60 * 1000,
            'last_progress_at' => '2026-12-01T11:59:40.000000Z',
            'resume_count' => 0,
            'interrupted_at' => null,
            'next_attempt_at' => null,
            'end_detail' => null,
            'ended_at' => null,
        ], $overrides);
    }

    /** A status-message row. Unless told otherwise it is a live edit-mode row last emitted 10 s ago for the default progress. */
    private function row(array $attributes = [], ?array $forProgress = null): AgentRunStatusMessage
    {
        $row = new AgentRunStatusMessage();
        $row->forceFill(array_merge([
            'run_id' => '0b6b7c5e-3d6f-4c0e-9a55-1c3a3f2b8e77',
            'mode' => 'edit',
            'message_ref' => 'ref-1',
            'messages_sent' => 1,
            'edits' => 0,
            'last_state' => 'working',
            'last_signature' => $this->policy()->signature($forProgress ?? $this->progress()),
            'last_emitted_at' => Carbon::now()->subSeconds(10),
            'consecutive_edit_failures' => 0,
            'finalized_at' => null,
        ], $attributes));

        return $row;
    }

    private function decide(AgentRunStatusMessage $row, array $progress, ?ChannelProgressCapabilities $capabilities = null, bool $forced = false, int $afterSeconds = 0): ProgressDecision
    {
        return $this->policy()->decide($row, $progress, Carbon::now()->addSeconds($afterSeconds), $forced, $capabilities ?? $this->presenting());
    }

    private function kind(ProgressDecision $decision): string
    {
        return $decision->kind instanceof \BackedEnum ? (string) $decision->kind->value : (string) $decision->kind;
    }

    // ---------------------------------------------------------------
    // Terminal for emission
    // ---------------------------------------------------------------

    /** @return array<string, array{0: string, 1: ?string, 2: ?string}> state, end_detail, ended_at */
    public static function terminalStates(): array
    {
        return [
            'finished' => ['finished', null, '2026-12-01T11:59:50.000000Z'],
            'failed' => ['failed', null, '2026-12-01T11:59:50.000000Z'],
            'cancelled' => ['cancelled', 'user_stopped', '2026-12-01T11:59:50.000000Z'],
            'cancelled while the run is still closing' => ['cancelled', 'user_stopped', null],
            'stopped at the task limits while closing' => ['cancelled', 'budget_stopped', null],
        ];
    }

    #[Test]
    #[DataProvider('terminalStates')]
    public function a_terminal_task_with_a_status_message_is_closed_by_editing_it_in_edit_mode(string $state, ?string $detail, ?string $endedAt): void
    {
        $progress = $this->progress(['state' => $state, 'end_detail' => $detail, 'ended_at' => $endedAt, 'activity' => ['kind' => 'none']]);

        $decision = $this->decide($this->row(), $progress);

        $this->assertSame('finalize_edit', $this->kind($decision));
        $this->assertTrue($decision->final, 'the closing update is marked final (no control)');
        $this->assertStringStartsWith('Task status', (string) $decision->text);
        $this->assertStringNotContainsString('Now:', (string) $decision->text, 'the closing text has no live activity line');
    }

    #[Test]
    #[DataProvider('terminalStates')]
    public function a_terminal_task_is_closed_by_one_edit_in_append_mode_when_the_adapter_presents_progress(string $state, ?string $detail, ?string $endedAt): void
    {
        // A row switched to append after edit failures would otherwise leave
        // "Working" on the last status message for good.
        $progress = $this->progress(['state' => $state, 'end_detail' => $detail, 'ended_at' => $endedAt, 'activity' => ['kind' => 'none']]);

        $decision = $this->decide($this->row(['mode' => 'append']), $progress, $this->presenting());

        $this->assertSame('finalize_edit', $this->kind($decision));
        $this->assertTrue($decision->final);
    }

    #[Test]
    #[DataProvider('terminalStates')]
    public function a_terminal_task_on_a_deliver_only_adapter_is_closed_silently(string $state, ?string $detail, ?string $endedAt): void
    {
        $progress = $this->progress(['state' => $state, 'end_detail' => $detail, 'ended_at' => $endedAt, 'activity' => ['kind' => 'none']]);

        $decision = $this->decide($this->row(['mode' => 'append']), $progress, $this->deliverOnly());

        $this->assertSame('finalize_silent', $this->kind($decision), 'no closing message follows the reply');
        $this->assertNull($decision->text);
    }

    #[Test]
    #[DataProvider('terminalStates')]
    public function a_terminal_task_without_a_status_message_is_closed_silently_in_both_modes(string $state, ?string $detail, ?string $endedAt): void
    {
        $progress = $this->progress(['state' => $state, 'end_detail' => $detail, 'ended_at' => $endedAt, 'activity' => ['kind' => 'none']]);

        foreach (['edit', 'append'] as $mode) {
            $decision = $this->decide($this->row(['mode' => $mode, 'message_ref' => null, 'messages_sent' => 0, 'last_state' => null, 'last_signature' => null, 'last_emitted_at' => null]), $progress);

            $this->assertSame('finalize_silent', $this->kind($decision), "{$mode} mode, no message to close");
        }
    }

    #[Test]
    public function a_finalized_row_is_never_emitted_again_not_even_when_forced(): void
    {
        $terminal = $this->progress(['state' => 'finished', 'ended_at' => '2026-12-01T11:59:50.000000Z', 'activity' => ['kind' => 'none']]);
        $row = $this->row(['finalized_at' => Carbon::now()->subSeconds(5)]);

        $this->assertSame('none', $this->kind($this->decide($row, $terminal)));
        $this->assertSame('none', $this->kind($this->decide($row, $terminal, forced: true)));
        $this->assertSame('none', $this->kind($this->decide($row, $this->progress(), forced: true, afterSeconds: 4000)), 'even a live-looking state after finalization sends nothing');
    }

    // ---------------------------------------------------------------
    // No message yet
    // ---------------------------------------------------------------

    #[Test]
    public function with_no_message_while_waiting_on_the_user_nothing_is_sent(): void
    {
        $progress = $this->progress(['state' => 'waiting_on_user', 'waiting_on' => 'question', 'activity' => ['kind' => 'none']]);

        foreach (['edit', 'append'] as $mode) {
            $row = $this->row(['mode' => $mode, 'message_ref' => null, 'messages_sent' => 0, 'last_state' => null, 'last_signature' => null, 'last_emitted_at' => null]);

            $this->assertSame('none', $this->kind($this->decide($row, $progress)), "{$mode} mode");
            $this->assertSame('none', $this->kind($this->decide($row, $progress, forced: true)), "{$mode} mode, forced");
        }
    }

    #[Test]
    public function with_no_message_otherwise_the_first_message_is_sent(): void
    {
        foreach (['edit', 'append'] as $mode) {
            $row = $this->row(['mode' => $mode, 'message_ref' => null, 'messages_sent' => 0, 'last_state' => null, 'last_signature' => null, 'last_emitted_at' => null]);

            $decision = $this->decide($row, $this->progress());

            $this->assertSame('send', $this->kind($decision), "{$mode} mode");
            $this->assertStringStartsWith('Task status', (string) $decision->text);
            $this->assertFalse($decision->final);
        }
    }

    #[Test]
    public function a_first_send_that_failed_is_tried_again_at_the_next_opportunity(): void
    {
        // The previous send failed: a row exists but no message does, and nothing was recorded as emitted.
        $row = $this->row(['message_ref' => null, 'messages_sent' => 0, 'last_state' => null, 'last_signature' => null, 'last_emitted_at' => null, 'failures' => 1]);

        $this->assertSame('send', $this->kind($this->decide($row, $this->progress())));
    }

    // ---------------------------------------------------------------
    // State change, forced
    // ---------------------------------------------------------------

    #[Test]
    public function a_changed_state_is_shown_at_once_even_inside_the_interval(): void
    {
        $waiting = $this->progress(['state' => 'waiting_provider_retry', 'activity' => ['kind' => 'waiting_to_retry'], 'next_attempt_at' => '2026-12-01T12:02:00.000000Z']);

        $this->assertSame('edit', $this->kind($this->decide($this->row(['last_emitted_at' => Carbon::now()->subSeconds(2)]), $waiting)));
        $this->assertSame('send', $this->kind($this->decide($this->row(['mode' => 'append', 'last_emitted_at' => Carbon::now()->subSeconds(2)]), $waiting)), 'append mode: one message per state change');
    }

    #[Test]
    public function a_forced_refresh_is_always_shown(): void
    {
        $this->assertSame('edit', $this->kind($this->decide($this->row(['last_emitted_at' => Carbon::now()->subSeconds(1)]), $this->progress(), forced: true)));
        $this->assertSame('send', $this->kind($this->decide($this->row(['mode' => 'append', 'last_emitted_at' => Carbon::now()->subSeconds(1)]), $this->progress(), forced: true)));
    }

    // ---------------------------------------------------------------
    // Quiescent states
    // ---------------------------------------------------------------

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function quiescentStates(): array
    {
        return [
            'a question' => [['state' => 'waiting_on_user', 'waiting_on' => 'question']],
            'a stopped question' => [['state' => 'waiting_on_user', 'waiting_on' => 'question_stopped']],
            'a confirmation' => [['state' => 'waiting_on_user', 'waiting_on' => 'confirmation']],
            'a decision on the limits' => [['state' => 'waiting_on_user', 'waiting_on' => 'budget_ceiling']],
            'interrupted' => [['state' => 'interrupted', 'waiting_on' => null, 'interrupted_at' => '2026-12-01T11:55:00.000000Z']],
        ];
    }

    #[Test]
    #[DataProvider('quiescentStates')]
    public function a_quiescent_task_is_not_updated_over_an_hour_of_idle_minutes(array $quiescent): void
    {
        $progress = $this->progress($quiescent + ['activity' => ['kind' => 'none']]);
        $shown = $this->policy()->signature($progress);

        foreach (['edit', 'append'] as $mode) {
            $row = $this->row(['mode' => $mode, 'last_state' => $quiescent['state'], 'last_signature' => $shown, 'last_emitted_at' => Carbon::now()]);

            for ($minute = 1; $minute <= 60; $minute++) {
                // Only the elapsed time moves.
                $later = $progress;
                $later['elapsed_ms'] += $minute * 60_000;

                $this->assertSame('none', $this->kind($this->decide($row, $later, afterSeconds: $minute * 60)), "{$mode} mode, idle minute {$minute}");
            }
        }
    }

    #[Test]
    #[DataProvider('quiescentStates')]
    public function a_quiescent_task_whose_signature_changed_is_updated(array $quiescent): void
    {
        $progress = $this->progress($quiescent + ['activity' => ['kind' => 'none']]);
        $row = $this->row(['last_state' => $quiescent['state'], 'last_signature' => $this->policy()->signature($progress), 'last_emitted_at' => Carbon::now()]);
        $changed = $this->progress($quiescent + ['activity' => ['kind' => 'none'], 'steps_completed' => 38]);

        $this->assertSame('edit', $this->kind($this->decide($row, $changed, afterSeconds: 5)));
        $this->assertSame('send', $this->kind($this->decide($row->replicate()->forceFill(['mode' => 'append']), $changed, afterSeconds: 5)));
    }

    #[Test]
    public function a_stopped_question_that_is_answered_late_is_a_state_change(): void
    {
        $stopped = $this->progress(['state' => 'waiting_on_user', 'waiting_on' => 'question_stopped', 'activity' => ['kind' => 'none']]);
        $row = $this->row(['last_state' => 'waiting_on_user', 'last_signature' => $this->policy()->signature($stopped), 'last_emitted_at' => Carbon::now()->subMinutes(30)]);

        $this->assertSame('edit', $this->kind($this->decide($row, $this->progress(), afterSeconds: 0)), 'the task is working again');
    }

    // ---------------------------------------------------------------
    // The interval
    // ---------------------------------------------------------------

    #[Test]
    public function in_edit_mode_a_live_task_is_edited_once_the_interval_has_passed_and_not_before(): void
    {
        $row = $this->row(['last_emitted_at' => Carbon::now()]);

        $this->assertSame('none', $this->kind($this->decide($row, $this->progress(), afterSeconds: 59)));
        $this->assertSame('edit', $this->kind($this->decide($row, $this->progress(['elapsed_ms' => 73 * 60 * 1000]), afterSeconds: 61)));
    }

    #[Test]
    public function in_append_mode_a_new_message_needs_both_the_interval_and_a_changed_signature(): void
    {
        $progress = $this->progress();
        $row = $this->row(['mode' => 'append', 'last_emitted_at' => Carbon::now()]);
        $moved = $this->progress(['steps_completed' => 52]);

        $this->assertSame('none', $this->kind($this->decide($row, $moved, afterSeconds: 899)), 'the signature changed but the interval has not passed');
        $this->assertSame('send', $this->kind($this->decide($row, $moved, afterSeconds: 901)), 'both hold');
        $this->assertSame('none', $this->kind($this->decide($row, $progress, afterSeconds: 3 * 3600)), 'nothing changed in three hours: nothing is sent (the elapsed time alone is not a reason)');
    }

    #[Test]
    public function an_edit_mode_row_is_not_sent_new_messages_by_the_append_interval(): void
    {
        $row = $this->row(['last_emitted_at' => Carbon::now()]);

        $this->assertNotSame('send', $this->kind($this->decide($row, $this->progress(['steps_completed' => 60]), afterSeconds: 3600)));
    }

    // ---------------------------------------------------------------
    // The signature
    // ---------------------------------------------------------------

    #[Test]
    public function the_signature_is_a_sha256_that_ignores_every_time(): void
    {
        $base = $this->progress();
        $later = $this->progress([
            'elapsed_ms' => 5 * 3600 * 1000,
            'last_progress_at' => '2026-12-01T12:30:00.000000Z',
            'activity' => ['started_at' => '2026-12-01T11:00:00.000000Z', 'last_alive_at' => '2026-12-01T12:29:00.000000Z'],
            'resume_count' => 0,
        ]);

        $signature = $this->policy()->signature($base);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $signature);
        $this->assertSame($signature, $this->policy()->signature($later), 'times and elapsed durations are not part of it');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function changesThatMatter(): array
    {
        return [
            'the state' => [['state' => 'waiting_provider_retry', 'activity' => ['kind' => 'waiting_to_retry']]],
            'what it waits on' => [['state' => 'waiting_on_user', 'waiting_on' => 'question']],
            'the activity kind' => [['activity' => ['kind' => 'waiting_for_model']]],
            'the activity label' => [['activity' => ['label' => 'Run the test suite']]],
            'the steps completed' => [['steps_completed' => 38]],
            'the structure counts' => [['structure' => ['kind' => 'stages', 'completed' => 2, 'total' => 5, 'label' => 'stage 3 of 5']]],
            'going silent' => [['activity' => ['silent_since' => '2026-12-01T11:56:00.000000Z']]],
        ];
    }

    #[Test]
    #[DataProvider('changesThatMatter')]
    public function the_signature_changes_with_every_fact_a_reader_would_notice(array $change): void
    {
        $this->assertNotSame(
            $this->policy()->signature($this->progress()),
            $this->policy()->signature($this->progress($change)),
        );
    }

    #[Test]
    public function the_structure_counts_are_part_of_the_signature(): void
    {
        $stage2 = $this->progress(['structure' => ['kind' => 'stages', 'completed' => 2, 'total' => 5, 'label' => 'stage 3 of 5']]);
        $stage3 = $this->progress(['structure' => ['kind' => 'stages', 'completed' => 3, 'total' => 5, 'label' => 'stage 4 of 5']]);

        $this->assertNotSame($this->policy()->signature($stage2), $this->policy()->signature($stage3));
    }

    // ---------------------------------------------------------------
    // The policy's vocabulary
    // ---------------------------------------------------------------

    #[Test]
    public function the_policy_only_ever_answers_with_its_five_kinds_never_a_replacement(): void
    {
        $progresses = [
            $this->progress(),
            $this->progress(['steps_completed' => 99]),
            $this->progress(['state' => 'waiting_on_user', 'waiting_on' => 'question', 'activity' => ['kind' => 'none']]),
            $this->progress(['state' => 'interrupted', 'activity' => ['kind' => 'none']]),
            $this->progress(['state' => 'finished', 'ended_at' => '2026-12-01T11:59:50.000000Z', 'activity' => ['kind' => 'none']]),
            $this->progress(['state' => 'cancelled', 'end_detail' => 'user_stopped', 'activity' => ['kind' => 'none']]),
        ];

        $seen = [];
        foreach ($progresses as $progress) {
            foreach (['edit', 'append'] as $mode) {
                foreach ([true, false] as $hasRef) {
                    foreach ([true, false] as $forced) {
                        foreach ([$this->presenting(), $this->deliverOnly()] as $capabilities) {
                            foreach ([0, 61, 901, 7200] as $after) {
                                $row = $this->row(['mode' => $mode, 'message_ref' => $hasRef ? 'ref-1' : null, 'last_emitted_at' => Carbon::now()]);
                                $seen[$this->kind($this->decide($row, $progress, $capabilities, $forced, $after))] = true;
                            }
                        }
                    }
                }
            }
        }

        $this->assertSame([], array_diff(array_keys($seen), self::KINDS), 'no kind outside none, send, edit, finalize_edit, finalize_silent');
        $this->assertNotContains('replace', array_keys($seen));
    }
}
