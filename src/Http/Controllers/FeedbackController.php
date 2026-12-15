<?php

namespace CoderStudios\DoInterview\Http\Controllers;

use CoderStudios\DoInterview\Debriefs\DebriefStatus;
use CoderStudios\DoInterview\Models\Debrief;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Retention\Keeping;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The feedback on a session: a page, and the address the page asks while the report is written.
 * Who may see either is decided in one place, the gate ability `do-interview.view`.
 */
final class FeedbackController
{
    public function __construct(private readonly Keeping $keeping) {}

    public function show(Request $request, string $session, ViewFactory $views): Response
    {
        [$record, $debrief] = $this->find($session);
        $state = $this->state($record, $debrief);

        $page = $views->make('do-interview::feedback', [
            'state' => $state,
            'report' => $state === 'ready' ? $debrief?->report : null,
            // The transcript is shown once the session is over, whatever became of the feedback.
            'turns' => $record->isOpen() || $state === 'deleted' ? [] : $record->transcript()->turns,
            'statusUrl' => route($request->route()?->getName().'.status', ['session' => $record->id]),
            // The pages the interview's background came from, if research ran.
            'sources' => $state === 'deleted' || $record->isOpen() || $record->interview === null ? [] : InterviewController::sources($record->interview),
            // When all of this is deleted, and the controls to save it or delete it now.
            'keeping' => match (true) {
                $state === 'deleted' => null,
                $record->interview !== null => $this->keeping->forInterview($record->interview, $request, $record),
                default => $this->keeping->forSession($record),
            },
        ]);

        // A report is personal: no cache, shared or the browser's own, should keep it.
        return response($page)->header('Cache-Control', 'no-store, private');
    }

    public function status(string $session): JsonResponse
    {
        [$record, $debrief] = $this->find($session);

        return response()->json(['status' => $this->state($record, $debrief)])->header('Cache-Control', 'no-store, private');
    }

    /**
     * @return array{Session, Debrief|null}
     */
    private function find(string $session): array
    {
        // Looked up here, not by route binding, so it works whatever middleware the host has set.
        $record = Session::query()->find($session);
        abort_if($record === null, 404);
        abort_unless(Gate::allows('do-interview.view', $record), 403);

        return [$record, Debrief::query()->where('session_id', $record->id)->first()];
    }

    /**
     * What the page shows: deleted, in_progress, pending, ready, too_short, failed, or none when the
     * session ended with no feedback owed.
     */
    private function state(Session $record, ?Debrief $debrief): string
    {
        return match (true) {
            $record->contentDeleted() => 'deleted',
            $record->isOpen() => 'in_progress',
            $debrief === null => 'none',
            // A report that can't be read is not shown as ready.
            $debrief->status === DebriefStatus::Ready && ! is_array($debrief->report) => 'failed',
            default => $debrief->status->value,
        };
    }
}
