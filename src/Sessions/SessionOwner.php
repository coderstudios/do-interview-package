<?php

namespace CoderStudios\DoInterview\Sessions;

use CoderStudios\DoInterview\Contracts\InterviewUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Who a session belongs to: a signed-in user, by id, or a guest, by a token kept in their browser
 * session. The database holds only a hash of the guest's token.
 */
final readonly class SessionOwner
{
    private const SESSION_KEY = 'do-interview.guest';

    public function __construct(
        public ?string $userId,
        public ?string $guestKey = null,
    ) {}

    /**
     * The id a session is stored under for this user, or null for a guest.
     */
    public static function userIdOf(mixed $user): ?string
    {
        $id = match (true) {
            $user instanceof InterviewUser => $user->interviewUserId(),
            $user instanceof Authenticatable => (string) $user->getAuthIdentifier(),
            default => null,
        };

        return $id === '' ? null : $id;
    }

    /**
     * @param  bool  $forNewSession  Give a guest a token if they have none yet. Leave it false when
     *                               only checking who is asking.
     */
    public static function fromRequest(Request $request, bool $forNewSession = false): self
    {
        $userId = self::userIdOf($request->user());

        // A route with no session middleware and no login has nothing to tie a guest to. Such a
        // session has no owner: nobody can report its end, and only its deadline closes it.
        $token = null;
        if ($request->hasSession()) {
            $token = $request->session()->get(self::SESSION_KEY);
            if (! is_string($token) || $token === '') {
                $token = null;
                if ($forNewSession && $userId === null) {
                    $token = Str::random(40);
                    $request->session()->put(self::SESSION_KEY, $token);
                }
            }
        }

        return new self($userId, $token === null ? null : hash('sha256', $token));
    }
}
