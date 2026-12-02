# Person checklist: web screens, the operator check and repeatability

These checks need a browser, a screen reader or a second maintainer, so no automated test can do them. The
automated real-process suite in this directory covers everything that can be driven without a person; its outcomes
are in `VERIFICATION-RECORD.md`. The bot steps are in
`telegram-integration/telegram-integration-backend/tests/Live/BOT-CHECKLIST.md`.

**Never paste a token, a password or a full webhook address into this file.**

No step in this file runs a migration, a seeder or any schema command. The dev install must already be migrated by
its owner. After a run, fill the outcome line of each section and copy it into the record.

## Common setup

- Dev install at the commit under test, already migrated by the owner, with a model server assigned to the
  inference role (the model setup screen shows it as ready).
- Queue workers running on `default`, `http` and `delegation-batches`, and cron running
  `php artisan schedule:run` every minute (see the README's "Running the workers").
- Screens used below are under `/clarion-app/llm-client/`: `conversations`, `conversations/:id`, `runs` and
  `runs/:id`.
- A model that follows instructions to use a question tool. Tell it plainly what to ask.

---

### W1: Web question as numbered plain text (C130-1)

**Prerequisites**: common setup; a web conversation open.
**Env**: none

| # | Do | Expected |
|---|---|---|
| 1 | Send: "Ask me which of red, green or blue I prefer, using a question." | A question form appears in the conversation. The choices read `1. red`, `2. green`, `3. blue` (number, full stop, text), as plain text with no stray markup characters. A last choice "Answer with something else" is also offered |
| 2 | Choose `2. green` and submit | The form turns to "Answered: 2. green" and its choices are disabled |
| 3 | Wait for the agent's next message | It arrives once and refers to green, not red or blue |

**Outcome**: Date ____ · Person ____ · passed / failed (what differed) / could not be exercised (what was missing)

---

### W2: Run diagram shows the waiting question (C130-5)

**Prerequisites**: common setup.
**Env**: none

| # | Do | Expected |
|---|---|---|
| 1 | In a web conversation send: "Ask me to pick red, green or blue using a question." Do not answer | A question form appears and stays pending |
| 2 | Open `runs` and open the run for that conversation | The run diagram opens. The header carries the badge "Waiting for you" |
| 3 | Find the `ask_user` action in the diagram | Its status reads "Waiting for your answer" |
| 4 | Go back to the conversation and answer the question | The form turns to "Answered: ..." |
| 5 | Reload the run diagram | The `ask_user` action's status is no longer "Waiting for your answer". Opening the action shows the question text, the three choices, your answer and the wait it caused |
| 6 | Look at the header after the run finishes | The "Waiting for you" badge is gone. It appears only while a question is pending |

**Outcome**: Date ____ · Person ____ · passed / failed (what differed) / could not be exercised (what was missing)

---

### W3: Two browsers, one user (C131-3)

**Prerequisites**: common setup; two browsers (or one normal window and one private window) signed in as the same
user; a bot linked to that user if you want the Telegram half (step 6).
**Env**: none

| # | Do | Expected |
|---|---|---|
| 1 | In browser A open a conversation and send: "Ask me to pick red, green or blue using a question." | The question form appears in A |
| 2 | In browser B open the same conversation | The same pending form is shown |
| 3 | In A choose `1. red` and submit | A shows "Answered: 1. red" |
| 4 | Watch B without reloading | Within a few seconds B's form changes to resolved ("Answered: 1. red") and its choices are disabled. No reload was needed |
| 5 | In B try to submit anyway (if it still lets you) | A message says the question was already answered; nothing else is sent |
| 6 | Only if a bot is linked and the conversation is on Telegram: look at the chat | The question message was edited: buttons removed, "Answered: 1. red" shown |

**Outcome**: Date ____ · Person ____ · passed / failed (what differed) / could not be exercised (what was missing)

---

### W4: Keyboard and screen reader (C131-5)

**Prerequisites**: common setup; a pending question on screen (as W1 step 1); a screen reader (for example NVDA with
Firefox, or VoiceOver with Safari).
**Env**: none

| # | Do | Expected |
|---|---|---|
| 1 | Without the mouse, press Tab until focus reaches the first choice | A visible focus ring is on the first radio button (single choice) or checkbox (several choices) |
| 2 | Press the arrow keys (radios) or Tab then Space (checkboxes) | Focus and the selection move between choices in order; each choice shows its number |
| 3 | With a choice selected, Tab to the submit button and press Enter | The answer is sent; the form turns to "Answered: ..." |
| 4 | Start a fresh pending question. With the screen reader on, move into the choices | The reader announces the group by the question text (for example "Which of red, green or blue do you prefer, group"), then each choice as its number and text with its state, for example "1. red, radio button, 1 of 4, not checked" |
| 5 | Submit with nothing selected | The reader announces the alert "Choose an option or type an answer." and the keyboard focus stays in the form |
| 6 | Answer the question | The reader announces the resolved line "Answered: ..." |

**Outcome**: Date ____ · Person ____ · Browser and reader ____ · passed / failed (what differed) / could not be exercised (what was missing)

---

### W5: Expiry seen live on the web (C132-3)

**Prerequisites**: common setup; the queue worker and the broadcaster running; cron running every minute.
**Env**: `LLM_CLIENT_QUESTION_MIN_EXPIRY_MINUTES=1` in the install's `.env`, then restart every queue worker. To
revert: delete the line and restart every queue worker; confirm with
`php artisan config:show llm-client.agent_questions.min_expiry_minutes` (it prints 60 again once the config cache is
cleared).

| # | Do | Expected |
|---|---|---|
| 1 | In a web conversation send: "Ask me to pick red, green or blue using a question. If I do not answer within one minute, proceed on the assumption that I chose red." | The question form appears and stays pending |
| 2 | Leave the screen open and do not touch it. Wait up to three minutes | Without a reload, a notice appears that the question expired and names the assumption, and the form turns resolved ("Expired — the agent continued on its stated assumption.") |
| 3 | Wait for the agent's next message | It continues on the stated assumption, once |

**Outcome**: Date ____ · Person ____ · passed / failed (what differed) / could not be exercised (what was missing)

---

### W6: Limits panel, ceiling prompt and run badges (C133-2)

**Prerequisites**: common setup; a request that takes several steps (for example "Look up the weather in three
cities, one at a time, and summarise").
**Env**: none

| # | Do | Expected |
|---|---|---|
| 1 | In a web conversation open "Limits", set "Step limit" to 3, and send the multi-step request | The conversation's limits panel (heading "Limits") shows the step bar |
| 2 | Watch the panel while the reply streams | The "N of 3 steps" line and the bar move as steps complete, without a reload |
| 3 | When the third step is used | The panel reads "Paused at budget ceiling — awaiting your decision" and a prompt appears with three choices: "Continue with more allowance (...)", "Accept what has been done" and "Stop". Selecting the first shows "Additional steps" and "Additional spend" fields |
| 4 | Open `runs` | The run's row carries the badge "Paused at budget ceiling" |
| 5 | Open the run | The run header carries the same badge |
| 6 | Back in the conversation, choose "Continue with more allowance" and submit | The panel returns to "Running", the task continues, and the badge is gone once it finishes |
| 7 | Repeat steps 1 to 3 and choose "Stop" | The panel reads "Stopped at budget ceiling"; `runs` shows "Stopped at budget ceiling" |

**Outcome**: Date ____ · Person ____ · passed / failed (what differed) / could not be exercised (what was missing)

---

### O1: The queue retry window against the stream timeout (C134-6)

**Prerequisites**: shell access to the install; the install's README section "Running the workers" open
(`llm-client/README.md`).
**Env**: none. This check only reads configuration.

| # | Do | Expected |
|---|---|---|
| 1 | Read which queue connection your workers use (`php artisan config:show queue.default`, or the `--connection` your supervisor passes) | A connection name, for example `database` |
| 2 | Run `php artisan config:show queue.connections.<conn>.retry_after`, replacing `<conn>` with that name | A number of seconds |
| 3 | Run `php artisan config:show llm-client.resume.stream_job_timeout_seconds` | A number of seconds (600 unless `LLM_CLIENT_RESUME_STREAM_JOB_TIMEOUT_SECONDS` is set). If it prints "Configuration file or key ... does not exist", the install is running a copy of the package older than this feature: update the package, clear the config cache and repeat |
| 4 | Compare the two numbers | The step 2 number is larger than the step 3 number. If it is not, raise `retry_after` (or lower the timeout), restart the workers and repeat from step 2 |
| 5 | Check the README section lists a worker for `http`, at least two for `delegation-batches`, and one for `default` and `sequence-runs`, and a `schedule:run` cron line; compare with what your install runs | Every queue the README names has a worker on your install, and the cron line is present |

**Outcome**: Date ____ · Person ____ · retry_after ____ · stream timeout ____ · passed / failed (what differed) / could not be exercised (what was missing)

---

### X1: Repeat the automated set (SC-007)

This one is for a maintainer who did not write the checks. Use only the repository, the header command of
`VERIFICATION-RECORD.md` and `specs/136-live-verify-long-tasks/quickstart.md`.

**Prerequisites**: Docker running (the harness starts a throwaway MariaDB); the PHP `posix` and `pcntl`
extensions (`php -m` lists both); the `llm-client` dependencies installed; about 50 minutes for the whole set (the
15-minute outage situation dominates).
**Env**: none. The harness creates and drops its own database; never run a migration or seeder yourself.

| # | Do | Expected |
|---|---|---|
| 1 | Open `VERIFICATION-RECORD.md` and copy the header command | One line starting with `LLM_CLIENT_REAL_DB_STRICT=1` |
| 2 | Run it from `llm-client/`, in the foreground, with no output limit on the shell | The run ends with "OK" and a count of tests and assertions, and no skipped test |
| 3 | Open the newest file in `tests/RealProcess/outcomes/` (or read the table printed at the end) | One entry per situation (S0 to S12 and their variants) with an outcome and timing |
| 4 | Compare each situation's outcome with the record's row for the id named in its `checks` list | The same outcome (`passed`) for every situation. Timings differ by machine; the bound each situation asserts is its own |
| 5 | Note any situation whose outcome differs, or that could not start (name the missing prerequisite) | Either none, or each one listed with its reason |

**Outcome**: Date ____ · Person ____ · Machine ____ · same outcome per situation / differed (which, and what) / could not be exercised (what was missing)
