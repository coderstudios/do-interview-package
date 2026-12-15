<?php

namespace CoderStudios\DoInterview\Http\Controllers;

use CoderStudios\DoInterview\Jobs\CloseProviderSession;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The page reports that its session has ended. Only the session's owner may. The answer is the
 * record as it now stands, so a second call (a retry, or a beacon as the page closes) changes
 * nothing and reads the same.
 */
final class SessionEndedController
{
    public function __invoke(Request $request, string $session): JsonResponse
    {
        // Looked up here, not by route binding, so it works whatever middleware the host has set.
        $record = Session::query()->find($session);
        abort_if($record === null, 404);
        abort_unless($record->isOwnedBy(SessionOwner::fromRequest($request)), 403);

        // Only the reason is read from the page. The time used is worked out from the server's clock.
        if ($record->isOpen() && $record->endFromPage($request->input('reason')) && $record->mayBeRunningAtProvider()) {
            // The page's word is not proof that the provider's session has closed, and that is the
            // one that costs money. So the server closes it too.
            try {
                CloseProviderSession::dispatch($record->id);
            } catch (Throwable $e) {
                // The scheduled command closes it at the deadline instead.
                Log::error('do-interview.stop.not_queued', ['session' => $record->id, 'error' => $e::class]);
            }
        }

        return response()->json([
            'id' => $record->id,
            'ended' => true,
            'end_reason' => $record->end_reason?->value,
            'seconds_used' => $record->seconds_used,
        ]);
    }
}
