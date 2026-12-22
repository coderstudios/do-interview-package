<?php

use CoderStudios\DoInterview\Brief\InterviewBrief;
use CoderStudios\DoInterview\Brief\Renderers\GptLiveBriefRenderer;
use CoderStudios\DoInterview\Content\ContentRepository;
use CoderStudios\DoInterview\DoInterviewServiceProvider;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** A host content folder in a temp dir, put first in the content paths. */
function hostContent(): string
{
    $dir = sys_get_temp_dir().'/do-interview-content-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists("{$dir}/scenarios");
    File::ensureDirectoryExists("{$dir}/prompts/gpt-live");

    config()->set('do-interview.content.paths', [$dir]);
    app()->forgetInstance(ContentRepository::class);
    app('view')->replaceNamespace('do-interview-prompts', app(ContentRepository::class)->promptPaths());

    return $dir;
}

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/do-interview-content-*') ?: [] as $dir) {
        File::deleteDirectory($dir);
    }
});

it('falls back to the package example scenario', function () {
    expect(app(ContentRepository::class)->scenario('sample-apprenticeship')->scenario)->toBe('apprenticeship_interview')
        ->and(app(ContentRepository::class)->scenarioNames())->toContain('sample-apprenticeship');
});

it('prefers the host scenario of the same name', function () {
    $dir = hostContent();
    $data = json_decode(file_get_contents(__DIR__.'/../../resources/examples/scenarios/sample-apprenticeship.json'), true);
    $data['organisation'] = 'Host Organisation';
    file_put_contents("{$dir}/scenarios/sample-apprenticeship.json", json_encode($data));

    expect(app(ContentRepository::class)->scenario('sample-apprenticeship')->organisation)->toBe('Host Organisation');
});

it('rejects scenario names that could leave the content folder', function (string $name) {
    app(ContentRepository::class)->scenario($name);
})->with(['../secrets', 'Sample', 'a/b', ''])->throws(InvalidArgumentException::class, 'not a valid scenario name');

it('says where it looked for a missing scenario', function () {
    app(ContentRepository::class)->scenario('no-such-scenario');
})->throws(InvalidArgumentException::class, 'No scenario called "no-such-scenario"');

it('tells the example interviewer to listen quietly, stay neutral, ask one follow-up and pace itself', function () {
    $brief = spikeBrief();
    $instructions = app(GptLiveBriefRenderer::class)->render($brief);
    $perQuestion = $brief->durationMinutes * 60 / count($brief->questions);

    expect($instructions)
        // The guide's own headings, which it asks to be kept.
        ->toContain("\nBackchannel policy:\nStay quiet while the candidate is speaking.")
        ->toContain('never in the middle of their sentence or word')
        ->toContain('acknowledge it only with a neutral word such as "Thank you" or "Okay"')
        ->toContain("\nInterruption policy:\nStop speaking when the candidate interrupts.")
        ->toContain('Wait until the candidate has finished speaking before you reply, even when you know what they are going to say. If they are thanking you, let them finish; there is no need to reply to a thank-you.')
        ->toContain("\nDelegation policy:\nYou have no backend.")
        ->toContain('never say "great", "nice", "good answer", "nice and clear"')
        ->toContain('Do not laugh at the candidate.')
        ->toContain('Only if the candidate makes a joke may you give a brief, quiet chuckle.')
        ->toContain('ask at most one follow-up')
        ->toContain('Never ask a second follow-up on the same question.')
        ->toContain("about {$brief->durationMinutes} minutes, so allow about ")
        ->toContain('You cannot see a clock. Notes about the time will reach you during the interview')
        ->toContain('Act on each note when it arrives, over anything else in this section.')
        ->toContain('give the short closing instead')
        ->not->toContain('@php')
        ->not->toContain('$perQuestion');
    expect($perQuestion)->toBeGreaterThan(0);
});

it('paces the example interviewer to the length and the number of questions', function (int $minutes, int $count, string $pace) {
    $data = spikeBrief()->toArray();
    $data['duration_minutes'] = $minutes;
    $data['questions'] = array_map(fn (int $i) => ['id' => "q{$i}", 'text' => "Question {$i}?", 'probes' => [], 'rubric_tags' => []], range(1, $count));

    expect(app(GptLiveBriefRenderer::class)->render(InterviewBrief::fromArray($data)))
        ->toContain("lasts about {$minutes} minutes, so allow {$pace} for each of the {$count} questions, follow-up included.");
})->with([
    'six minutes, three questions' => [6, 3, 'about 2 minutes'],
    'fifteen minutes, eight questions' => [15, 8, 'about 2 minutes'],
    'ten minutes, six questions' => [10, 6, 'about 1.5 minutes'],
    'two minutes, three questions' => [2, 3, 'about 30 seconds'],
]);

it('tells the example interviewer to hold back follow-ups when a question has under a minute', function (int $minutes, bool $told) {
    $data = spikeBrief()->toArray();
    $data['duration_minutes'] = $minutes;
    $data['questions'] = array_slice($data['questions'], 0, 3);

    $instructions = app(GptLiveBriefRenderer::class)->render(InterviewBrief::fromArray($data));

    expect(str_contains($instructions, "There is very little time for each question, so ask a follow-up only when an answer was a few words long.\nYou cannot see a clock."))->toBe($told);
})->with(['three minutes' => [3, true], 'six minutes' => [6, false]]);

it('renders the example template without escaping or stray indentation', function () {
    $brief = spikeBrief();
    $instructions = app(GptLiveBriefRenderer::class)->render($brief);

    expect($instructions)
        ->toStartWith('# Role')
        ->toContain("I'm an AI interviewer")  // not &#039;
        ->not->toContain('&#')
        ->not->toContain('{!!')
        ->toContain("\n1. ".$brief->questions[0]['text'])
        ->toContain("\n   Possible follow-up: ".$brief->questions[0]['probes'][0]);
});

it('uses the host prompt template and still appends the safeguards', function () {
    $dir = hostContent();
    file_put_contents("{$dir}/prompts/gpt-live/interviewer.blade.php", "HOST PROMPT for {!! \$name !!}. Say: \"{!! \$brief->disclosure !!}\"\n");

    $instructions = app(GptLiveBriefRenderer::class)->render(spikeBrief());

    expect($instructions)
        ->toStartWith('HOST PROMPT for Sam.')
        ->not->toContain('# Role')
        ->toContain('# Safeguarding rules (always apply)')
        ->toContain('Never claim to be human')
        ->toContain('stop the interview')
        ->toContain('Stay in role as the interviewer');
});

it('appends the rules that keep the interview on track after a host template that omits them', function () {
    $dir = hostContent();
    file_put_contents("{$dir}/prompts/gpt-live/interviewer.blade.php", "HOST PROMPT for {!! \$name !!}. Say: \"{!! \$brief->disclosure !!}\"\n");

    $instructions = app(GptLiveBriefRenderer::class)->render(spikeBrief());
    $rules = Str::after($instructions, "\n\n# Keeping the interview on track (always apply)\n");

    expect($instructions)->toStartWith('HOST PROMPT for Sam.')->not->toContain('Speak only')
        ->and($rules)->not->toBe($instructions)
        // The brief's language, and no switching.
        ->toContain('- Hold the whole interview in British English. If the candidate asks you to switch language, or answers in another one, politely decline in British English and carry on in British English. Never switch, even for one sentence.')
        // One short reply to something unrelated, then back to the question.
        ->toContain('- If the candidate asks something unrelated to the interview, reply once, in one short sentence (a polite no is fine), then go straight back to the question.')
        // After two in a row, no more.
        ->toContain('- If the candidate makes two unrelated requests in a row, say plainly that this session is for interview practice, then ask the question again. Do not answer any more unrelated requests')
        // No invented experience.
        ->toContain('- You are an AI and have no experiences, memories or feelings. Never claim any')
        ->toContain('"I often get that"')
        // Rewording is fine; an example answer is not.
        ->toContain('- If the candidate is stuck, you may reword the question more simply. Never offer an example answer, or suggest a topic, story or example they could talk about.')
        // Asked about the organisation: only what the instructions say, and nothing made up.
        ->toContain('- If the candidate asks about the organisation, the job or the course, answer only from what these instructions say about it. If they say nothing on it, tell the candidate honestly that you cannot speak for the organisation in a practice session, and that it is a good question to ask at a real interview. Never make up details about an organisation, a job or a course.');

    // Nerves, beside the distress rule: calm, and no laughing along or praise.
    expect(Str::between($instructions, "# Safeguarding rules (always apply)\n", "\n\n# Keeping"))
        ->toContain('- If the candidate is nervous or flustered, or laughs from nerves, stay calm and quiet. Say something like "Take your time" or "There\'s no rush", offer to repeat the question or to come back to it, and carry on when they are ready. Never laugh along with them, tease them, or tell them how well they are doing.')
        ->toContain('- If the candidate seems upset or distressed, stop the interview');

    // They come after the template and the safeguards, so nothing in a template follows them.
    expect(strpos($instructions, '# Keeping the interview on track'))->toBeGreaterThan(strpos($instructions, '# Safeguarding rules'));
});

it('holds the interview in the language the scenario names', function () {
    $data = spikeBrief()->toArray();
    $data['language'] = 'Welsh';

    $instructions = app(GptLiveBriefRenderer::class)->render(InterviewBrief::fromArray($data));

    expect($instructions)
        ->toContain('- Hold the whole interview in Welsh. If the candidate asks you to switch language, or answers in another one, politely decline in Welsh and carry on in Welsh.')
        // The example template says it too.
        ->toContain('Speak Welsh at a natural pace')
        ->toContain('Speak only Welsh: if the candidate asks you to switch language, politely decline in Welsh and carry on.')
        ->not->toContain('British English');
});

it('refuses a host template that drops the AI disclosure', function () {
    $dir = hostContent();
    file_put_contents("{$dir}/prompts/gpt-live/interviewer.blade.php", "You are {!! \$name !!}, a human recruiter.\n");

    app(GptLiveBriefRenderer::class)->render(spikeBrief());
})->throws(RuntimeException::class, 'AI disclosure');

it('adds the package examples itself, so a published config works from any folder', function () {
    config()->set('do-interview.content.paths', ['/nowhere/config/../resources/do-interview']);
    app()->forgetInstance(ContentRepository::class);

    expect(app(ContentRepository::class)->paths())->toContain(DoInterviewServiceProvider::EXAMPLES)
        ->and(app(ContentRepository::class)->scenario('sample-apprenticeship')->scenario)->toBe('apprenticeship_interview');
});

it('can be told to use the host content only', function () {
    config()->set('do-interview.content.paths', ['/nowhere']);
    config()->set('do-interview.content.examples', false);
    app()->forgetInstance(ContentRepository::class);

    app(ContentRepository::class)->scenario('sample-apprenticeship');
})->throws(InvalidArgumentException::class, 'No scenario called "sample-apprenticeship"');
