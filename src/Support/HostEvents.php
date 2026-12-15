<?php

namespace CoderStudios\DoInterview\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fires the events a host listens to. Two promises are kept here. An event is fired after the
 * database has committed what it reports, so a listener never acts on a change that is then
 * rolled back. And a listener that throws does not stop the engine: the session it was told
 * about still has to be closed at the provider. The host's exception goes to the host's own
 * exception handler.
 */
final class HostEvents
{
    public static function fire(Model $about, object $event): void
    {
        $fire = static function () use ($about, $event): void {
            try {
                event($event);
            } catch (Throwable $e) {
                Log::error('do-interview.event.listener_failed', ['event' => class_basename($event), 'about' => $about->getKey(), 'error' => $e::class]);
                rescue(fn () => report($e), report: false);
            }
        };

        try {
            // Straight away when no transaction is open.
            $about->getConnection()->afterCommit($fire);
        } catch (Throwable) {
            // No transaction manager: nothing can be waited for.
            $fire();
        }
    }
}
