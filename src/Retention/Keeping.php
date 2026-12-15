<?php

namespace CoderStudios\DoInterview\Retention;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Models\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * What a page says about how long an interview is kept, and the addresses of its two controls:
 * save or stop saving, and delete now. The controls are offered only to someone who may use them
 * (the gate ability `do-interview.manage`), and only where their routes exist beside the page's own.
 *
 * @phpstan-type KeepingFacts array{until: CarbonImmutable|null, saved: bool, savedUrl: string|null, deleteUrl: string|null, from: string|null, hours: int, days: int}
 */
final class Keeping
{
    /**
     * @return KeepingFacts|null Null when the content has already gone.
     */
    public function forInterview(Interview $interview, Request $request, ?Session $from = null): ?array
    {
        if ($interview->content_deleted_at !== null) {
            return null;
        }

        // The routes beside the page being shown, whatever name prefix the host gave the group.
        $name = (string) $request->route()?->getName();
        $group = Str::endsWith($name, 'feedback') ? Str::beforeLast($name, 'feedback') : Str::beforeLast($name, 'interviews.');
        $offered = Route::has($group.'interviews.saved') && Route::has($group.'interviews.destroy') && Gate::allows('do-interview.manage', $interview);

        return [
            'until' => $interview->delete_after,
            'saved' => $interview->saved,
            'savedUrl' => $offered ? route($group.'interviews.saved', ['interview' => $interview->id]) : null,
            'deleteUrl' => $offered ? route($group.'interviews.destroy', ['interview' => $interview->id]) : null,
            'from' => $from?->id,
            'hours' => Interview::unsavedHours(),
            'days' => Interview::savedDays(),
        ];
    }

    /**
     * A session that belongs to no interview: nobody can save it, and it goes on a fixed date.
     *
     * @return KeepingFacts|null Null while it is running, and when the content has already gone.
     */
    public function forSession(Session $session): ?array
    {
        if ($session->ended_at === null || $session->content_deleted_at !== null) {
            return null;
        }

        return [
            'until' => $session->ended_at->addHours(Interview::unsavedHours()),
            'saved' => false,
            'savedUrl' => null,
            'deleteUrl' => null,
            'from' => null,
            'hours' => Interview::unsavedHours(),
            'days' => Interview::savedDays(),
        ];
    }
}
