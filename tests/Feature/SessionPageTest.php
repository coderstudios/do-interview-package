<?php

use CoderStudios\DoInterview\Brief\BriefSource;
use CoderStudios\DoInterview\Brief\InterviewBrief;
use CoderStudios\DoInterview\Content\ContentRepository;
use CoderStudios\DoInterview\Contracts\VoiceProvider;
use CoderStudios\DoInterview\Debriefs\DebriefStatus;
use CoderStudios\DoInterview\Jobs\EndSessionAtDeadline;
use CoderStudios\DoInterview\Models\Brief;
use CoderStudios\DoInterview\Models\Debrief;
use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Models\TranscriptTurn;
use CoderStudios\DoInterview\Reasoning\ReasoningManager;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Sessions\SessionAllowance;
use CoderStudios\DoInterview\Sessions\TimeNotes;
use CoderStudios\DoInterview\Voice\Drivers\FakeVoiceDriver;
use CoderStudios\DoInterview\Voice\Drivers\OpenAiLiveDriver;
use CoderStudios\DoInterview\Voice\VoiceManager;
use CoderStudios\DoInterview\Voice\VoiceProviderException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

const SESSION_OFFER = "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\n";

function sessionUser(int $id = 42): User
{
    return (new User)->forceFill(['id' => $id]);
}

/**
 * An interview whose brief is written: three questions made from a CV, for six minutes.
 *
 * @param  array<string, mixed>  $overrides
 */
function readyInterview(array $overrides = []): Interview
{
    $interview = Interview::query()->create($overrides + [
        'user_id' => '42',
        'scenario' => 'job-interview',
        'organisation' => 'Northfield Engineering',
        'role' => 'Engineering Technician apprenticeship',
        'advert' => 'Apprentice technician wanted.',
        'cv' => 'I led a team of four on the canal restoration project.',
        'minutes' => 6,
        'status' => 'ready',
        'host_reference' => 'order-7',
    ]);

    $seed = app(ContentRepository::class)->scenario('job-interview');
    Brief::query()->create([
        'interview_id' => $interview->id,
        'brief' => (new InterviewBrief(
            scenario: $seed->scenario,
            organisation: 'Northfield Engineering',
            role: 'Engineering Technician apprenticeship',
            persona: ['name' => 'Priya', 'style' => 'warm and direct'],
            disclosure: $seed->disclosure,
            durationMinutes: 6,
            questions: array_map(fn (int $i) => ['id' => "q{$i}", 'text' => "Question {$i} about the canal restoration project?", 'probes' => ['What was your part?'], 'rubric_tags' => ['evidence']], [1, 2, 3]),
            rubric: $seed->rubric,
            boundaries: $seed->boundaries,
        ))->toArray(),
        'version' => InterviewBrief::VERSION,
        'source' => BriefSource::Generated,
    ]);

    return $interview;
}

beforeEach(function () {
    $this->voice = new FakeVoiceDriver;
    $this->app->instance(VoiceProvider::class, $this->voice);
    config()->set('do-interview.profiles.default.brief.driver', 'fake');
    config()->set('do-interview.profiles.default.debrief.driver', 'fake');
    $this->reasoning = app(ReasoningManager::class)->driver('fake');
    $this->withoutMiddleware(ValidateCsrfToken::class);
    $this->freezeSecond();
});

describe('the session page', function () {
    it('shows what the person needs before they start, and nothing a developer would', function () {
        $interview = readyInterview();

        $page = $this->actingAs(sessionUser())->get("/interviews/{$interview->id}/session")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->getContent();

        expect($page)
            ->toContain('data-state="ready"')
            ->toContain('Engineering Technician apprenticeship, Northfield Engineering')
            // The AI disclosure, before the start and while it runs.
            ->toContain('Priya, your interviewer, is an AI and not a person.')
            ->toContain('You are talking to an AI interviewer, for practice.')
            ->toContain('There are 3 questions, and the interview lasts up to 6 minutes.')
            ->toContain('Use headphones if you can')
            ->toContain('The interview ends if you switch to another app or tab, or lock your screen.')
            // It starts from a tap, and there is a clear timer and a way to end.
            ->toContain('<button type="button" id="start">Start the interview</button>')
            ->toContain('id="end" disabled>End the interview</button>')
            ->toContain('<p class="timer" id="timer" role="timer" aria-live="off">6:00</p>')
            ->toContain('<audio id="remote" autoplay playsinline></audio>')
            ->toContain('const START_URL = '.json_encode(route('do-interview.interviews.session.start', ['interview' => $interview->id])))
            // The events channel is the driver's, named by the server.
            ->toContain('const DATA_CHANNEL = "events";')
            ->toContain('let secondsAllowed = 360;')
            ->toContain(route('do-interview.interviews.show', ['interview' => $interview->id]));

        // No event log, no price, no questions, no pasted text, and no vendor's name.
        expect(strtolower($page))
            ->not->toContain('event log')->not->toContain('$0')->not->toContain('price')->not->toContain('download')
            ->not->toContain('canal')->not->toContain('question 1')
            ->not->toContain('openai')->not->toContain('oai-')->not->toContain('gpt')->not->toContain('claude')->not->toContain('anthropic');
    });

    it('sends the interviewer its notes about the time, each once, the order to close as an instruction', function () {
        $page = $this->actingAs(sessionUser())->get('/interviews/'.readyInterview()->id.'/session')->getContent(); // six minutes

        expect($page)
            ->toContain('let timeNotes = '.json_encode(TimeNotes::forSession(360)->toArray(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT).';')
            // Silent context, except the order to close, which the interviewer must act on.
            ->toContain("const NOTE_EVENTS = { context: 'session.thinking.append', instruction: 'session.instructions.append' };")
            // Each once and in order; after a stall only the latest is sent.
            ->toContain('while (notesSent < timeNotes.notes.length && left <= timeNotes.notes[notesSent].seconds_before_end) due = timeNotes.notes[notesSent++];')
            ->toContain('if (due && left > 0) send({ type: NOTE_EVENTS[due.kind] || NOTE_EVENTS.context, delegation_id: null, content: due.message });')
            // The session's real length goes with the note that starts the interview.
            ->toContain("Begin the interview now with your greeting and the disclosure. ' + timeNotes.opening });")
            // Start sends the notes for the length the gate grants then.
            ->toContain('if (body.time_notes && Array.isArray(body.time_notes.notes)) timeNotes = body.time_notes;');
    });

    it('sends no wind-down in a session no longer than its lead time, or when it is switched off', function (int $lead) {
        config()->set('do-interview.session.warn_seconds_before_end', $lead);
        $interview = readyInterview(); // six minutes
        $this->actingAs(sessionUser());

        expect($this->get("/interviews/{$interview->id}/session")->getContent())
            ->toContain('let timeNotes = {')
            ->not->toContain('Do not ask another main question');
        $notes = $this->postJson("/interviews/{$interview->id}/session", ['sdp' => SESSION_OFFER])->assertCreated()->json('time_notes.notes');

        // The order to close is still sent.
        expect(implode(' ', array_column($notes, 'message')))->not->toContain('Do not ask another main question')
            ->and(end($notes))->toMatchArray(['seconds_before_end' => 20, 'kind' => 'instruction']);
    })->with(['as long as the session' => [360], 'longer' => [600], 'off' => [0]]);

    it('lets the interviewer finish its closing at the time limit, within ten seconds', function () {
        $page = $this->actingAs(sessionUser())->get('/interviews/'.readyInterview()->id.'/session')->getContent();

        // The service lets a reply under way finish and then confirms the close, which ends the
        // page. Only if no confirmation comes is the connection cut, ten seconds on.
        expect($page)
            ->toContain('const CLOSE_WAIT_MS = 10000;')
            ->toContain("hardStop = setTimeout(() => finish('time_limit'), CLOSE_WAIT_MS);")
            ->toContain("case 'session.closed':");
        expect(10)->toBeLessThan(config('do-interview.stop.grace_seconds'));
    });

    it('reads the times of the notes from the environment: a minute and twenty seconds unless they are set', function () {
        $config = fn () => (require __DIR__.'/../../config/do-interview.php')['session'];

        expect($config())->toMatchArray(['warn_seconds_before_end' => 60, 'close_seconds_before_end' => 20, 'time_checks' => true]);

        putenv('DO_INTERVIEW_SESSION_WARN_SECONDS=45');
        putenv('DO_INTERVIEW_SESSION_CLOSE_SECONDS=15');
        putenv('DO_INTERVIEW_SESSION_TIME_CHECKS=false');
        try {
            expect($config())->toMatchArray(['warn_seconds_before_end' => 45, 'close_seconds_before_end' => 15, 'time_checks' => false]);
        } finally {
            putenv('DO_INTERVIEW_SESSION_WARN_SECONDS');
            putenv('DO_INTERVIEW_SESSION_CLOSE_SECONDS');
            putenv('DO_INTERVIEW_SESSION_TIME_CHECKS');
        }
    });

    it('handles the phone cases in the page: a refused or missing microphone, a wake lock, and a page that goes into the background', function () {
        $page = $this->actingAs(sessionUser())->get('/interviews/'.readyInterview()->id.'/session')->getContent();

        expect($page)
            ->toContain('The microphone is blocked. Allow the microphone for this site')
            ->toContain('No microphone was found.')
            ->toContain("This browser can't run a spoken interview on this page.")
            ->toContain("navigator.wakeLock.request('screen')")
            ->toContain("document.addEventListener('visibilitychange'")
            ->toContain("window.addEventListener('pagehide', leave)")
            ->toContain("finish('background', true)")
            ->toContain('window.location.assign(to)');
    });

    it('records nothing and offers no download unless the host switches it on', function () {
        expect(config('do-interview.audio.download'))->toBeFalse();
        $interview = readyInterview();

        $page = $this->actingAs(sessionUser())->get("/interviews/{$interview->id}/session")->assertOk()->getContent();

        expect($page)
            ->toContain('const tape = null;')
            ->not->toContain('MediaRecorder')
            ->not->toContain('AudioContext')
            ->not->toContain('createObjectURL');
        expect(strtolower($page))->not->toContain('recording')->not->toContain('download');
    });

    it('reads the audio switch from the environment, off unless it is set', function () {
        $config = fn () => (require __DIR__.'/../../config/do-interview.php')['audio'];

        expect($config())->toBe(['download' => false]);

        putenv('DO_INTERVIEW_AUDIO_DOWNLOAD=true');
        try {
            expect($config())->toBe(['download' => true]);
        } finally {
            putenv('DO_INTERVIEW_AUDIO_DOWNLOAD');
        }
    });

    it('offers the audio as a download when the host switches it on, and tells the person before the start', function () {
        config()->set('do-interview.audio.download', true);
        $interview = readyInterview();

        $page = $this->actingAs(sessionUser())->get("/interviews/{$interview->id}/session")->assertOk()->getContent();

        expect($page)
            // Said before the start, with the other things to know.
            ->toContain('<li id="recording-note">When the interview ends you can download a recording of it. The recording is made in this browser and is never sent to us, and it is removed from this page once you download it or skip it.</li>')
            // A browser that can't record says so and carries on.
            ->toContain('This browser can\'t record, so there will be no recording to download. The interview itself works as normal.')
            ->toContain('No recording is being made: this browser could not record. The interview carries on as normal.')
            // Said while it runs.
            ->toContain('<p class="hint" id="recording-live" hidden></p>')
            ->toContain('Recording in this browser, for you to download at the end.')
            // The choice at the end, hidden until there is a recording.
            ->toContain('<div id="recording" hidden>')
            ->toContain('It is only in this browser and has not been sent to us. Download it now, or skip it and it is gone.')
            ->toContain('<button type="button" id="download">Download the recording</button>')
            ->toContain('<button type="button" class="secondary" id="skip">Skip</button>')
            ->toContain('The recording has been downloaded and removed from this page.')
            ->toContain('The recording has been discarded.')
            ->not->toContain('const tape = null;');

        // Hidden parts stay hidden, whatever a button's or a row's own style says.
        expect($page)->toContain('[hidden] { display: none !important; }');

        // The recorder mixes the two voices and keeps the result in the page. Nothing in it can
        // send anything anywhere.
        $recorder = Str::between($page, 'const tape = (() => {', 'const fmt =');
        expect($recorder)
            ->toContain('new MediaRecorder(mixed.stream')
            ->toContain('createMediaStreamDestination()')
            ->toContain('URL.createObjectURL(new Blob(chunks')
            ->toContain('URL.revokeObjectURL(url)')
            ->not->toContain('fetch(')
            ->not->toContain('sendBeacon')
            ->not->toContain('XMLHttpRequest')
            ->not->toContain('WebSocket')
            ->not->toContain('FormData')
            ->not->toContain('dc.send')
            ->not->toContain('http');

        // And the rest of the page sends only what it sent before: the offer, the turns as text and the end.
        expect(substr_count($page, 'fetch('))->toBe(3)
            ->and(substr_count($page, 'navigator.sendBeacon('))->toBe(2)
            ->and($page)->not->toContain('OpenAI')->not->toContain('openai')->not->toContain('GPT');
    });

    it('sends the person back to the interview\'s page when there is nothing to start', function (array $state) {
        $interview = readyInterview($state);

        $this->actingAs(sessionUser())->get("/interviews/{$interview->id}/session")
            ->assertRedirect(route('do-interview.interviews.show', ['interview' => $interview->id]));
        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => SESSION_OFFER])
            ->assertStatus(409)->assertExactJson(['message' => 'This interview is not ready to start.']);

        expect($this->voice->started)->toBe([])->and(Session::query()->count())->toBe(0);
    })->with([
        'still being prepared' => [['status' => 'preparing']],
        'failed' => [['status' => 'failed']],
        'deleted' => [['content_deleted_at' => '2026-12-01 00:00:00']],
    ]);

    it('is linked from the interview\'s page once the interview is ready', function () {
        $interview = readyInterview();

        $this->actingAs(sessionUser())->get("/interviews/{$interview->id}")
            ->assertSee('Start the interview')
            ->assertSee('href="'.route('do-interview.interviews.session', ['interview' => $interview->id]).'"', false);
    });

    it('is for the interview\'s owner only', function () {
        $interview = readyInterview();

        $this->getJson("/interviews/{$interview->id}/session")->assertUnauthorized();
        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => SESSION_OFFER])->assertUnauthorized();

        $this->actingAs(sessionUser(7));
        $this->get("/interviews/{$interview->id}/session")->assertForbidden();
        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => SESSION_OFFER])->assertForbidden();
        $this->get('/interviews/01JF0000000000000000000000/session')->assertNotFound();

        expect($this->voice->started)->toBe([])->and(Session::query()->count())->toBe(0);
    });
});

describe('starting', function () {
    it('starts a session from the interview\'s own brief, tied to the interview, for its minutes', function () {
        Queue::fake();
        $interview = readyInterview();

        $response = $this->actingAs(sessionUser())->postJson("/interviews/{$interview->id}/session", ['sdp' => SESSION_OFFER])->assertCreated();

        $session = Session::query()->sole();
        expect($session)
            ->interview_id->toBe($interview->id)
            ->user_id->toBe('42')
            ->scenario->toBe('job-interview')
            ->host_reference->toBe('order-7')
            ->seconds_allowed->toBe(360)
            ->provider->toBe('fake')
            ->and($session->isOpen())->toBeTrue()
            ->and($session->interview->is($interview))->toBeTrue()
            ->and($session->must_end_by->equalTo(now()->addSeconds(360)))->toBeTrue();

        // The interviewer is given the stored brief, not the scenario's own questions.
        expect($this->voice->started)->toHaveCount(1)
            ->and($this->voice->started[0]['brief']->toArray())->toBe($interview->brief->brief)
            ->and($this->voice->started[0]['brief']->questions[0]['text'])->toBe('Question 1 about the canal restoration project?')
            ->and($this->voice->started[0]['options']->maxSeconds)->toBe(360)
            ->and($this->voice->started[0]['options']->sdpOffer)->toBe(SESSION_OFFER)
            // No AI call is made to start: the brief is reused.
            ->and($this->reasoning->calls)->toBe([]);

        $response->assertExactJson([
            'provider' => 'fake',
            'session_id' => 'fake_1',
            'transport' => 'webrtc',
            'sdp' => "v=0\r\no=- 0 0 IN IP4 127.0.0.1\r\ns=fake\r\n",
            'max_seconds' => 360,
            'config' => ['data_channel' => 'events'],
            'id' => $session->id,
            'seconds_allowed' => 360,
            'time_notes' => TimeNotes::forSession(360)->toArray(),
            'ended_url' => route('do-interview.sessions.ended', ['session' => $session->id]),
            'turns_url' => route('do-interview.sessions.turns', ['session' => $session->id]),
            'feedback_url' => route('do-interview.feedback', ['session' => $session->id]),
        ]);

        // The server will stop it at the deadline, whatever the page does.
        Queue::assertPushed(EndSessionAtDeadline::class, fn (EndSessionAtDeadline $job) => $job->sessionId === $session->id);
    });

    it('never runs longer than the host\'s ceiling, and says so on the page', function () {
        config()->set('do-interview.session.max_seconds', 300);
        $interview = readyInterview(['minutes' => 15]);
        $this->actingAs(sessionUser());

        $this->get("/interviews/{$interview->id}/session")->assertSee('lasts up to 5 minutes')->assertSee('>5:00</p>', false);
        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => SESSION_OFFER])->assertCreated()->assertJsonPath('seconds_allowed', 300);

        expect(Session::query()->sole()->seconds_allowed)->toBe(300)
            ->and(app(SessionAllowance::class)->forInterview(readyInterview(['minutes' => 15])))->toBe(300)
            ->and(config()->set('do-interview.session.max_seconds', 1800))->toBeNull()
            ->and(app(SessionAllowance::class)->forInterview($interview))->toBe(900)
            ->and(app(SessionAllowance::class)->forInterview(readyInterview(['minutes' => 120])))->toBe(1800);
    });

    it('rejects a missing or malformed offer', function (array $body) {
        $interview = readyInterview();

        $this->actingAs(sessionUser())->postJson("/interviews/{$interview->id}/session", $body)->assertUnprocessable();

        expect($this->voice->started)->toBe([])->and(Session::query()->count())->toBe(0);
    })->with([
        'missing' => [[]],
        'not an offer' => [['sdp' => 'hello']],
        'too long' => [['sdp' => 'v=0'.str_repeat('a', 20000)]],
    ]);

    it('limits how many sessions one person can start in an hour', function () {
        config()->set('do-interview.session.starts_per_hour', 2);
        $interview = readyInterview();
        $this->actingAs(sessionUser());

        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => SESSION_OFFER])->assertCreated();
        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => SESSION_OFFER])->assertCreated();
        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => SESSION_OFFER])->assertTooManyRequests();

        expect($this->voice->started)->toHaveCount(2);
    });

    it('trying again starts a new session on the same brief, and ends the one before it', function () {
        $interview = readyInterview();
        $this->actingAs(sessionUser());

        $first = $this->postJson("/interviews/{$interview->id}/session", ['sdp' => SESSION_OFFER])->assertCreated()->json('id');
        $second = $this->postJson("/interviews/{$interview->id}/session", ['sdp' => SESSION_OFFER])->assertCreated()->json('id');

        expect(Session::query()->find($first))->end_reason->toBe(EndReason::Replaced)->interview_id->toBe($interview->id)
            ->and(Session::query()->find($second)->isOpen())->toBeTrue()
            ->and($interview->sessions()->count())->toBe(2)
            ->and($this->voice->started[1]['brief']->toArray())->toBe($this->voice->started[0]['brief']->toArray())
            ->and(Brief::query()->count())->toBe(1)
            ->and($this->reasoning->calls)->toBe([]);
    });

    it('gives a plain message when the voice service fails, and keeps its words out of the log', function () {
        $this->app->forgetInstance(VoiceProvider::class);
        $this->app->offsetUnset(VoiceProvider::class);
        $this->app->bind(VoiceProvider::class, fn ($app) => $app->make(VoiceManager::class)->driver('openai-live'));
        Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid instructions: Question 1 about the canal restoration project?']], 400)]);
        Log::spy();
        $interview = readyInterview();

        $this->actingAs(sessionUser())->postJson("/interviews/{$interview->id}/session", ['sdp' => SESSION_OFFER])
            ->assertStatus(502)
            ->assertExactJson(['message' => 'The interview could not start. Try again in a moment.']);

        expect(Session::query()->sole())->end_reason->toBe(EndReason::FailedToStart)->interview_id->toBe($interview->id);
        Log::shouldHaveReceived('warning')->once()->with('do-interview.session.start_failed', [
            'interview' => $interview->id,
            'provider' => 'openai-live',
            'error' => VoiceProviderException::class,
            'status' => 400,
        ]);
        Log::shouldNotHaveReceived('info');
    });

    it('offers no feedback address when feedback is switched off', function () {
        config()->set('do-interview.debrief.enabled', false);
        $interview = readyInterview();

        $this->actingAs(sessionUser())->postJson("/interviews/{$interview->id}/session", ['sdp' => SESSION_OFFER])
            ->assertCreated()->assertJsonPath('feedback_url', null);
    });

    it('logs the start with ids only', function () {
        Log::spy();
        $interview = readyInterview();

        $id = $this->actingAs(sessionUser())->postJson("/interviews/{$interview->id}/session", ['sdp' => SESSION_OFFER])->json('id');

        Log::shouldHaveReceived('info')->once()->with('do-interview.session.started', ['session' => $id, 'interview' => $interview->id, 'provider' => 'fake', 'max_seconds' => 360]);
    });
});

describe('while it runs, and when it ends', function () {
    beforeEach(function () {
        $this->interview = readyInterview();
        $this->actingAs(sessionUser());
        $this->started = $this->postJson("/interviews/{$this->interview->id}/session", ['sdp' => SESSION_OFFER])->assertCreated()->json();
        $this->say = fn () => $this->postJson($this->started['turns_url'], ['turns' => [
            ['seq' => 0, 'speaker' => 'interviewer', 'text' => 'Question 1 about the canal restoration project?', 'start_ms' => 0, 'end_ms' => 4000],
            ['seq' => 1, 'speaker' => 'user', 'text' => str_repeat('I led the canal restoration project with a team of four. ', 6), 'start_ms' => 5000, 'end_ms' => 35000],
        ]]);
    });

    it('saves the turns the page posts, for the owner only', function () {
        ($this->say)()->assertOk()->assertExactJson(['saved' => 2]);

        expect(TranscriptTurn::query()->where('session_id', $this->started['id'])->count())->toBe(2);

        $this->actingAs(sessionUser(7))->postJson($this->started['turns_url'], ['turns' => [['seq' => 2, 'speaker' => 'user', 'text' => 'Not mine.']]])->assertForbidden();
        $this->postJson($this->started['ended_url'], ['reason' => 'finished'])->assertForbidden();
        expect(Session::query()->find($this->started['id'])->isOpen())->toBeTrue();
    });

    it('ends as finished, owes feedback, and the feedback address works', function () {
        ($this->say)();
        $this->travel(40)->seconds();

        $this->postJson($this->started['ended_url'], ['reason' => 'finished'])->assertOk()->assertJsonPath('end_reason', 'finished')->assertJsonPath('seconds_used', 40);

        expect(Debrief::query()->sole())->session_id->toBe($this->started['id'])->status->toBe(DebriefStatus::Pending);

        // Where the page goes next.
        $this->get($this->started['feedback_url'])->assertOk()->assertSee('data-state="pending"', false)->assertSee('Writing your feedback.');
    });

    it('ends as a lost connection when the page says so, keeps the turns, and still owes feedback', function () {
        ($this->say)();
        $this->travel(40)->seconds();

        // As a beacon sends it when the page goes into the background: a form, not JSON.
        $this->post($this->started['ended_url'], ['reason' => 'connection_lost'])->assertOk()->assertJsonPath('end_reason', 'connection_lost');

        $session = Session::query()->find($this->started['id']);
        expect($session)->end_reason->toBe(EndReason::ConnectionLost)->seconds_used->toBe(40)
            ->and($session->turns()->count())->toBe(2)
            ->and(Debrief::query()->sole()->status)->toBe(DebriefStatus::Pending);

        // The last words can still arrive just after the end.
        $this->post($this->started['turns_url'], ['turns' => json_encode([['seq' => 2, 'speaker' => 'user', 'text' => 'And we finished a week early.']])])->assertOk();

        // And the feedback is written from the interview's own brief.
        $this->travel(11)->seconds();
        $this->artisan('do-interview:write-debriefs')->assertSuccessful();
        $material = json_decode(end($this->reasoning->calls)['prompt']->material['interview'], true);
        expect(Debrief::query()->sole()->status)->toBe(DebriefStatus::Ready)
            ->and($material['questions'][0]['text'])->toBe('Question 1 about the canal restoration project?')
            ->and(end($this->reasoning->calls)['prompt']->material['transcript'])->toContain('And we finished a week early.');
    });

    it('records the time limit when the time is up, whatever the page claims', function () {
        $this->travel(361)->seconds();

        $this->postJson($this->started['ended_url'], ['reason' => 'finished'])->assertOk()->assertJsonPath('end_reason', 'time_limit')->assertJsonPath('seconds_used', 360);
    });
});

it('names the events channel in each driver\'s capabilities', function () {
    expect((new FakeVoiceDriver)->capabilities()->dataChannel)->toBe('events')
        ->and(app(VoiceManager::class)->driver('openai-live')->capabilities()->dataChannel)->toBe(OpenAiLiveDriver::DATA_CHANNEL);
});
