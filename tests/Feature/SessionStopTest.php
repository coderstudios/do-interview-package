<?php

use CoderStudios\DoInterview\Console\EndOverdueSessions;
use CoderStudios\DoInterview\Jobs\CloseProviderSession;
use CoderStudios\DoInterview\Jobs\EndSessionAtDeadline;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use CoderStudios\DoInterview\Sessions\SessionStopper;
use CoderStudios\DoInterview\Tests\TestCase;
use CoderStudios\DoInterview\Voice\VoiceManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

const STOP_OFFER = "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\n";

function stopUser(int $id = 42): User
{
    return (new User)->forceFill(['id' => $id]);
}

function startSessionAs(TestCase $test, ?User $user = null): Session
{
    $id = ($user ? $test->actingAs($user) : $test)
        ->postJson('/interview-spike/session', ['sdp' => STOP_OFFER])
        ->assertCreated()
        ->json('id');

    return Session::query()->findOrFail($id);
}

function runDeadlineJob(Session $session): void
{
    (new EndSessionAtDeadline($session->id))->handle(app(SessionStopper::class));
}

beforeEach(function () {
    // The fake driver comes from the profile, so the stop and the spike share one instance.
    config()->set('do-interview.profiles.default.voice.driver', 'fake');
    $this->fake = app(VoiceManager::class)->driver('fake');
    $this->withoutMiddleware(ValidateCsrfToken::class);
    $this->freezeSecond();
});

afterEach(function () {
    TestCase::$spikeMiddleware = ['web', 'auth'];
});

it('queues the stop when a session starts, for the deadline plus the grace', function () {
    Queue::fake();
    config()->set('do-interview.queue', 'interviews');

    $session = startSessionAs($this, stopUser());

    Queue::assertPushedOn('interviews', EndSessionAtDeadline::class, fn (EndSessionAtDeadline $job) => $job->sessionId === $session->id
        && $job->delay->equalTo($session->must_end_by->addSeconds(15)));
    // The job carries the id and nothing else.
    expect(array_keys(get_object_vars(new EndSessionAtDeadline($session->id))))->toContain('sessionId')
        ->and(serialize(new EndSessionAtDeadline($session->id)))->not->toContain('apprenticeship');
});

it('ends the session at the deadline', function () {
    Queue::fake();
    $session = startSessionAs($this, stopUser());

    $this->travel(315)->seconds();
    runDeadlineJob($session);

    $session->refresh();

    expect($session->end_reason)->toBe(EndReason::TimeLimit)
        ->and($session->seconds_used)->toBe(300)
        ->and($session->provider_closed_at)->not->toBeNull()
        ->and($this->fake->ended)->toBe(['fake_1']);
});

it('leaves the session alone when the job runs before the deadline', function () {
    // The sync queue can't delay a job, so the job runs as the session starts.
    $session = startSessionAs($this, stopUser());

    expect($session->isOpen())->toBeTrue()->and($this->fake->ended)->toBeEmpty();

    $this->travel(314)->seconds();
    runDeadlineJob($session);

    expect($session->fresh()->isOpen())->toBeTrue()->and($this->fake->ended)->toBeEmpty();
});

it('does not end the session twice when the page got there first', function () {
    $user = stopUser();
    $session = startSessionAs($this, $user);

    $this->travel(100)->seconds();
    $this->actingAs($user)->postJson("/interview-spike/session/{$session->id}/ended", ['reason' => 'finished'])->assertOk();

    // The server did not take the page's word for it: it closed the provider's session itself.
    expect($this->fake->ended)->toBe(['fake_1'])
        ->and($session->fresh()->provider_closed_at)->not->toBeNull();

    $this->travel(215)->seconds();
    runDeadlineJob($session);
    $this->artisan('do-interview:end-overdue')->assertSuccessful();

    $session->refresh();

    expect($session->end_reason)->toBe(EndReason::Finished)
        ->and($session->seconds_used)->toBe(100)
        ->and($this->fake->ended)->toBe(['fake_1']);
});

it('closes the provider session only once when the page reports the end twice', function () {
    Queue::fake();
    $user = stopUser();
    $session = startSessionAs($this, $user);

    $this->actingAs($user)->postJson("/interview-spike/session/{$session->id}/ended")->assertOk();
    $this->actingAs($user)->postJson("/interview-spike/session/{$session->id}/ended")->assertOk();

    Queue::assertPushed(CloseProviderSession::class, 1);
});

it('catches a session whose job was lost', function () {
    Queue::fake();
    $session = startSessionAs($this, stopUser());

    // Past the deadline, but still inside the grace: the page's own close may yet arrive.
    $this->travel(310)->seconds();
    $this->artisan('do-interview:end-overdue')->assertSuccessful();
    expect($session->fresh()->isOpen())->toBeTrue();

    $this->travel(5)->seconds();
    $this->artisan('do-interview:end-overdue')->expectsOutputToContain('Ended 1 overdue session(s).')->assertSuccessful();

    $session->refresh();

    expect($session->end_reason)->toBe(EndReason::TimeLimit)
        ->and($session->seconds_used)->toBe(300)
        ->and($session->provider_closed_at)->not->toBeNull()
        ->and($this->fake->ended)->toBe(['fake_1']);

    // And it is left alone after that.
    $this->travel(60)->seconds();
    $this->artisan('do-interview:end-overdue')->expectsOutputToContain('Ended 0 overdue session(s).');
    expect($this->fake->ended)->toBe(['fake_1']);
});

it('tries again when the provider could not be reached, then gives up', function () {
    Queue::fake();
    Log::spy();
    $session = startSessionAs($this, stopUser());
    $this->fake->failToEnd = true;

    $this->travel(315)->seconds();
    $this->artisan('do-interview:end-overdue')->expectsOutputToContain('1 could not be confirmed closed')->assertSuccessful();

    // The record is ended at once. The provider's session is still not known to be closed.
    $session->refresh();
    expect($session->end_reason)->toBe(EndReason::TimeLimit)
        ->and($session->provider_closed_at)->toBeNull();
    Log::shouldHaveReceived('warning')->with('do-interview.stop.failed', Mockery::on(fn (array $context) => $context['session'] === $session->id && $context['provider'] === 'fake'));

    $this->fake->failToEnd = false;
    $this->travel(60)->seconds();
    $this->artisan('do-interview:end-overdue')->expectsOutputToContain('Ended 1 overdue session(s).');

    expect($session->fresh()->provider_closed_at)->not->toBeNull()
        ->and($this->fake->ended)->toBe(['fake_1']);
});

it('stops trying once the provider has been unreachable for too long', function () {
    Queue::fake();
    config()->set('do-interview.stop.give_up_after_seconds', 600);
    $session = startSessionAs($this, stopUser());
    $this->fake->failToEnd = true;

    $this->travel(315)->seconds();
    $this->artisan('do-interview:end-overdue');

    // Ten minutes past the deadline it is no longer chased.
    $this->fake->failToEnd = false;
    $this->travel(600)->seconds();
    $this->artisan('do-interview:end-overdue')->expectsOutputToContain('Ended 0 overdue session(s).');

    expect($this->fake->ended)->toBeEmpty()
        ->and($session->fresh()->end_reason)->toBe(EndReason::TimeLimit);
});

it('ends an old open session even after the time to give up', function () {
    Queue::fake();
    $session = startSessionAs($this, stopUser());

    // The scheduler was not running for an hour.
    $this->travel(3600)->seconds();
    $this->artisan('do-interview:end-overdue')->expectsOutputToContain('Ended 1 overdue session(s).');

    expect($session->fresh()->end_reason)->toBe(EndReason::TimeLimit)
        ->and($this->fake->ended)->toBe(['fake_1']);
});

it('closes at the deadline a session the page reported as over while the provider was unreachable', function () {
    $user = stopUser();
    $session = startSessionAs($this, $user);
    $this->fake->failToEnd = true;

    $this->travel(20)->seconds();
    $this->actingAs($user)->postJson("/interview-spike/session/{$session->id}/ended", ['reason' => 'finished'])->assertOk();

    expect($session->fresh()->end_reason)->toBe(EndReason::Finished)
        ->and($session->fresh()->provider_closed_at)->toBeNull();

    // A page that lied could still be talking. Its time runs out like anyone else's.
    $this->fake->failToEnd = false;
    $this->travel(295)->seconds();
    $this->artisan('do-interview:end-overdue');

    $session->refresh();

    expect($this->fake->ended)->toBe(['fake_1'])
        ->and($session->provider_closed_at)->not->toBeNull()
        ->and($session->end_reason)->toBe(EndReason::Finished)
        ->and($session->seconds_used)->toBe(20);
});

it('ends an open row that never got a provider session', function () {
    $session = Session::open(new SessionOwner('42'), 'sample-apprenticeship', 'fake', 'default', 300);

    $this->travel(315)->seconds();
    $this->artisan('do-interview:end-overdue')->expectsOutputToContain('Ended 1 overdue session(s).');

    expect($session->fresh()->end_reason)->toBe(EndReason::TimeLimit)
        ->and($this->fake->ended)->toBeEmpty();
});

it('does not fail the command when a session names a driver that no longer exists', function () {
    Log::spy();
    $session = Session::open(new SessionOwner('42'), 'sample-apprenticeship', 'retired-driver', 'default', 300);
    $session->markStarted('abc');

    $this->travel(315)->seconds();
    $this->artisan('do-interview:end-overdue')->assertSuccessful();

    expect($session->fresh()->end_reason)->toBe(EndReason::TimeLimit);
    Log::shouldHaveReceived('warning')->with('do-interview.stop.failed', Mockery::on(fn (array $context) => $context['error'] === InvalidArgumentException::class));
});

it('ends the old session when the same person starts another', function () {
    $user = stopUser();
    $first = startSessionAs($this, $user);
    $other = startSessionAs($this, stopUser(43));

    $this->travel(40)->seconds();
    $second = startSessionAs($this, $user);

    $first->refresh();

    expect($first->end_reason)->toBe(EndReason::Replaced)
        ->and($first->seconds_used)->toBe(40)
        ->and($first->provider_closed_at)->not->toBeNull()
        ->and($this->fake->ended)->toBe(['fake_1'])
        ->and($second->isOpen())->toBeTrue()
        ->and($other->fresh()->isOpen())->toBeTrue();
});

it('gives a guest one open session too', function () {
    TestCase::$spikeMiddleware = ['web'];
    $this->refreshApplication();
    config()->set('do-interview.profiles.default.voice.driver', 'fake');
    $this->withoutMiddleware(ValidateCsrfToken::class);
    $this->artisan('migrate');

    $first = startSessionAs($this);
    $second = startSessionAs($this);

    // Another browser is another guest.
    $this->flushSession();
    $third = startSessionAs($this);

    expect($first->fresh()->end_reason)->toBe(EndReason::Replaced)
        ->and($second->fresh()->isOpen())->toBeTrue()
        ->and($third->fresh()->isOpen())->toBeTrue();
});

it('still starts a session when the stop cannot be queued', function () {
    Log::spy();
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('queue is down'));

    $session = startSessionAs($this, stopUser());

    expect($session->isOpen())->toBeTrue();
    Log::shouldHaveReceived('error')->with('do-interview.stop.not_queued', Mockery::on(fn (array $context) => $context['session'] === $session->id));
});

it('schedules the backstop every minute', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'do-interview:end-overdue'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and(app(Kernel::class)->all())->toHaveKey('do-interview:end-overdue')
        ->and(EndOverdueSessions::class)->toBeString();
});
