<?php

namespace CoderStudios\DoInterview\Voice\Drivers;

use CoderStudios\DoInterview\Brief\InterviewBrief;
use CoderStudios\DoInterview\Contracts\VoiceProvider;
use CoderStudios\DoInterview\Support\Money;
use CoderStudios\DoInterview\Voice\ClientSession;
use CoderStudios\DoInterview\Voice\SessionOptions;
use CoderStudios\DoInterview\Voice\Transcript;
use CoderStudios\DoInterview\Voice\VoiceCapabilities;
use CoderStudios\DoInterview\Voice\VoiceProviderException;

/**
 * A voice provider that calls nothing, for tests and offline development.
 */
final class FakeVoiceDriver implements VoiceProvider
{
    /** @var list<array{brief: InterviewBrief, options: SessionOptions}> */
    public array $started = [];

    /** @var list<string> The provider session ids the server asked to end, in order. */
    public array $ended = [];

    /** Set to true to make every endSession() call fail, as an unreachable provider would. */
    public bool $failToEnd = false;

    public function name(): string
    {
        return 'fake';
    }

    public function capabilities(): VoiceCapabilities
    {
        return new VoiceCapabilities(fullDuplex: true, languages: ['en-GB'], transport: 'webrtc-relay', dataChannel: 'events');
    }

    public function startSession(InterviewBrief $brief, SessionOptions $options): ClientSession
    {
        $this->started[] = ['brief' => $brief, 'options' => $options];

        return new ClientSession(
            provider: $this->name(),
            providerSessionId: 'fake_'.count($this->started),
            transport: 'webrtc',
            sdpAnswer: "v=0\r\no=- 0 0 IN IP4 127.0.0.1\r\ns=fake\r\n",
            maxSeconds: $options->maxSeconds,
            clientConfig: ['data_channel' => 'events'],
        );
    }

    public function endSession(string $providerSessionId): void
    {
        if ($this->failToEnd) {
            throw VoiceProviderException::endFailed($this->name(), 'The fake driver was told to fail.');
        }

        $this->ended[] = $providerSessionId;
    }

    public function fetchTranscript(string $providerSessionId): ?Transcript
    {
        return null;
    }

    public function estimateCost(int $seconds): Money
    {
        return new Money(0);
    }
}
