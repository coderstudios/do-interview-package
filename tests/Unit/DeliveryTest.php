<?php

use CoderStudios\DoInterview\Debriefs\Delivery;
use CoderStudios\DoInterview\Voice\Transcript;

const FILLERS = ['um', 'umm', 'er', 'you know', 'i mean'];

function userTurn(string $text, ?int $start = null, ?int $end = null): array
{
    return ['speaker' => 'user', 'text' => $text, 'start_ms' => $start, 'end_ms' => $end];
}

it('counts the person\'s words, and not the interviewer\'s', function () {
    $delivery = Delivery::fromTranscript(new Transcript([
        ['speaker' => 'interviewer', 'text' => 'Um, tell me about yourself, you know.', 'start_ms' => 0, 'end_ms' => 3000],
        userTurn("I'm a well-organised person; I've led 3 projects."),
    ]), FILLERS);

    expect($delivery->words)->toBe(8)
        ->and($delivery->fillerCount)->toBe(0)
        ->and($delivery->fillers)->toBe([]);
});

it('counts fillers as whole words and phrases, whatever their case', function () {
    $delivery = Delivery::fromTranscript(new Transcript([
        userTurn('Um, I took my umbrella. UM... er, you  know, the summer term. I mean it. Umm.'),
        userTurn('You know what, erm, I know you.'),
    ]), FILLERS);

    expect($delivery->fillers)->toBe(['um' => 2, 'you know' => 2, 'umm' => 1, 'er' => 1, 'i mean' => 1])
        ->and($delivery->fillerCount)->toBe(7);
});

it('works out the pace from the turns that carry times', function () {
    $delivery = Delivery::fromTranscript(new Transcript([
        userTurn(str_repeat('word ', 60), 1000, 31000),
        // No times: its words count, but not towards the pace.
        userTurn(str_repeat('word ', 500)),
        userTurn(str_repeat('word ', 30), 40000, 70000),
    ]), FILLERS);

    expect($delivery->words)->toBe(590)
        ->and($delivery->speakingSeconds)->toBe(60)
        ->and($delivery->wordsPerMinute)->toBe(90);
});

it('gives no pace when too little speech was timed', function () {
    $untimed = Delivery::fromTranscript(new Transcript([userTurn('A few words with no times.')]), FILLERS);
    $brief = Delivery::fromTranscript(new Transcript([userTurn('Yes, I think so.', 1000, 2500), userTurn('Backwards.', 9000, 8000)]), FILLERS);

    expect($untimed->wordsPerMinute)->toBeNull()
        ->and($untimed->speakingSeconds)->toBeNull()
        ->and($untimed->describe())->toBe('6 words spoken, no filler words')
        ->and($brief->wordsPerMinute)->toBeNull()
        ->and($brief->speakingSeconds)->toBe(2);
});
