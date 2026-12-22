<?php

namespace CoderStudios\DoInterview\Sessions;

/**
 * What the interviewer is told about the time while a session runs, so that its closing is spoken
 * before the limit, whatever the limit is.
 *
 * The interviewer has no clock. Its instructions give a length, and nothing tells it how much of
 * that has passed, so the page sends it these notes, worked out here from the seconds the session
 * was granted:
 *
 * - at the start, how long this session really is, which can be less than its questions were
 *   planned for;
 * - time checks at half and three quarters of the way, so it can drop follow-ups while there is
 *   still time for that to help;
 * - a wind-down: let the candidate finish, ask nothing new, then close;
 * - an order to close now, a few seconds before the end. The others are silent context, which the
 *   interviewer may take in late or not at all. This one is an instruction, so a closing is still
 *   said when the candidate is talking as the time runs out.
 *
 * The words are the engine's, not the host's prompt, so every host gets them. A note that would
 * fall too near another, or would take up too much of a short session, is left out.
 */
final class TimeNotes
{
    /** Silent context: the interviewer takes it into account and is not asked to speak. */
    public const CONTEXT = 'context';

    /** An instruction to act on now, which may cut across what is being said. */
    public const INSTRUCTION = 'instruction';

    /** A time check or the wind-down is left out when it would fall this close to the next note. */
    private const GAP_SECONDS = 30;

    /**
     * @param  string  $opening  Added to the note that starts the interview.
     * @param  list<array{seconds_before_end: int, kind: string, message: string}>  $notes  In the order they fall due.
     */
    private function __construct(
        public readonly string $opening,
        public readonly array $notes,
    ) {}

    public static function forSession(int $sessionSeconds): self
    {
        $sessionSeconds = max(1, $sessionSeconds);
        $close = self::closeLead($sessionSeconds);
        $windDown = self::windDownLead($sessionSeconds, $close);
        $notes = [];

        if ((bool) config('do-interview.session.time_checks', true)) {
            $next = max($windDown, $close);
            foreach ([[2, 'half', 'If you have asked fewer than half of your questions, ask no more follow-ups, and move on to the next question after each answer.'],
                [4, 'three quarters', 'If more than a quarter of your questions are still to ask, ask no more follow-ups and leave questions out, so that your closing is finished before the time runs out.']] as [$part, $gone, $advice]) {
                $left = intdiv($sessionSeconds, $part);
                if ($left >= $next + self::GAP_SECONDS) {
                    $notes[] = self::note($left, self::CONTEXT, "About {$gone} of the time has gone: about ".self::span($left)." is left. {$advice}");
                }
            }
        }

        if ($windDown > 0) {
            $notes[] = self::note($windDown, self::CONTEXT, 'About '.self::span($windDown).' of the interview is left. '
                .'Let the candidate finish the answer they are giving now, without interrupting them. '
                .'Do not ask another main question or a follow-up. When they have finished, go straight to your closing and end the interview. '
                .'Keep the closing short: it must be finished before the time runs out.');
        }

        if ($close > 0) {
            $notes[] = self::note($close, self::INSTRUCTION, 'The time is up: about '.self::span($close).' is left. End the interview now. '
                .'Thank the candidate and give your closing in one or two short sentences. Ask nothing, not even whether they have a question for you. '
                .'If the candidate is still speaking, break in politely: say you are sorry to stop them there, but the time is up. '
                .'If you are already giving your closing, finish it.');
        }

        $opening = 'This session lasts '.self::span($sessionSeconds).', whatever length your instructions give, and your opening and your closing must fit inside that time.';
        if ($notes !== []) {
            $opening .= ' You cannot see a clock, so you will be sent notes about the time as it passes. Act on each one when it arrives.';
        }

        return new self($opening, $notes);
    }

    /** @return array{opening: string, notes: list<array{seconds_before_end: int, kind: string, message: string}>} */
    public function toArray(): array
    {
        return ['opening' => $this->opening, 'notes' => $this->notes];
    }

    /** How long before the end the interviewer is ordered to close. 0: never. */
    private static function closeLead(int $sessionSeconds): int
    {
        $lead = max(0, (int) config('do-interview.session.close_seconds_before_end', 20));

        // Not in a session so short that the order would come before its middle.
        return $lead > 0 && $sessionSeconds > 2 * $lead ? $lead : 0;
    }

    /**
     * How long before the end the interviewer is told to ask nothing new. 0: never.
     *
     * The configured time, or a tenth of the session (to the half minute above) when that is
     * longer: in a long interview one answer can take more than a minute.
     */
    private static function windDownLead(int $sessionSeconds, int $close): int
    {
        $lead = max(0, (int) config('do-interview.session.warn_seconds_before_end', 60));
        if ($lead === 0) {
            return 0;
        }

        $lead = max($lead, (int) ceil($sessionSeconds / 10 / 30) * 30);

        // Not when it would arrive at the start, or on top of the order to close.
        return $sessionSeconds > $lead && ($close === 0 || $lead >= $close + self::GAP_SECONDS) ? $lead : 0;
    }

    /** @return array{seconds_before_end: int, kind: string, message: string} */
    private static function note(int $secondsBeforeEnd, string $kind, string $message): array
    {
        return ['seconds_before_end' => $secondsBeforeEnd, 'kind' => $kind, 'message' => $message];
    }

    /** A length of time in words: seconds under two minutes, otherwise minutes to the nearest half. */
    private static function span(int $seconds): string
    {
        if ($seconds === 60) {
            return 'one minute';
        }
        if ($seconds < 120) {
            return $seconds.' seconds';
        }

        $halves = (int) round($seconds / 30);
        $minutes = intdiv($halves, 2);

        return $halves % 2 === 0 ? $minutes.' minutes' : $minutes.' and a half minutes';
    }
}
