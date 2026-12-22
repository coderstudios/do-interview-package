<?php

use CoderStudios\DoInterview\Debriefs\DebriefSchema;
use CoderStudios\DoInterview\Debriefs\DebriefStatus;
use CoderStudios\DoInterview\Debriefs\DebriefWriter;
use CoderStudios\DoInterview\Jobs\WriteDebrief;
use CoderStudios\DoInterview\Models\Debrief;
use CoderStudios\DoInterview\Models\ProviderRun;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Models\TranscriptTurn;
use CoderStudios\DoInterview\Pipeline\Stage;
use CoderStudios\DoInterview\Reasoning\Drivers\FakeReasoningDriver;
use CoderStudios\DoInterview\Reasoning\ReasoningException;
use CoderStudios\DoInterview\Reasoning\ReasoningManager;
use CoderStudios\DoInterview\Reasoning\ReasoningRefused;
use CoderStudios\DoInterview\Reasoning\SchemaCheck;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use CoderStudios\DoInterview\Tests\Fixtures\TrialTranscript;
use CoderStudios\DoInterview\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

// What the person said. These words must never reach a log.
const ANSWER_ONE = 'Um, I have always liked taking things apart. I rebuilt a bike engine with my uncle last summer, you know, and that is why this apprenticeship appeals to me.';
const ANSWER_TWO = 'We had a team of four on the canal project. Er, I kept the plan and checked we hit each deadline, and we finished a week early.';

function feedbackUser(int $id = 42): User
{
    return (new User)->forceFill(['id' => $id]);
}

/**
 * A session that has ended, with a short conversation saved.
 *
 * @param  list<array{string, string, int|null, int|null}>|null  $turns
 */
function endedSession(?array $turns = null, string $userId = '42', EndReason $reason = EndReason::Finished): Session
{
    $session = Session::open(new SessionOwner($userId), 'sample-apprenticeship', 'fake', 'default', 300);
    $session->markStarted('fake_1');

    foreach ($turns ?? [
        ['interviewer', 'Tell me a bit about yourself and why this apprenticeship appeals to you.', 0, 4000],
        ['user', ANSWER_ONE, 5000, 17000],
        ['interviewer', 'Tell me about a time you worked with other people to get something done.', 18000, 22000],
        ['user', ANSWER_TWO, 23000, 35000],
    ] as $seq => [$speaker, $text, $start, $end]) {
        TranscriptTurn::query()->create(['session_id' => $session->id, 'seq' => $seq, 'speaker' => $speaker, 'text' => $text, 'start_ms' => $start, 'end_ms' => $end]);
    }

    test()->travel(40)->seconds();
    $session->end($reason);

    return $session;
}

/** Let the wait pass, then run the job as a worker would. */
function writeDebrief(Session $session): ?Debrief
{
    test()->travel(11)->seconds();
    (new WriteDebrief($session->id))->handle(app(DebriefWriter::class));

    return Debrief::query()->where('session_id', $session->id)->first();
}

/**
 * What a model might write for the conversation above.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function modelReport(array $overrides = []): array
{
    return $overrides + [
        'distress' => false,
        'distress_message' => '',
        'summary' => 'A confident start with real examples.',
        'answers' => [
            [
                'question_id' => 'q1',
                'quote' => 'I rebuilt a bike engine with my uncle last summer',
                'scores' => [['tag' => 'motivation', 'score' => 4], ['tag' => 'teamwork', 'score' => 5]],
                'landed' => 'A specific, personal reason.',
                'vague' => 'You did not say why this firm.',
            ],
            [
                'question_id' => 'q2',
                'quote' => 'I kept the plan and checked we hit each deadline',
                'scores' => [['tag' => 'teamwork', 'score' => 3]],
                'landed' => 'Your own part was clear.',
                'vague' => 'What you learned was missing.',
            ],
            ['question_id' => 'q9', 'quote' => '', 'scores' => [], 'landed' => 'Not a real question.', 'vague' => ''],
        ],
        'delivery_comment' => 'A steady pace with few fillers.',
        'weakest_question_id' => 'q2',
        'stronger_answer' => 'We were a team of four on the canal project. I kept the plan, and we finished a week early. What I learned was [say what you learned].',
        'practise_first' => 'Say why this firm.',
        'practise_second' => 'End each example with what you learned.',
        'practise_third' => 'Pause instead of saying um.',
    ];
}

beforeEach(function () {
    config()->set('do-interview.profiles.default.voice.driver', 'fake');
    config()->set('do-interview.profiles.default.debrief.driver', 'fake');
    $this->fake = app(ReasoningManager::class)->driver('fake');
    $this->withoutMiddleware(ValidateCsrfToken::class);
    $this->freezeSecond();
});

afterEach(function () {
    TestCase::$spikeMiddleware = ['web', 'auth'];
});

describe('when a session ends', function () {
    it('owes feedback and queues the job for a few seconds later, carrying only the id', function () {
        config()->set('do-interview.queue', 'interviews');
        Queue::fake();

        $session = endedSession();

        expect(Debrief::query()->sole())
            ->session_id->toBe($session->id)
            ->status->toBe(DebriefStatus::Pending)
            ->attempts->toBe(0)
            ->report->toBeNull();

        Queue::assertPushedOn('interviews', WriteDebrief::class, function (WriteDebrief $job) use ($session) {
            return $job->sessionId === $session->id
                && $job->delay->equalTo(now()->addSeconds(10))
                && ! str_contains(serialize($job), 'canal')
                && $job->tries === 1
                && $job->timeout === 840;
        });
        Queue::assertPushed(WriteDebrief::class, 1);
    });

    it('owes nothing for a session that never started or was replaced, or when feedback is off', function (EndReason $reason, bool $enabled) {
        config()->set('do-interview.debrief.enabled', $enabled);
        Queue::fake();

        endedSession(reason: $reason);

        expect(Debrief::query()->count())->toBe(0);
        Queue::assertNotPushed(WriteDebrief::class);
    })->with([
        'failed to start' => [EndReason::FailedToStart, true],
        'replaced' => [EndReason::Replaced, true],
        'switched off' => [EndReason::Finished, false],
    ]);

    it('ends the session all the same when the job cannot be queued', function () {
        Log::spy();
        Queue::shouldReceive('connection')->andThrow(new RuntimeException('queue is down'));

        $session = endedSession();

        expect($session->fresh()->isOpen())->toBeFalse()
            ->and(Debrief::query()->sole()->status)->toBe(DebriefStatus::Pending);
        Log::shouldHaveReceived('error')->with('do-interview.debrief.not_queued', Mockery::on(fn (array $context) => $context['session'] === $session->id));
    });

    it('waits for the last words: a job that runs at once leaves the work to the scheduled command', function () {
        // The sync queue ran the job inside end(), too early.
        $session = endedSession();
        expect($this->fake->calls)->toBeEmpty()
            ->and(Debrief::query()->sole())->status->toBe(DebriefStatus::Pending)->attempts->toBe(0);

        $this->artisan('do-interview:write-debriefs')->assertSuccessful();
        expect($this->fake->calls)->toBeEmpty();

        $this->travel(11)->seconds();
        $this->fake->respondWith(modelReport());
        $this->artisan('do-interview:write-debriefs')->expectsOutputToContain('Looked at 1 pending debrief(s).')->assertSuccessful();

        expect($session->debrief)->status->toBe(DebriefStatus::Ready)->attempts->toBe(1);
    });

    it('schedules the backstop every minute', function () {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'do-interview:write-debriefs'));

        expect($event)->not->toBeNull()
            ->and($event->expression)->toBe('* * * * *')
            ->and($event->withoutOverlapping)->toBeTrue();
    });
});

describe('writing the report', function () {
    it('marks an interview with too little said as too short, and asks no model', function () {
        $session = endedSession([
            ['interviewer', 'Tell me a bit about yourself.', 0, 2000],
            ['user', 'Um, I am not sure really.', 3000, 5000],
        ]);

        $debrief = writeDebrief($session);

        expect($debrief)->status->toBe(DebriefStatus::TooShort)->report->toBeNull();
        expect($this->fake->calls)->toBeEmpty()
            ->and(ProviderRun::query()->where('stage', 'debrief')->count())->toBe(0);
    });

    it('takes the word count for "too short" from config', function () {
        config()->set('do-interview.debrief.min_words', 100);

        expect(writeDebrief(endedSession())->status)->toBe(DebriefStatus::TooShort);
    });

    it('builds the report from the model\'s answer, checked against the brief', function () {
        $this->fake->respondWith(modelReport());
        $session = endedSession();

        $debrief = writeDebrief($session);

        expect($debrief)->status->toBe(DebriefStatus::Ready)->detail->toBeNull()->attempts->toBe(1);

        $report = $debrief->report;
        expect($report['version'])->toBe(1)
            ->and($report['distressed'])->toBeFalse()
            ->and($report['summary'])->toBe('A confident start with real examples.')
            // The question's text comes from the brief, and the unknown question is gone.
            ->and(array_column($report['answers'], 'question_id'))->toBe(['q1', 'q2'])
            ->and($report['answers'][0]['question'])->toBe('Tell me a bit about yourself and why this apprenticeship appeals to you.')
            ->and($report['answers'][0]['quote'])->toBe('I rebuilt a bike engine with my uncle last summer')
            ->and($report['answers'][0]['quoted'])->toBeTrue()
            // q1 is scored on motivation only: a score for another tag is dropped.
            ->and($report['answers'][0]['scores'])->toBe([['tag' => 'motivation', 'score' => 4]])
            ->and($report['answers'][1]['scores'])->toBe([['tag' => 'teamwork', 'score' => 3]])
            ->and($report['answers'][1]['vague'])->toBe('What you learned was missing.')
            ->and($report['stronger_answer']['question_id'])->toBe('q2')
            ->and($report['stronger_answer']['question'])->toBe('Tell me about a time you worked with other people to get something done.')
            ->and($report['stronger_answer']['text'])->toContain('[say what you learned]')
            ->and($report['practise'])->toBe(['Say why this firm.', 'End each example with what you learned.', 'Pause instead of saying um.'])
            ->and($report['delivery']['comment'])->toBe('A steady pace with few fillers.');

        // One call, recorded against the session.
        expect($this->fake->calls)->toHaveCount(1);
        expect(ProviderRun::query()->where('stage', 'debrief')->sole())->session_id->toBe($session->id)->driver->toBe('fake');
    });

    it('counts pace and filler words in code and tells the model the numbers', function () {
        $this->fake->respondWith(modelReport());

        $report = writeDebrief(endedSession())->report;

        // 29 + 27 words over two 12-second turns.
        expect($report['delivery'])->toMatchArray([
            'words' => 56,
            'speaking_seconds' => 24,
            'words_per_minute' => 140,
            'filler_count' => 3,
            'fillers' => ['um' => 1, 'er' => 1, 'you know' => 1],
        ]);

        $prompt = $this->fake->calls[0]['prompt'];
        expect(implode("\n", $prompt->rules))
            ->toContain('56 words spoken, about 140 words a minute, 3 filler words ("um" 1, "er" 1, "you know" 1)')
            ->toContain('Do not count again.');
    });

    it('gives the model the brief and the transcript as material, and nothing personal anywhere else', function () {
        $this->fake->respondWith(modelReport());
        $session = endedSession();
        writeDebrief($session);

        ['prompt' => $prompt, 'schema' => $schema] = $this->fake->calls[0];

        expect($prompt->stage)->toBe(Stage::Debrief)
            ->and($prompt->template)->toBe('debrief')
            ->and($prompt->sessionId)->toBe($session->id)
            ->and(array_keys($prompt->material))->toBe(['interview', 'transcript'])
            ->and($prompt->material['transcript'])->toBe(implode("\n", [
                'Interviewer: Tell me a bit about yourself and why this apprenticeship appeals to you.',
                'Candidate: '.ANSWER_ONE,
                'Interviewer: Tell me about a time you worked with other people to get something done.',
                'Candidate: '.ANSWER_TWO,
            ]));

        $interview = json_decode($prompt->material['interview'], true);
        expect($interview['role'])->toBe('Level 3 Engineering Technician apprenticeship')
            ->and($interview['questions'][0])->toBe(['id' => 'q1', 'text' => 'Tell me a bit about yourself and why this apprenticeship appeals to you.', 'rubric_tags' => ['motivation']])
            ->and($interview['rubric'][0]['tag'])->toBe('motivation');

        // The engine's rules, which no template can drop.
        $rules = implode("\n", $prompt->rules);
        expect($rules)->toContain('Judge the answers, not the person.')
            ->toContain('accent')
            ->toContain('The reader may be 16.')
            ->toContain('score nothing')
            ->toContain('[say what the result was]')
            ->toContain('Never invent experience')
            // Sounds in brackets are not words: never quoted or scored, weighed only for distress.
            ->toContain('a word in square brackets, such as [laugh], [sigh] or [cry], is a sound the transcriber heard, not something the candidate said. Never put one in a quote')
            ->not->toContain('canal')->not->toContain('Northfield');
        expect(json_encode($prompt->data))->not->toContain('canal')->not->toContain('Northfield');

        SchemaCheck::assertUsable($schema);
        expect($schema)->toBe(DebriefSchema::schema());
    });

    it('cuts a very long transcript before it is sent', function () {
        config()->set('do-interview.debrief.max_transcript_characters', 1000);
        $this->fake->respondWith(modelReport(['answers' => []]));
        $turns = [];
        for ($i = 0; $i < 30; $i++) {
            $turns[] = ['interviewer', "Question {$i}?", null, null];
            $turns[] = ['user', "Answer {$i}: ".str_repeat('word ', 20), null, null];
        }

        writeDebrief(endedSession($turns));

        $sent = $this->fake->calls[0]['prompt']->material['transcript'];
        expect(mb_strlen($sent))->toBeLessThan(1100)
            ->and($sent)->toEndWith('[The transcript was cut here because of its length.]');
    });
});

describe('a transcript with the trial\'s splits and sounds', function () {
    it('reads the answers joined up and without sound tags, and leaves the stored turns as recorded', function () {
        $this->fake->respondWith(modelReport(['answers' => [[
            'question_id' => 'q1',
            // Runs across two splits, one of them inside "hands-on".
            'quote' => 'I want more hands on experience, er, than I get at school',
            'scores' => [['tag' => 'motivation', 'score' => 4]],
            'landed' => 'A real reason.',
            'vague' => '',
        ]]]));
        $session = endedSession(TrialTranscript::turns());

        $debrief = writeDebrief($session);

        expect($this->fake->calls)->toHaveCount(1)
            ->and($this->fake->calls[0]['prompt']->material['transcript'])->toBe(implode("\n", array_map(
                fn (array $turn) => ($turn[0] === 'user' ? 'Candidate: ' : 'Interviewer: ').$turn[1],
                TrialTranscript::prepared(),
            )))
            ->and($debrief->report['answers'][0]['quoted'])->toBeTrue()
            ->and($debrief->report['answers'][0]['quote'])->toBe('I want more hands on experience, er, than I get at school')
            ->and($debrief->report['delivery']['fillers'])->toBe(['um' => 2, 'er' => 1]);
        // The model is shown the candidate's sounds, tidied; the quote was checked against the words.
        expect($this->fake->calls[0]['prompt']->material['transcript'])->toContain('Candidate: [inhale] Yes, I\'m ready.');

        // The stored transcript is what was recorded, sounds and splits and all.
        expect(TranscriptTurn::query()->where('session_id', $session->id)->orderBy('seq')->pluck('text')->all())
            ->toBe(array_column(TrialTranscript::turns(), 1));
    });

    it('does not count sound tags towards the words needed for feedback', function () {
        config()->set('do-interview.debrief.min_words', 5);

        $debrief = writeDebrief(endedSession([
            ['interviewer', 'Tell me about yourself.', 0, 2000],
            ['user', '[inhale] I like [click] engines. [clear throat] [sigh]', 2000, 6000],
        ]));

        expect($debrief->status)->toBe(DebriefStatus::TooShort)
            ->and($this->fake->calls)->toBe([]);
    });
});

describe('the quote check', function () {
    it('asks once more when a quote is not in the transcript, and keeps the second answer', function () {
        $invented = modelReport();
        $invented['answers'][0]['quote'] = 'I rebuilt a car engine on my own';
        $this->fake->respondWith($invented)->respondWith(modelReport());

        $report = writeDebrief(endedSession())->report;

        expect($this->fake->calls)->toHaveCount(2)
            ->and($this->fake->calls[0]['prompt']->rules)->not->toContain(DebriefSchema::QUOTE_RETRY_RULE)
            ->and($this->fake->calls[1]['prompt']->rules)->toContain(DebriefSchema::QUOTE_RETRY_RULE)
            ->and($report['answers'][0]['quote'])->toBe('I rebuilt a bike engine with my uncle last summer')
            ->and($report['answers'][0]['quoted'])->toBeTrue();
        expect(ProviderRun::query()->where('stage', 'debrief')->count())->toBe(2);
    });

    it('drops a quote that is still not in the transcript after the retry, and never asks a third time', function () {
        $invented = modelReport();
        $invented['answers'][0]['quote'] = 'I rebuilt a car engine on my own';
        $this->fake->respondWith($invented)->respondWith($invented)->respondWith(modelReport());

        $debrief = writeDebrief(endedSession());

        expect($this->fake->calls)->toHaveCount(2)
            ->and($debrief->status)->toBe(DebriefStatus::Ready)
            ->and($debrief->report['answers'][0]['quote'])->toBeNull()
            ->and($debrief->report['answers'][0]['quoted'])->toBeFalse()
            // The rest of that answer, and the other answer's real quote, are kept.
            ->and($debrief->report['answers'][0]['landed'])->toBe('A specific, personal reason.')
            ->and($debrief->report['answers'][1]['quoted'])->toBeTrue()
            ->and(json_encode($debrief->report))->not->toContain('car engine');
    });

    it('keeps the first answer, without the bad quote, when the retry fails', function () {
        $invented = modelReport();
        $invented['answers'][1]['quote'] = 'We finished a month early';
        $this->fake->respondWith($invented)->respondWith(ReasoningException::unreachable('fake', 1));

        $debrief = writeDebrief(endedSession());

        expect($debrief->status)->toBe(DebriefStatus::Ready)
            ->and($debrief->report['answers'][0]['quoted'])->toBeTrue()
            ->and($debrief->report['answers'][1]['quote'])->toBeNull();
    });

    it('evens out case, spacing, quote marks and end punctuation, and nothing else', function (string $quote, bool $said) {
        $report = modelReport();
        $report['answers'] = [['question_id' => 'q1', 'quote' => $quote, 'scores' => [], 'landed' => '', 'vague' => '']];
        $this->fake->respondWith($report)->respondWith($report);

        $answer = writeDebrief(endedSession([
            ['interviewer', 'Why this apprenticeship?', null, null],
            ['user', "I've always liked   taking things apart. I rebuilt a bike engine,", null, null],
            ['interviewer', 'Mm-hm.', null, null],
            ['user', 'with my uncle. '.str_repeat('It was good. ', 12), null, null],
        ]))->report['answers'][0];

        expect($answer['quoted'])->toBe($said)
            ->and($answer['quote'] !== null)->toBe($said)
            ->and(count($this->fake->calls))->toBe($said ? 1 : 2);
    })->with([
        'exact' => ['I rebuilt a bike engine', true],
        'other case and spacing' => ['i REBUILT a  bike engine', true],
        'a curly apostrophe' => ["I\u{2019}ve always liked taking things apart", true],
        'wrapped in quote marks, with a full stop' => ["\u{201C}I rebuilt a bike engine.\u{201D}", true],
        'across two of their turns' => ['I rebuilt a bike engine, with my uncle', true],
        'a changed word' => ['I rebuilt a car engine', false],
        'words left out' => ['I rebuilt an engine', false],
        'the interviewer\'s words' => ['Why this apprenticeship', false],
        'joined with an ellipsis' => ['I rebuilt a bike engine ... It was good', false],
    ]);

    it('shows an empty quote as no quote, without a retry', function () {
        $report = modelReport();
        $report['answers'][0]['quote'] = '';
        $this->fake->respondWith($report);

        $debrief = writeDebrief(endedSession());

        expect($this->fake->calls)->toHaveCount(1)
            ->and($debrief->report['answers'][0]['quoted'])->toBeFalse();
    });
});

describe('safeguards', function () {
    it('scores nothing when the model says the person seemed distressed', function () {
        $this->fake->respondWith(modelReport(['distress' => true, 'distress_message' => '']));

        $report = writeDebrief(endedSession())->report;

        expect($report['distressed'])->toBeTrue()
            ->and($report['message'])->toBe(DebriefSchema::DISTRESS_MESSAGE)
            ->and($report['answers'])->toBe([])
            ->and($report['stronger_answer'])->toBeNull()
            ->and($report['practise'])->toBe([])
            ->and($report['summary'])->toBe('');
    });

    it('uses the model\'s own gentle note when it wrote one', function () {
        $this->fake->respondWith(modelReport(['distress' => true, 'distress_message' => 'That sounded hard. It is fine to stop.']));

        expect(writeDebrief(endedSession())->report['message'])->toBe('That sounded hard. It is fine to stop.');
    });

    it('ignores scores that are not whole numbers from 1 to 5', function () {
        $report = modelReport();
        $report['answers'][0]['scores'] = [['tag' => 'motivation', 'score' => 9]];
        $report['answers'][1]['scores'] = [['tag' => 'teamwork', 'score' => '5'], ['tag' => 'teamwork', 'score' => 2], ['tag' => 'teamwork', 'score' => 4]];
        $this->fake->respondWith($report);

        $answers = writeDebrief(endedSession())->report['answers'];

        expect($answers[0]['scores'])->toBe([])
            ->and($answers[1]['scores'])->toBe([['tag' => 'teamwork', 'score' => 2]]);
    });
});

describe('failures', function () {
    it('tries once more through the scheduled command, then fails for good', function () {
        Log::spy();
        $this->fake
            ->respondWith(ReasoningException::requestFailed('fake', 529, 'overloaded_error', null, 2))
            ->respondWith(ReasoningException::requestFailed('fake', 500, 'api_error', null, 2));
        $session = endedSession();

        expect(writeDebrief($session))
            ->status->toBe(DebriefStatus::Pending)
            ->detail->toBe('overloaded_error')
            ->attempts->toBe(1)
            ->started_at->toBeNull();

        $this->artisan('do-interview:write-debriefs')->assertSuccessful();

        expect($session->debrief)
            ->status->toBe(DebriefStatus::Failed)
            ->detail->toBe('api_error')
            ->attempts->toBe(2)
            ->report->toBeNull();

        // Nothing more is tried, and the log has the session's id and a code, not what was said.
        $this->artisan('do-interview:write-debriefs')->assertSuccessful();
        expect($this->fake->calls)->toHaveCount(2);
        Log::shouldHaveReceived('warning')->once()->with('do-interview.debrief.failed_for_good', ['session' => $session->id, 'detail' => 'api_error']);
    });

    it('fails at once on a refusal, or an answer cut off at the output limit', function (ReasoningException $failure, string $detail) {
        $this->fake->respondWith($failure)->respondWith(modelReport());

        $debrief = writeDebrief(endedSession());

        expect($debrief)->status->toBe(DebriefStatus::Failed)->detail->toBe($detail)->attempts->toBe(1);
        $this->artisan('do-interview:write-debriefs');
        expect($this->fake->calls)->toHaveCount(1);
    })->with([
        'refused' => [fn () => ReasoningRefused::byProvider('fake', 'general_harms', null, 1), 'refused'],
        'cut off' => [fn () => ReasoningException::truncated('fake', null, 1), 'max_tokens'],
    ]);

    it('fails when the session\'s scenario can no longer be found', function () {
        $session = endedSession();
        Session::query()->whereKey($session->id)->update(['scenario' => 'gone']);

        expect(writeDebrief($session))->status->toBe(DebriefStatus::Failed)->detail->toBe('no_brief');
        expect($this->fake->calls)->toBeEmpty();
    });

    it('lets only one worker write a debrief', function () {
        $session = endedSession();
        $this->travel(11)->seconds();
        // Another worker took it a moment ago.
        Debrief::query()->update(['started_at' => now(), 'attempts' => 1]);

        app(DebriefWriter::class)->write($session->id);
        $this->artisan('do-interview:write-debriefs');

        expect($this->fake->calls)->toBeEmpty()
            ->and($session->debrief->status)->toBe(DebriefStatus::Pending);
    });

    it('takes over from a worker that died, and gives up when every attempt has died', function () {
        $session = endedSession();
        Debrief::query()->update(['started_at' => now(), 'attempts' => 1]);
        $this->travel(16)->minutes();
        $this->fake->respondWith(modelReport());

        $this->artisan('do-interview:write-debriefs');
        expect($session->debrief)->status->toBe(DebriefStatus::Ready)->attempts->toBe(2);

        $other = endedSession(userId: '77');
        Debrief::query()->where('session_id', $other->id)->update(['started_at' => now(), 'attempts' => 2]);
        $this->travel(16)->minutes();

        $this->artisan('do-interview:write-debriefs')->expectsOutputToContain('1 abandoned and marked as failed.');
        expect($other->debrief)->status->toBe(DebriefStatus::Failed)->detail->toBe('gave_up');
        expect($this->fake->calls)->toHaveCount(1);
    });

    it('never puts what was said in a log line', function () {
        Log::spy();
        $this->fake->respondWith(new ReasoningException('boom'))->respondWith(new ReasoningException('boom'));
        $session = endedSession();
        writeDebrief($session);
        $this->artisan('do-interview:write-debriefs');

        foreach (['error', 'warning', 'info', 'debug'] as $level) {
            Log::shouldNotHaveReceived($level, fn (...$args) => str_contains(json_encode($args), 'canal') || str_contains(json_encode($args), 'bike'));
        }
        expect($session->debrief->status)->toBe(DebriefStatus::Failed);
    });
});

describe('the feedback page', function () {
    it('shows that the report is being written, and where to ask for it', function () {
        $session = endedSession();

        $this->actingAs(feedbackUser())->get("/interview-spike/session/{$session->id}/feedback")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('data-state="pending"', false)
            ->assertSee('Writing your feedback.')
            ->assertSee('This feedback was written by an AI.')
            ->assertSee(route('do-interview.spike.feedback.status', ['session' => $session->id]), false)
            // The transcript is already there to read.
            ->assertSee('I kept the plan and checked we hit each deadline');

        $this->getJson("/interview-spike/session/{$session->id}/feedback/status")
            ->assertOk()
            ->assertExactJson(['status' => 'pending'])
            ->assertHeader('Cache-Control', 'no-store, private');
    });

    it('shows the report when it is ready', function () {
        $this->fake->respondWith(modelReport());
        $session = endedSession();
        writeDebrief($session);

        $this->actingAs(feedbackUser())->getJson("/interview-spike/session/{$session->id}/feedback/status")->assertExactJson(['status' => 'ready']);

        $this->get("/interview-spike/session/{$session->id}/feedback")
            ->assertOk()
            ->assertSee('data-state="ready"', false)
            ->assertSee('This feedback was written by an AI.')
            ->assertSee('A confident start with real examples.')
            ->assertSee('Tell me a bit about yourself and why this apprenticeship appeals to you.')
            ->assertSee('<blockquote>I rebuilt a bike engine with my uncle last summer</blockquote>', false)
            ->assertSee('Motivation <b>4</b> out of 5', false)
            ->assertSee('Teamwork <b>3</b> out of 5', false)
            ->assertSee('What you learned was missing.')
            ->assertSee('About 140 words a minute')
            ->assertSee('A steady pace with few fillers.')
            ->assertSee('A stronger answer')
            ->assertSee('[say what you learned]')
            ->assertSee('Anything in [square brackets] is a gap for you to fill')
            ->assertSeeInOrder(['Things to practise', 'Say why this firm.', 'End each example with what you learned.', 'Pause instead of saying um.'])
            ->assertSeeInOrder(['Transcript', 'Interviewer', 'You', ANSWER_ONE])
            ->assertDontSee('Writing your feedback.')
            ->assertDontSee('<script>', false);
    });

    it('says so when a quote could not be shown', function () {
        $invented = modelReport();
        $invented['answers'][0]['quote'] = 'I rebuilt a car engine on my own';
        $this->fake->respondWith($invented)->respondWith($invented);
        $session = endedSession();
        writeDebrief($session);

        $this->actingAs(feedbackUser())->get("/interview-spike/session/{$session->id}/feedback")
            ->assertSee('No quote from your answer is shown here.')
            ->assertDontSee('car engine');
    });

    it('shows a gentle note and no scores when the person seemed distressed', function () {
        $this->fake->respondWith(modelReport(['distress' => true, 'distress_message' => 'That sounded hard. It is fine to stop.']));
        $session = endedSession();
        writeDebrief($session);

        $this->actingAs(feedbackUser())->get("/interview-spike/session/{$session->id}/feedback")
            ->assertOk()
            ->assertSee('That sounded hard. It is fine to stop.')
            ->assertSee('Nothing in this session has been scored.')
            ->assertDontSee('out of 5')
            ->assertDontSee('Filler words')
            ->assertDontSee('Things to practise');
    });

    it('explains an interview that was too short, one that failed, one with no feedback and one still running', function () {
        $short = endedSession([['user', 'Hello there.', null, null]]);
        writeDebrief($short);
        $this->actingAs(feedbackUser())->get("/interview-spike/session/{$short->id}/feedback")
            ->assertSee('data-state="too_short"', false)->assertSee('There wasn\'t enough said in this interview', false);

        $this->fake->respondWith(ReasoningRefused::byProvider('fake', null, null, 1));
        $failed = endedSession();
        writeDebrief($failed);
        $this->get("/interview-spike/session/{$failed->id}/feedback")
            ->assertSee('data-state="failed"', false)->assertSee('could not be written')->assertSee('Your transcript is below.')->assertSee(ANSWER_TWO);
        $this->getJson("/interview-spike/session/{$failed->id}/feedback/status")->assertExactJson(['status' => 'failed']);

        $none = endedSession(reason: EndReason::Replaced);
        $this->get("/interview-spike/session/{$none->id}/feedback")
            ->assertSee('data-state="none"', false)->assertSee('There is no feedback for this interview.');

        $open = Session::open(new SessionOwner('42'), 'sample-apprenticeship', 'fake', 'default', 300);
        $this->get("/interview-spike/session/{$open->id}/feedback")
            ->assertSee('data-state="in_progress"', false)->assertSee('hasn\'t finished yet');
        $this->getJson("/interview-spike/session/{$open->id}/feedback/status")->assertExactJson(['status' => 'in_progress']);
    });

    it('escapes whatever was said or written', function () {
        $report = modelReport(['summary' => '<img src=x onerror=alert(1)>']);
        $this->fake->respondWith($report);
        $session = endedSession([['user', '<script>alert("x")</script> '.str_repeat('I worked hard on it. ', 12), null, null]]);
        writeDebrief($session);

        $this->actingAs(feedbackUser())->get("/interview-spike/session/{$session->id}/feedback")
            ->assertOk()
            ->assertDontSee('<img src=x', false)
            ->assertDontSee('<script>alert', false)
            ->assertSee('&lt;script&gt;alert', false);
    });
});

describe('who may see an interview', function () {
    it('refuses someone else\'s report, on the page and at the status address', function () {
        $this->fake->respondWith(modelReport());
        $session = endedSession();
        writeDebrief($session);

        $this->actingAs(feedbackUser(7))->get("/interview-spike/session/{$session->id}/feedback")
            ->assertForbidden()
            ->assertDontSee('bike engine');
        $this->getJson("/interview-spike/session/{$session->id}/feedback/status")->assertForbidden();
    });

    it('turns away a visitor who is not signed in, and answers 404 for no such session', function () {
        $session = endedSession();

        $this->getJson("/interview-spike/session/{$session->id}/feedback/status")->assertUnauthorized();
        $this->actingAs(feedbackUser())->get('/interview-spike/session/01JF0000000000000000000000/feedback')->assertNotFound();
    });

    it('lets a guest see their own interview and nobody else\'s', function () {
        TestCase::$spikeMiddleware = ['web'];
        $this->refreshApplication();
        config()->set('do-interview.profiles.default.voice.driver', 'fake');
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->artisan('migrate');

        $id = $this->postJson('/interview-spike/session', ['sdp' => "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\n"])->assertCreated()->json('id');
        $this->postJson("/interview-spike/session/{$id}/ended", ['reason' => 'finished'])->assertOk();

        $this->get("/interview-spike/session/{$id}/feedback")->assertOk()->assertSee('data-state="pending"', false);

        $this->flushSession();
        $this->get("/interview-spike/session/{$id}/feedback")->assertForbidden();
    });

    it('is decided by one gate ability, which a host can redefine', function () {
        $session = endedSession();

        expect(Gate::forUser(feedbackUser(42))->allows('do-interview.view', $session))->toBeTrue()
            ->and(Gate::forUser(feedbackUser(7))->allows('do-interview.view', $session))->toBeFalse();

        // A host lets a team's members see one another's interviews.
        Gate::define('do-interview.view', fn (User $user, Session $session) => in_array($user->getAuthIdentifier(), [7, 42], true));

        $this->actingAs(feedbackUser(7))->get("/interview-spike/session/{$session->id}/feedback")->assertOk();
        $this->actingAs(feedbackUser(8))->get("/interview-spike/session/{$session->id}/feedback")->assertForbidden();
    });
});

it('tells the spike page where the feedback will be', function () {
    $response = $this->actingAs(feedbackUser())->postJson('/interview-spike/session', ['sdp' => "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\n"])->assertCreated();

    expect($response->json('feedback_url'))->toBe(route('do-interview.spike.feedback', ['session' => $response->json('id')]));

    $this->get('/interview-spike')->assertOk()->assertSee('See your feedback');
});

it('sends the example prompt to Claude with the engine\'s rules after it', function () {
    config()->set('do-interview.profiles.default.debrief.driver', 'claude');
    config()->set('do-interview.providers.claude.api_key', 'sk-ant-test-not-a-real-key');
    Http::fake(['*' => Http::response([
        'model' => 'claude-opus-5-5',
        'stop_reason' => 'end_turn',
        'content' => [['type' => 'text', 'text' => json_encode(modelReport())]],
        'usage' => ['input_tokens' => 2000, 'output_tokens' => 900],
    ])]);
    $session = endedSession();

    expect(writeDebrief($session)->status)->toBe(DebriefStatus::Ready);

    Http::assertSent(function (Request $request) {
        $system = $request['system'];
        $message = $request['messages'][0]['content'];

        return $request['model'] === 'claude-opus-5-5'
            && $request['output_config']['effort'] === 'high'
            && $request['output_config']['format']['schema'] === DebriefSchema::schema()
            && str_starts_with($system, 'You give feedback on a practice job interview.')
            && str_contains($system, 'an AI interviewer, who had 4 questions to ask')
            && strpos($system, '# Rules that always apply') > strpos($system, 'Give three things to practise')
            && str_contains($system, 'Judge the answers, not the person.')
            && ! str_contains($system, 'canal') && ! str_contains($system, 'Northfield')
            && preg_match('/<material-[0-9a-f]{12} name="transcript">\nInterviewer: /', $message) === 1
            && str_contains($message, 'name="interview">')
            && str_contains($message, ANSWER_TWO);
    });
    expect(ProviderRun::query()->where('stage', 'debrief')->sole())->driver->toBe('claude')->input_tokens->toBe(2000);
});

it('the fake driver\'s own answer makes a report with nothing scored', function () {
    expect($this->fake)->toBeInstanceOf(FakeReasoningDriver::class);

    $debrief = writeDebrief(endedSession());

    expect($debrief->status)->toBe(DebriefStatus::Ready)
        ->and($debrief->report['distressed'])->toBeFalse()
        ->and($debrief->report['answers'])->toBe([]);
});
