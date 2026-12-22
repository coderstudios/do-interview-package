<?php

use CoderStudios\DoInterview\Brief\BriefSource;
use CoderStudios\DoInterview\Brief\InterviewBrief;
use CoderStudios\DoInterview\Content\ContentRepository;
use CoderStudios\DoInterview\Contracts\SessionGate;
use CoderStudios\DoInterview\Contracts\VoiceProvider;
use CoderStudios\DoInterview\Debriefs\DebriefStatus;
use CoderStudios\DoInterview\Debriefs\DebriefWriter;
use CoderStudios\DoInterview\Events\DebriefFailed;
use CoderStudios\DoInterview\Events\DebriefReady;
use CoderStudios\DoInterview\Events\SessionAbandoned;
use CoderStudios\DoInterview\Events\SessionCompleted;
use CoderStudios\DoInterview\Events\SessionStarted;
use CoderStudios\DoInterview\Jobs\EndSessionAtDeadline;
use CoderStudios\DoInterview\Jobs\WriteBrief;
use CoderStudios\DoInterview\Jobs\WriteDebrief;
use CoderStudios\DoInterview\Models\Brief;
use CoderStudios\DoInterview\Models\Debrief;
use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Models\ProviderRun;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Models\TranscriptTurn;
use CoderStudios\DoInterview\Reasoning\ReasoningManager;
use CoderStudios\DoInterview\Reasoning\ReasoningRefused;
use CoderStudios\DoInterview\Sessions\DenyAllGate;
use CoderStudios\DoInterview\Sessions\DevelopmentGate;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Sessions\GateResult;
use CoderStudios\DoInterview\Sessions\GateUser;
use CoderStudios\DoInterview\Sessions\SessionAllowance;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use CoderStudios\DoInterview\Sessions\SessionRefused;
use CoderStudios\DoInterview\Sessions\SessionStopper;
use CoderStudios\DoInterview\Tests\Fixtures\HostUser;
use CoderStudios\DoInterview\Tests\Fixtures\RecordingGate;
use CoderStudios\DoInterview\Tests\TestCase;
use CoderStudios\DoInterview\Voice\Drivers\FakeVoiceDriver;
use CoderStudios\DoInterview\Voice\VoiceProviderException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

const GATE_OFFER = "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\n";
// What the person pasted. A gate's refusal must not lose it, and must not store it.
const GATE_CV = 'I led a team of four on the canal restoration project.';
const GATE_NO = 'You have no credits left. Buy a pack to carry on.';

function gateUser(int $id = 42): User
{
    return (new User)->forceFill(['id' => $id]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function gateForm(array $overrides = []): array
{
    return $overrides + [
        'organisation' => 'Northfield Engineering',
        'role' => 'Engineering Technician apprenticeship',
        'advert' => 'Apprentice technician wanted.',
        'cv' => GATE_CV,
        'consent' => '1',
    ];
}

/**
 * An interview whose questions are written, set up for six minutes.
 *
 * @param  array<string, mixed>  $overrides
 */
function gatedInterview(array $overrides = []): Interview
{
    $interview = Interview::query()->create($overrides + [
        'user_id' => '42',
        'scenario' => 'job-interview',
        'organisation' => 'Northfield Engineering',
        'role' => 'Engineering Technician apprenticeship',
        'advert' => 'Apprentice technician wanted.',
        'cv' => GATE_CV,
        'minutes' => 6,
        'status' => 'ready',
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
            questions: array_map(fn (int $i) => ['id' => "q{$i}", 'text' => "Question {$i}?", 'probes' => ['What was your part?'], 'rubric_tags' => ['evidence']], [1, 2, 3]),
            rubric: $seed->rubric,
            boundaries: $seed->boundaries,
        ))->toArray(),
        'version' => InterviewBrief::VERSION,
        'source' => BriefSource::Generated,
    ]);

    return $interview;
}

/** A session that the provider has opened, on a driver whose price is known. */
function gatedSession(string $provider = 'openai-live', int $seconds = 300): Session
{
    $session = Session::open(new SessionOwner('42'), 'sample-apprenticeship', $provider, 'default', $seconds);
    $session->markStarted('live_abc');

    return $session;
}

/** Enough said to be worth feedback. */
function gateTurns(Session $session): void
{
    foreach ([
        ['interviewer', 'Tell me a bit about yourself and why this apprenticeship appeals to you.'],
        ['user', 'I have always liked taking things apart. I rebuilt a bike engine with my uncle last summer, and that is why this apprenticeship appeals to me. We had a team of four on the canal project and I kept the plan and checked we hit each deadline.'],
    ] as $seq => [$speaker, $text]) {
        TranscriptTurn::query()->create(['session_id' => $session->id, 'seq' => $seq, 'speaker' => $speaker, 'text' => $text, 'start_ms' => $seq * 5000, 'end_ms' => $seq * 5000 + 4000]);
    }
}

/** Let the wait pass, then run the feedback job as a worker would. */
function gateDebrief(Session $session): ?Debrief
{
    test()->travel(11)->seconds();
    (new WriteDebrief($session->id))->handle(app(DebriefWriter::class));

    return Debrief::query()->where('session_id', $session->id)->first();
}

/**
 * The host's events the engine has fired, in order, as [class, event].
 *
 * @return list<object>
 */
function gateHeard(string ...$classes): array
{
    return array_values(array_filter(test()->heard, fn (object $event) => $classes === [] || in_array($event::class, $classes, true)));
}

beforeEach(function () {
    $this->voice = new FakeVoiceDriver;
    $this->app->instance(VoiceProvider::class, $this->voice);
    config()->set('do-interview.profiles.default.brief.driver', 'fake');
    config()->set('do-interview.profiles.default.debrief.driver', 'fake');
    $this->reasoning = app(ReasoningManager::class)->driver('fake');

    $this->hostGate = new RecordingGate;
    $this->app->instance(SessionGate::class, $this->hostGate);

    // A real listener, as a host has, so that when an event is fired is tested too.
    $this->heard = [];
    Event::listen([SessionStarted::class, SessionCompleted::class, SessionAbandoned::class, DebriefReady::class, DebriefFailed::class], function (object $event) {
        $this->heard[] = $event;
    });

    $this->withoutMiddleware(ValidateCsrfToken::class);
    $this->freezeSecond();
});

afterEach(function () {
    TestCase::$gate = DevelopmentGate::class;
    TestCase::$spikeMiddleware = ['web', 'auth'];
});

describe('an install whose host has bound no gate', function () {
    beforeEach(function () {
        TestCase::$gate = null;
        $this->refreshApplication();
        $this->voice = new FakeVoiceDriver;
        $this->app->instance(VoiceProvider::class, $this->voice);
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->artisan('migrate');
    });

    it('refuses everyone', function () {
        Log::spy();
        $gate = app(SessionGate::class);

        expect($gate)->toBeInstanceOf(DenyAllGate::class);

        $answer = $gate->allow(GateUser::from(gateUser()), 'job-interview', 15);

        expect($answer)->allowed->toBeFalse()->seconds->toBe(0)->reason->toBe('Interviews are not available here yet.')->hostReference->toBeNull();
        // Whoever set the site up is told why, in the log.
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => $message === 'do-interview.gate.not_bound');

        expect(fn () => $gate->reserve(GateUser::from(gateUser()), new Session, GateResult::allow(60)))->toThrow(SessionRefused::class);
    });

    it('sets up no interview, so no AI call is paid for', function () {
        Queue::fake();

        $this->actingAs(gateUser())->post('/interviews', gateForm())
            ->assertRedirect(route('do-interview.interviews.create'))
            ->assertSessionHasErrors(['gate' => 'Interviews are not available here yet.']);

        expect(Interview::query()->count())->toBe(0);
        Queue::assertNothingPushed();
    });

    it('starts no session, and says so before the microphone is asked for', function () {
        $interview = gatedInterview();
        $this->actingAs(gateUser());

        $page = $this->get("/interviews/{$interview->id}/session")->assertOk()->getContent();
        expect($page)->toContain('Interviews are not available here yet.')
            ->toContain(route('do-interview.interviews.show', ['interview' => $interview->id]))
            ->not->toContain('id="start"')->not->toContain('START_URL')->not->toContain('<audio');

        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])
            ->assertForbidden()
            ->assertExactJson(['message' => 'Interviews are not available here yet.', 'refused' => true]);

        expect(Session::query()->count())->toBe(0)->and($this->voice->started)->toBe([]);
    });

    it('leaves the spike alone, which asks no gate and has its own limit', function () {
        $this->actingAs(gateUser())->postJson('/interview-spike/session', ['sdp' => GATE_OFFER])->assertCreated();

        expect(Session::query()->sole())->seconds_allowed->toBe(300)->isOpen()->toBeTrue();
    });

    it('keeps a gate the host bound before the package registered', function () {
        // The test base binds its gate before the package's provider runs, as a host's provider can.
        TestCase::$gate = RecordingGate::class;
        $this->refreshApplication();

        expect(app(SessionGate::class))->toBeInstanceOf(RecordingGate::class);
    });
});

describe('the gate at intake', function () {
    it('is asked who, which scenario and for how long, before anything is stored', function () {
        $this->hostGate->answer = GateResult::allow(900, 'wallet-3');

        $this->actingAs(gateUser())->post('/interviews', gateForm())->assertRedirect();

        expect($this->hostGate->asked)->toHaveCount(1)
            ->and($this->hostGate->asked[0]['scenario'])->toBe('job-interview')
            // The scenario's own length, since the host set none.
            ->and($this->hostGate->asked[0]['minutes'])->toBe(15)
            ->and($this->hostGate->asked[0]['user']->interviewUserId())->toBe('42')
            // Asking is not reserving.
            ->and($this->hostGate->reserved)->toBe([])
            ->and(Interview::query()->sole())->minutes->toBe(15)->host_reference->toBe('wallet-3');
    });

    it('gives a host\'s own user model to the gate as it is, and wraps any other', function () {
        $host = (new HostUser)->forceFill(['id' => 9]);
        $plain = gateUser(7);

        $this->actingAs($host)->post('/interviews', gateForm())->assertRedirect();
        $this->actingAs($plain)->post('/interviews', gateForm())->assertRedirect();

        expect($this->hostGate->asked[0]['user'])->toBe($host)
            ->and($this->hostGate->asked[1]['user'])->toBeInstanceOf(GateUser::class)
            ->and($this->hostGate->asked[1]['user']->user)->toBe($plain)
            ->and($this->hostGate->asked[1]['user']->interviewUserId())->toBe('7')
            ->and($this->hostGate->asked[1]['user']->isAdult())->toBeNull()
            ->and(GateUser::from(null))->toBeNull()
            ->and(GateUser::from('42'))->toBeNull();
    });

    it('plans the interview for the time granted, and never for longer than was asked', function (int $granted, ?int $hostMinutes, int $asked, int $minutes) {
        config()->set('do-interview.intake.minutes', $hostMinutes);
        $this->hostGate->answer = GateResult::allow($granted);

        $this->actingAs(gateUser())->post('/interviews', gateForm())->assertRedirect();

        expect($this->hostGate->asked[0]['minutes'])->toBe($asked)
            ->and(Interview::query()->sole()->minutes)->toBe($minutes);
    })->with([
        'six minutes of a fifteen-minute scenario' => [360, null, 15, 6],
        'more than was asked' => [3600, null, 15, 15],
        'part of a minute is rounded up' => [400, null, 15, 7],
        'under a minute' => [20, null, 15, 1],
        'the host\'s own length' => [1800, 30, 30, 30],
    ]);

    it('writes the questions for the granted length', function () {
        $this->hostGate->answer = GateResult::allow(360);
        // A queue with a worker, as a host has. On the sync queue the scheduled command writes it.
        config()->set('queue.default', 'database');
        Queue::fake();

        $this->actingAs(gateUser())->post('/interviews', gateForm())->assertRedirect();

        $interview = Interview::query()->sole();
        Queue::assertPushed(WriteBrief::class, fn (WriteBrief $job) => $job->interviewId === $interview->id);
        // Six minutes at two minutes a question.
        expect($interview->minutes)->toBe(6)
            ->and(intdiv($interview->minutes, (int) config('do-interview.brief.minutes_per_question')))->toBe(3);
    });

    it('turns a refused person back to the form with the reason, and stores nothing', function () {
        Queue::fake();
        Log::spy();
        $this->hostGate->answer = GateResult::deny(GATE_NO);
        $this->actingAs(gateUser());

        $this->post('/interviews', gateForm())
            ->assertRedirect(route('do-interview.interviews.create'))
            ->assertSessionHasErrors(['gate' => GATE_NO]);

        expect(Interview::query()->count())->toBe(0)->and($this->reasoning->calls)->toBe([]);
        Queue::assertNothingPushed();

        // What they typed is still there, and the page says why in the host's words.
        $page = $this->get('/interviews/new')->assertOk()->getContent();
        expect($page)->toContain(e(GATE_NO))
            ->toContain('nothing has been saved')
            ->toContain(e(GATE_CV))
            ->not->toContain('They are marked below');

        // Nothing a person pasted went to a log.
        Log::shouldNotHaveReceived('error');
        foreach (['debug', 'info', 'notice', 'warning'] as $level) {
            Log::shouldNotHaveReceived($level, [Mockery::any(), Mockery::on(fn (mixed $context) => str_contains((string) json_encode($context), 'canal'))]);
        }
    });

    it('asks nothing of the gate until the form is right', function () {
        $this->actingAs(gateUser())->post('/interviews', gateForm(['organisation' => '']))->assertSessionHasErrors('organisation');

        expect($this->hostGate->asked)->toBe([]);
    });
});

describe('the gate at the start of a session', function () {
    it('is asked again, and what it grants is how long the session runs', function () {
        $interview = gatedInterview();
        $this->hostGate->answer = GateResult::allow(240, 'hold-9');

        $response = $this->actingAs(gateUser())->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])->assertCreated();

        $session = Session::query()->sole();
        expect($this->hostGate->asked)->toHaveCount(1)
            ->and($this->hostGate->asked[0]['scenario'])->toBe('job-interview')
            // The interview's own minutes are what is asked for.
            ->and($this->hostGate->asked[0]['minutes'])->toBe(6)
            ->and($session)->seconds_allowed->toBe(240)->host_reference->toBe('hold-9')
            ->and($session->must_end_by->equalTo(now()->addSeconds(240)))->toBeTrue()
            ->and($this->voice->started[0]['options']->maxSeconds)->toBe(240);
        $response->assertJsonPath('seconds_allowed', 240)->assertJsonPath('max_seconds', 240);
    });

    it('sends the notes about the time for the length it grants, and no wind-down when the grant is no longer than its lead time', function () {
        config()->set('do-interview.session.warn_seconds_before_end', 240);
        config()->set('do-interview.session.time_checks', false);
        $interview = gatedInterview();
        $this->actingAs(gateUser());

        // The page offered six minutes, so it had a wind-down at four minutes left.
        expect($this->get("/interviews/{$interview->id}/session")->getContent())->toContain('"seconds_before_end":240');

        // Four minutes granted: only the order to close, and the opening names the real length.
        $this->hostGate->answer = GateResult::allow(240);
        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])->assertCreated()
            ->assertJsonCount(1, 'time_notes.notes')
            ->assertJsonPath('time_notes.notes.0.kind', 'instruction')
            ->assertJsonPath('time_notes.opening', fn (string $opening) => str_starts_with($opening, 'This session lasts 4 minutes,'));

        $this->hostGate->answer = GateResult::allow(300);
        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])->assertCreated()
            ->assertJsonPath('time_notes.notes.0.seconds_before_end', 240)
            ->assertJsonPath('time_notes.notes.1.seconds_before_end', 20);
    });

    it('never runs longer than the interview was planned for, the host\'s ceiling, or shorter than a minute', function (int $granted, int $minutes, int $ceiling, int $seconds) {
        config()->set('do-interview.session.max_seconds', $ceiling);
        $interview = gatedInterview(['minutes' => $minutes]);
        $this->hostGate->answer = GateResult::allow($granted);

        $this->actingAs(gateUser())->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])->assertCreated()->assertJsonPath('seconds_allowed', $seconds);

        expect(Session::query()->sole()->seconds_allowed)->toBe($seconds)
            ->and(app(SessionAllowance::class)->forInterview($interview, $this->hostGate->answer))->toBe($seconds);
    })->with([
        'the grant is the limit' => [240, 6, 1800, 240],
        'a grant longer than the plan' => [3600, 6, 1800, 360],
        'no grant lifts the ceiling' => [3600, 60, 600, 600],
        'a grant under a minute' => [5, 6, 1800, 60],
    ]);

    it('keeps the interview\'s own reference when the grant has none', function () {
        $interview = gatedInterview(['host_reference' => 'order-7']);

        $this->actingAs(gateUser())->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])->assertCreated();

        expect(Session::query()->sole()->host_reference)->toBe('order-7');
    });

    it('reserves once, after the row is written and before the provider is asked', function () {
        $interview = gatedInterview();
        $user = (new HostUser)->forceFill(['id' => 42]);
        $interview->forceFill(['user_id' => 'host-42'])->save();
        $this->hostGate->answer = GateResult::allow(300, 'hold-1');
        $asked = null;
        $this->hostGate->onReserve = function () use (&$asked) {
            $asked = count($this->voice->started);
        };

        $this->actingAs($user)->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])->assertCreated();

        $session = Session::query()->sole();
        expect($this->hostGate->reserved)->toHaveCount(1)
            ->and($this->hostGate->reserved[0]['user'])->toBe($user)
            ->and($this->hostGate->reserved[0]['grant'])->toBe($this->hostGate->answer)
            ->and($this->hostGate->reserved[0]['session']->is($session))->toBeTrue()
            ->and($this->hostGate->reserved[0]['open'])->toBeTrue()
            ->and($this->hostGate->reserved[0]['at_provider'])->toBeFalse()
            ->and($asked)->toBe(0)
            ->and($this->voice->started)->toHaveCount(1);

        // Started, and nothing else yet.
        expect(gateHeard())->toHaveCount(1)
            ->and(gateHeard()[0])->toBeInstanceOf(SessionStarted::class)
            ->and(gateHeard()[0]->session->is($session))->toBeTrue()
            ->and(gateHeard()[0]->session->provider_session_id)->toBe('fake_1');
    });

    it('turns a refused person away with the reason, and opens nothing', function () {
        $interview = gatedInterview();
        $this->hostGate->answer = GateResult::deny(GATE_NO);
        $this->actingAs(gateUser());

        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])
            ->assertForbidden()
            ->assertExactJson(['message' => GATE_NO, 'refused' => true]);

        expect(Session::query()->count())->toBe(0)
            ->and($this->hostGate->reserved)->toBe([])
            ->and($this->voice->started)->toBe([])
            ->and(gateHeard())->toBe([]);
    });

    it('shows the refusal on the session page in place of the start', function () {
        $interview = gatedInterview();
        $this->actingAs(gateUser());

        $this->hostGate->answer = GateResult::allow(240);
        $allowed = $this->get("/interviews/{$interview->id}/session")->assertOk()->getContent();
        expect($allowed)->toContain('id="start"')->toContain('lasts up to 4 minutes')->toContain('let secondsAllowed = 240;')->toContain('body.refused');

        $this->hostGate->answer = GateResult::deny('<b>No</b> credits & no interview.');
        $refused = $this->get("/interviews/{$interview->id}/session")->assertOk()->getContent();
        expect($refused)->toContain('&lt;b&gt;No&lt;/b&gt; credits &amp; no interview.')
            ->not->toContain('<b>No</b>')
            ->not->toContain('id="start"')->not->toContain('START_URL');

        // Looking at the page reserves nothing.
        expect($this->hostGate->reserved)->toBe([]);
    });

    it('abandons the session when the gate will not reserve it after all', function () {
        $interview = gatedInterview();
        $this->hostGate->onReserve = fn () => throw new SessionRefused(GATE_NO);

        $this->actingAs(gateUser())->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])
            ->assertForbidden()
            ->assertExactJson(['message' => GATE_NO, 'refused' => true]);

        $session = Session::query()->sole();
        expect($session)->end_reason->toBe(EndReason::Refused)->seconds_used->toBe(0)->provider_session_id->toBeNull()
            ->and($session->isOpen())->toBeFalse()
            // The provider was never asked, so there is no cost row and no feedback to write.
            ->and($this->voice->started)->toBe([])
            ->and(ProviderRun::query()->count())->toBe(0)
            ->and(Debrief::query()->count())->toBe(0);

        expect(gateHeard())->toHaveCount(1)
            ->and(gateHeard()[0])->toBeInstanceOf(SessionAbandoned::class)
            ->and(gateHeard()[0])->reason->toBe(EndReason::Refused)->secondsUsed->toBe(0)->providerCost->toBeNull()
            ->and(gateHeard()[0]->session->is($session))->toBeTrue();
    });

    it('abandons the session when the gate breaks while reserving', function () {
        $interview = gatedInterview();
        $this->hostGate->onReserve = fn () => throw new RuntimeException('The wallet service is down.');

        $this->actingAs(gateUser())->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])->assertServerError();

        expect(Session::query()->sole())->end_reason->toBe(EndReason::Refused)
            ->and($this->voice->started)->toBe([])
            ->and(gateHeard(SessionAbandoned::class))->toHaveCount(1)
            ->and(gateHeard(SessionStarted::class))->toBe([]);
    });

    it('tells the host when the provider will not start, so it can give back what it held', function () {
        $interview = gatedInterview();
        $voice = Mockery::mock(VoiceProvider::class);
        $voice->shouldReceive('name')->andReturn('fake');
        $voice->shouldReceive('startSession')->once()->andThrow(new VoiceProviderException('The provider refused.', 503));
        $this->app->instance(VoiceProvider::class, $voice);

        $this->actingAs(gateUser())->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])->assertStatus(502);

        $session = Session::query()->sole();
        expect($this->hostGate->reserved)->toHaveCount(1)
            ->and($session->end_reason)->toBe(EndReason::FailedToStart)
            ->and(gateHeard())->toHaveCount(1)
            ->and(gateHeard()[0])->toBeInstanceOf(SessionAbandoned::class)
            ->and(gateHeard()[0])->reason->toBe(EndReason::FailedToStart)->secondsUsed->toBe(0)->providerCost->toBeNull();
    });

    it('turns away a guest on routes whose host took the login off', function () {
        TestCase::$routesMiddleware = ['web'];
        $this->refreshApplication();
        $gate = new RecordingGate;
        $this->app->instance(SessionGate::class, $gate);
        $this->app->instance(VoiceProvider::class, new FakeVoiceDriver);
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->artisan('migrate');
        Gate::define('do-interview.view', fn (?User $user) => true);
        $interview = gatedInterview();

        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])->assertForbidden();

        expect($gate->asked)->toBe([])->and(Session::query()->count())->toBe(0);

        TestCase::$routesMiddleware = ['web', 'auth'];
    });
});

describe('the event at the end of a session', function () {
    it('is one of completed or abandoned, by the reason it ended', function (EndReason $reason, string $event, int $used) {
        $session = gatedSession();
        $this->travel(90)->seconds();

        expect($session->end($reason))->toBeTrue();

        expect(gateHeard())->toHaveCount(1)
            ->and(gateHeard()[0])->toBeInstanceOf($event)
            ->and(gateHeard()[0])->reason->toBe($reason)->secondsUsed->toBe($used)
            ->and(gateHeard()[0]->session->is($session))->toBeTrue()
            ->and(gateHeard()[0]->session->end_reason)->toBe($reason)
            ->and($reason->completed())->toBe($event === SessionCompleted::class);
    })->with([
        'finished' => [EndReason::Finished, SessionCompleted::class, 90],
        'time limit' => [EndReason::TimeLimit, SessionCompleted::class, 90],
        'connection lost' => [EndReason::ConnectionLost, SessionCompleted::class, 90],
        'failed to start' => [EndReason::FailedToStart, SessionAbandoned::class, 0],
        'replaced' => [EndReason::Replaced, SessionAbandoned::class, 90],
        'deleted' => [EndReason::Deleted, SessionAbandoned::class, 90],
        'refused' => [EndReason::Refused, SessionAbandoned::class, 0],
    ]);

    it('has a rule for every reason there is', function () {
        $tested = ['finished', 'time_limit', 'connection_lost', 'failed_to_start', 'replaced', 'deleted', 'refused'];

        expect(array_map(fn (EndReason $reason) => $reason->value, EndReason::cases()))->toEqualCanonicalizing($tested);
    });

    it('carries the seconds the server counted and what the provider will bill for them', function () {
        $session = gatedSession(seconds: 300);
        $this->travel(90)->seconds();
        $session->end(EndReason::Finished);

        $event = gateHeard(SessionCompleted::class)[0];
        // Five cents a minute, for ninety seconds.
        expect($event->secondsUsed)->toBe(90)
            ->and($event->providerCost?->micros)->toBe(75_000)
            ->and($event->providerCost?->currency)->toBe('USD')
            ->and($event->providerCost?->micros)->toBe(ProviderRun::query()->sole()->estimated_cost_micros);

        // Never more than the time allowed, however late the end is recorded.
        $late = gatedSession(seconds: 60);
        $this->travel(10)->minutes();
        $late->end(EndReason::TimeLimit);

        expect(gateHeard(SessionCompleted::class)[1])->secondsUsed->toBe(60);
    });

    it('charges an abandoned session that ran for the time it ran', function () {
        $session = gatedSession();
        $this->travel(120)->seconds();
        $session->end(EndReason::Replaced);

        expect(gateHeard(SessionAbandoned::class)[0])->secondsUsed->toBe(120)
            ->and(gateHeard(SessionAbandoned::class)[0]->providerCost?->micros)->toBe(100_000);
    });

    it('is fired once when two callers end the same session', function () {
        $session = gatedSession();
        $this->travel(30)->seconds();
        // Two workers, each with its own copy of the row as it was while open.
        $page = Session::query()->findOrFail($session->id);
        $server = Session::query()->findOrFail($session->id);

        expect($page->end(EndReason::Finished))->toBeTrue()
            ->and($server->end(EndReason::TimeLimit))->toBeFalse()
            ->and($session->end(EndReason::ConnectionLost))->toBeFalse();

        expect(gateHeard())->toHaveCount(1)
            ->and(gateHeard()[0])->toBeInstanceOf(SessionCompleted::class)
            ->and(gateHeard()[0]->reason)->toBe(EndReason::Finished)
            ->and(ProviderRun::query()->count())->toBe(1);
    });

    it('is fired once when the page and the server\'s stop both end a session', function () {
        $interview = gatedInterview();
        $this->actingAs(gateUser());
        $ended = $this->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])->assertCreated()->json('ended_url');
        $session = Session::query()->sole();
        $this->travel(400)->seconds();

        // The stop job and the scheduled command get there first, then the page's own report.
        (new EndSessionAtDeadline($session->id))->handle(app(SessionStopper::class));
        $this->artisan('do-interview:end-overdue')->assertSuccessful();
        $this->postJson($ended, ['reason' => 'finished'])->assertSuccessful();

        expect(gateHeard(SessionCompleted::class, SessionAbandoned::class))->toHaveCount(1)
            ->and(gateHeard(SessionCompleted::class)[0])->reason->toBe(EndReason::TimeLimit)->secondsUsed->toBe(360)
            ->and(gateHeard(SessionStarted::class))->toHaveCount(1);
    });

    it('is fired for the session a new start replaces, and the new one is reserved', function () {
        $interview = gatedInterview();
        $this->actingAs(gateUser());

        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])->assertCreated();
        $first = Session::query()->sole();
        $this->travel(20)->seconds();
        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => GATE_OFFER])->assertCreated();

        expect($this->hostGate->reserved)->toHaveCount(2)
            ->and(gateHeard(SessionAbandoned::class))->toHaveCount(1)
            ->and(gateHeard(SessionAbandoned::class)[0])->reason->toBe(EndReason::Replaced)->secondsUsed->toBe(20)
            ->and(gateHeard(SessionAbandoned::class)[0]->session->is($first))->toBeTrue()
            ->and(gateHeard(SessionStarted::class))->toHaveCount(2);
    });

    it('waits for the database to commit, and is never fired for an end that was rolled back', function () {
        $session = gatedSession();

        DB::transaction(function () use ($session) {
            expect($session->end(EndReason::Finished))->toBeTrue()
                // Ended inside the transaction, but nobody has been told.
                ->and(gateHeard())->toBe([]);
        });
        expect(gateHeard())->toHaveCount(1)->and(gateHeard()[0])->toBeInstanceOf(SessionCompleted::class);

        $other = gatedSession();
        try {
            DB::transaction(function () use ($other) {
                $other->end(EndReason::Finished);

                throw new RuntimeException('Something later in the host\'s transaction failed.');
            });
        } catch (RuntimeException) {
            // The end went with it.
        }

        expect(gateHeard())->toHaveCount(1)
            ->and(Session::query()->findOrFail($other->id)->isOpen())->toBeTrue();
    });

    it('still ends the session, and closes it at the provider, when a host\'s listener throws', function () {
        Exceptions::fake();
        Log::spy();
        Event::listen(SessionCompleted::class, fn () => throw new LogicException('The host could not settle the credit.'));
        config()->set('do-interview.profiles.default.voice.driver', 'fake');
        $session = gatedSession('fake');

        expect(app(SessionStopper::class)->stop($session, EndReason::TimeLimit))->toBeTrue();

        expect($session->refresh())->end_reason->toBe(EndReason::TimeLimit)->provider_closed_at->not->toBeNull();
        // The host's own exception handler hears about it; the engine's log names the class only.
        Exceptions::assertReported(LogicException::class);
        Log::shouldHaveReceived('error')->once()->with('do-interview.event.listener_failed', ['event' => 'SessionCompleted', 'about' => $session->id, 'error' => LogicException::class]);
    });
});

describe('the events about feedback', function () {
    it('say when the feedback is ready, once', function () {
        $session = gatedSession('fake');
        gateTurns($session);
        $session->end(EndReason::Finished);

        expect(gateDebrief($session)?->status)->toBe(DebriefStatus::Ready);
        // A second worker finds nothing to do.
        gateDebrief($session);
        $this->artisan('do-interview:write-debriefs');

        expect(gateHeard(DebriefReady::class, DebriefFailed::class))->toHaveCount(1)
            ->and(gateHeard(DebriefReady::class)[0]->session->is($session))->toBeTrue();
    });

    it('say when it failed for good, with a code and nothing that was said', function () {
        $session = gatedSession('fake');
        gateTurns($session);
        $session->end(EndReason::Finished);
        $this->reasoning->respondWith(ReasoningRefused::byProvider('fake', 'general_harms', null, 1));

        expect(gateDebrief($session)?->status)->toBe(DebriefStatus::Failed);

        $event = gateHeard(DebriefFailed::class)[0];
        expect(gateHeard(DebriefReady::class, DebriefFailed::class))->toHaveCount(1)
            ->and($event)->status->toBe(DebriefStatus::Failed)->detail->toBe('refused')
            ->and($event->tooShort())->toBeFalse()
            ->and($event->session->is($session))->toBeTrue();
    });

    it('say so when the person said too little, which is not a failure of the writing', function () {
        $session = gatedSession('fake');
        TranscriptTurn::query()->create(['session_id' => $session->id, 'seq' => 0, 'speaker' => 'user', 'text' => 'Hello.', 'start_ms' => 0, 'end_ms' => 500]);
        $session->end(EndReason::ConnectionLost);

        expect(gateDebrief($session)?->status)->toBe(DebriefStatus::TooShort);

        $event = gateHeard(DebriefFailed::class)[0];
        expect($event)->status->toBe(DebriefStatus::TooShort)->detail->toBeNull()
            ->and($event->tooShort())->toBeTrue()
            ->and($this->reasoning->calls)->toBe([]);
    });

    it('say it failed when every attempt died without an answer', function () {
        $session = gatedSession('fake');
        gateTurns($session);
        $session->end(EndReason::Finished);
        Debrief::query()->update(['started_at' => now(), 'attempts' => 2]);
        $this->travel(16)->minutes();

        $this->artisan('do-interview:write-debriefs')->expectsOutputToContain('1 abandoned and marked as failed.');
        $this->artisan('do-interview:write-debriefs');

        expect(gateHeard(DebriefFailed::class))->toHaveCount(1)
            ->and(gateHeard(DebriefFailed::class)[0])->status->toBe(DebriefStatus::Failed)->detail->toBe('gave_up');
    });

    it('never follow a session that was abandoned', function () {
        $session = gatedSession('fake');
        gateTurns($session);
        $session->end(EndReason::Replaced);

        expect(gateDebrief($session))->toBeNull()
            ->and(gateHeard(DebriefReady::class, DebriefFailed::class))->toBe([]);
    });
});

describe('the development gate', function () {
    it('lets anyone have the minutes they asked for, and holds nothing', function () {
        $gate = app(DevelopmentGate::class);
        $user = GateUser::from(gateUser());

        expect($gate->allow($user, 'job-interview', 15))->allowed->toBeTrue()->seconds->toBe(900)->reason->toBeNull()->hostReference->toBeNull()
            ->and($gate->allow($user, 'job-interview', 0))->seconds->toBe(60);

        $gate->reserve($user, new Session, GateResult::allow(900));
    });

    it('refuses everyone in production, where it would be no limit on spending', function () {
        Log::spy();
        $this->app['env'] = 'production';
        $gate = app(DevelopmentGate::class);
        $user = GateUser::from(gateUser());

        expect($gate->allow($user, 'job-interview', 15))->allowed->toBeFalse()->reason->toBe('Interviews are not available here yet.')
            ->and(fn () => $gate->reserve($user, new Session, GateResult::allow(900)))->toThrow(SessionRefused::class);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => $message === 'do-interview.gate.development_in_production');
    });
});

it('will not make a grant of no time at all', function () {
    expect(fn () => GateResult::allow(0))->toThrow(InvalidArgumentException::class)
        ->and(GateResult::allow(1, 'ref'))->allowed->toBeTrue()->seconds->toBe(1)->hostReference->toBe('ref')
        ->and(GateResult::deny(GATE_NO))->allowed->toBeFalse()->seconds->toBe(0)->reason->toBe(GATE_NO);
});
