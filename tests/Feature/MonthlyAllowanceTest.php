<?php

use CoderStudios\DoInterview\Brief\BriefSource;
use CoderStudios\DoInterview\Brief\InterviewBrief;
use CoderStudios\DoInterview\Content\ContentRepository;
use CoderStudios\DoInterview\Contracts\SessionGate;
use CoderStudios\DoInterview\Contracts\VoiceProvider;
use CoderStudios\DoInterview\Models\AllowanceUse;
use CoderStudios\DoInterview\Models\Brief;
use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Models\ProviderRun;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Retention\ContentRemover;
use CoderStudios\DoInterview\Sessions\DenyAllGate;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Sessions\GateResult;
use CoderStudios\DoInterview\Sessions\GateUser;
use CoderStudios\DoInterview\Sessions\MonthlyAllowanceGate;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use CoderStudios\DoInterview\Sessions\SessionRefused;
use CoderStudios\DoInterview\Voice\Drivers\FakeVoiceDriver;
use CoderStudios\DoInterview\Voice\VoiceProviderException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Log;

const FREE_OFFER = "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\n";
const FREE_USED_UP = 'You have used your 2 free practice interviews for this month. You can have another from 1 January.';
const FREE_BUDGET_GONE = 'This month\'s free practice interviews have all been used. They start again on 1 January.';

function freeUser(int $id = 42): User
{
    return (new User)->forceFill(['id' => $id]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function freeForm(array $overrides = []): array
{
    return $overrides + [
        'organisation' => 'Northfield Engineering',
        'role' => 'Engineering Technician apprenticeship',
        'advert' => 'Apprentice technician wanted.',
        'consent' => '1',
    ];
}

/** An interview whose questions are written, set up for six minutes. */
function freeInterview(string $userId = '42'): Interview
{
    $interview = Interview::query()->create([
        'user_id' => $userId,
        'scenario' => 'job-interview',
        'organisation' => 'Northfield Engineering',
        'role' => 'Engineering Technician apprenticeship',
        'advert' => 'Apprentice technician wanted.',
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

/** Start a session on the interview as its owner, over HTTP, and give back the session. */
function freeStart(Interview $interview): Session
{
    $response = test()->actingAs(freeUser((int) $interview->user_id))
        ->postJson("/interviews/{$interview->id}/session", ['sdp' => FREE_OFFER])
        ->assertCreated();

    return Session::query()->findOrFail($response->json('id'));
}

/** A session that ran for two minutes and was ended by the person: a use of the allowance. */
function freeRan(Interview $interview): Session
{
    $session = freeStart($interview);
    test()->travel(2)->minutes();
    $session->end(EndReason::Finished);

    return $session;
}

/** A row of the record of AI calls, with this cost in millionths. */
function freeRun(?int $micros, array $overrides = []): ProviderRun
{
    return ProviderRun::query()->create($overrides + [
        'stage' => 'voice',
        'profile' => 'default',
        'driver' => 'fake',
        'model' => 'fake-1',
        'status' => 'ok',
        'attempts' => 1,
        'estimated_cost_micros' => $micros,
        'currency' => $micros === null ? null : 'USD',
    ]);
}

function freeAnswer(int $userId = 42, int $minutes = 15): GateResult
{
    return app(SessionGate::class)->allow(GateUser::from(freeUser($userId)), 'job-interview', $minutes);
}

/** What the gate has counted, as "user:month:slot". */
function freeUses(): array
{
    return AllowanceUse::query()->orderBy('user_id')->orderBy('month')->orderBy('slot')->get()
        ->map(fn (AllowanceUse $use) => "{$use->user_id}:{$use->month}:{$use->slot}")->all();
}

beforeEach(function () {
    $this->withoutMiddleware(ValidateCsrfToken::class);
    $this->travelTo('2026-12-15 10:00:00');

    $this->voice = new FakeVoiceDriver;
    $this->app->instance(VoiceProvider::class, $this->voice);
    config()->set('do-interview.profiles.default.brief.driver', 'fake');
    config()->set('do-interview.profiles.default.debrief.driver', 'fake');

    // As a host with a free edition has it.
    $this->app->bind(SessionGate::class, MonthlyAllowanceGate::class);
    config()->set('do-interview.allowance.sessions_per_user_per_month', 2);
    config()->set('do-interview.allowance.session_minutes', 6);
    config()->set('do-interview.allowance.monthly_budget', 100);
});

describe('who may have a session', function () {
    it('refuses everyone until the host has set both numbers', function (string $missing) {
        Log::spy();
        config()->set('do-interview.allowance.'.$missing, null);

        $answer = freeAnswer();

        expect($answer->allowed)->toBeFalse()->and($answer->reason)->toBe(DenyAllGate::REASON);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $name) => $name === 'do-interview.gate.allowance_not_set');
    })->with(['sessions_per_user_per_month', 'monthly_budget']);

    it('has no numbers of its own', function () {
        $defaults = require __DIR__.'/../../config/do-interview.php';

        expect($defaults['allowance']['sessions_per_user_per_month'])->toBeNull()
            ->and($defaults['allowance']['monthly_budget'])->toBeNull()
            ->and($defaults['allowance']['session_minutes'])->toBeNull();
    });

    it('grants the free length, whatever was asked for', function () {
        $answer = freeAnswer(minutes: 15);

        expect($answer->allowed)->toBeTrue()
            ->and($answer->seconds)->toBe(360)
            ->and($answer->hostReference)->toBe('allowance:2026-12');
    });

    it('grants what was asked for when the host has set no length', function () {
        config()->set('do-interview.allowance.session_minutes', null);

        expect(freeAnswer(minutes: 15)->seconds)->toBe(900);
    });

    it('sets an interview up for the free length at intake, and counts nothing yet', function () {
        $this->actingAs(freeUser())->post('/interviews', freeForm())->assertRedirect()->assertSessionHasNoErrors();

        $interview = Interview::query()->sole();
        expect($interview->minutes)->toBe(6)
            ->and($interview->host_reference)->toBe('allowance:2026-12')
            ->and(freeUses())->toBe([]);

        // Nor does looking at the page with the Start button.
        $ready = freeInterview();
        $this->get("/interviews/{$ready->id}/session")->assertOk();
        expect(freeUses())->toBe([]);
    });

    it('counts a session when it starts, and runs it for the free length', function () {
        $session = freeStart(freeInterview());

        expect($session->seconds_allowed)->toBe(360)
            ->and(freeUses())->toBe(['42:2026-12:1'])
            ->and(AllowanceUse::query()->sole()->session_id)->toBe($session->id);
    });

    it('refuses a third session in the month: at intake, on the session page and at Start', function () {
        $interview = freeInterview();
        freeRan($interview);
        freeRan($interview);

        expect(freeUses())->toBe(['42:2026-12:1', '42:2026-12:2']);

        $this->actingAs(freeUser())->post('/interviews', freeForm())->assertSessionHasErrors(['gate' => FREE_USED_UP]);
        expect(Interview::query()->count())->toBe(1);

        expect($this->get("/interviews/{$interview->id}/session")->assertOk()->getContent())->toContain(FREE_USED_UP);

        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => FREE_OFFER])
            ->assertForbidden()->assertExactJson(['message' => FREE_USED_UP, 'refused' => true]);
        expect(Session::query()->count())->toBe(2)->and(count($this->voice->started))->toBe(2);
    });

    it('starts again on the first of the month', function () {
        $interview = freeInterview();
        freeRan($interview);
        freeRan($interview);
        expect(freeAnswer()->allowed)->toBeFalse();

        $this->travelTo('2026-12-31 23:59:59');
        expect(freeAnswer()->allowed)->toBeFalse();

        $this->travelTo('2027-01-01 00:00:00');
        expect(freeAnswer()->allowed)->toBeTrue();

        freeStart($interview);
        expect(freeUses())->toBe(['42:2026-12:1', '42:2026-12:2', '42:2027-01:1']);
    });

    it('counts each person separately', function () {
        freeRan(freeInterview('42'));
        freeRan(freeInterview('42'));

        expect(freeAnswer(42)->allowed)->toBeFalse()->and(freeAnswer(7)->allowed)->toBeTrue();

        freeStart(freeInterview('7'));
        expect(freeUses())->toBe(['42:2026-12:1', '42:2026-12:2', '7:2026-12:1']);
    });

    it('says it in the singular, and says so when there are none', function () {
        config()->set('do-interview.allowance.sessions_per_user_per_month', 1);
        freeRan(freeInterview());
        expect(freeAnswer()->reason)->toBe('You have used your free practice interview for this month. You can have another from 1 January.');

        config()->set('do-interview.allowance.sessions_per_user_per_month', 0);
        expect(freeAnswer(7)->reason)->toBe('There are no free practice interviews this month.');
    });
});

describe('counting', function () {
    beforeEach(function () {
        $this->allowance = app(MonthlyAllowanceGate::class);
        $this->person = GateUser::from(freeUser());
        $this->open = fn () => Session::open(new SessionOwner('42'), 'job-interview', 'fake', 'default', 360);
    });

    it('counts a session once, however often it is asked', function () {
        $session = ($this->open)();

        $this->allowance->reserve($this->person, $session, GateResult::allow(360));
        $this->allowance->reserve($this->person, $session, GateResult::allow(360));

        expect(freeUses())->toBe(['42:2026-12:1']);
    });

    it('refuses the session that would be one too many, even if it was allowed a moment before', function () {
        $this->allowance->reserve($this->person, ($this->open)(), GateResult::allow(360));
        $this->allowance->reserve($this->person, ($this->open)(), GateResult::allow(360));

        expect(fn () => $this->allowance->reserve($this->person, ($this->open)(), GateResult::allow(360)))
            ->toThrow(SessionRefused::class, 'The gate refused to reserve the session.');
        expect(freeUses())->toBe(['42:2026-12:1', '42:2026-12:2']);

        // And a session it had already counted is still fine when everything is taken.
        $this->allowance->reserve($this->person, Session::query()->oldest('id')->firstOrFail(), GateResult::allow(360));
    });

    it('gives the person the reason in words when it refuses at that point', function () {
        config()->set('do-interview.allowance.sessions_per_user_per_month', 0);

        try {
            $this->allowance->reserve($this->person, ($this->open)(), GateResult::allow(360));
            $this->fail('It should have refused.');
        } catch (SessionRefused $refused) {
            expect($refused->reason)->toBe('There are no free practice interviews this month.');
        }
    });

    it('cannot count two sessions into one place: the database refuses the second', function () {
        $first = ($this->open)();
        $second = ($this->open)();
        $row = ['user_id' => '42', 'month' => '2026-12', 'slot' => 2, 'created_at' => now(), 'updated_at' => now()];
        AllowanceUse::query()->insert($row + ['session_id' => $first->id]);

        // What a start that lost the race for the last place meets.
        expect(AllowanceUse::query()->insertOrIgnore($row + ['session_id' => $second->id]))->toBe(0)
            ->and(fn () => AllowanceUse::query()->insert($row + ['session_id' => $second->id]))->toThrow(UniqueConstraintViolationException::class);

        // The gate takes the place that is left, and then there are none.
        $this->allowance->reserve($this->person, $second, GateResult::allow(360));
        expect(freeUses())->toBe(['42:2026-12:1', '42:2026-12:2']);
    });

    it('fills a place that was given back', function () {
        $this->allowance->reserve($this->person, $first = ($this->open)(), GateResult::allow(360));
        $this->allowance->reserve($this->person, ($this->open)(), GateResult::allow(360));
        AllowanceUse::query()->where('session_id', $first->id)->delete();

        $this->allowance->reserve($this->person, ($this->open)(), GateResult::allow(360));

        expect(freeUses())->toBe(['42:2026-12:1', '42:2026-12:2']);
    });
});

describe('giving a session back', function () {
    it('gives it back when the provider would not start it', function () {
        $interview = freeInterview();
        $voice = Mockery::mock(VoiceProvider::class);
        $voice->shouldReceive('name')->andReturn('fake');
        $voice->shouldReceive('startSession')->once()->andThrow(new VoiceProviderException('The provider refused.', 503));
        $this->app->instance(VoiceProvider::class, $voice);

        $this->actingAs(freeUser())->postJson("/interviews/{$interview->id}/session", ['sdp' => FREE_OFFER])->assertStatus(502);

        expect(Session::query()->sole()->end_reason)->toBe(EndReason::FailedToStart)
            ->and(freeUses())->toBe([])
            ->and(freeAnswer()->allowed)->toBeTrue();
    });

    it('gives it back when it ended within the first minute, as it does when the microphone fails', function (EndReason $reason) {
        $session = freeStart(freeInterview());
        $this->travel(59)->seconds();

        $session->end($reason);

        expect(freeUses())->toBe([]);
    })->with([EndReason::Finished, EndReason::ConnectionLost, EndReason::Replaced, EndReason::Deleted]);

    it('keeps it counted once the session has run for a minute, however it ended', function (EndReason $reason) {
        $session = freeStart(freeInterview());
        $this->travel(60)->seconds();

        $session->end($reason);

        expect(freeUses())->toBe(['42:2026-12:1']);
    })->with([EndReason::Finished, EndReason::ConnectionLost, EndReason::TimeLimit, EndReason::Replaced, EndReason::Deleted]);

    it('lets the host change how short is too short, or count every session that started', function () {
        config()->set('do-interview.allowance.free_under_seconds', 120);
        $session = freeStart(freeInterview());
        $this->travel(119)->seconds();
        $session->end(EndReason::Finished);
        expect(freeUses())->toBe([]);

        config()->set('do-interview.allowance.free_under_seconds', 0);
        freeStart(freeInterview())->end(EndReason::Finished);
        expect(freeUses())->toBe(['42:2026-12:1']);
    });

    it('does not hold a session that has only just started against the person who reloads the page', function () {
        config()->set('do-interview.allowance.sessions_per_user_per_month', 1);
        $interview = freeInterview();
        $first = freeStart($interview);

        // The page was reloaded before it could say the session was over. The session is still
        // open, and starting again will end it, so the Start button is still offered.
        $this->travel(20)->seconds();
        expect(freeAnswer()->allowed)->toBeTrue()
            ->and($this->actingAs(freeUser())->get("/interviews/{$interview->id}/session")->getContent())->not->toContain('You have used');

        $second = freeStart($interview);
        expect($first->refresh()->end_reason)->toBe(EndReason::Replaced)
            ->and(AllowanceUse::query()->sole()->session_id)->toBe($second->id);

        // Once a session has run for a minute it is the person's one for the month.
        $this->travel(60)->seconds();
        expect(freeAnswer()->reason)->toBe('You have used your free practice interview for this month. You can have another from 1 January.');
    });

    it('does nothing for a session it never counted, such as the spike\'s', function () {
        $this->actingAs(freeUser())->postJson('/interview-spike/session', ['sdp' => FREE_OFFER])->assertCreated();
        $counted = freeStart(freeInterview());
        $this->travel(2)->minutes();

        Session::query()->whereKeyNot($counted->id)->sole()->end(EndReason::Finished);

        expect(freeUses())->toBe(['42:2026-12:1']);
    });
});

describe('the monthly budget', function () {
    it('stops giving sessions to anyone once the month\'s AI calls have cost the budget', function () {
        freeRun(60_000_000, ['stage' => 'brief']);
        freeRun(39_999_999, ['stage' => 'voice']);
        expect(freeAnswer()->allowed)->toBeTrue();

        freeRun(1, ['stage' => 'debrief']);

        expect(freeAnswer()->reason)->toBe(FREE_BUDGET_GONE)
            ->and(freeAnswer(7)->reason)->toBe(FREE_BUDGET_GONE);
    });

    it('refuses at intake and at Start alike, and makes no AI call', function () {
        $interview = freeInterview();
        freeRun(100_000_000);

        $this->actingAs(freeUser())->post('/interviews', freeForm())->assertSessionHasErrors(['gate' => FREE_BUDGET_GONE]);
        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => FREE_OFFER])
            ->assertForbidden()->assertExactJson(['message' => FREE_BUDGET_GONE, 'refused' => true]);

        expect(Interview::query()->count())->toBe(1)->and(Session::query()->count())->toBe(0)->and($this->voice->started)->toBe([]);
    });

    it('adds up this month only: every stage, failed calls that were billed, and nothing it has no figure for', function () {
        freeRun(90_000_000, ['created_at' => '2026-11-30 23:59:59']);
        freeRun(10_000_000, ['stage' => 'research', 'created_at' => '2026-12-01 00:00:00']);
        freeRun(5_000_000, ['stage' => 'brief', 'status' => 'failed']);
        freeRun(null, ['stage' => 'debrief']);
        freeRun(80_000_000, ['currency' => 'GBP']);

        expect(MonthlyAllowanceGate::spentMicros())->toBe(15_000_000)
            ->and(freeAnswer()->allowed)->toBeTrue();
    });

    it('starts again on the first of the month', function () {
        freeRun(100_000_000);
        expect(freeAnswer()->allowed)->toBeFalse();

        $this->travelTo('2027-01-01 00:00:00');

        expect(freeAnswer()->allowed)->toBeTrue();
    });

    it('takes a budget with pence in it, and in another currency if the costs are in that', function () {
        config()->set('do-interview.allowance.monthly_budget', '0.50');
        freeRun(499_999);
        expect(freeAnswer()->allowed)->toBeTrue();
        freeRun(1);
        expect(freeAnswer()->allowed)->toBeFalse();

        config()->set('do-interview.allowance.currency', 'gbp');
        expect(freeAnswer()->allowed)->toBeTrue();
        freeRun(500_000, ['currency' => 'GBP']);
        expect(freeAnswer()->allowed)->toBeFalse();
    });

    it('gives no sessions out on a budget of nothing', function () {
        config()->set('do-interview.allowance.monthly_budget', 0);

        expect(freeAnswer()->reason)->toBe(FREE_BUDGET_GONE);
    });

    it('tells a person who has used theirs about their own count first', function () {
        freeRan(freeInterview());
        freeRan(freeInterview());
        freeRun(100_000_000);

        expect(freeAnswer()->reason)->toBe(FREE_USED_UP);
    });
});

describe('keeping the count', function () {
    it('forgets the months before last month when content is pruned', function () {
        foreach (['2026-09', '2026-10', '2026-11', '2026-12'] as $month) {
            AllowanceUse::query()->create(['user_id' => '42', 'month' => $month, 'slot' => 1]);
        }

        $this->artisan('do-interview:prune')->assertSuccessful();

        expect(freeUses())->toBe(['42:2026-11:1', '42:2026-12:1']);
    });

    it('forgets a person\'s count when their account is deleted', function () {
        freeStart(freeInterview('42'));
        freeStart(freeInterview('7'));

        app(ContentRemover::class)->removeForUser('42');

        expect(freeUses())->toBe(['7:2026-12:1']);
    });

    it('keeps the count when a session row is deleted, without the link', function () {
        $session = freeStart(freeInterview());
        $this->travel(2)->minutes();
        $session->end(EndReason::Finished);

        Session::query()->whereKey($session->id)->delete();

        expect(freeUses())->toBe(['42:2026-12:1'])->and(AllowanceUse::query()->sole()->session_id)->toBeNull();
    });
});

describe('the "Powered by" line', function () {
    beforeEach(function () {
        $this->session = freeRan(freeInterview());
        $this->pages = ['/interviews/new', "/interviews/sessions/{$this->session->id}/feedback"];
    });

    it('is off unless the host switches it on', function () {
        config()->set('do-interview.powered_by.url', 'https://example.test/from-a-host?ref=host');

        foreach ($this->pages as $page) {
            expect($this->actingAs(freeUser())->get($page)->assertOk()->getContent())
                ->not->toContain('class="powered-by"')->not->toContain('example.test');
        }
    });

    it('shows on the intake form and the feedback, as a link that tells the other site nothing', function () {
        config()->set('do-interview.powered_by.enabled', true);
        config()->set('do-interview.powered_by.url', 'https://example.test/from-a-host?ref=host&x=1');

        foreach ($this->pages as $page) {
            $html = $this->actingAs(freeUser())->get($page)->assertOk()->getContent();

            // The address exactly as the host wrote it, with no referrer sent.
            expect($html)->toContain('<a href="https://example.test/from-a-host?ref=host&amp;x=1" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">Powered by DoInterviews</a>');

            preg_match('/<p class="powered-by">.*?<\/p>/s', $html, $line);
            expect($line[0])->not->toContain($this->session->id)
                ->not->toContain((string) $this->session->interview_id)
                ->not->toContain('42');
        }
    });

    it('is plain words when the address is missing or is not a web address', function (?string $url) {
        config()->set('do-interview.powered_by.enabled', true);
        config()->set('do-interview.powered_by.url', $url);

        $html = $this->actingAs(freeUser())->get('/interviews/new')->assertOk()->getContent();
        preg_match('/<p class="powered-by">.*?<\/p>/s', $html, $line);

        expect($line[0])->toContain('Powered by DoInterviews')->not->toContain('<a')->not->toContain('href');
    })->with([null, '', 'javascript:alert(1)', 'mailto:someone@example.test', 'not an address', '//example.test/page']);

    it('takes the host\'s own words, and treats them as words', function () {
        config()->set('do-interview.powered_by.enabled', true);
        config()->set('do-interview.powered_by.label', 'Made with <b>Interviews</b>');

        expect($this->actingAs(freeUser())->get('/interviews/new')->getContent())
            ->toContain('Made with &lt;b&gt;Interviews&lt;/b&gt;');

        config()->set('do-interview.powered_by.label', '  ');
        expect($this->get('/interviews/new')->getContent())->not->toContain('class="powered-by"');
    });
});
