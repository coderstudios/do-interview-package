# Changelog

What changed in each version of the package, and what a host must do to upgrade.

While the version starts with `0.`, a new `0.x` may change what a host must do. Each entry below says how. Pin to a tag, such as `^0.2`.

## Unreleased

Fixes from the voice trials of 15 and 16 December, and from a three-minute practice on 22 December that ran out of time before the interviewer closed. Nothing for a host to set: the new environment values (`DO_INTERVIEW_SESSION_WARN_SECONDS`, `DO_INTERVIEW_SESSION_CLOSE_SECONDS`, `DO_INTERVIEW_SESSION_TIME_CHECKS`) have defaults. A host that published the session or spike view, or the config, should compare it with the package's. A host with its own tuned interviewer prompt should make the changes in "Changed" to it.

### Added

- **Notes that tell the interviewer how the time is going, so that it closes before the limit** (`Sessions\TimeNotes`). The interviewer has no clock, so the page sends it: the session's real length at the start; silent time checks at half and three quarters of the way (`DO_INTERVIEW_SESSION_TIME_CHECKS`, default on); a silent wind-down, to let the candidate finish, ask nothing new and close (`DO_INTERVIEW_SESSION_WARN_SECONDS`, default 60, and a tenth of the session when that is longer); and an order to say a short closing now (`DO_INTERVIEW_SESSION_CLOSE_SECONDS`, default 20), sent as an instruction so that a closing is said even when the candidate is still talking. At the limit the page waits up to 10 seconds for the voice provider to confirm the close, so the closing words are not cut off. The spike does the same. A host that published the session or spike view must publish it again to get it. See the README, "Time running out".
  - Before 22 December this was one silent note at 60 seconds (`Sessions\TimeWarning`, `warning` in Start's answer and in the views). That class is gone: the views are given `$timeNotes`, and Start's answer has `time_notes` (`opening`, and `notes` with `seconds_before_end`, `kind` and `message`). A host that published a view after 15 December must publish it again, or it will fail on the missing `$warning`.
  - The order to close uses `session.instructions.append`, which this package had not sent before. It has not yet run against the real API: listen to one session run to its limit before relying on it.
- **Rules that keep the interview on track**, appended after the host's interviewer prompt and the safeguarding rules, so no template can drop them: hold the interview in the scenario's language and decline a switch; answer something unrelated once, briefly, and after two in a row answer no more; never claim experiences or feelings; never offer an example answer. See the README, "Scenarios and prompts belong to the host".
- **A scenario may name its `language`** (default `"British English"`). The interview is held in it and the questions are written in it; the feedback stays in British English. `InterviewBrief` has a new `language` property, last in its constructor, and `toArray()` includes it. A brief stored without one reads as British English.
- **Two more rules in the interviewer's appended instructions:** a nervous or flustered candidate is met with calm ("Take your time", an offer to repeat the question or come back to it), never laughter or praise; and a question about the organisation, the job or the course is answered only from the instructions, never with made-up details.
- **The feedback reads a joined-up transcript.** Interviewer turns that are only "mm-hmm", "yeah", "okay" and the like (`do-interview.debrief.acknowledgements`) are left out, the person's answer on either side of one is joined back into a single turn, broken sound tags and stranded full stops are repaired, and the person's sounds ("[laugh]", "[cry]") are shown to the model, which is told never to quote or score them, while the quote check and the counts read only the words. This is a copy made for the feedback; the stored transcript is unchanged. Nothing for a host to do. See the README, "Feedback".

### Changed

- The example interviewer prompt (`prompts/gpt-live/interviewer.blade.php`) has GPT-Live's "Backchannel policy", "Interruption policy" and "Delegation policy" sections. The interviewer stays quiet while the person speaks, acknowledges only with neutral words, never praises an answer or laughs at a slip, asks at most one follow-up, and paces itself to the length: about the minutes, less 40 seconds for the opening and the closing, divided by the questions for each. With under a minute a question it holds back follow-ups. It is told that it has no clock, that notes about the time will arrive and are to be acted on over its other pacing rules, and to give a short closing with no "do you have a question?" when a note says time is short. A host with its own tuned prompt should make the same changes to it: GPT-Live has no session setting for any of this.
- The example interviewer prompt also tells the interviewer to wait until the candidate has finished before replying, and not to answer a thank-you still being said.
- The scenario boundary "stay in role" now renders as "Stay in role as the interviewer." alone: what to do with unrelated requests is in the always-appended rules.

## 0.2.0 (15 December 2026)

The whole pipeline for one person: intake, the questions, the spoken interview, the transcript, feedback, and deletion on a date. 0.1 was a five-minute voice test from a fixed scenario with nothing stored.

Most of this has only been tested with fake drivers and faked HTTP. See "Known gaps" in the README before you rely on it.

### Upgrading from 0.1

A host on 0.1 runs the spike (`/interview-spike`). The spike still works, but it now needs more from the host.

1. **Change the version in `composer.json` to `^0.2`.** `^0.1` does not take 0.2.
2. **Run `php artisan migrate`.** The package now has nine tables, prefixed `iv_`. Starting a session fails without them.
3. **Keep Laravel's scheduler running.** The package schedules four commands by itself (README, "The scheduler"). They stop sessions at their time limit, pick up lost jobs and delete content on time.
4. **Decide on the queue.** The package now queues jobs (README, "The queue worker"). With the `sync` driver the scheduled commands do the work instead, within about a minute. With any other driver, run a worker and set the connection's `retry_after` above 840 seconds.
5. **Decide on feedback. It is on by default, and it costs money.** After every session, the spike's included, a report is written by Claude. Set `ANTHROPIC_API_KEY`, with a spending cap on its workspace, or set `DO_INTERVIEW_DEBRIEF=false` to write none. With neither, every report is marked `failed` and nothing is spent.
6. **Allow a WebSocket out to the voice provider** on port 443. The server uses one to end a session.
7. **If you published the config,** compare it with the package's. It needs the `claude` block under `providers` (without it Claude's key is never read) and the profile entries as they are now. In 0.1 the profile named the `claude` driver outright, so `DO_INTERVIEW_REASONING_DRIVER=fake` does not reach a config published then.
8. **If you published the views,** publish the spike's page again. The new page tells the server when a session ends and posts the transcript as it is spoken. An old copy does neither: its sessions stay open on the server until their time limit, and there is no transcript to write feedback from.
9. **If you wrote your own voice driver,** add `endSession(string $providerSessionId): void` to it. `VoiceCapabilities` has a new optional `dataChannel`: the label of the data channel the page must open.
10. **If you wrote your own scenarios,** check that every rubric entry has a `tag`. A scenario with an entry that has none no longer loads.
11. **Tell your users what changed** in your privacy page: the transcript of a session is now stored on your server, a report is written from it by an AI service, and both are deleted 24 hours after the session ends (`DO_INTERVIEW_RETENTION_UNSAVED_HOURS`). A bare record of each session stays: who, when, how long and how it ended.

What a person on the spike will notice:

- A session is ended by the server about 15 seconds after its time limit if the page has not ended it.
- Starting a second session ends the first, with the end reason `replaced`.
- After a session, the page links to feedback on it. The feedback and the transcript say "deleted" after 24 hours.

The new pages (intake onwards) are off until you set `DO_INTERVIEW_ROUTES=true`. Before you do:

- Put your own checks on their route group (README, "The pipeline's routes").
- **Bind a `SessionGate`** in a service provider (README, "The session gate"). Until you do, the pages refuse everyone: the intake form comes back with "Interviews are not available here yet." The spike asks no gate and is not affected.
- Listen for the session events if a credit or an allowance of yours depends on how a session ended (README, "The session events").

### Added

- **A record of every session** in the host's database (`iv_sessions`), written before the provider is asked, so a start that fails is recorded too. It holds no content.
- **A stop from the server.** A session ends at its deadline whatever the page is doing: a delayed job, and a scheduled command (`do-interview:end-overdue`) as the backstop. The provider's own session is closed over its WebSocket, and the page's word that a session ended is checked the same way.
- **The transcript, saved as the interview happens** (`iv_transcript_turns`). The page posts the turns; the provider keeps none.
- **A contract for written answers from a model** (`ReasoningProvider`), with a Claude driver that holds the answer to a JSON schema, and a fake driver. What a person typed or said is sent apart from the instructions, and the engine's rules are added after the host's prompt.
- **A record of every AI call** (`iv_provider_runs`): the stage, the model, the time, the tokens and an estimated cost. No content.
- **Feedback** (`iv_debriefs`): a report that scores each answer against the scenario's rubric, with a quote from the person for each. Every quote is checked against the transcript, and one the person did not say is never shown. Pace and filler words are counted in code.
- **Intake**: a form for the organisation, the role, the advert, the CV and a worry, as pasted text (`iv_interviews`), with a record of what the person agreed to (`iv_consents`).
- **The brief** (`iv_briefs`): a model writes the interview's questions from what was pasted, the answer is checked in code, and an interview falls back to the scenario's own questions when no usable brief can be had.
- **The interview's own page**, for a phone: one tap to start, the time left, a caption, and an end that leads to the feedback. Leaving the page ends the interview.
- **Deleting content on time**: 24 hours after the last session, or 90 days if the person asked to save the interview. The scheduled command `do-interview:prune` does it. There is a "delete now" control on the pages, and a call for the host to make when it deletes an account (`ContentRemover::removeForUser()`). A bare record stays.
- **An audio download**, off by default (`DO_INTERVIEW_AUDIO_DOWNLOAD`): the recording is made in the browser and never reaches the server.
- **Research**, off by default (`DO_INTERVIEW_RESEARCH`): a web search for the organisation and the role before the questions are written, with the pages it used shown to the person (`iv_research_packs`).
- **The pipeline's route group**, off by default (`DO_INTERVIEW_ROUTES`), with its prefix and middleware from config.
- **Two gate abilities** a host can define for itself: `do-interview.view` and `do-interview.manage`.
- **The session gate** (`SessionGate`): the host says who may have an interview and for how long, and holds what it costs in `reserve()`. It is asked at intake, on the session page and at Start. What it grants sets the interview's length and the session's. With no gate bound, `DenyAllGate` refuses everyone. `DevelopmentGate` is for local work and tests, and refuses in production.
- **Five events**: `SessionStarted`, `SessionCompleted`, `SessionAbandoned`, `DebriefReady` and `DebriefFailed`. Each session fires exactly one of completed or abandoned, after the database has committed, with the end reason, the seconds used and an estimate of the voice provider's cost.
- **A new end reason, `refused`**: the gate would not reserve the session, so the provider was never asked.
- **`MonthlyAllowanceGate`**, a gate for a free edition that a host may bind instead of writing one: a number of sessions for each person in a calendar month (`DO_INTERVIEW_FREE_SESSIONS`), and a monthly budget for the whole site checked against the estimates in `iv_provider_runs` (`DO_INTERVIEW_FREE_BUDGET`, in US dollars). Neither has a default, and the gate refuses everyone until both are set. A session that never got going is given back. New table `iv_allowance_usage`: run `php artisan migrate`. See the README, "The monthly allowance gate".
- **A "Powered by" line** under the intake form and the feedback, off by default (`DO_INTERVIEW_POWERED_BY`, `_LABEL`, `_URL`). Its link sends no referrer and nothing about the person. A host that published the intake or feedback view must publish them again to get it.
- **CV upload**, off by default (`DO_INTERVIEW_CV_UPLOAD=true`): a person can upload their CV as a PDF or a Word file (.docx). Only the text is kept; the file is never stored. A scan gets a plain "paste it instead". Each file is read in a separate PHP process with a time limit and a memory limit. A host that switches it on needs `proc_open`, a command-line `php`, and for PDF `composer require smalot/pdfparser` (LGPL-3.0; versions before 2.15 are refused). See the README, "CV upload".
- **A cost report**: `php artisan do-interview:costs` prints the average and the worst cost of an interview, by stage, by profile and by month, from `iv_provider_runs`. `CostReporter` gives a host the same figures in code, with each interview's cost by its id. Nothing to set up: it is run by hand.
- **Example content**: a general `job-interview` scenario, and example prompts for the brief, the feedback and research.
- **A local app that runs the whole pipeline** with `composer serve`, including a sign-in for local use only.

### Changed

- `VoiceProvider` has a new method, `endSession()`.
- `InterviewBrief` rejects a rubric entry with no `tag`, and has `toArray()`.
- The spike's page reports the end of its session, posts its transcript and links to the feedback. It has four new routes under its own prefix.
- The fake voice driver's data channel is named `events`.
- The package now needs `illuminate/console`, `illuminate/database`, `illuminate/queue`, `illuminate/validation` and `symfony/process`. Every Laravel 13 app already has them.
- The package conflicts with `smalot/pdfparser` before 2.15.0. A host that already has an older one must update it.
- The intake form says "what you give us here" where it said "what you paste here", so the wording holds whether a CV is pasted or uploaded. `DO_INTERVIEW_CONSENT_VERSION` is unchanged, since no version with the older wording was released.

### Not in this version

- A gate that takes money or holds credits. A host writes that one.
- A list of a person's past interviews.
- A step that shows a person the text read from their uploaded CV before it is used.
- Reading scanned CVs (no text recognition), older Word files (.doc), or anything but PDF and .docx.

## 0.1.1 (24 November 2026)

- The package's example scenario and prompt are always searched last, after the host's own content, however the config was published. `DO_INTERVIEW_CONTENT_EXAMPLES=false` turns the examples off.

## 0.1.0 (24 November 2026)

- The first version: a five-minute spoken interview from a fixed scenario (the spike), to judge the voice. A voice contract with a GPT-Live driver and a fake one, the `InterviewBrief`, and the lookup of a host's scenarios and prompts.
