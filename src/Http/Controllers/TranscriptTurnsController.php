<?php

namespace CoderStudios\DoInterview\Http\Controllers;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Models\TranscriptTurn;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use CoderStudios\DoInterview\Voice\TranscriptStorageException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The page posts the turns of its conversation as they are spoken. The provider has no transcript
 * to fetch afterwards, so this is the only copy. A turn posted again replaces the one before, so
 * the page can post a turn while it is still growing, and can retry.
 */
final class TranscriptTurnsController
{
    public function __invoke(Request $request, string $session): JsonResponse
    {
        $record = Session::query()->find($session);
        abort_if($record === null, 404);
        abort_unless($record->isOwnedBy(SessionOwner::fromRequest($request)), 403);

        // A session whose content has been deleted takes no more.
        if ($record->content_deleted_at !== null) {
            return response()->json(['message' => 'This session has ended, and its transcript is closed.'], 409);
        }

        // Turns are taken while the session is open, and for a short while after it ends, so the
        // last words still arrive. After that the transcript is closed.
        $window = max(0, (int) config('do-interview.transcript.accept_after_end_seconds', 60));
        if ($record->ended_at !== null && CarbonImmutable::now()->greaterThan($record->ended_at->addSeconds($window))) {
            return response()->json(['message' => 'This session has ended, and its transcript is closed.'], 409);
        }

        $maxTurns = max(1, (int) config('do-interview.transcript.max_turns', 400));
        $maxCharacters = max(1, (int) config('do-interview.transcript.max_turn_characters', 4000));

        // A beacon can only send a form, so there the turns arrive as one JSON string.
        $turns = $request->input('turns');
        if (is_string($turns)) {
            $turns = json_decode($turns, true);
        }

        $validated = Validator::make(['turns' => $turns], [
            'turns' => ['required', 'array', 'list', 'max:'.max(1, (int) config('do-interview.transcript.max_turns_per_post', 50))],
            'turns.*' => ['array:seq,speaker,text,start_ms,end_ms'],
            'turns.*.seq' => ['required', 'integer', 'min:0', 'max:'.($maxTurns - 1)],
            'turns.*.speaker' => ['required', 'string', Rule::in(TranscriptTurn::SPEAKERS)],
            'turns.*.text' => ['required', 'string', 'max:'.$maxCharacters],
            'turns.*.start_ms' => ['nullable', 'integer', 'min:0', 'max:86400000'],
            'turns.*.end_ms' => ['nullable', 'integer', 'min:0', 'max:86400000'],
        ])->validate();

        $now = CarbonImmutable::now();
        $rows = [];
        foreach ($validated['turns'] as $turn) {
            // Keyed by number: if a post names a turn twice, the later one wins.
            $rows[(int) $turn['seq']] = [
                'session_id' => $record->id,
                'seq' => (int) $turn['seq'],
                'speaker' => $turn['speaker'],
                // Control characters have no place in speech. Line breaks and tabs are kept.
                'text' => (string) preg_replace('/[^\P{Cc}\n\t]/u', '', $turn['text']),
                'start_ms' => isset($turn['start_ms']) ? (int) $turn['start_ms'] : null,
                'end_ms' => isset($turn['end_ms']) ? (int) $turn['end_ms'] : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        try {
            TranscriptTurn::query()->upsert(array_values($rows), ['session_id', 'seq'], ['speaker', 'text', 'start_ms', 'end_ms', 'updated_at']);
        } catch (QueryException $e) {
            // The database's own message quotes the text. Report this one in its place.
            throw TranscriptStorageException::couldNotSave($record->id, $e->getCode());
        }

        return response()->json(['saved' => count($rows)]);
    }
}
