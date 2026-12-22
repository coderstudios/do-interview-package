<?php

use CoderStudios\DoInterview\Debriefs\Delivery;
use CoderStudios\DoInterview\Debriefs\FeedbackTranscript;
use CoderStudios\DoInterview\Debriefs\QuoteCheck;
use CoderStudios\DoInterview\Tests\Fixtures\NervousTrialTranscript;
use CoderStudios\DoInterview\Tests\Fixtures\TrialTranscript;
use CoderStudios\DoInterview\Voice\Transcript;

/** @param  list<array{string, string, int|null, int|null}>  $turns */
function transcriptOf(array $turns): Transcript
{
    return new Transcript(array_map(fn (array $t) => ['speaker' => $t[0], 'text' => $t[1], 'start_ms' => $t[2], 'end_ms' => $t[3]], $turns));
}

function prepared(Transcript $transcript): Transcript
{
    return FeedbackTranscript::prepare($transcript, config('do-interview.debrief.acknowledgements'));
}

function spoken(Transcript $transcript): Transcript
{
    return FeedbackTranscript::spoken(prepared($transcript));
}

it('joins the first trial\'s split answers, drops the listening sounds, keeps the candidate\'s sounds for the model, and keeps um and er', function () {
    expect(prepared(transcriptOf(TrialTranscript::turns()))->turns)->toBe(transcriptOf(TrialTranscript::prepared())->turns)
        ->and(spoken(transcriptOf(TrialTranscript::turns()))->turns)->toBe(transcriptOf(TrialTranscript::spoken())->turns);
});

it('repairs the second trial\'s broken tags and stranded full stops, and joins a thank-you split around "You\'re welcome"', function () {
    expect(prepared(transcriptOf(NervousTrialTranscript::turns()))->turns)->toBe(transcriptOf(NervousTrialTranscript::prepared())->turns)
        ->and(spoken(transcriptOf(NervousTrialTranscript::turns()))->turns)->toBe(transcriptOf(NervousTrialTranscript::spoken())->turns);
});

it('keeps the candidate\'s distress sounds where the model can see them, but never in what is quoted or counted', function () {
    $prepared = prepared(transcriptOf(NervousTrialTranscript::turns()));
    $quotes = new QuoteCheck(FeedbackTranscript::spoken($prepared));

    expect(implode(' ', array_column($prepared->turns, 'text')))->toContain('[cry]')->toContain('[groan]')
        ->and($quotes->said('I, this is so strange'))->toBeTrue()
        ->and($quotes->said('[cry] I, this is so strange'))->toBeFalse()
        ->and(Delivery::fromTranscript(FeedbackTranscript::spoken($prepared), [])->words)->toBe(Delivery::countWords('Oh no, um I, this is so strange Okay. Thank you Well, er, at school we built a bridge out of straws.'));
});

it('leaves the recorded transcript as it was', function () {
    $recorded = transcriptOf(TrialTranscript::turns());

    prepared($recorded);

    expect($recorded->turns)->toBe(transcriptOf(TrialTranscript::turns())->turns);
});

it('lets a quote run across a split, and not include a sound tag', function () {
    $quotes = new QuoteCheck(spoken(transcriptOf(TrialTranscript::turns())));

    expect($quotes->said('I want more hands on experience, er, than I get at school'))->toBeTrue()
        ->and($quotes->said("so I've always liked building things"))->toBeTrue()
        ->and($quotes->said("so I've always liked [click] building things"))->toBeFalse()
        // The interviewer's words are never the candidate's.
        ->and($quotes->said('Mm-hmm'))->toBeFalse();
});

it('counts the joined answer, without the tags as words, and still finds um and er', function () {
    $recorded = Delivery::fromTranscript(transcriptOf(TrialTranscript::turns()), config('do-interview.debrief.fillers'));
    $delivery = Delivery::fromTranscript(spoken(transcriptOf(TrialTranscript::turns())), config('do-interview.debrief.fillers'));

    // "inhale", "click", "clear throat" twice: six words that were never said.
    expect($recorded->words - $delivery->words)->toBe(6)
        ->and($delivery->fillers)->toBe(['um' => 2, 'er' => 1])
        // The long answer runs from its first piece to its last, 12.5 s to 26.5 s, with the other
        // three answers: 1.3 + 14 + 3.8 + 0.3 seconds.
        ->and($delivery->speakingSeconds)->toBe(19);
});

it('treats an interviewer turn as an acknowledgement only when that is all it says', function (string $text, bool $dropped) {
    $turns = prepared(transcriptOf([
        ['user', 'I worked on the', 0, 1000],
        ['interviewer', $text, 1000, 1200],
        ['user', 'canal project.', 1200, 2000],
    ]))->turns;

    expect(count($turns))->toBe($dropped ? 1 : 3);
    if ($dropped) {
        expect($turns[0])->toBe(['speaker' => 'user', 'text' => 'I worked on the canal project.', 'start_ms' => 0, 'end_ms' => 2000]);
    }
})->with([
    'mm-hmm' => ['Mm-hmm.', true],
    'cut short' => ['Mm-h', true],
    'cut shorter' => ['mm.', true],
    'mhm' => ['Mhm', true],
    'hmm' => ['Hmm.', true],
    'yeah' => ['Yeah.', true],
    'okay' => ['Okay!', true],
    'right' => ['Right,', true],
    'a few together' => ['Mm-hmm, yeah, okay.', true],
    'thank you' => ['Thank you.', true],
    'uh-huh' => ['Uh-huh.', true],
    'you\'re welcome' => ["You're welcome.", true],
    'curly apostrophe' => ['You’re welcome', true],
    'right, as a question' => ['Right?', true],
    'only punctuation' => ['.', true],
    'only a laugh' => ['[laughs]', true],
    'with a question' => ['Okay. What was your part in it?', false],
    'a word that starts like one' => ['Mmm, marvellous.', false],
    'a word that holds one' => ['Okayish.', false],
    'a real reply' => ['Right, go on then.', false],
]);

it('keeps the candidate\'s own "yeah", which is their answer', function () {
    $turns = prepared(transcriptOf([
        ['interviewer', 'Are you ready?', 0, 1000],
        ['user', 'Yeah.', 1000, 1300],
        ['interviewer', 'First question.', 1300, 2000],
    ]))->turns;

    expect(array_column($turns, 'text'))->toBe(['Are you ready?', 'Yeah.', 'First question.']);
});

it('joins at a hyphen without a space, and anywhere else with one', function () {
    $turns = prepared(transcriptOf([
        ['user', 'I like hands-', 0, 1000],
        ['interviewer', 'Mm.', 1000, 1100],
        ['user', 'on work and', 1100, 2000],
        ['interviewer', 'Yeah.', 2000, 2100],
        ['user', 'problem solving.', 2100, 3000],
    ]))->turns;

    expect($turns)->toHaveCount(1)
        ->and($turns[0]['text'])->toBe('I like hands-on work and problem solving.');
});

it('keeps the times it has when a piece has none', function () {
    $turns = prepared(transcriptOf([
        ['user', 'First part', null, null],
        ['interviewer', 'Mm-hmm.', null, null],
        ['user', 'second part', 2000, 3000],
        ['interviewer', 'Okay.', null, null],
        ['user', 'third part.', null, null],
    ]))->turns;

    expect($turns)->toBe([['speaker' => 'user', 'text' => 'First part second part third part.', 'start_ms' => 2000, 'end_ms' => 3000]]);
});

it('still drops listening sounds when the host lists no acknowledgements', function () {
    $turns = FeedbackTranscript::prepare(transcriptOf([
        ['user', 'One', 0, 1000],
        ['interviewer', 'Mm-hmm.', 1000, 1100],
        ['user', 'two', 1100, 2000],
        ['interviewer', 'Yeah.', 2000, 2100],
        ['user', 'three.', 2100, 3000],
    ]), [])->turns;

    expect(array_column($turns, 'text'))->toBe(['One two', 'Yeah.', 'three.']);
});

it('leaves square brackets that are not a sound alone', function () {
    $transcript = transcriptOf([['user', 'I scored [4/5] on the test [inhale] last year.', 0, 1000]]);

    expect(prepared($transcript)->turns[0]['text'])->toBe('I scored [4/5] on the test [inhale] last year.')
        ->and(spoken($transcript)->turns[0]['text'])->toBe('I scored [4/5] on the test last year.');
});

it('drops a turn of only sounds or punctuation, from either speaker, in what is counted', function () {
    $transcript = transcriptOf([
        ['interviewer', 'First question?', 0, 1000],
        ['user', '[sigh]', 1000, 1500],
        ['interviewer', '.', 1500, 1600],
        ['user', '.', 1600, 1700],
    ]);

    expect(array_column(prepared($transcript)->turns, 'text'))->toBe(['First question?', '[sigh]'])
        ->and(array_column(spoken($transcript)->turns, 'text'))->toBe(['First question?']);
});
