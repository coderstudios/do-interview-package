<?php

namespace CoderStudios\DoInterview\Voice\Drivers;

use CoderStudios\DoInterview\Brief\InterviewBrief;
use CoderStudios\DoInterview\Brief\Renderers\GptLiveBriefRenderer;
use CoderStudios\DoInterview\Contracts\VoiceProvider;
use CoderStudios\DoInterview\Support\Money;
use CoderStudios\DoInterview\Support\WebSocket\WebSocketConnector;
use CoderStudios\DoInterview\Support\WebSocket\WebSocketException;
use CoderStudios\DoInterview\Voice\ClientSession;
use CoderStudios\DoInterview\Voice\SessionOptions;
use CoderStudios\DoInterview\Voice\Transcript;
use CoderStudios\DoInterview\Voice\VoiceCapabilities;
use CoderStudios\DoInterview\Voice\VoiceProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;

/**
 * OpenAI GPT-Live over WebRTC (developers.openai.com/api/docs/guides/live).
 *
 * The browser builds an SDP offer and sends it to our server; this driver posts it to
 * POST /v1/live/sessions with the project API key and hands the SDP answer back. The browser
 * then talks to OpenAI directly over WebRTC, with JSON events on the "oai-events" data channel.
 *
 * Ending a session from the server uses the documented "sideband": a WebSocket from our server to
 * wss://.../v1/live/sessions/{session_id}/attach, on which we send session.close and wait for
 * session.closed (developers.openai.com/api/reference/resources/live/sideband-websocket, read
 * 14 December 2026). The session cannot be given a maximum length when it is created.
 */
final class OpenAiLiveDriver implements VoiceProvider
{
    /** The data channel the session's JSON events arrive on. */
    public const DATA_CHANNEL = 'oai-events';

    /**
     * @param  array{api_key?: string|null, base_url?: string, model?: string, voice?: string, timeout?: int, end_timeout?: int|float, price_per_minute_usd?: float}  $config
     */
    public function __construct(
        private readonly Http $http,
        private readonly GptLiveBriefRenderer $renderer,
        private readonly array $config,
        private readonly WebSocketConnector $sockets,
    ) {}

    public function name(): string
    {
        return 'openai-live';
    }

    public function capabilities(): VoiceCapabilities
    {
        // A session can't be given a length limit when it is created, so the app enforces its own
        // (endSession). OpenAI's reference says connected calls are limited to two hours.
        return new VoiceCapabilities(fullDuplex: true, languages: ['en-GB', 'en'], transport: 'webrtc-relay', dataChannel: self::DATA_CHANNEL);
    }

    public function startSession(InterviewBrief $brief, SessionOptions $options): ClientSession
    {
        $key = $this->config['api_key'] ?? null;
        if (! is_string($key) || $key === '') {
            throw VoiceProviderException::missingCredentials($this->name());
        }
        if ($options->sdpOffer === null || $options->sdpOffer === '') {
            throw VoiceProviderException::missingOffer($this->name());
        }

        $payload = [
            'session' => [
                'model' => $this->config['model'] ?? 'gpt-live-1.1',
                'instructions' => $this->renderer->render($brief),
                'audio' => ['output' => ['voice' => $options->voice ?? $this->config['voice'] ?? 'vesper']],
                // Nothing is stored at OpenAI. Recording mode (build.md 3a) is handled by the app.
                'store' => false,
            ],
            'transport' => ['type' => 'webrtc', 'sdp' => $options->sdpOffer],
        ];

        try {
            $response = $this->http
                ->withToken($key)
                ->acceptJson()
                ->timeout($this->config['timeout'] ?? 15)
                ->post(rtrim($this->config['base_url'] ?? 'https://api.openai.com/v1', '/').'/live/sessions', $payload);
        } catch (ConnectionException) {
            throw VoiceProviderException::requestFailed($this->name(), 0, 'Could not reach the provider.');
        }

        if ($response->failed()) {
            $detail = $response->json('error.message');

            throw VoiceProviderException::requestFailed($this->name(), $response->status(), is_string($detail) ? $detail : null);
        }

        $sessionId = $response->json('session.id');
        $answer = $response->json('transport.sdp');
        if (! is_string($sessionId) || ! is_string($answer) || $sessionId === '' || $answer === '') {
            throw VoiceProviderException::unexpectedResponse($this->name());
        }

        return new ClientSession(
            provider: $this->name(),
            providerSessionId: $sessionId,
            transport: 'webrtc',
            sdpAnswer: $answer,
            maxSeconds: $options->maxSeconds,
            clientConfig: ['data_channel' => self::DATA_CHANNEL],
        );
    }

    public function endSession(string $providerSessionId): void
    {
        $key = $this->config['api_key'] ?? null;
        if (! is_string($key) || $key === '') {
            throw VoiceProviderException::missingCredentials($this->name());
        }
        if ($providerSessionId === '') {
            throw VoiceProviderException::endFailed($this->name(), 'There is no session ID.');
        }

        $base = (string) preg_replace('#^http#i', 'ws', rtrim($this->config['base_url'] ?? 'https://api.openai.com/v1', '/'));
        $timeout = max(1.0, (float) ($this->config['end_timeout'] ?? 10));
        $deadline = microtime(true) + $timeout;

        try {
            $socket = $this->sockets->connect(
                $base.'/live/sessions/'.rawurlencode($providerSessionId).'/attach',
                ['Authorization' => 'Bearer '.$key],
                $timeout,
            );
        } catch (WebSocketException $e) {
            // OpenAI doesn't document its answer for a session that has already closed. "Not
            // found" and "gone" can only mean there is no session left to end. Every other
            // refusal, a wrong key for one, may leave a session running, so it counts as a failure.
            if (in_array($e->httpStatus, [404, 410], true)) {
                return;
            }

            throw VoiceProviderException::endFailed($this->name(), $e->getMessage());
        }

        // Our own id for the request, so an error can be matched to it. On attaching, the provider
        // replays the last few seconds of events, which may hold errors that are not about us.
        $eventId = 'close_'.bin2hex(random_bytes(8));

        try {
            $socket->send((string) json_encode(['type' => 'session.close', 'event_id' => $eventId]));

            while (($remaining = $deadline - microtime(true)) > 0) {
                $message = $socket->receive($remaining);
                if ($message === null) {
                    throw VoiceProviderException::endFailed($this->name(), 'The connection closed first.');
                }

                $event = json_decode($message, true);
                $type = is_array($event) ? ($event['type'] ?? null) : null;

                if ($type === 'session.closed') {
                    return;
                }
                if ($type === 'error' && ($event['error']['client_event_id'] ?? null) === $eventId) {
                    $code = $event['error']['code'] ?? null;

                    throw VoiceProviderException::endFailed($this->name(), 'The provider rejected the request'.(is_string($code) ? " ({$code})." : '.'));
                }
            }

            throw VoiceProviderException::endFailed($this->name(), 'It did not answer in time.');
        } catch (WebSocketException $e) {
            throw VoiceProviderException::endFailed($this->name(), $e->getMessage());
        } finally {
            $socket->close();
        }
    }

    public function fetchTranscript(string $providerSessionId): ?Transcript
    {
        // GPT-Live streams transcripts as data-channel events and has no transcript endpoint.
        return null;
    }

    public function estimateCost(int $seconds): Money
    {
        $perMinute = (float) ($this->config['price_per_minute_usd'] ?? 0.05);

        return Money::fromDecimal(max(0, $seconds) * $perMinute / 60);
    }
}
