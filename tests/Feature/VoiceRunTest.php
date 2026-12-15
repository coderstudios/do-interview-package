<?php

use CoderStudios\DoInterview\Models\ProviderRun;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Pipeline\RunStatus;
use CoderStudios\DoInterview\Pipeline\Stage;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Sessions\SessionOwner;

function voiceSession(string $provider = 'openai-live'): Session
{
    $session = Session::open(new SessionOwner('42'), 'sample-apprenticeship', $provider, 'default', 300);
    $session->markStarted('live_abc');

    return $session;
}

it('records the voice stage when a session ends, from the seconds used', function () {
    $session = voiceSession();
    expect(ProviderRun::query()->count())->toBe(0);

    $this->travel(90)->seconds();
    $session->end(EndReason::Finished);

    expect(ProviderRun::query()->sole())
        ->stage->toBe(Stage::Voice)
        ->profile->toBe('default')
        ->driver->toBe('openai-live')
        ->model->toBe('gpt-live-1.1')
        ->status->toBe(RunStatus::Ok)
        ->detail->toBe('finished')
        ->duration_ms->toBe(90000)
        ->input_tokens->toBeNull()
        ->output_tokens->toBeNull()
        // 90 seconds at $0.05 a minute.
        ->estimated_cost_micros->toBe(75000)
        ->currency->toBe('USD')
        ->session_id->toBe($session->id);
});

it('records the voice stage once, however many callers end the session', function () {
    $session = voiceSession();
    $this->travel(30)->seconds();

    expect($session->end(EndReason::TimeLimit))->toBeTrue()
        ->and($session->end(EndReason::Finished))->toBeFalse()
        ->and(Session::query()->findOrFail($session->id)->end(EndReason::ConnectionLost))->toBeFalse();

    expect(ProviderRun::query()->sole()->detail)->toBe('time_limit');
});

it('records a session that never started as a failed run with no cost', function () {
    $session = Session::open(new SessionOwner('42'), 'sample-apprenticeship', 'openai-live', 'default', 300);

    $session->end(EndReason::FailedToStart);

    expect(ProviderRun::query()->sole())
        ->status->toBe(RunStatus::Failed)
        ->detail->toBe('failed_to_start')
        ->duration_ms->toBe(0)
        ->estimated_cost_micros->toBeNull();
});

it('still ends the session when the provider is one no driver knows', function () {
    $session = voiceSession('retired-provider');
    $this->travel(10)->seconds();

    expect($session->end(EndReason::Finished))->toBeTrue();
    expect(ProviderRun::query()->sole())
        ->driver->toBe('retired-provider')
        ->model->toBeNull()
        ->estimated_cost_micros->toBeNull();
});
