<?php

use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Models\TranscriptTurn;
use CoderStudios\DoInterview\Tests\TestCase;
use CoderStudios\DoInterview\Voice\Transcript;
use CoderStudios\DoInterview\Voice\TranscriptStorageException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

const TURNS_OFFER = "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\n";

// Words that must never reach a log or an error.
const SPOKEN = 'I once led a team of four on the canal project';

function turnsUser(int $id = 42): User
{
    return (new User)->forceFill(['id' => $id]);
}

function sessionWithTurnsUrl(TestCase $test, User $user): array
{
    $response = $test->actingAs($user)->postJson('/interview-spike/session', ['sdp' => TURNS_OFFER])->assertCreated();

    return [Session::query()->findOrFail($response->json('id')), $response->json('turns_url')];
}

function turn(int $seq, string $speaker, string $text, ?int $start = null, ?int $end = null): array
{
    return ['seq' => $seq, 'speaker' => $speaker, 'text' => $text, 'start_ms' => $start, 'end_ms' => $end];
}

beforeEach(function () {
    config()->set('do-interview.profiles.default.voice.driver', 'fake');
    $this->withoutMiddleware(ValidateCsrfToken::class);
    $this->freezeSecond();
    $this->user = turnsUser();
    [$this->session, $this->url] = sessionWithTurnsUrl($this, $this->user);
});

it('gives the page the address to post turns to', function () {
    expect($this->url)->toBe(route('do-interview.spike.turns', ['session' => $this->session->id]))
        ->and($this->url)->toEndWith("/interview-spike/session/{$this->session->id}/turns");
});

it('saves turns in order, with their times', function () {
    // Posted out of order, and over two posts.
    $this->actingAs($this->user)->postJson($this->url, ['turns' => [
        turn(1, 'user', 'Hello, I am Sam.', 2100, 3900),
        turn(0, 'interviewer', "I'm an AI interviewer. Shall we begin?", 0, 1800),
    ]])->assertOk()->assertExactJson(['saved' => 2]);

    $this->actingAs($this->user)->postJson($this->url, ['turns' => [turn(2, 'interviewer', 'Tell me about yourself.', 4000, 5200)]])->assertOk();

    $transcript = $this->session->transcript();

    expect($transcript)->toBeInstanceOf(Transcript::class)
        ->and($transcript->isEmpty())->toBeFalse()
        ->and($transcript->turns)->toBe([
            ['speaker' => 'interviewer', 'text' => "I'm an AI interviewer. Shall we begin?", 'start_ms' => 0, 'end_ms' => 1800],
            ['speaker' => 'user', 'text' => 'Hello, I am Sam.', 'start_ms' => 2100, 'end_ms' => 3900],
            ['speaker' => 'interviewer', 'text' => 'Tell me about yourself.', 'start_ms' => 4000, 'end_ms' => 5200],
        ]);
});

it('has an empty transcript before anything is posted', function () {
    expect($this->session->transcript()->isEmpty())->toBeTrue();
});

it('replaces a turn that is posted again', function () {
    $this->actingAs($this->user)->postJson($this->url, ['turns' => [turn(0, 'user', 'I once led', 1000, 1500)]])->assertOk();
    // The same turn, grown, and sent twice as a retry would.
    $grown = ['turns' => [turn(0, 'user', SPOKEN, 1000, 4200)]];
    $this->actingAs($this->user)->postJson($this->url, $grown)->assertOk();
    $this->actingAs($this->user)->postJson($this->url, $grown)->assertOk();

    expect(TranscriptTurn::query()->count())->toBe(1)
        ->and($this->session->transcript()->turns)->toBe([['speaker' => 'user', 'text' => SPOKEN, 'start_ms' => 1000, 'end_ms' => 4200]]);
});

it('keeps the later of two turns with the same number in one post', function () {
    $this->actingAs($this->user)->postJson($this->url, ['turns' => [turn(0, 'user', 'first'), turn(0, 'user', 'second')]])
        ->assertOk()->assertExactJson(['saved' => 1]);

    expect($this->session->transcript()->turns[0]['text'])->toBe('second');
});

it('accepts turns as a form post, as a beacon sends them', function () {
    $this->actingAs($this->user)
        ->post($this->url, ['turns' => json_encode([turn(0, 'user', SPOKEN, 10, 20)])])
        ->assertOk();

    expect($this->session->transcript()->turns)->toBe([['speaker' => 'user', 'text' => SPOKEN, 'start_ms' => 10, 'end_ms' => 20]]);
});

it('removes control characters and keeps line breaks', function () {
    $this->actingAs($this->user)->postJson($this->url, ['turns' => [turn(0, 'user', "one\x00\x07 two\nthree\x1b")]])->assertOk();

    expect($this->session->transcript()->turns[0]['text'])->toBe("one two\nthree");
});

it("refuses turns for someone else's session", function () {
    $this->actingAs(turnsUser(43))->postJson($this->url, ['turns' => [turn(0, 'user', SPOKEN)]])->assertForbidden();

    $this->app['auth']->forgetGuards();
    $this->postJson($this->url, ['turns' => [turn(0, 'user', SPOKEN)]])->assertUnauthorized();

    expect(TranscriptTurn::query()->count())->toBe(0);
});

it('returns not found for a session that does not exist', function () {
    $this->actingAs($this->user)->postJson('/interview-spike/session/01jf0000000000000000000000/turns', ['turns' => [turn(0, 'user', 'x')]])->assertNotFound();
});

it('takes turns for a minute after the session ends, then refuses them', function () {
    $this->travel(30)->seconds();
    $this->actingAs($this->user)->postJson("/interview-spike/session/{$this->session->id}/ended")->assertOk();

    $this->travel(60)->seconds();
    $this->actingAs($this->user)->postJson($this->url, ['turns' => [turn(0, 'user', 'the last words')]])->assertOk();

    $this->travel(1)->seconds();
    $this->actingAs($this->user)->postJson($this->url, ['turns' => [turn(1, 'user', 'too late')]])
        ->assertStatus(409)
        ->assertJsonPath('message', 'This session has ended, and its transcript is closed.');

    expect(TranscriptTurn::query()->pluck('text')->all())->toBe(['the last words']);
});

it('refuses turns that break a limit', function (array $turns, string $field) {
    config()->set('do-interview.transcript.max_turns', 400);
    config()->set('do-interview.transcript.max_turn_characters', 4000);
    config()->set('do-interview.transcript.max_turns_per_post', 50);

    $this->actingAs($this->user)->postJson($this->url, ['turns' => $turns])->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(TranscriptTurn::query()->count())->toBe(0);
})->with([
    'a turn that is too long' => [[turn(0, 'user', str_repeat('a', 4001))], 'turns.0.text'],
    'a turn number past the cap' => [[turn(400, 'user', 'x')], 'turns.0.seq'],
    'a negative turn number' => [[turn(-1, 'user', 'x')], 'turns.0.seq'],
    'too many turns in one post' => [array_map(fn (int $i) => turn($i, 'user', 'x'), range(0, 50)), 'turns'],
    'an unknown speaker' => [[turn(0, 'system', 'x')], 'turns.0.speaker'],
    'no text' => [[turn(0, 'user', '')], 'turns.0.text'],
    'a time that is not a number' => [[['seq' => 0, 'speaker' => 'user', 'text' => 'x', 'start_ms' => 'soon']], 'turns.0.start_ms'],
    'an extra field' => [[['seq' => 0, 'speaker' => 'user', 'text' => 'x', 'session_id' => 'other']], 'turns.0'],
    'no turns' => [[], 'turns'],
    'turns that are not a list' => [['a' => turn(0, 'user', 'x')], 'turns'],
]);

it('accepts a turn at the length limit and the last turn number', function () {
    $this->actingAs($this->user)->postJson($this->url, ['turns' => [turn(399, 'user', str_repeat('é', 4000))]])->assertOk();

    expect(TranscriptTurn::query()->sole()->seq)->toBe(399);
});

it('refuses a post that is not turns at all', function (mixed $turns) {
    $this->actingAs($this->user)->postJson($this->url, ['turns' => $turns])->assertUnprocessable();
})->with(['a string that is not JSON' => ['hello'], 'a number' => [7], 'nothing' => [null]]);

it('rate limits posts per session', function () {
    config()->set('do-interview.transcript.posts_per_minute', 3);

    foreach (range(0, 2) as $i) {
        $this->actingAs($this->user)->postJson($this->url, ['turns' => [turn($i, 'user', 'x')]])->assertOk();
    }
    $this->actingAs($this->user)->postJson($this->url, ['turns' => [turn(3, 'user', 'x')]])->assertTooManyRequests();

    // Another session of the same person has its own allowance.
    [, $otherUrl] = sessionWithTurnsUrl($this, $this->user);
    $this->actingAs($this->user)->postJson($otherUrl, ['turns' => [turn(0, 'user', 'x')]])->assertOk();
});

it('puts nothing of the text in the log', function () {
    Log::spy();

    $this->actingAs($this->user)->postJson($this->url, ['turns' => [turn(0, 'user', SPOKEN)]])->assertOk();
    // A refused post, too: the error names the field, not what was in it.
    $refused = $this->actingAs($this->user)->postJson($this->url, ['turns' => [turn(0, 'user', str_repeat(SPOKEN, 200))]])->assertUnprocessable();

    expect($refused->getContent())->not->toContain('canal');
    foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
        Log::shouldNotHaveReceived($level, fn (...$arguments) => str_contains(json_encode($arguments), 'canal'));
    }
});

it('keeps the text out of the error when the database fails', function () {
    Exceptions::fake();
    Schema::drop('iv_transcript_turns');

    $response = $this->actingAs($this->user)->postJson($this->url, ['turns' => [turn(0, 'user', SPOKEN)]])->assertStatus(500);

    expect($response->getContent())->not->toContain('canal');
    Exceptions::assertReported(fn (TranscriptStorageException $e) => ! str_contains($e->getMessage(), 'canal')
        && $e->getPrevious() === null
        && str_contains($e->getMessage(), $this->session->id));
    Exceptions::assertNotReported(QueryException::class);
});

it('deletes the turns with their session', function () {
    $this->actingAs($this->user)->postJson($this->url, ['turns' => [turn(0, 'user', SPOKEN)]])->assertOk();

    $this->session->delete();

    expect(TranscriptTurn::query()->count())->toBe(0);
});

it('keeps the download button and posts turns from the page', function () {
    $this->actingAs($this->user)->get('/interview-spike')
        ->assertOk()
        ->assertSee('Download transcript')
        ->assertSee('turns_url', false)
        ->assertSee('sendBeacon', false);
});
