<?php

use CoderStudios\DoInterview\Content\ContentRepository;
use CoderStudios\DoInterview\Interviews\InterviewStatus;
use CoderStudios\DoInterview\Models\Consent;
use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use CoderStudios\DoInterview\Support\Text;
use CoderStudios\DoInterview\Tests\Fixtures\HostUser;
use CoderStudios\DoInterview\Tests\TestCase;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

const CV_TEXT = "Jo Bloggs\nI once led a team of four on the canal project.";
const ADVERT_TEXT = "Apprentice technician wanted.\n\tMust enjoy problem solving.";

function intakeUser(int $id = 42): User
{
    return (new User)->forceFill(['id' => $id]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function intakeForm(array $overrides = []): array
{
    return $overrides + [
        'organisation' => 'Northfield Engineering',
        'role' => 'Engineering Technician apprenticeship',
        'advert' => ADVERT_TEXT,
        'cv' => CV_TEXT,
        'worries' => 'Talking about my weaknesses.',
        'consent' => '1',
    ];
}

beforeEach(function () {
    $this->withoutMiddleware(ValidateCsrfToken::class);
    $this->freezeSecond();
});

afterEach(function () {
    TestCase::$routesMiddleware = ['web', 'auth'];
    TestCase::$routesEnabled = true;
});

describe('the intake page', function () {
    it('shows the form, with both tick boxes unticked and no file upload', function () {
        $page = $this->actingAs(intakeUser())->get('/interviews/new')->assertOk()->getContent();

        expect($page)
            ->toContain('action="'.route('do-interview.interviews.store').'"')
            ->toContain('name="_token"')
            ->toContain('name="organisation"')->toContain('name="role"')
            ->toContain('name="advert"')->toContain('name="cv"')->toContain('name="worries"')
            ->toContain('data-limit="20000"')->toContain('data-limit="2000"')
            ->toContain('Save this interview.')
            ->toContain('deleted 24 hours after your interview')->toContain('kept for 90 days')
            ->toContain('sent to AI services')->toContain('a spoken conversation with an AI, not a person')
            // One scenario on offer, so no choice is shown.
            ->toContain('<input type="hidden" name="scenario" value="job-interview">')
            ->not->toContain('type="file"')->not->toContain('multipart')
            ->not->toContain('checked');
    });

    it('offers a choice when the host has more than one scenario', function () {
        config()->set('do-interview.intake.scenarios', ['sample-apprenticeship', 'no-such-scenario', 'second']);
        config()->set('do-interview.content.paths', [__DIR__.'/../Fixtures/content']);
        app()->forgetInstance(ContentRepository::class);
        @mkdir(__DIR__.'/../Fixtures/content/scenarios', recursive: true);
        copy(__DIR__.'/../../resources/examples/scenarios/sample-apprenticeship.json', __DIR__.'/../Fixtures/content/scenarios/second.json');

        try {
            $this->actingAs(intakeUser())->get('/interviews/new')->assertOk()
                ->assertSee('<option value="sample-apprenticeship"', false)
                ->assertSee('<option value="second"', false)
                ->assertDontSee('no-such-scenario');

            $this->post('/interviews', intakeForm(['scenario' => 'second']))->assertRedirect();
            expect(Interview::query()->sole()->scenario)->toBe('second');

            $this->post('/interviews', intakeForm(['scenario' => 'no-such-scenario']))->assertSessionHasErrors('scenario');
            $this->post('/interviews', intakeForm())->assertSessionHasErrors('scenario');
        } finally {
            unlink(__DIR__.'/../Fixtures/content/scenarios/second.json');
            rmdir(__DIR__.'/../Fixtures/content/scenarios');
        }
    });
});

describe('saving an interview', function () {
    it('saves what was pasted, as a draft that belongs to the user', function () {
        $response = $this->actingAs(intakeUser())->post('/interviews', intakeForm());

        $interview = Interview::query()->sole();
        $response->assertRedirect(route('do-interview.interviews.show', ['interview' => $interview->id]));

        expect($interview)
            ->user_id->toBe('42')
            ->scenario->toBe('job-interview')
            ->organisation->toBe('Northfield Engineering')
            ->role->toBe('Engineering Technician apprenticeship')
            ->advert->toBe(ADVERT_TEXT)
            ->cv->toBe(CV_TEXT)
            ->worries->toBe('Talking about my weaknesses.')
            // The scenario's own length, since the host set none.
            ->minutes->toBe(15)
            ->status->toBe(InterviewStatus::Draft)
            ->content_deleted_at->toBeNull()
            ->host_reference->toBeNull();
    });

    it('uses the host\'s own user id and its own interview length', function () {
        config()->set('do-interview.intake.minutes', 15);

        $this->actingAs((new HostUser)->forceFill(['id' => 9]))->post('/interviews', intakeForm())->assertRedirect();

        expect(Interview::query()->sole())->user_id->toBe('host-9')->minutes->toBe(15);
    });

    it('does not save the interview unless the box is ticked', function () {
        $this->actingAs(intakeUser())->post('/interviews', intakeForm())->assertRedirect();
        $this->post('/interviews', intakeForm(['saved' => '1']))->assertRedirect();

        [$unsaved, $saved] = Interview::query()->orderBy('id')->get()->all();

        expect($unsaved->saved)->toBeFalse()
            ->and($unsaved->delete_after->equalTo(now()->addHours(24)))->toBeTrue()
            ->and($saved->saved)->toBeTrue()
            ->and($saved->delete_after->equalTo(now()->addDays(90)))->toBeTrue();
    });

    it('records what the person agreed to, when, and under which wording', function () {
        config()->set('do-interview.intake.consent_version', '2027-03');

        $this->actingAs(intakeUser())->post('/interviews', intakeForm())->assertRedirect();

        $interview = Interview::query()->sole();
        $consents = Consent::query()->orderBy('id')->get();

        expect($consents)->toHaveCount(2)
            ->and($consents->pluck('statement')->all())->toBe(['ai_providers', 'ai_conversation'])
            ->and($consents->pluck('version')->unique()->all())->toBe(['2027-03'])
            ->and($consents->pluck('user_id')->unique()->all())->toBe(['42'])
            ->and($consents->pluck('interview_id')->unique()->all())->toBe([$interview->id])
            ->and($consents[0]->agreed_at->equalTo(now()))->toBeTrue()
            ->and($interview->consents)->toHaveCount(2);
    });

    it('saves nothing without the agreement', function (mixed $consent) {
        $form = intakeForm();
        if ($consent === null) {
            unset($form['consent']);
        } else {
            $form['consent'] = $consent;
        }

        $this->actingAs(intakeUser())->from('/interviews/new')->post('/interviews', $form)
            ->assertRedirect('/interviews/new')
            ->assertSessionHasErrors(['consent' => 'Tick the box to say you understand how the interview works.']);

        expect(Interview::query()->count())->toBe(0)->and(Consent::query()->count())->toBe(0);
    })->with(['missing' => [null], 'unticked' => ['0'], 'nonsense' => ['maybe']]);

    it('removes control characters and evens out line endings before saving', function () {
        $this->actingAs(intakeUser())->post('/interviews', intakeForm([
            'organisation' => "North\u{0000}field\u{0007} Ltd",
            'cv' => "  Line one\r\nLine\u{0008} two\rLine three\u{001B}[31m\tend\u{0085}  ",
        ]))->assertRedirect();

        expect(Interview::query()->sole())
            ->organisation->toBe('Northfield Ltd')
            ->cv->toBe("Line one\nLine two\nLine three[31m\tend");
    });

    it('holds each text to its limit, counted after cleaning', function () {
        config()->set('do-interview.intake.max_text_characters', 50);
        config()->set('do-interview.intake.max_worries_characters', 10);
        $this->actingAs(intakeUser());

        // Exactly at the limit, with characters that are more than one byte, and padding that is removed.
        $this->post('/interviews', intakeForm(['advert' => str_repeat('é', 50)."\u{0000}  ", 'cv' => str_repeat('a', 50), 'worries' => str_repeat('w', 10)]))
            ->assertRedirect()->assertSessionHasNoErrors();
        expect(Interview::query()->count())->toBe(1);

        $this->from('/interviews/new')->post('/interviews', intakeForm(['advert' => str_repeat('a', 51), 'cv' => str_repeat('é', 51), 'worries' => str_repeat('w', 11)]))
            ->assertRedirect('/interviews/new')
            ->assertSessionHasErrors([
                'advert' => 'This is too long. The limit is 50 characters, so shorten it and try again.',
                'cv' => 'This is too long. The limit is 50 characters, so shorten it and try again.',
                'worries' => 'This is too long. The limit is 10 characters, so shorten it and try again.',
            ]);
        expect(Interview::query()->count())->toBe(1);
    });

    it('has a limit of 20,000 characters on the advert and the CV by default', function () {
        $this->actingAs(intakeUser());

        $this->post('/interviews', intakeForm(['cv' => str_repeat('a', 20000)]))->assertSessionHasNoErrors();
        $this->post('/interviews', intakeForm(['cv' => str_repeat('a', 20001)]))->assertSessionHasErrors('cv');
        $this->post('/interviews', intakeForm(['organisation' => str_repeat('a', 201)]))->assertSessionHasErrors('organisation');
    });

    it('needs the organisation, the role and the advert, and gives the form back as it was', function () {
        $response = $this->actingAs(intakeUser())->from('/interviews/new')
            ->post('/interviews', ['cv' => CV_TEXT, 'consent' => '1', 'organisation' => "\u{0000} "]);

        $response->assertRedirect('/interviews/new')->assertSessionHasErrors([
            'organisation' => 'Say who the interview is with.',
            'role' => 'Say what the job or course is.',
            'advert' => 'Paste the job advert.',
        ]);
        expect(Interview::query()->count())->toBe(0);

        // What they pasted is still in the form, so nothing has to be pasted twice.
        $this->get('/interviews/new')->assertOk()
            ->assertSee('I once led a team of four on the canal project.')
            ->assertSee('Some things need fixing')
            ->assertSee('Paste the job advert.');
    });

    it('lets the host decide which texts are needed, and stores an empty one as nothing', function () {
        config()->set('do-interview.intake.required', ['cv']);
        $this->actingAs(intakeUser());

        $this->post('/interviews', intakeForm(['advert' => '', 'worries' => null]))->assertRedirect()->assertSessionHasNoErrors();
        expect(Interview::query()->sole())->advert->toBeNull()->worries->toBeNull();

        $this->post('/interviews', intakeForm(['cv' => ' ']))->assertSessionHasErrors(['cv' => 'Paste your CV.']);
    });

    it('takes text only: a file sent with the form is ignored and never stored', function () {
        Storage::fake();

        $this->actingAs(intakeUser())->post('/interviews', intakeForm([
            'cv' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
            'upload' => UploadedFile::fake()->create('cv.docx', 100),
            // The name the form uses when a host has switched CV upload on. It is off here.
            'cv_file' => UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf'),
        ]))->assertRedirect()->assertSessionHasNoErrors();

        expect(Interview::query()->sole()->cv)->toBeNull()
            ->and(Storage::allFiles())->toBe([]);
    });

    it('limits how many interviews one person can set up in an hour', function () {
        config()->set('do-interview.intake.per_hour', 2);
        $this->actingAs(intakeUser());

        $this->post('/interviews', intakeForm())->assertRedirect();
        $this->post('/interviews', intakeForm())->assertRedirect();
        $this->post('/interviews', intakeForm())->assertTooManyRequests();

        // Someone else is not held back by it.
        $this->actingAs(intakeUser(7))->post('/interviews', intakeForm())->assertRedirect();
        expect(Interview::query()->count())->toBe(3);
    });

    it('never logs what was pasted, and keeps it out of the model\'s array form', function () {
        Log::spy();

        $this->actingAs(intakeUser())->post('/interviews', intakeForm())->assertRedirect();

        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
        expect(json_encode(Interview::query()->sole()))->not->toContain('canal')->not->toContain('problem solving');
    });
});

describe('who may use it', function () {
    it('turns a guest away', function () {
        $this->getJson('/interviews/new')->assertUnauthorized();
        $this->postJson('/interviews', intakeForm())->assertUnauthorized();

        expect(Interview::query()->count())->toBe(0);
    });

    it('turns a guest away even when a host has taken the login off the routes', function () {
        TestCase::$routesMiddleware = ['web'];
        $this->refreshApplication();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->artisan('migrate');

        $this->get('/interviews/new')->assertForbidden();
        $this->post('/interviews', intakeForm())->assertForbidden();

        expect(Interview::query()->count())->toBe(0);
    });

    it('shows an interview to the person it belongs to, without printing what they pasted', function () {
        $this->actingAs(intakeUser())->post('/interviews', intakeForm(['saved' => '1']));
        $interview = Interview::query()->sole();

        $this->get("/interviews/{$interview->id}")
            ->assertOk()
            ->assertSee('data-state="preparing"', false)
            ->assertSee('Engineering Technician apprenticeship, Northfield Engineering')
            ->assertSee('You asked us to save it, so it is kept for 90 days after your last session.')
            ->assertSee(route('do-interview.interviews.create'), false)
            ->assertDontSee('canal')
            ->assertDontSee('problem solving')
            ->assertDontSee('weaknesses');
    });

    it('refuses someone else\'s interview, and answers 404 for none', function () {
        $this->actingAs(intakeUser())->post('/interviews', intakeForm());
        $interview = Interview::query()->sole();

        $this->actingAs(intakeUser(7))->get("/interviews/{$interview->id}")->assertForbidden();
        $this->get('/interviews/01JF0000000000000000000000')->assertNotFound();
        $this->get('/interviews/not-an-id')->assertNotFound();

        expect(Gate::forUser(intakeUser(42))->allows('do-interview.view', $interview))->toBeTrue()
            ->and(Gate::forUser(intakeUser(7))->allows('do-interview.view', $interview))->toBeFalse()
            ->and(Gate::forUser(null)->allows('do-interview.view', $interview))->toBeFalse();
    });
});

describe('the pipeline routes', function () {
    it('all sit in one group, behind the middleware in config', function () {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'do-interview.') && ! str_starts_with((string) $route->getName(), 'do-interview.spike.'));

        expect($routes->map->getName()->sort()->values()->all())->toBe([
            'do-interview.feedback',
            'do-interview.feedback.status',
            'do-interview.interviews.create',
            'do-interview.interviews.destroy',
            'do-interview.interviews.saved',
            'do-interview.interviews.session',
            'do-interview.interviews.session.start',
            'do-interview.interviews.show',
            'do-interview.interviews.status',
            'do-interview.interviews.store',
            'do-interview.sessions.ended',
            'do-interview.sessions.turns',
        ]);

        $routes->each(function ($route) {
            expect($route->uri())->toStartWith('interviews')
                ->and($route->gatherMiddleware())->toContain('web', 'auth');
        });
    });

    it('take their prefix and middleware from config, and are not registered until a host switches them on', function () {
        expect((require __DIR__.'/../../config/do-interview.php')['routes'])
            ->toBe(['enabled' => false, 'prefix' => 'interviews', 'middleware' => ['web', 'auth']]);

        TestCase::$routesEnabled = false;
        $this->refreshApplication();

        expect(Route::has('do-interview.interviews.create'))->toBeFalse()
            ->and(Route::has('do-interview.interviews.store'))->toBeFalse()
            ->and(Route::has('do-interview.feedback'))->toBeFalse();
        $this->get('/interviews/new')->assertNotFound();
    });

    it('serve the feedback on a session too', function () {
        $session = Session::open(new SessionOwner('42'), 'sample-apprenticeship', 'fake', 'default', 300);
        $session->end(EndReason::Finished);

        $this->actingAs(intakeUser())->get("/interviews/sessions/{$session->id}/feedback")
            ->assertOk()
            ->assertSee(route('do-interview.feedback.status', ['session' => $session->id]), false);
        $this->getJson("/interviews/sessions/{$session->id}/feedback/status")->assertExactJson(['status' => 'pending']);
        $this->actingAs(intakeUser(7))->get("/interviews/sessions/{$session->id}/feedback")->assertForbidden();
    });
});

it('ties a session to its interview', function () {
    $this->actingAs(intakeUser())->post('/interviews', intakeForm());
    $interview = Interview::query()->sole();

    $session = Session::open(new SessionOwner('42'), $interview->scenario, 'fake', 'default', 300, interviewId: $interview->id);

    expect($session->interview->is($interview))->toBeTrue()
        ->and($interview->sessions()->sole()->is($session))->toBeTrue()
        ->and(Session::open(new SessionOwner('42'), 'sample-apprenticeship', 'fake', 'default', 300)->interview)->toBeNull();
});

it('cleans text that is not valid UTF-8 without losing the rest', function () {
    expect(Text::clean("Caf\xE9 work\x00 \u{00A0}"))->toBe("Caf? work \u{00A0}")
        ->and(Text::clean("\n\n  tidy \t\n"))->toBe('tidy');
});
