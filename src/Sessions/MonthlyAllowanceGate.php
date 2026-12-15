<?php

namespace CoderStudios\DoInterview\Sessions;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Contracts\InterviewUser;
use CoderStudios\DoInterview\Contracts\SessionGate;
use CoderStudios\DoInterview\Events\SessionAbandoned;
use CoderStudios\DoInterview\Events\SessionCompleted;
use CoderStudios\DoInterview\Models\AllowanceUse;
use CoderStudios\DoInterview\Models\ProviderRun;
use CoderStudios\DoInterview\Models\Session;
use Illuminate\Support\Facades\Log;

/**
 * A gate for a free edition: each person may have a set number of sessions a month, and the whole
 * site stops giving them out for the month once its AI calls have cost a set amount.
 *
 * The numbers are the host's, in config `do-interview.allowance`. Until both the number of
 * sessions and the budget are set, this gate refuses everyone, as DenyAllGate does.
 *
 * A session is counted when it starts (`reserve()`), and given back if it never got going: the
 * provider would not start it, or it ended within a few seconds (`free_under_seconds`), as it
 * does when the microphone or the connection fails. The package wires that up by itself.
 */
final class MonthlyAllowanceGate implements SessionGate
{
    public function allow(InterviewUser $user, string $scenario, int $requestedMinutes): GateResult
    {
        $limit = self::sessionsAMonth();
        $budget = self::budgetMicros();

        if ($limit === null || $budget === null) {
            Log::warning('do-interview.gate.allowance_not_set', ['hint' => 'MonthlyAllowanceGate refuses every interview until do-interview.allowance has sessions_per_user_per_month and monthly_budget.']);

            return GateResult::deny(DenyAllGate::REASON);
        }

        $now = CarbonImmutable::now();
        $month = self::month($now);

        $userId = $user->interviewUserId();

        if (self::used($userId, $month) - self::stillToBeDecided($userId, $month, $now) >= $limit) {
            return GateResult::deny(self::usedUp($limit, $now));
        }

        if (self::spentMicros($now) >= $budget) {
            return GateResult::deny('This month\'s free practice interviews have all been used. They start again on '.self::nextMonth($now).'.');
        }

        $minutes = config('do-interview.allowance.session_minutes');

        return GateResult::allow(max(1, is_numeric($minutes) ? (int) $minutes : $requestedMinutes) * 60, 'allowance:'.$month);
    }

    /**
     * Count the session against the person's month. Safe against two starts at the same instant:
     * each use takes a numbered place, and the database lets a place be taken once.
     */
    public function reserve(InterviewUser $user, Session $session, GateResult $grant): void
    {
        $limit = self::sessionsAMonth();
        if ($limit === null) {
            throw new SessionRefused(DenyAllGate::REASON);
        }

        $now = CarbonImmutable::now();
        $month = self::month($now);
        $userId = $user->interviewUserId();

        // Asked twice for one session, it counts once.
        if (AllowanceUse::query()->where('session_id', $session->id)->exists()) {
            return;
        }

        $taken = AllowanceUse::query()->where('user_id', $userId)->where('month', $month)->pluck('slot')->all();
        $free = $limit < 1 ? [] : array_diff(range(1, $limit), $taken);

        foreach ($free as $slot) {
            // Ignored, not failed, when another start took this place a moment ago: try the next.
            $placed = AllowanceUse::query()->insertOrIgnore([
                'user_id' => $userId,
                'month' => $month,
                'slot' => $slot,
                'session_id' => $session->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($placed === 1) {
                return;
            }
        }

        throw new SessionRefused(self::usedUp($limit, $now));
    }

    /**
     * Give a session back if it never got going. Called for every session that ends, whichever
     * gate the host uses: a session this gate never counted has no row, and nothing happens.
     */
    public function sessionEnded(SessionCompleted|SessionAbandoned $event): void
    {
        $under = max(0, (int) config('do-interview.allowance.free_under_seconds', 60));

        if ($event->reason->neverStarted() || $event->secondsUsed < $under) {
            AllowanceUse::query()->where('session_id', $event->session->id)->delete();
        }
    }

    /** How many sessions a person has used in a month (YYYY-MM). */
    public static function used(string $userId, string $month): int
    {
        return AllowanceUse::query()->where('user_id', $userId)->where('month', $month)->count();
    }

    /**
     * How many of a person's counted sessions are open and too young to count yet. Starting
     * another session ends them, and that gives them back, so they must not stand in its way:
     * otherwise a person whose microphone failed, and who reloaded the page, would be told they
     * had used a session that never got going.
     */
    private static function stillToBeDecided(string $userId, string $month, CarbonImmutable $now): int
    {
        $under = max(0, (int) config('do-interview.allowance.free_under_seconds', 60));
        if ($under < 1) {
            return 0;
        }

        $young = Session::query()->select('id')->whereNull('ended_at')->where('started_at', '>', $now->subSeconds($under));

        return AllowanceUse::query()->where('user_id', $userId)->where('month', $month)->whereIn('session_id', $young)->count();
    }

    /**
     * What every AI call of the month so far is estimated to have cost, in millionths of the
     * budget's currency. A call with no estimate (a model with no price in config) adds nothing.
     */
    public static function spentMicros(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();

        return (int) ProviderRun::query()
            ->where('created_at', '>=', $now->startOfMonth())
            ->where('currency', self::currency())
            ->sum('estimated_cost_micros');
    }

    /** Forget the months before last month. Returns how many rows went. */
    public static function forgetOldMonths(?CarbonImmutable $now = null): int
    {
        return (int) AllowanceUse::query()->where('month', '<', self::month(($now ?? CarbonImmutable::now())->startOfMonth()->subMonth()))->delete();
    }

    private static function sessionsAMonth(): ?int
    {
        $limit = config('do-interview.allowance.sessions_per_user_per_month');

        return is_numeric($limit) ? max(0, (int) $limit) : null;
    }

    private static function budgetMicros(): ?int
    {
        $budget = config('do-interview.allowance.monthly_budget');

        return is_numeric($budget) ? max(0, (int) round((float) $budget * 1_000_000)) : null;
    }

    private static function currency(): string
    {
        return strtoupper((string) config('do-interview.allowance.currency', 'USD'));
    }

    private static function month(CarbonImmutable $when): string
    {
        return $when->format('Y-m');
    }

    private static function nextMonth(CarbonImmutable $now): string
    {
        return $now->startOfMonth()->addMonth()->format('j F');
    }

    private static function usedUp(int $limit, CarbonImmutable $now): string
    {
        if ($limit < 1) {
            return 'There are no free practice interviews this month.';
        }

        return ($limit === 1 ? 'You have used your free practice interview for this month.' : "You have used your {$limit} free practice interviews for this month.")
            .' You can have another from '.self::nextMonth($now).'.';
    }
}
