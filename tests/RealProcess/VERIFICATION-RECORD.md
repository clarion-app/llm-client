# Verification record: questions, budgets and resumable long tasks, run for real

**Purpose.** One row for every item that earlier features left as a manual check (23 checks, `C130-1` to `C134-6`)
or as a known gap (5 items, `G1` to `G5`): what was done about it, by what means, and what the outcome was. A
maintainer who did not write the checks can see each one and repeat it.

**The automated set** (about 50 minutes; needs Docker, the PHP `posix` and `pcntl` extensions; it creates and drops
its own throwaway database and never touches yours):

```sh
cd llm-client && LLM_CLIENT_REAL_DB_STRICT=1 COMPOSER_PROCESS_TIMEOUT=0 composer test:real-process
```

One situation: add `-- --filter=<TestClassOrMethod>`. The two production-timing runs (SC-004 and the scheduler
cadence) add `LIVE_VERIFY_TIMING=production` and a `--filter` (see `specs/136-live-verify-long-tasks/quickstart.md`
section 2). Each run writes `tests/RealProcess/outcomes/<time>-<sha>.json` (kept out of git); copy outcomes from
there.

**The person checklists**:
[`PERSON-CHECKLIST.md`](PERSON-CHECKLIST.md) (W1 to W6, O1, X1) and
[`BOT-CHECKLIST.md`](../../../telegram-integration/telegram-integration-backend/tests/Live/BOT-CHECKLIST.md) (T1 to T6).

**Rules.**

- One row per item. A row is never `passed` without an execution. A person check no one ran is `not_yet_exercised`.
- `Disposition` is `automated`, `person` or `unreachable`. For a check, `automated` means run against real
  processes (situation ids in `Means`). For a gap, `automated` means closed by a code change proven by the
  regression tests named in `Means` (red before the fix), plus the live situation where one exists.
- `Outcome` is `passed`, `failed`, `could_not_be_exercised` or `not_yet_exercised`.
- Dates are 2026-12-02. Every automated run below is `composer test:real-process @ 21078df` (the sha written into
  its outcome file; the working tree carried the Phase 7 changes, committed afterwards), strict real database,
  unless the Timing column says otherwise. "Fast" timing shortens the windows and cadences of the production
  settings; "production" uses them as shipped. The stand-ins are a model server and a Telegram Bot API that run as
  real processes; no real model server or real bot was used by any automated run.
- No token and no webhook address appears in this file or in the outcome files.

## Rows

| Id | Source | Disposition | Means | Expected | Date | By | Timing | Outcome | Defect / reason |
|---|---|---|---|---|---|---|---|---|---|
| C130-1 | spec 130 | person | W1 | Web: a 3-choice question reads as numbered plain text; reply `2`; the continuation reflects choice 2 | not run | no one | n/a | not_yet_exercised | no person performed it before the feature closed; needs a person with a browser and the W1 steps (the same path is covered by S3's model-side check, which is not a substitute for reading the screen) |
| C130-2 | spec 130 | person | T1 (BOT-CHECKLIST) | Telegram: the question arrives as plain text; reply `1` continues; a question over 4096 characters arrives complete | not run | no one | n/a | not_yet_exercised | no person performed it before the feature closed; needs a phone with Telegram and a real bot linked to a dev install (T1) |
| C130-3 | spec 130 | automated | S3 `question_survives_full_restart` | Every worker and the web server restarted while a question waits; the answer is accepted and the task continues | 2026-12-02 | `composer test:real-process @ 21078df` | fast, 10.9 s | passed | none. The model's next request carried `selected: [{number: 2, text: Green}]`, one continuation, one reply |
| C130-4 | spec 130 | automated | S5 `expiry_reaches_both_channels_under_the_scheduler` (web half and Telegram half against the Bot API stand-in) | Expiry under the real scheduler: web and chat both show the notice; the agent reacts to `expired_assumed` | 2026-12-02 | `composer test:real-process @ 21078df` | fast, 73.1 s | passed | none in the product. Seen 64.5 s after the prompt; one web notice, one `sendMessage` notice, the prompt edited once with no keyboard, one continuation. A test-side fault made S5 fail intermittently (the run's own progress status message also carries a keyboard, and the test picked the prompt by keyboard alone); it now selects the prompt by keyboard and question text, no assertion weakened. The stand-in is not a real bot: T4 and T5 cover the real-bot view |
| C130-5 | spec 130 | person | W2 | Run diagram: "Waiting for your answer", then question, choices, answer and wait; "Waiting for you" header only while pending | not run | no one | n/a | not_yet_exercised | no person performed it before the feature closed; needs a person with a browser and the W2 steps (component tests cover the wording; nothing automated looks at the rendered screen) |
| C131-1 | spec 131 | person | T2 (BOT-CHECKLIST) | Real bot, webhook mode: single tap, multi toggle and submit, long label shortened, buttons removed, second tap "already answered" | not run | no one | n/a | not_yet_exercised | no person performed it before the feature closed; needs a real bot, a phone and a dev install with the webhook set (T2). Taps cannot be sent through the stand-in |
| C131-2 | spec 131 | person | T3 (BOT-CHECKLIST) | Real bot, polling mode: the same as T2, plus a confirmation tap | not run | no one | n/a | not_yet_exercised | no person performed it before the feature closed; needs a real bot, a phone and `telegram:poll` on a dev install (T3) |
| C131-3 | spec 131 | person | W3 | Two live browsers: answering in one turns the other resolved without a reload; the Telegram message edits too | not run | no one | n/a | not_yet_exercised | no person performed it before the feature closed; needs two browsers signed in as one user and the W3 steps (S9 covers the Telegram edit through the stand-in) |
| C131-4 | spec 131 | automated | S9 `question_answered_on_the_web_replies_in_the_chat` | A Telegram conversation's question answered through the web path; the reply arrives in the chat | 2026-12-02 | `composer test:real-process @ 21078df` | fast, 2.9 s | passed | none. One prompt with a keyboard, the answer returned 201, the reply as one `sendMessage`, the prompt edited once with the keyboard removed and text ending `Answered: 2. Green`. Through the Bot API stand-in; the real bot's view is T1 to T6 |
| C131-5 | spec 131 | person | W4 | Keyboard only and a screen reader: each choice announced with its number and text inside the question group | not run | no one | n/a | not_yet_exercised | no person performed it before the feature closed; needs a person with a screen reader (NVDA or VoiceOver) and the W4 steps |
| C132-1 | spec 132 | person | T4 (BOT-CHECKLIST) | Bot, stop policy, one-minute window, real scheduler: stop notice, keyboard "Expired — work stopped", a late tap continues | not run | no one | n/a | not_yet_exercised | no person performed it before the feature closed; needs a real bot, a phone, cron running and the one-minute env setting (T4). S4 proves the server half (stopped, late answer accepted, one continuation) |
| C132-2 | spec 132 | person | T5 (BOT-CHECKLIST) | Bot, proceed policy: the notice names the assumption, the continuation arrives, a stale tap is acknowledged | not run | no one | n/a | not_yet_exercised | no person performed it before the feature closed; needs a real bot, a phone and cron running (T5). S5 proves the server half |
| C132-3 | spec 132 | person | W5 | Web screen open while the deadline passes: the notice and the form update live | not run | no one | n/a | not_yet_exercised | no person performed it before the feature closed; needs a browser left open, a broadcaster and queue worker running, and the one-minute env setting (W5) |
| C132-4 | spec 132 | automated | S4 `stopped_question_survives_full_restart` | Every service process restarted while a task is stopped; answered later; it resumes | 2026-12-02 | `composer test:real-process @ 21078df` | fast, 68.7 s | passed | none. The question went `stopped` 64.2 s after it was asked, the late answer was accepted, one continuation, one reply, progress `finished` |
| C133-1 | spec 133 | person | T6 (BOT-CHECKLIST) | Telegram `/budget steps=3`: approach notice, prompt with three buttons, Continue, expiring prompt keeps its keyboard, worker restart, "continue" resumes once | not run | no one | n/a | not_yet_exercised | no person performed it before the feature closed; needs a real bot, a phone, cron running and the one-minute env setting (T6) |
| C133-2 | spec 133 | person | W6 | Web limits panel live while streaming; the ceiling variant of the question form; run badges | not run | no one | n/a | not_yet_exercised | no person performed it before the feature closed; needs a person with a browser, a model that makes several steps, and the W6 steps |
| C133-3 | spec 133 | automated | S7b `batch_at_the_step_ceiling` | Two real `delegation-batches` workers, a batch at the ceiling: `steps_used` never exceeds `max_steps` | 2026-12-02 | `composer test:real-process @ 21078df` | fast, 25.1 s | passed | none. `max_steps` 4, highest `steps_used` seen 4, 4 at the end, the ceiling prompt once |
| C134-1 | spec 134 | automated | S1 `worker_killed_mid_tool_resumes`, S2 `killed_again_during_its_own_recovery` | `kill -9` of the `http` worker mid-tool: interrupted, resuming, continues; one reply per step | 2026-12-02 | `composer test:real-process @ 21078df` | fast, S1 34.6 s, S2 59.1 s; production, S1 450.2 s (`@ 52bdf99`, 201224Z) | passed | Two defects found and fixed: L-1 (`RunCheckpointReleasedLeaseTest` red→green, fix 21078df) and L-2 (`ResumeFaultInjectionStreamTest::a_resumed_streamed_tool_step_leaves_one_assistant_message_not_two` red→green, fix 21078df), each re-run 2026-12-02 passed. Production timing: seen interrupted 397.8 s and resumed 397.4 s after the kill, inside window + 60 s running-step grace + one sweep interval (at most 7 minutes; the first design said 6 minutes and was corrected, see the log). S2: recovery killed twice, then stopped once as `stopped_unresumable`, one report |
| C134-2 | spec 134 | automated | S8 `web_restart_mid_task_delivers_the_reply_in_the_chat` | Telegram task, web server killed and restarted mid-task: the reply arrives in the chat | 2026-12-02 | `composer test:real-process @ 21078df` | fast, 37.0 s | passed | One defect found and fixed: L-5 (the chat job's own sends bypassed the one client seam; four regressions red→green, fix 6dfbe40 in telegram-integration-backend, re-run 2026-12-02 passed). Run completed with `resume_count` 1, the reply reached the chat once 16.1 s after the kill, no step repeated |
| C134-3 | spec 134 | automated | S6a `ninety_second_outage_is_outlasted`, S6b `fifteen_minute_outage_reports_unavailable`, S6c `service_returns_before_the_final_retry` | Model server down 90 s: the task continues. Down 15 minutes: one "provider unavailable" report | 2026-12-02 | `composer test:real-process @ 21078df` | fast, S6a 168.3 s, S6b 914.9 s, S6c 334.9 s | passed | none. S6a completed 137 s after the cut, 4 attempts; S6b failed after 5 attempts with one report naming the completed steps and no transport text or canary; S6c completed after the final retry window with no report. Delays are the production ones (the outage cannot be shortened) |
| C134-4 | spec 134 | automated | S7a `one_worker_killed_mid_member` | Two `delegation-batches` workers, one killed mid-member: three results, once each | 2026-12-02 | `composer test:real-process @ 21078df` | fast, 24.2 s | passed | none. The parent completed 12 s after the kill, three results one per call id, the interrupted member's write started once |
| C134-5 | spec 134 | automated | S10 `SchedulerThreeUsersRestartTest` | Cron `schedule:run`; the service killed and restarted while three users' tasks are mid-way | 2026-12-02 | `composer test:real-process @ 21078df` | fast, 95.2 s; production, 473.0 s (`@ 52bdf99`, 202632Z) | passed | One defect found and fixed: L-3 (`ScheduleOverlapMutexExpiryTest`, 10 data sets, red→green, fix 21078df; the first run of S10 failed, the re-run passed 2026-12-02). Production run: killed inside the sweep, restarted 0.3 s later, the sweep ran again 60.7 s after the restart, all three tasks completed in their own runs. The final gate found a second defect, L-7 (about 1 run in 3 failed before the fix; `InterruptedActionDurationTest` r4d red→green; 8 of 8 re-runs passed 2026-12-03) |
| C134-6 | spec 134 | person | O1, against README "Running the workers" | Operator: `queue.connections.<conn>.retry_after` is above `llm-client.resume.stream_job_timeout_seconds` | not run | no one | n/a | not_yet_exercised | no person performed it before the feature closed; needs an operator on the real install to read the two config values and compare (O1). The rule is now written in the README |
| G1 | spec 134 reconciliation | automated | R1a to R1k (`R1c` on MariaDB), S11 `killed_before_finalize` and its two variants | A consensus request whose process dies between naming its batch and `finalize()` is recovered once, or failed after a bound; never left `in_progress` | 2026-12-02 | `composer test:real-process @ 21078df` (S11) | fast, S11 52.6 s, `killed_until_the_bound` 157.1 s, `a_live_slow_judge_is_not_taken_over` 21.1 s | passed | stuck consensus request — R1a to R1j red→green — fix df790fa (columns 9e18946) — re-run 2026-12-02 passed. S11 found a second defect, L-4 (`ConsensusJudgeConversationTest` red→green, fix 21078df), re-run passed. Recovery minted 33.6 s after the kill, one answer, contributors run once; killed three times it fails once with one report; a slow live judge is not taken over |
| G2 | spec 134 follow-ups | automated | R2 (`ResumeStreamJobJourneyTest::a_repeated_model_call_at_the_spend_ceiling_pauses_and_continues_once`), mutation M10 | A journey exists for the stream half of a ceiling pause on a repeated model call | 2026-12-02 | fast suite, `composer test` | n/a | passed | journey added (fix 2338d99), green on arrival and shown non-vacuous by mutation M10 (see the mutation table in the spec's task log). The journey exposed two defects, D-a and D-b, fixed in the same commit. No live situation exists for G2 |
| G3 | spec 134 follow-ups | automated | R3 (`UnattendedRetryToolCallIdTest`) | An unattended retry's per-attempt actions carry `tool_call_id` | 2026-12-02 | fast suite, `composer test` | n/a | passed | missing `tool_call_id` on retry actions — R3 red→green — fix 2338d99 — re-run 2026-12-02 passed (fast suite). No live situation exists for G3 |
| G4 | spec 134 reconciliation | automated | R4a to R4c (`InterruptedActionDurationTest`), `InterruptedCloseTimingTest` (MariaDB), S1 | The downtime of an interrupted action is not counted in its duration | 2026-12-02 | `composer test:real-process @ 21078df` (S1) | fast, S1 34.6 s; production, S1 450.2 s | passed | downtime counted in an action's duration — R4a to R4c red→green — fix 2338d99 — re-run 2026-12-02 passed. S1 saw the interrupted action end 0.18 s before the kill (fast) and 0.06 s before it (production). The effect-free tool call was missed and closed later, as L-7 |
| G5 | spec 134 observed, not changed | automated | R5a to R5d (`CancelledDeadRunCloseTest`), S12 `a_cancelled_task_whose_worker_died_is_closed_as_cancelled` | A cancelled run whose worker died is closed as cancelled, never `abandoned` | 2026-12-02 | `composer test:real-process @ 21078df` (S12) | fast, 46.1 s | passed | cancelled run closed `abandoned` — R5a to R5d red→green — fix 2338d99 — re-run 2026-12-02 passed. S12: closed `stopped_early` "This task was cancelled." after the sweep, never `abandoned` over 20 s of ticks, progress `cancelled`, the interrupted write not repeated |

## Defects found during live verification

The first three are the known ones the feature set out to fix; L-1 to L-5 were found by the live situations; L-6 was found by the reconciliation of the code against the design (tasks.md T080); L-7 was found by S10 on the final gate run (tasks.md T081).

| # | Where found | Root cause | Regression (red before the fix) | Fix sha |
|---|---|---|---|---|
| G1 | spec 134 reconciliation; live check S11 | `batch_id` and `completed_at` were used as one-shot claims, with no lease to tell a dead finisher from a live one, and the answer posted before the terminal write | R1a to R1j (R1c on MariaDB) | df790fa |
| G4 | spec 134 reconciliation; live check S1 | resume closed a dead process's action with `now()` | R4a to R4c | 2338d99 |
| G5 | spec 134 "Observed, not changed"; live check S12 | the resume sweep excluded cancelled runs, and the abandonment sweep's bulk `UPDATE` ignored `cancelled_at` | R5a to R5d | 2338d99 |
| L-1 | S1 (the first call of every streamed task) | `RunCheckpoint::guardLeasePassive()` read "zero changed rows" as a lost lease; on MariaDB an UPDATE that changes nothing reports 0, so the request that opens a streamed run answered 500 | `RunCheckpointReleasedLeaseTest::the_first_step_of_a_streamed_run_opens_after_the_lease_was_handed_off` | 21078df |
| L-2 | S1 (one assistant reply per step) | `AgentLoopStreamHandler::handleToolCalls()` created the step's message row without naming it on the step, so a resumed tool-only step created a second assistant message | `ResumeFaultInjectionStreamTest::a_resumed_streamed_tool_step_leaves_one_assistant_message_not_two` | 21078df |
| L-3 | S10 (a scheduler killed inside the resume sweep) | every recovery sweep's `withoutOverlapping` mutex had the default 1440-minute expiry in the persistent cache, so a killed sweep was never run again | `ScheduleOverlapMutexExpiryTest` (10 data sets, one per recovery sweep) | 21078df |
| L-4 | S11 (every multi-opinion request that reached its judge) | `ConsensusService::createJudgeConversation()` opened the judge's conversation without `model`, a NOT NULL column with no default; SQLite accepts it, strict MariaDB refuses | `ConsensusJudgeConversationTest::a_request_that_reaches_its_judge_opens_the_judge_conversation_on_the_real_engine` | 21078df |
| L-5 | S8 (found writing it; the boot spike named it) | the inbound chat job, the notification forwarder, the broadcast command and the bot-config token check built `new TelegramApiService($token)` instead of resolving `TelegramApiFactory`, so their sends went to the real Bot API address | `ProcessTelegramChatMessageTest`, `NotificationForwarderFactoryTest`, `BroadcastTelegramMessageFactoryTest`, `BotConfigControllerFactoryTest` (telegram-integration-backend) | 6dfbe40 (telegram-integration-backend) |
| L-6 | reconciliation (T080), SC-003 "wherever in the request it died" | a request whose process died after creating it and before asking any contributor had nothing for `continueRequest()` to resume; each recovery returned without writing, so the request stayed `in_progress` for `M + 1` lease lapses, and the bound stop then found no task budget to end (it read it from a contributor) | `ConsensusFinishRecoveryTest::a_process_that_dies_before_asking_any_contributor_ends_the_request_at_its_first_recovery` (R1k; red: `the first recovery ends the request; it does not wait for the bound`, `'failed'` expected, `'in_progress'` actual) | T080 (`ConsensusService::continueRequest()` ends such a request at once through `endUnanswered()`; `requestTaskBudgetId()` finds its task) |
| L-7 | S10 on the final gate (about 1 run in 3 failed with `product_ms clamped` in the web worker's log) | an effect-free tool call that was interrupted (its worker died inside it, or between opening its action and recording the call) left its action `in_progress`; nothing closed it until the run ended, when `flushUnfinishedActions()` closed it at that moment, so the downtime counted as tool time and the tool and model time together exceeded the run's total. Spec 134's G4 fix covered the lost model call, the outcome-unknown tool and the reused helper result, not this one | `InterruptedActionDurationTest::r4d_an_effect_free_tool_run_again_leaves_no_action_counting_the_downtime` (2 data sets; red: `the run's tool time does not include the ten minutes it was down`, `600000` is not less than `300000`) | T081 (`RunResumer::closeLostToolActions()`, called from `applyOutcomeUnknown()`: the open tool actions of the step being finished end at the run's last sign of life, except those of calls resolved from their own record) |

A second test-side fault: `S11-bound` failed in about 2 of 8 runs because the backend's own five-second `NodeDiscovery` job
(dispatched every ten seconds) occupies the single `default` worker, so a recovery job waited longer than the shortened
ten-second lease and the next mint superseded it (`finish_attempts` 4 to 8, two kills instead of three). It now runs two
workers on the `default` queue and kills both. The product behaviour (a recovery is minted per lapsed lease) is the design's;
at shipped timing the lease is 300 s. No assertion was weakened.

A test-side fault, not a product defect: S5 failed in about 3 of 12 runs because the run's own progress status
message also carries a keyboard and the test picked the prompt by keyboard alone. It now selects by keyboard and
question text. No assertion was weakened.

## Repeatability (SC-007)

**Rehearsal by the implementer (T075, 2026-12-02).** From a fresh shell, only the header command and the quickstart
were used to re-run `HarnessSelfTest` and `CancelledAfterWorkerDeathTest` (S0 and S12), and the outcome was compared
with this record. See the comparison below. The implementer wrote the checks, so this rehearsal does not satisfy
SC-007.

| Walked | Command or steps | Result |
|---|---|---|
| Automated | the header command with `-- --filter='HarnessSelfTest\|CancelledAfterWorkerDeathTest'`, strict, `COMPOSER_PROCESS_TIMEOUT=0`, foreground | OK, 2 tests, 43 assertions, 1 min 7 s; the real-database report said Executed 2, Skipped 0. Outcome file `20261202T233055Z-79c7624.json` |
| S0 `harness` | compared with the record (S0, 13.0 s, passed) | passed, 11.9 s: the same outcome |
| S12 `G5` | compared with row G5 (46.1 s, passed) | passed, 45.1 s: the same outcome |
| O1 | the written steps run on this machine's dev install (`test-laravel`) | steps 1 and 2 worked: the connection is `database` and `retry_after` is 90. Step 3 failed: `llm-client.resume.stream_job_timeout_seconds` does not exist, because that install's vendored copy of the package predates this feature. The checklist gave no hint, so step 3 now says what that error means and what to do. No other missing context found |
| X1 | the written steps read against the header command and the quickstart | each step has its command and an observable result; the prerequisites (Docker, `posix`, `pcntl`) are listed with how to check. Nothing further needed |

**X1 (a maintainer who did not write the checks, re-running the automated set from the header command and the
quickstart alone and comparing each outcome).**

| Step | Date | By | Outcome | Reason |
|---|---|---|---|---|
| X1 | not run | no one | not_yet_exercised | no one other than the implementer has run it; it needs a second maintainer with Docker, `posix` and `pcntl` and about 50 minutes |

SC-007 is recorded as **not yet met** until X1 is performed by someone other than the implementer.
