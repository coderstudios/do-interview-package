<?php

use CoderStudios\DoInterview\Brief\Renderers\GptLiveBriefRenderer;
use CoderStudios\DoInterview\Support\WebSocket\WebSocketException;
use CoderStudios\DoInterview\Tests\Fixtures\FakeWebSocketConnector;
use CoderStudios\DoInterview\Voice\Drivers\OpenAiLiveDriver;
use CoderStudios\DoInterview\Voice\VoiceProviderException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

function endingDriver(FakeWebSocketConnector $sockets, array $config = []): OpenAiLiveDriver
{
    return new OpenAiLiveDriver(app(Factory::class), app(GptLiveBriefRenderer::class), array_merge([
        'api_key' => 'sk-test-not-a-real-key',
        'base_url' => 'https://api.openai.com/v1',
        'end_timeout' => 2,
    ], $config), $sockets);
}

/** The id the driver gave its own session.close, so a test can answer it. */
function closeEventId(FakeWebSocketConnector $sockets): string
{
    return json_decode($sockets->sent[0], true)['event_id'];
}

it('ends a session over the documented sideband', function () {
    Http::fake();
    $sockets = new FakeWebSocketConnector([
        // On attaching, the provider replays recent events before anything new.
        ['type' => 'session.usage.updated', 'usage' => ['seconds' => 310]],
        'not json',
        ['type' => 'session.closed', 'reason' => 'close_requested', 'usage' => ['seconds' => 312]],
    ]);

    endingDriver($sockets)->endSession('live_123');

    expect($sockets->connections)->toHaveCount(1)
        ->and($sockets->connections[0]['url'])->toBe('wss://api.openai.com/v1/live/sessions/live_123/attach')
        ->and($sockets->connections[0]['headers'])->toBe(['Authorization' => 'Bearer sk-test-not-a-real-key'])
        ->and($sockets->sent)->toHaveCount(1)
        ->and(json_decode($sockets->sent[0], true))->toMatchArray(['type' => 'session.close'])
        ->and(closeEventId($sockets))->toStartWith('close_')
        ->and($sockets->closed)->toBeTrue();

    // Ending a session is not an HTTP call.
    Http::assertNothingSent();
});

it('follows the configured base address', function () {
    $sockets = new FakeWebSocketConnector([['type' => 'session.closed']]);

    endingDriver($sockets, ['base_url' => 'http://localhost:8080/v1/'])->endSession('live_9');

    expect($sockets->connections[0]['url'])->toBe('ws://localhost:8080/v1/live/sessions/live_9/attach');
});

it('counts a session the provider no longer has as ended', function (int $status) {
    $sockets = new FakeWebSocketConnector(refusal: new WebSocketException("The WebSocket server refused the connection (HTTP {$status}).", $status));

    endingDriver($sockets)->endSession('live_123');

    expect($sockets->sent)->toBeEmpty();
})->with([404, 410]);

it('fails when the provider refuses the connection for any other reason', function (?int $status) {
    $sockets = new FakeWebSocketConnector(refusal: new WebSocketException('Refused.', $status));

    expect(fn () => endingDriver($sockets)->endSession('live_123'))->toThrow(VoiceProviderException::class, 'did not confirm');
})->with([400, 401, 403, 429, 500, null]);

it('fails when the provider rejects the close', function () {
    $sockets = new FakeWebSocketConnector([
        // The error names our own request, whose id is only known once it has been sent.
        fn (array $sent) => ['type' => 'error', 'error' => ['code' => 'session_not_active', 'message' => 'Some detail', 'client_event_id' => json_decode($sent[0], true)['event_id']]],
    ]);

    expect(fn () => endingDriver($sockets)->endSession('live_123'))->toThrow(VoiceProviderException::class, 'rejected the request (session_not_active)');
    expect($sockets->closed)->toBeTrue();
});

it('ignores an error that is about some other request', function () {
    $sockets = new FakeWebSocketConnector([
        ['type' => 'error', 'error' => ['code' => 'something_else', 'client_event_id' => 'event_from_the_page']],
        ['type' => 'session.closed', 'reason' => 'close_requested'],
    ]);

    endingDriver($sockets)->endSession('live_123');

    expect($sockets->closed)->toBeTrue();
});

it('fails when the provider never confirms', function (array $incoming, string $message) {
    $sockets = new FakeWebSocketConnector($incoming);

    expect(fn () => endingDriver($sockets)->endSession('live_123'))->toThrow(VoiceProviderException::class, $message);
    expect($sockets->closed)->toBeTrue();
})->with([
    'the connection closes first' => [[['type' => 'session.usage.updated'], null], 'The connection closed first'],
    'nothing arrives' => [[], 'sent nothing in time'],
    'the connection breaks' => [[new WebSocketException('The WebSocket connection was lost.')], 'connection was lost'],
]);

it('refuses to end a session without an API key, before connecting', function () {
    $sockets = new FakeWebSocketConnector;

    expect(fn () => endingDriver($sockets, ['api_key' => ''])->endSession('live_123'))->toThrow(VoiceProviderException::class, 'no API key');
    expect($sockets->connections)->toBeEmpty();
});

it('never puts the key in an error', function () {
    $sockets = new FakeWebSocketConnector(refusal: new WebSocketException('The WebSocket server refused the connection (HTTP 401).', 401));

    try {
        endingDriver($sockets)->endSession('live_123');
        $this->fail('Expected an exception');
    } catch (VoiceProviderException $e) {
        expect($e->getMessage())->toContain('HTTP 401')->not->toContain('sk-test');
    }
});
