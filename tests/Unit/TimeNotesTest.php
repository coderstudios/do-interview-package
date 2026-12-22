<?php

use CoderStudios\DoInterview\Sessions\TimeNotes;

/** @return list<array{int, string}> */
function noteTimes(int $seconds): array
{
    return array_map(fn (array $note) => [$note['seconds_before_end'], $note['kind']], TimeNotes::forSession($seconds)->notes);
}

it('plans the notes for the length of the session, earliest first, ending with the order to close', function (int $seconds, array $expected) {
    expect(noteTimes($seconds))->toBe($expected);
})->with([
    // Too short for anything but the order to close.
    'one minute' => [60, [[20, 'instruction']]],
    'two minutes' => [120, [[60, 'context'], [20, 'instruction']]],
    // The free practice that ran out of time on 22 December 2026.
    'three minutes' => [180, [[90, 'context'], [60, 'context'], [20, 'instruction']]],
    'six minutes' => [360, [[180, 'context'], [90, 'context'], [60, 'context'], [20, 'instruction']]],
    // In a long session the wind-down is a tenth of it, not a minute.
    'fifteen minutes' => [900, [[450, 'context'], [225, 'context'], [90, 'context'], [20, 'instruction']]],
    'thirty minutes' => [1800, [[900, 'context'], [450, 'context'], [180, 'context'], [20, 'instruction']]],
]);

it('says what each note is for', function () {
    $notes = TimeNotes::forSession(360);

    expect($notes->opening)->toBe('This session lasts 6 minutes, whatever length your instructions give, and your opening and your closing must fit inside that time. '
        .'You cannot see a clock, so you will be sent notes about the time as it passes. Act on each one when it arrives.');
    expect(array_column($notes->notes, 'message'))->toBe([
        'About half of the time has gone: about 3 minutes is left. If you have asked fewer than half of your questions, ask no more follow-ups, and move on to the next question after each answer.',
        'About three quarters of the time has gone: about 90 seconds is left. If more than a quarter of your questions are still to ask, ask no more follow-ups and leave questions out, so that your closing is finished before the time runs out.',
        'About one minute of the interview is left. Let the candidate finish the answer they are giving now, without interrupting them. '
            .'Do not ask another main question or a follow-up. When they have finished, go straight to your closing and end the interview. '
            .'Keep the closing short: it must be finished before the time runs out.',
        'The time is up: about 20 seconds is left. End the interview now. Thank the candidate and give your closing in one or two short sentences. '
            .'Ask nothing, not even whether they have a question for you. If the candidate is still speaking, break in politely: say you are sorry to stop them there, but the time is up. '
            .'If you are already giving your closing, finish it.',
    ]);
});

it('puts a length of time into words', function (int $lead, string $words) {
    config()->set('do-interview.session.warn_seconds_before_end', $lead);
    config()->set('do-interview.session.time_checks', false);

    expect(TimeNotes::forSession(600)->notes[0]['message'])->toStartWith("About {$words} of the interview is left.");
})->with(['a minute' => [60, 'one minute'], 'whole minutes' => [120, '2 minutes'], 'seconds' => [90, '90 seconds'], 'half minutes' => [150, '2 and a half minutes']]);

it('leaves each kind of note out when it is switched off', function () {
    config()->set('do-interview.session.time_checks', false);
    expect(noteTimes(360))->toBe([[60, 'context'], [20, 'instruction']]);

    config()->set('do-interview.session.warn_seconds_before_end', 0);
    expect(noteTimes(360))->toBe([[20, 'instruction']]);

    config()->set('do-interview.session.close_seconds_before_end', 0);
    expect(noteTimes(360))->toBe([])
        // With no notes to come, the opening promises none.
        ->and(TimeNotes::forSession(360)->opening)->toBe('This session lasts 6 minutes, whatever length your instructions give, and your opening and your closing must fit inside that time.');
});

it('leaves out a note that would fall on top of the next one, or take up half of a short session', function () {
    // A wind-down no more than half a minute before the order to close adds nothing.
    config()->set('do-interview.session.warn_seconds_before_end', 40);
    config()->set('do-interview.session.time_checks', false);
    expect(noteTimes(120))->toBe([[20, 'instruction']]);

    // An order to close that would come before the middle of the session is not sent.
    config()->set('do-interview.session.close_seconds_before_end', 45);
    config()->set('do-interview.session.warn_seconds_before_end', 0);
    expect(noteTimes(90))->toBe([])->and(noteTimes(91))->toBe([[45, 'instruction']]);
});
