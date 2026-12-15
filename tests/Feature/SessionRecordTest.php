<?php

use CoderStudios\DoInterview\Contracts\VoiceProvider;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Sessions\SessionAllowance;
use CoderStudios\DoInterview\Tests\Fixtures\HostUser;
use CoderStudios\DoInterview\Tests\TestCase;
use CoderStudios\DoInterview\Voice\Drivers\FakeVoiceDriver;
use CoderStudios\DoInterview\Voice\VoiceManager;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

const RECORD_OFFER = "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\n";

function userWithId(int $id): User
{
    return (new User)->forceFill(['id' => $id]);
}

/** Starts a session through the spike's route and returns its row. */
function startedSession(TestCase $test, ?User $user = null): Session
{
    $id = ($user ? $test->actingAs($user) : $test)
        ->postJson('/interview-spike/session', ['sdp' => RECORD_OFFER])
        ->assertCreated()
        ->json('id');

    return Session::query()->findOrFail($id);
}

function endedUrl(Session $session): string
{
    return "/interview-spike/session/{$session->id}/ended";
}

beforeEach(function () {
    $this->fake = new FakeVoiceDriver;
    $this->app->instance(VoiceProvider::class, $this->fake);
    $this->withoutMiddleware(ValidateCsrfToken::class);
    $this->freezeSecond();
});

afterEach(function () {
    TestCase::$spikeMiddleware = ['web', 'auth'];
});

it('migrates the sessions table from the package', function () {
    expect(Schema::hasTable('iv_sessions'))->toBeTrue()
        ->and(Schema::hasColumns('iv_sessions', [
            'id', 'user_id', 'scenario', 'provider', 'provider_session_id', 'profile', 'seconds_allowed',
            'started_at', 'must_end_by', 'ended_at', 'end_reason', 'seconds_used', 'host_reference',
        ]))->toBeTrue();
});

it('records a session and its deadline when one starts', function () {
    $response = $this->actingAs(userWithId(42))
        ->postJson('/interview-spike/session', ['sdp' => RECORD_OFFER])
        ->assertCreated();

    $session = Session::query()->sole();

    expect(Str::isUlid($session->id))->toBeTrue()
        ->and($session->user_id)->toBe('42')
        ->and($session->guest_key)->toBeNull()
        ->and($session->scenario)->toBe('sample-apprenticeship')
        ->and($session->provider)->toBe('fake')
        ->and($session->provider_session_id)->toBe('fake_1')
        ->and($session->profile)->toBe('default')
        ->and($session->seconds_allowed)->toBe(300)
        ->and($session->started_at->equalTo(now()))->toBeTrue()
        ->and($session->must_end_by->equalTo(now()->addSeconds(300)))->toBeTrue()
        ->and($session->ended_at)->toBeNull()
        ->and($session->end_reason)->toBeNull()
        ->and($session->seconds_used)->toBeNull()
        ->and($session->host_reference)->toBeNull();

    $response->assertJsonPath('id', $session->id)
        ->assertJsonPath('ended_url', route('do-interview.spike.ended', ['session' => $session->id]))
        ->assertJsonPath('session_id', 'fake_1');
});

it('sets the deadline from the seconds allowed', function () {
    config()->set('do-interview.spike.max_seconds', 120);

    $session = startedSession($this, userWithId(42));

    expect($session->seconds_allowed)->toBe(120)
        ->and($session->must_end_by->equalTo($session->started_at->addSeconds(120)))->toBeTrue();
});

it('allows the smaller of the config limit and the length of the brief', function () {
    $allowance = new SessionAllowance;

    config()->set('do-interview.spike.max_seconds', 120);
    expect($allowance->seconds(spikeBrief()))->toBe(120);

    // The example brief is five minutes long.
    config()->set('do-interview.spike.max_seconds', 3600);
    expect($allowance->seconds(spikeBrief()))->toBe(300);
});

it('records a failed start', function () {
    $this->app->offsetUnset(VoiceProvider::class);
    $this->app->bind(VoiceProvider::class, fn ($app) => $app->make(VoiceManager::class)->driver('openai-live'));
    Http::fake(['*' => Http::response(['error' => ['message' => 'Internal detail']], 500)]);

    $this->actingAs(userWithId(42))
        ->postJson('/interview-spike/session', ['sdp' => RECORD_OFFER])
        ->assertStatus(502)
        ->assertJsonMissingPath('id');

    $session = Session::query()->sole();

    expect($session->end_reason)->toBe(EndReason::FailedToStart)
        ->and($session->provider)->toBe('openai-live')
        ->and($session->provider_session_id)->toBeNull()
        ->and($session->ended_at)->not->toBeNull()
        ->and($session->seconds_used)->toBe(0)
        ->and($session->isOpen())->toBeFalse();
});

it('records a failed start when the driver breaks in some other way', function () {
    $this->app->instance(VoiceProvider::class, Mockery::mock(VoiceProvider::class, function ($mock) {
        $mock->shouldReceive('name')->andReturn('fake');
        $mock->shouldReceive('startSession')->andThrow(new RuntimeException('broken'));
    }));

    $this->actingAs(userWithId(42))->postJson('/interview-spike/session', ['sdp' => RECORD_OFFER])->assertStatus(500);

    expect(Session::query()->sole()->end_reason)->toBe(EndReason::FailedToStart);
});

it('ends a session when its owner reports the end, using the server clock', function () {
    $user = userWithId(42);
    $session = startedSession($this, $user);

    $this->travel(90)->seconds();

    $this->actingAs($user)
        ->postJson(endedUrl($session), ['reason' => 'finished', 'seconds_used' => 5])
        ->assertOk()
        ->assertJsonPath('ended', true)
        ->assertJsonPath('end_reason', 'finished')
        ->assertJsonPath('seconds_used', 90);

    $session->refresh();

    expect($session->end_reason)->toBe(EndReason::Finished)
        ->and($session->seconds_used)->toBe(90)
        ->and($session->ended_at->equalTo($session->started_at->addSeconds(90)))->toBeTrue();
});

it('changes nothing when the end is reported twice', function () {
    $user = userWithId(42);
    $session = startedSession($this, $user);

    $this->travel(60)->seconds();
    $this->actingAs($user)->postJson(endedUrl($session), ['reason' => 'finished'])->assertOk();
    $first = $session->fresh();

    $this->travel(200)->seconds();
    $this->actingAs($user)
        ->postJson(endedUrl($session), ['reason' => 'connection_lost'])
        ->assertOk()
        ->assertJsonPath('end_reason', 'finished')
        ->assertJsonPath('seconds_used', 60);

    $second = $session->fresh();

    expect($second->end_reason)->toBe(EndReason::Finished)
        ->and($second->seconds_used)->toBe(60)
        ->and($second->ended_at->equalTo($first->ended_at))->toBeTrue();
});

it('ends a session only once when two callers race', function () {
    $session = startedSession($this, userWithId(42));
    $stale = Session::query()->findOrFail($session->id);

    $this->travel(30)->seconds();
    expect($session->end(EndReason::Finished))->toBeTrue();

    $this->travel(30)->seconds();
    expect($stale->end(EndReason::TimeLimit))->toBeFalse()
        ->and($stale->end_reason)->toBe(EndReason::Finished)
        ->and($stale->seconds_used)->toBe(30);
});

it("refuses to end someone else's session", function () {
    $session = startedSession($this, userWithId(42));

    $this->actingAs(userWithId(43))->postJson(endedUrl($session), ['reason' => 'finished'])->assertForbidden();

    expect($session->fresh()->isOpen())->toBeTrue();
});

it('requires login to report the end', function () {
    $session = startedSession($this, userWithId(42));

    $this->app['auth']->forgetGuards();
    $this->postJson(endedUrl($session))->assertUnauthorized();

    expect($session->fresh()->isOpen())->toBeTrue();
});

it('returns not found for a session that does not exist', function () {
    $this->actingAs(userWithId(42))->postJson('/interview-spike/session/'.strtolower((string) Str::ulid()).'/ended')->assertNotFound();
    $this->actingAs(userWithId(42))->postJson('/interview-spike/session/not-an-id/ended')->assertNotFound();
});

it('caps the seconds used at the seconds allowed, and records the time limit', function () {
    $user = userWithId(42);
    $session = startedSession($this, $user);

    $this->travel(400)->seconds();

    // The page says the person finished, but the server's clock says the time ran out.
    $this->actingAs($user)
        ->postJson(endedUrl($session), ['reason' => 'finished'])
        ->assertOk()
        ->assertJsonPath('end_reason', 'time_limit')
        ->assertJsonPath('seconds_used', 300);

    expect($session->fresh()->seconds_used)->toBe(300);
});

it('takes only two reasons from the page', function (mixed $claimed, string $recorded) {
    $user = userWithId(42);
    $session = startedSession($this, $user);

    $this->travel(10)->seconds();
    $this->actingAs($user)->postJson(endedUrl($session), ['reason' => $claimed])->assertOk()->assertJsonPath('end_reason', $recorded);
})->with([
    'finished' => ['finished', 'finished'],
    'connection lost' => ['connection_lost', 'connection_lost'],
    'time limit before the deadline' => ['time_limit', 'finished'],
    'replaced' => ['replaced', 'finished'],
    'failed to start' => ['failed_to_start', 'finished'],
    'nonsense' => [['x' => 1], 'finished'],
    'nothing' => [null, 'finished'],
]);

it('accepts the end as a form post, as a beacon sends it', function () {
    $user = userWithId(42);
    $session = startedSession($this, $user);

    $this->actingAs($user)->post(endedUrl($session), ['reason' => 'connection_lost'])->assertOk();

    expect($session->fresh()->end_reason)->toBe(EndReason::ConnectionLost);
});

it("uses the host's own user id when its user implements InterviewUser", function () {
    $user = (new HostUser)->forceFill(['id' => 7]);
    $session = startedSession($this, $user);

    expect($session->user_id)->toBe('host-7');

    // A plain user whose key happens to be 7 is someone else.
    $this->actingAs(userWithId(7))->postJson(endedUrl($session))->assertForbidden();
    $this->actingAs($user)->postJson(endedUrl($session))->assertOk();
});

it("ties a guest's session to their browser session", function () {
    TestCase::$spikeMiddleware = ['web'];
    $this->refreshApplication();
    $this->app->instance(VoiceProvider::class, new FakeVoiceDriver);
    $this->withoutMiddleware(ValidateCsrfToken::class);
    $this->artisan('migrate');

    $session = startedSession($this);
    $token = session('do-interview.guest');

    expect($session->user_id)->toBeNull()
        ->and($token)->toBeString()
        ->and($session->guest_key)->toBe(hash('sha256', $token))
        ->and($session->guest_key)->not->toBe($token);

    // Another browser has no token, or a different one.
    $this->flushSession();
    $this->postJson(endedUrl($session))->assertForbidden();
    $this->withSession(['do-interview.guest' => 'someone-else'])->postJson(endedUrl($session))->assertForbidden();
    expect($session->fresh()->isOpen())->toBeTrue();

    // A signed-in user isn't the guest either.
    $this->flushSession();
    $this->actingAs(userWithId(42))->postJson(endedUrl($session))->assertForbidden();

    $this->app['auth']->forgetGuards();
    $this->withSession(['do-interview.guest' => $token])->postJson(endedUrl($session))->assertOk()->assertJsonPath('end_reason', 'finished');
});
