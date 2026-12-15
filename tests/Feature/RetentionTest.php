<?php

use CoderStudios\DoInterview\Brief\BriefSource;
use CoderStudios\DoInterview\Brief\BriefWriter;
use CoderStudios\DoInterview\Brief\InterviewBrief;
use CoderStudios\DoInterview\Console\PruneContent;
use CoderStudios\DoInterview\Content\ContentRepository;
use CoderStudios\DoInterview\Contracts\ReasoningProvider;
use CoderStudios\DoInterview\Contracts\VoiceProvider;
use CoderStudios\DoInterview\Debriefs\DebriefStatus;
use CoderStudios\DoInterview\Debriefs\DebriefWriter;
use CoderStudios\DoInterview\Models\Brief;
use CoderStudios\DoInterview\Models\Consent;
use CoderStudios\DoInterview\Models\Debrief;
use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Models\ProviderRun;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Models\TranscriptTurn;
use CoderStudios\DoInterview\Pipeline\Stage;
use CoderStudios\DoInterview\Reasoning\Drivers\FakeReasoningDriver;
use CoderStudios\DoInterview\Reasoning\ReasoningManager;
use CoderStudios\DoInterview\Reasoning\StructuredPrompt;
use CoderStudios\DoInterview\Retention\ContentRemover;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use CoderStudios\DoInterview\Voice\Drivers\FakeVoiceDriver;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

// What the person typed and said. None of it may outlive its date, or reach a log.
const KEPT_ORGANISATION = 'Northfield Engineering';
const KEPT_ROLE = 'Engineering Technician apprenticeship';
const KEPT_ADVERT = 'Apprentice technician wanted. You will maintain pumps and keep service records.';
const KEPT_CV = 'Jo Bloggs. I led a team of four on the canal restoration project.';
const KEPT_WORRIES = 'I freeze when asked about my weaknesses.';
const KEPT_ANSWER = 'I rebuilt a bike engine with my uncle last summer, and I kept the plan for our canal project so that we hit each deadline and finished a week early. That taught me to write things down, to ask early when I am stuck, and to check my own work before somebody else has to.';
const KEPT_OFFER = "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\n";

function keptUser(int $id = 42): User
{
    return (new User)->forceFill(['id' => $id]);
}

/**
 * An interview with everything a person can give it, its questions written, and what they agreed to.
 *
 * @param  array<string, mixed>  $overrides
 */
function keptInterview(array $overrides = []): Interview
{
    $interview = Interview::query()->create($overrides + [
        'user_id' => '42',
        'scenario' => 'job-interview',
        'organisation' => KEPT_ORGANISATION,
        'role' => KEPT_ROLE,
        'advert' => KEPT_ADVERT,
        'cv' => KEPT_CV,
        'worries' => KEPT_WORRIES,
        'minutes' => 6,
        'status' => 'ready',
        'host_reference' => 'order-7',
    ]);

    Brief::query()->create([
        'interview_id' => $interview->id,
        'brief' => app(ContentRepository::class)->scenario('job-interview')->toArray(),
        'version' => InterviewBrief::VERSION,
        'source' => BriefSource::Generated,
    ]);

    Consent::query()->create(['user_id' => $interview->user_id, 'interview_id' => $interview->id, 'statement' => Consent::AI_PROVIDERS, 'version' => '2026-12', 'agreed_at' => now()]);
    // What writing the questions cost.
    ProviderRun::query()->create(['stage' => 'brief', 'profile' => 'default', 'driver' => 'fake', 'status' => 'ok', 'interview_id' => $interview->id, 'estimated_cost_micros' => 41000, 'currency' => 'USD']);

    return $interview;
}

/**
 * A session with a short conversation, a minute long. It ends unless told to stay open. With no
 * interview it is a session of the spike's kind.
 */
function keptSession(?Interview $interview = null, bool $end = true, string $userId = '42'): Session
{
    $session = Session::open(new SessionOwner($userId), $interview->scenario ?? 'sample-apprenticeship', 'fake', 'default', 360, $interview?->host_reference, $interview?->id);
    $session->markStarted('fake_'.$session->id);

    foreach ([['interviewer', 'Tell me about a project you are proud of.'], ['user', KEPT_ANSWER]] as $seq => [$speaker, $text]) {
        TranscriptTurn::query()->create(['session_id' => $session->id, 'seq' => $seq, 'speaker' => $speaker, 'text' => $text, 'start_ms' => $seq * 5000, 'end_ms' => $seq * 5000 + 4000]);
    }

    if ($end) {
        test()->travel(60)->seconds();
        $session->end(EndReason::Finished);
    }

    return $session->refresh();
}

/** Write the feedback that is owed, with the fake driver. */
function keptFeedback(): void
{
    test()->travel(11)->seconds();
    test()->artisan('do-interview:write-debriefs')->assertSuccessful();
}

/** Every text column that can hold what a person typed or said, as one string. */
function keptEverything(): string
{
    return json_encode([
        Interview::query()->get()->map->getAttributes(),
        Brief::query()->get()->map->getAttributes(),
        TranscriptTurn::query()->get()->map->getAttributes(),
        Debrief::query()->get()->map->getAttributes(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

beforeEach(function () {
    $this->voice = new FakeVoiceDriver;
    $this->app->instance(VoiceProvider::class, $this->voice);
    config()->set('do-interview.profiles.default.brief.driver', 'fake');
    config()->set('do-interview.profiles.default.debrief.driver', 'fake');
    $this->reasoning = app(ReasoningManager::class)->driver('fake');
    $this->withoutMiddleware(ValidateCsrfToken::class);
    $this->freezeSecond();
});

describe('the date an interview is deleted on', function () {
    it('is set when the interview is made, whoever makes the row', function () {
        expect(keptInterview()->delete_after->equalTo(now()->addHours(24)))->toBeTrue()
            ->and(keptInterview(['saved' => true])->delete_after->equalTo(now()->addDays(90)))->toBeTrue();
    });

    it('is counted again from the end of each session', function () {
        $interview = keptInterview();
        $this->travel(5)->hours();

        keptSession($interview);

        expect($interview->refresh()->delete_after->equalTo(now()->addHours(24)))->toBeTrue();

        // A second session, a day on, moves it again. So does one that was cut short.
        $this->travel(20)->hours();
        keptSession($interview)->refresh();
        expect($interview->refresh()->delete_after->equalTo(now()->addHours(24)))->toBeTrue();
    });

    it('uses the host\'s own figures', function () {
        config()->set('do-interview.retention.unsaved_hours', 2);
        config()->set('do-interview.retention.saved_days', 30);

        $interview = keptInterview();
        expect($interview->delete_after->equalTo(now()->addHours(2)))->toBeTrue();

        $interview->setSaved(true);
        expect($interview->delete_after->equalTo(now()->addDays(30)))->toBeTrue();
    });

    it('moves to the longer period when the interview is saved, counted from its last session', function () {
        $interview = keptInterview();
        $session = keptSession($interview);
        $this->travel(3)->hours();

        $interview->setSaved(true);

        expect($interview->saved)->toBeTrue()
            ->and($interview->delete_after->equalTo($session->ended_at->addDays(90)))->toBeTrue();
    });

    it('never deletes at once when saving is switched off: the short period runs from the switch', function () {
        $interview = keptInterview(['saved' => true]);
        keptSession($interview);
        $this->travel(30)->days();

        $interview->setSaved(false);

        expect($interview->saved)->toBeFalse()
            ->and($interview->delete_after->equalTo(now()->addHours(24)))->toBeTrue();

        $this->artisan('do-interview:prune')->assertSuccessful();
        expect($interview->refresh()->content_deleted_at)->toBeNull()->and($interview->cv)->toBe(KEPT_CV);
    });
});

describe('the scheduled command', function () {
    it('deletes an unsaved interview\'s content 24 hours after its last session, and not before', function () {
        $interview = keptInterview();
        $session = keptSession($interview);
        keptFeedback();
        expect(Debrief::query()->sole()->status)->toBe(DebriefStatus::Ready);

        $this->travelTo($session->ended_at->addHours(24)->subSecond());
        $this->artisan('do-interview:prune')->expectsOutputToContain('0 interview(s)')->assertSuccessful();
        expect($interview->refresh()->content_deleted_at)->toBeNull()
            ->and(TranscriptTurn::query()->count())->toBe(2)
            ->and(Brief::query()->count())->toBe(1);

        $this->travel(1)->seconds();
        $this->artisan('do-interview:prune')->expectsOutputToContain('1 interview(s)')->assertSuccessful();

        $interview->refresh();
        expect($interview->content_deleted_at?->equalTo(now()))->toBeTrue()
            ->and($interview->only(['organisation', 'role', 'advert', 'cv', 'worries']))->each->toBeNull()
            ->and(Brief::query()->count())->toBe(0)
            ->and(TranscriptTurn::query()->count())->toBe(0)
            ->and(Debrief::query()->sole()->report)->toBeNull()
            ->and($session->refresh()->content_deleted_at?->equalTo(now()))->toBeTrue();

        // Nothing a person typed or said is left in any of the tables that held it.
        expect(keptEverything())
            ->not->toContain('Northfield')->not->toContain('Technician')->not->toContain('pumps')
            ->not->toContain('Bloggs')->not->toContain('weaknesses')->not->toContain('bike engine');
    });

    it('keeps a saved interview for 90 days after its last session', function () {
        $interview = keptInterview(['saved' => true]);
        $session = keptSession($interview);

        $this->travelTo($session->ended_at->addDays(90)->subSecond());
        $this->artisan('do-interview:prune')->assertSuccessful();
        expect($interview->refresh()->content_deleted_at)->toBeNull()->and($interview->cv)->toBe(KEPT_CV);

        $this->travel(1)->seconds();
        $this->artisan('do-interview:prune')->assertSuccessful();
        expect($interview->refresh()->content_deleted_at)->not->toBeNull()->and($interview->cv)->toBeNull();
    });

    it('deletes an interview that never ran, counted from when it was made', function () {
        $interview = keptInterview();

        $this->travel(24)->hours();
        $this->artisan('do-interview:prune')->assertSuccessful();

        expect($interview->refresh()->content_deleted_at)->not->toBeNull()->and(Brief::query()->count())->toBe(0);
    });

    it('leaves the bare record and the cost rows', function () {
        $interview = keptInterview();
        $session = keptSession($interview);
        keptFeedback();
        $before = $session->refresh()->only(['id', 'interview_id', 'user_id', 'scenario', 'provider', 'seconds_allowed', 'seconds_used', 'host_reference']);
        $runsBefore = ProviderRun::query()->orderBy('id')->get()->map->getAttributes()->all();

        $this->travel(25)->hours();
        $this->artisan('do-interview:prune')->assertSuccessful();

        $interview->refresh();
        expect($interview->only(['user_id', 'scenario', 'minutes', 'host_reference', 'saved']))
            ->toBe(['user_id' => '42', 'scenario' => 'job-interview', 'minutes' => 6, 'host_reference' => 'order-7', 'saved' => false])
            ->and($interview->created_at)->not->toBeNull()
            ->and($interview->delete_after)->not->toBeNull();

        $session->refresh();
        expect($session->only(array_keys($before)))->toBe($before)
            ->and($session->seconds_used)->toBe(60)
            ->and($session->end_reason)->toBe(EndReason::Finished)
            ->and($session->started_at)->not->toBeNull()
            ->and($session->ended_at)->not->toBeNull();

        // The feedback's row says it was written, with no report. What was agreed to stays.
        expect(Debrief::query()->sole())->status->toBe(DebriefStatus::Ready)->report->toBeNull()
            ->and(Consent::query()->where('interview_id', $interview->id)->count())->toBe(1);

        // Every AI call is still there to be counted: the brief, the voice session and the feedback.
        $runs = ProviderRun::query()->orderBy('id')->get();
        expect($runs->map->getAttributes()->all())->toBe($runsBefore)
            ->and($runs->map(fn (ProviderRun $run) => $run->stage)->unique()->values()->all())->toBe([Stage::Brief, Stage::Voice, Stage::Debrief])
            ->and($runs[0]->interview_id)->toBe($interview->id)
            ->and($runs[0]->estimated_cost_micros)->toBe(41000)
            ->and($runs[1]->session_id)->toBe($session->id);
    });

    it('waits for a session that is still running', function () {
        $interview = keptInterview();
        $this->travelTo($interview->delete_after->subSecond());
        $session = keptSession($interview, end: false);

        $this->travel(10)->minutes();
        $this->artisan('do-interview:prune')->assertSuccessful();
        expect($interview->refresh()->content_deleted_at)->toBeNull()
            ->and($session->refresh()->isOpen())->toBeTrue()
            ->and(TranscriptTurn::query()->count())->toBe(2);

        // When it ends, the 24 hours start again.
        $session->end(EndReason::Finished);
        $this->travelTo(now()->addHours(24)->subSecond());
        $this->artisan('do-interview:prune')->assertSuccessful();
        expect($interview->refresh()->content_deleted_at)->toBeNull();

        $this->travel(1)->seconds();
        $this->artisan('do-interview:prune')->assertSuccessful();
        expect($interview->refresh()->content_deleted_at)->not->toBeNull();
    });

    it('clears a session that belongs to no interview 24 hours after it ended', function () {
        $session = keptSession();
        keptFeedback();
        $runs = ProviderRun::query()->where('session_id', $session->id)->count();

        $this->travelTo($session->ended_at->addHours(24)->subSecond());
        $this->artisan('do-interview:prune')->expectsOutputToContain('0 session(s)')->assertSuccessful();
        expect(TranscriptTurn::query()->count())->toBe(2);

        $this->travel(1)->seconds();
        $this->artisan('do-interview:prune')->expectsOutputToContain('1 session(s)')->assertSuccessful();

        expect($session->refresh()->content_deleted_at)->not->toBeNull()
            ->and($session->seconds_used)->toBe(60)
            ->and(TranscriptTurn::query()->count())->toBe(0)
            ->and(Debrief::query()->sole()->report)->toBeNull()
            // The voice session and the feedback's calls are still counted.
            ->and($runs)->toBeGreaterThanOrEqual(2)
            ->and(ProviderRun::query()->where('session_id', $session->id)->count())->toBe($runs);
    });

    it('takes a limit, oldest first', function () {
        $first = keptInterview();
        $this->travel(1)->hours();
        $second = keptInterview();
        $this->travel(48)->hours();

        $this->artisan('do-interview:prune', ['--limit' => 1])->expectsOutputToContain('1 interview(s)')->assertSuccessful();

        expect($first->refresh()->content_deleted_at)->not->toBeNull()
            ->and($second->refresh()->content_deleted_at)->toBeNull();
    });

    it('is scheduled every ten minutes, and never runs twice at once', function () {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'do-interview:prune'));

        expect($event)->not->toBeNull()
            ->and($event->expression)->toBe('*/10 * * * *')
            ->and($event->withoutOverlapping)->toBeTrue();
        expect(app(PruneContent::class))->toBeInstanceOf(PruneContent::class);
    });

    it('logs nothing a person typed or said', function () {
        Log::spy();
        $interview = keptInterview();
        keptSession($interview);
        keptFeedback();
        $this->travel(25)->hours();

        $this->artisan('do-interview:prune')->assertSuccessful();
        app(ContentRemover::class)->removeForUser('42');

        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical'] as $level) {
            Log::shouldNotHaveReceived($level, fn (string $message, array $context = []) => (bool) preg_match('/Northfield|Technician|pumps|Bloggs|weaknesses|bike engine/', $message.json_encode($context)));
        }
        Log::shouldHaveReceived('info')->with('do-interview.content.deleted', ['user' => '42', 'why' => 'account', 'count' => 0]);
    });
});

describe('a race between a deletion and a write', function () {
    it('stores no brief for an interview deleted while its questions were being written', function () {
        $interview = Interview::query()->create(['user_id' => '42', 'scenario' => 'job-interview', 'organisation' => KEPT_ORGANISATION, 'role' => KEPT_ROLE, 'cv' => KEPT_CV, 'minutes' => 6]);

        // The model is asked, and the interview is deleted before it answers.
        $this->app->bind(ReasoningProvider::class, fn () => new class implements ReasoningProvider
        {
            public function generate(StructuredPrompt $prompt, array $schema): array
            {
                app(ContentRemover::class)->removeInterview(Interview::query()->sole());

                return (array) FakeReasoningDriver::example($schema);
            }
        });

        app(BriefWriter::class)->write($interview->id);

        expect(Brief::query()->count())->toBe(0)
            ->and($interview->refresh()->content_deleted_at)->not->toBeNull()
            ->and($interview->cv)->toBeNull();

        // And nobody takes it on again.
        expect(app(BriefWriter::class)->due()->count())->toBe(0);
    });

    it('stores no report for a session deleted while its feedback was being written', function () {
        $interview = keptInterview();
        $session = keptSession($interview);

        $this->app->bind(ReasoningProvider::class, fn () => new class implements ReasoningProvider
        {
            public function generate(StructuredPrompt $prompt, array $schema): array
            {
                app(ContentRemover::class)->removeInterview(Interview::query()->sole());

                return (array) FakeReasoningDriver::example($schema);
            }
        });

        $this->travel(11)->seconds();
        app(DebriefWriter::class)->write($session->id);

        expect(Debrief::query()->sole())->status->toBe(DebriefStatus::Failed)->detail->toBe('deleted')->report->toBeNull();
    });

    it('clears up on the next run what was written in the instant of a deletion', function () {
        $interview = keptInterview();
        $session = keptSession($interview);
        app(ContentRemover::class)->removeInterview($interview);

        // A turn and a brief that were on their way, and a session that was already starting.
        TranscriptTurn::query()->create(['session_id' => $session->id, 'seq' => 9, 'speaker' => 'user', 'text' => KEPT_ANSWER]);
        Brief::query()->create(['interview_id' => $interview->id, 'brief' => app(ContentRepository::class)->scenario('job-interview')->toArray(), 'version' => InterviewBrief::VERSION, 'source' => BriefSource::Fallback]);
        $late = keptSession($interview);
        expect($late->content_deleted_at)->toBeNull()->and(TranscriptTurn::query()->count())->toBe(3);

        $this->artisan('do-interview:prune')->expectsOutputToContain('Cleared up')->assertSuccessful();

        expect(TranscriptTurn::query()->count())->toBe(0)
            ->and(Brief::query()->count())->toBe(0)
            ->and($late->refresh()->content_deleted_at)->not->toBeNull()
            ->and(Debrief::query()->where('session_id', $late->id)->sole())->status->toBe(DebriefStatus::Failed)->detail->toBe('deleted');

        // A run with nothing to clear up says nothing about it.
        $this->artisan('do-interview:prune')->doesntExpectOutputToContain('Cleared up')->assertSuccessful();
    });

    it('takes no more turns for a session whose content has gone', function () {
        $session = keptSession();
        app(ContentRemover::class)->removeSession($session);

        // Still inside the minute in which the last words are normally accepted.
        $this->actingAs(keptUser())
            ->postJson(route('do-interview.spike.turns', ['session' => $session->id]), ['turns' => [['seq' => 5, 'speaker' => 'user', 'text' => KEPT_ANSWER]]])
            ->assertStatus(409);

        expect(TranscriptTurn::query()->count())->toBe(0);
    });
});

describe('deleting now', function () {
    it('removes the content at once and says so on every page', function () {
        $interview = keptInterview();
        $session = keptSession($interview);
        keptFeedback();
        $this->actingAs(keptUser());

        $this->delete("/interviews/{$interview->id}", ['from' => $session->id])
            ->assertRedirect(route('do-interview.feedback', ['session' => $session->id]));

        expect($interview->refresh()->content_deleted_at)->not->toBeNull()
            ->and($interview->cv)->toBeNull()
            ->and(Brief::query()->count())->toBe(0)
            ->and(TranscriptTurn::query()->count())->toBe(0)
            ->and(Debrief::query()->sole()->report)->toBeNull();

        $feedback = $this->get("/interviews/sessions/{$session->id}/feedback")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();
        expect($feedback)
            ->toContain('data-state="deleted"')
            ->toContain('This interview has been deleted. Its transcript and feedback are gone.')
            ->not->toContain('id="keeping"')
            ->not->toContain('Transcript</h2>')
            ->not->toContain('bike engine');
        $this->getJson("/interviews/sessions/{$session->id}/feedback/status")->assertOk()->assertExactJson(['status' => 'deleted']);

        $page = $this->get("/interviews/{$interview->id}")->assertOk()->getContent();
        expect($page)
            ->toContain('data-state="deleted"')
            ->toContain('This interview has been deleted: what you typed and pasted, the questions, the transcript and the feedback.')
            ->not->toContain('id="keeping"')
            ->not->toContain('Start the interview')
            ->not->toContain('<p class="sub">');
        $this->getJson("/interviews/{$interview->id}/status")->assertOk()->assertExactJson(['status' => 'deleted']);

        // And it can't be run again.
        $this->get("/interviews/{$interview->id}/session")->assertRedirect(route('do-interview.interviews.show', ['interview' => $interview->id]));
        $this->postJson("/interviews/{$interview->id}/session", ['sdp' => KEPT_OFFER])->assertStatus(409);
    });

    it('goes back to the interview\'s page when the form names no session, or one that is not its own', function () {
        $interview = keptInterview();
        $other = keptSession(keptInterview());
        $this->actingAs(keptUser());

        $this->delete("/interviews/{$interview->id}", ['from' => $other->id])
            ->assertRedirect(route('do-interview.interviews.show', ['interview' => $interview->id]));

        // Asking twice is harmless.
        $this->delete("/interviews/{$interview->id}", ['from' => 'https://example.com/'])
            ->assertRedirect(route('do-interview.interviews.show', ['interview' => $interview->id]));

        expect($other->refresh()->content_deleted_at)->toBeNull();
    });

    it('ends a session that is still running first, closes it at the provider, and owes no feedback', function () {
        $interview = keptInterview();
        $this->actingAs(keptUser());
        $started = $this->postJson("/interviews/{$interview->id}/session", ['sdp' => KEPT_OFFER])->assertCreated()->json();
        $this->postJson($started['turns_url'], ['turns' => [['seq' => 0, 'speaker' => 'user', 'text' => KEPT_ANSWER]]])->assertOk();
        $this->travel(30)->seconds();

        $this->delete("/interviews/{$interview->id}")->assertRedirect();

        $session = Session::query()->sole();
        expect($session)->end_reason->toBe(EndReason::Deleted)->seconds_used->toBe(30)
            ->and($session->content_deleted_at)->not->toBeNull()
            // The job that closes the provider's own session has run.
            ->and($session->provider_closed_at)->not->toBeNull()
            ->and(TranscriptTurn::query()->count())->toBe(0)
            ->and(Debrief::query()->count())->toBe(0);

        // The page's last words arrive after the deletion, and are refused.
        $this->postJson($started['turns_url'], ['turns' => [['seq' => 1, 'speaker' => 'user', 'text' => KEPT_ANSWER]]])->assertStatus(409);
        $this->postJson($started['ended_url'], ['reason' => 'finished'])->assertOk()->assertJsonPath('end_reason', 'deleted');
        expect(TranscriptTurn::query()->count())->toBe(0)->and(Debrief::query()->count())->toBe(0);
    });

    it('is for the person the interview belongs to, even where a host lets others see it', function () {
        $interview = keptInterview();

        $this->actingAs(keptUser(7))->delete("/interviews/{$interview->id}")->assertForbidden();
        $this->actingAs(keptUser(7))->post("/interviews/{$interview->id}/saved", ['saved' => '1'])->assertForbidden();

        // A host opens the pages to a team mate. They can read, and are offered no controls.
        Gate::define('do-interview.view', fn (User $user, Interview|Session $subject) => true);
        $this->actingAs(keptUser(7))->get("/interviews/{$interview->id}")->assertOk()->assertSee('id="kept-until"', false)->assertDontSee('id="delete-form"', false)->assertDontSee('id="saved-form"', false);
        $this->actingAs(keptUser(7))->delete("/interviews/{$interview->id}")->assertForbidden();
        $this->actingAs(keptUser(7))->post("/interviews/{$interview->id}/saved", ['saved' => '1'])->assertForbidden();

        expect($interview->refresh()->content_deleted_at)->toBeNull()->and($interview->saved)->toBeFalse();

        // Unless the host says they may.
        Gate::define('do-interview.manage', fn (User $user, Interview $subject) => true);
        $this->actingAs(keptUser(7))->get("/interviews/{$interview->id}")->assertOk()->assertSee('id="delete-form"', false);
        $this->actingAs(keptUser(7))->delete("/interviews/{$interview->id}")->assertRedirect();
        expect($interview->refresh()->content_deleted_at)->not->toBeNull();
    });

    it('logs the request with ids only', function () {
        Log::spy();
        $interview = keptInterview();

        $this->actingAs(keptUser())->delete("/interviews/{$interview->id}")->assertRedirect();
        $this->actingAs(keptUser())->delete("/interviews/{$interview->id}")->assertRedirect();

        Log::shouldHaveReceived('info')->once()->with('do-interview.content.deleted', ['interview' => $interview->id, 'why' => 'request']);
    });
});

describe('saving, and the pages that say how long', function () {
    it('says on the feedback page when the interview will be deleted, with both controls', function () {
        $interview = keptInterview();
        $session = keptSession($interview);
        keptFeedback();

        $page = $this->actingAs(keptUser())->get("/interviews/sessions/{$session->id}/feedback")->assertOk()->getContent();
        $until = $session->ended_at->addHours(24);

        expect($page)
            ->toContain('data-state="ready"')
            ->toContain('This interview will be deleted on <b id="kept-until">'.$until->format('j F Y').' at '.$until->format('H:i').'</b>: what you typed and pasted, the questions, the transcript and the feedback.')
            ->toContain('It is not saved, so it is kept for 24 hours after your last session. Saving it keeps it for 90 days.')
            // Save it: a plain form that comes back to this page.
            ->toContain('<form method="post" action="'.route('do-interview.interviews.saved', ['interview' => $interview->id]).'" class="inline" id="saved-form">')
            ->toContain('<input type="hidden" name="saved" value="1">')
            ->toContain('<input type="hidden" name="from" value="'.$session->id.'">')
            ->toContain('<button type="submit" class="quiet">Save this interview</button>')
            // Delete it: behind a second step that says what goes, with no JavaScript needed.
            ->toContain('<summary>Delete this interview now</summary>')
            ->toContain('It can\'t be undone.')
            ->toContain('<form method="post" action="'.route('do-interview.interviews.destroy', ['interview' => $interview->id]).'" class="inline" id="delete-form">')
            ->toContain('<input type="hidden" name="_method" value="DELETE">')
            ->toContain('<button type="submit" class="danger">Delete it now</button>');
    });

    it('switches saving on and off from the page, and moves the date', function () {
        $interview = keptInterview();
        $session = keptSession($interview);
        $this->actingAs(keptUser());

        $this->post("/interviews/{$interview->id}/saved", ['saved' => '1', 'from' => $session->id])
            ->assertRedirect(route('do-interview.feedback', ['session' => $session->id]));

        expect($interview->refresh()->saved)->toBeTrue()
            ->and($interview->delete_after->equalTo($session->ended_at->addDays(90)))->toBeTrue();

        $until = $session->ended_at->addDays(90);
        $page = $this->get("/interviews/sessions/{$session->id}/feedback")->assertOk()->getContent();
        expect($page)
            ->toContain('<b id="kept-until">'.$until->format('j F Y').' at '.$until->format('H:i').'</b>')
            ->toContain('You asked us to save it, so it is kept for 90 days after your last session.')
            ->toContain('<input type="hidden" name="saved" value="0">')
            ->toContain('Stop saving this interview</button>');

        $this->travel(2)->days();
        $this->post("/interviews/{$interview->id}/saved", ['saved' => '0'])
            ->assertRedirect(route('do-interview.interviews.show', ['interview' => $interview->id]));

        expect($interview->refresh()->saved)->toBeFalse()
            ->and($interview->delete_after->equalTo(now()->addHours(24)))->toBeTrue()
            ->and($interview->content_deleted_at)->toBeNull();
    });

    it('shows the same card on the interview\'s own page, before any session', function () {
        $interview = keptInterview(['saved' => true]);

        $this->actingAs(keptUser())->get("/interviews/{$interview->id}")->assertOk()
            ->assertSee('<b id="kept-until">'.$interview->delete_after->format('j F Y').' at '.$interview->delete_after->format('H:i').'</b>', false)
            ->assertSee('id="saved-form"', false)
            ->assertSee('id="delete-form"', false)
            ->assertDontSee('name="from"', false);
    });

    it('changes nothing about saving once the content has gone', function () {
        $interview = keptInterview();
        app(ContentRemover::class)->removeInterview($interview);
        $before = $interview->refresh()->delete_after;

        $this->actingAs(keptUser())->post("/interviews/{$interview->id}/saved", ['saved' => '1'])->assertRedirect();

        expect($interview->refresh()->saved)->toBeFalse()->and($interview->delete_after->equalTo($before))->toBeTrue();
    });

    it('says when a session with no interview is deleted, and offers no controls there', function () {
        $session = keptSession();
        $until = $session->ended_at->addHours(24);

        $url = route('do-interview.spike.feedback', ['session' => $session->id]);
        $page = $this->actingAs(keptUser())->get($url)->assertOk()->getContent();
        expect($page)
            ->toContain('<b id="kept-until">'.$until->format('j F Y').' at '.$until->format('H:i').'</b>')
            ->not->toContain('id="saved-form"')
            ->not->toContain('id="delete-form"');

        $this->travel(25)->hours();
        $this->artisan('do-interview:prune')->assertSuccessful();

        $this->get($url)->assertOk()->assertSee('data-state="deleted"', false)->assertDontSee('bike engine');
    });
});

describe('a host deleting an account', function () {
    it('removes all of that person\'s interview content in one call, and nobody else\'s', function () {
        $first = keptInterview();
        keptSession($first);
        $second = keptInterview(['saved' => true]);
        $running = keptSession($second, end: false);
        $loose = keptSession();
        $already = keptInterview();
        app(ContentRemover::class)->removeInterview($already);

        $theirs = keptInterview(['user_id' => '7']);
        $theirSession = keptSession($theirs, userId: '7');

        expect(app(ContentRemover::class)->removeForUser(keptUser()))->toBe(3);

        expect(Interview::query()->where('user_id', '42')->whereNull('content_deleted_at')->count())->toBe(0)
            ->and(Session::query()->where('user_id', '42')->whereNull('content_deleted_at')->count())->toBe(0)
            ->and($running->refresh())->end_reason->toBe(EndReason::Deleted)
            ->and($loose->refresh()->content_deleted_at)->not->toBeNull()
            ->and(TranscriptTurn::query()->pluck('session_id')->unique()->all())->toBe([$theirSession->id])
            ->and(Brief::query()->pluck('interview_id')->all())->toBe([$theirs->id])
            // The bare records are still there for the host's books.
            ->and(Interview::query()->where('user_id', '42')->count())->toBe(3)
            ->and(Session::query()->where('user_id', '42')->count())->toBe(3);

        expect($theirs->refresh()->content_deleted_at)->toBeNull()->and($theirs->cv)->toBe(KEPT_CV);

        // By id as well, and a second call finds nothing left.
        expect(app(ContentRemover::class)->removeForUser(42))->toBe(0)
            ->and(app(ContentRemover::class)->removeForUser(''))->toBe(0);
    });
});
