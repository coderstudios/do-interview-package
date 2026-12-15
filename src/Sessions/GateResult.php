<?php

namespace CoderStudios\DoInterview\Sessions;

use InvalidArgumentException;

/**
 * A gate's answer: yes or no, and with a yes, how long the session may run.
 */
final readonly class GateResult
{
    private function __construct(
        public bool $allowed,
        /** Seconds the session may run. Zero with a refusal. */
        public int $seconds,
        /** Why not, in words the person is shown. Null with a yes. */
        public ?string $reason,
        /**
         * Anything the host wants to find the session by later: an order, a wallet, a class. It is
         * stored on the interview and on the session as it is, so keep it under 255 characters
         * and put nothing private in it.
         */
        public ?string $hostReference,
    ) {}

    public static function allow(int $seconds, ?string $hostReference = null): self
    {
        if ($seconds < 1) {
            throw new InvalidArgumentException('A gate that allows a session must grant it at least one second.');
        }

        return new self(true, $seconds, null, $hostReference);
    }

    /**
     * @param  string  $reason  Shown to the person as it is, so write it for them.
     */
    public static function deny(string $reason): self
    {
        return new self(false, 0, $reason, null);
    }
}
