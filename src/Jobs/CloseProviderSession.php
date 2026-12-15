<?php

namespace CoderStudios\DoInterview\Jobs;

use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Sessions\SessionStopper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Closes the provider's session for a row that has already ended: the page said it was over, or a
 * newer session replaced it. The page's word is not proof, so the server closes it itself.
 */
final class CloseProviderSession implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** One attempt. A failure is tried again at the session's deadline, by the scheduled command. */
    public int $tries = 1;

    public function __construct(public readonly string $sessionId)
    {
        $this->onQueue(config('do-interview.queue'));
    }

    public function handle(SessionStopper $stopper): void
    {
        $session = Session::query()->find($this->sessionId);

        // An open session is not this job's to close.
        if ($session === null || $session->isOpen()) {
            return;
        }

        $stopper->closeAtProvider($session);
    }
}
