<?php

namespace CoderStudios\DoInterview\Http\Controllers;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Brief\BriefSource;
use CoderStudios\DoInterview\Brief\BriefWriter;
use CoderStudios\DoInterview\Content\ContentRepository;
use CoderStudios\DoInterview\Contracts\SessionGate;
use CoderStudios\DoInterview\Documents\DocumentRefused;
use CoderStudios\DoInterview\Documents\DocumentText;
use CoderStudios\DoInterview\Interviews\InterviewStatus;
use CoderStudios\DoInterview\Models\Consent;
use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Retention\ContentRemover;
use CoderStudios\DoInterview\Retention\Keeping;
use CoderStudios\DoInterview\Sessions\DenyAllGate;
use CoderStudios\DoInterview\Sessions\GateUser;
use CoderStudios\DoInterview\Sessions\SessionAllowance;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use CoderStudios\DoInterview\Support\Text;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Intake: the person says which job the interview is for and pastes the advert and their CV.
 * Text only, unless the host has switched CV upload on: then the text is read out of the file and
 * only the text is kept. Nothing a person pasted or uploaded is logged.
 */
final class InterviewController
{
    private const TEXTS = ['advert', 'cv', 'worries'];

    public function __construct(
        private readonly ContentRepository $content,
        private readonly BriefWriter $briefs,
        private readonly Keeping $keeping,
        private readonly SessionGate $gate,
        private readonly SessionAllowance $allowance,
        private readonly DocumentText $documents,
    ) {}

    public function create(Request $request, ViewFactory $views): View
    {
        $this->userId($request);

        return $views->make('do-interview::intake', [
            'storeUrl' => route($this->routeName($request, 'store')),
            'scenarios' => $this->scenarios(),
            'limits' => $this->limits(),
            'required' => $this->requiredTexts(),
            'retention' => ['unsaved_hours' => Interview::unsavedHours(), 'saved_days' => Interview::savedDays()],
            // With research on, the form says that the organisation and the role are looked up on the web.
            'research' => (bool) config('do-interview.research.enabled', false),
            // What the form says about uploading a CV, or null where there is no upload.
            'upload' => $this->documents->offer(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $userId = $this->userId($request);
        $scenarios = $this->scenarios();
        $limits = $this->limits();
        $required = $this->requiredTexts();

        // An uploaded CV becomes text here and takes the place of the box. From here on it is
        // pasted text like any other: cleaned, measured, and given back in the form if something
        // else needs fixing. With upload off, a file sent with the form is ignored.
        if ($this->documents->offer() !== null) {
            try {
                $uploaded = $this->documents->fromUpload($request->file('cv_file'), $limits['cv']);
            } catch (DocumentRefused $refused) {
                return redirect()->route($this->routeName($request, 'create'))
                    ->withInput()
                    ->withErrors(['cv_file' => $this->documents->explain($refused->why, $limits['cv'])]);
            }
            if ($uploaded !== null) {
                $request->merge(['cv' => $uploaded]);
            }
        }

        // Cleaned before it is measured, so the limit is on what would be stored.
        $input = [];
        foreach (['organisation', 'role', ...self::TEXTS] as $field) {
            $value = $request->input($field);
            $input[$field] = is_string($value) ? Text::clean($value) : '';
        }
        $scenario = $request->input('scenario');
        $input['scenario'] = is_string($scenario) && $scenario !== '' ? $scenario : (count($scenarios) === 1 ? array_key_first($scenarios) : '');
        $input['consent'] = $request->boolean('consent');

        $text = fn (string $field): array => [in_array($field, $required, true) ? 'required' : 'nullable', 'string', 'max:'.$limits[$field]];

        Validator::make($input, [
            'scenario' => ['required', Rule::in(array_keys($scenarios))],
            'organisation' => ['required', 'string', 'max:200'],
            'role' => ['required', 'string', 'max:200'],
            'advert' => $text('advert'),
            'cv' => $text('cv'),
            'worries' => $text('worries'),
            'consent' => ['accepted'],
        ], [
            'scenario.*' => 'Choose the kind of interview.',
            'organisation.required' => 'Say who the interview is with.',
            'role.required' => 'Say what the job or course is.',
            'advert.required' => 'Paste the job advert.',
            'cv.required' => 'Paste your CV.',
            'worries.required' => 'Say what you would like to work on.',
            'max' => 'This is too long. The limit is :max characters, so shorten it and try again.',
            'consent.accepted' => 'Tick the box to say you understand how the interview works.',
        ])->validate();

        // The host's gate, before anything is stored and before any AI call is paid for. What it
        // grants is the length the questions are planned for.
        $user = GateUser::from($request->user());
        abort_if($user === null, 403);

        $requested = $this->minutes($input['scenario']);
        $grant = $this->gate->allow($user, $input['scenario'], $requested);
        if (! $grant->allowed) {
            return redirect()->route($this->routeName($request, 'create'))
                ->withInput()
                ->withErrors(['gate' => $grant->reason ?? DenyAllGate::REASON]);
        }
        $minutes = $this->allowance->minutes($requested, $grant);

        $now = CarbonImmutable::now();
        $saved = $request->boolean('saved');

        $interview = DB::transaction(function () use ($userId, $input, $saved, $now, $minutes, $grant) {
            $interview = Interview::query()->create([
                'user_id' => $userId,
                'scenario' => $input['scenario'],
                'organisation' => $input['organisation'],
                'role' => $input['role'],
                'advert' => $input['advert'] === '' ? null : $input['advert'],
                'cv' => $input['cv'] === '' ? null : $input['cv'],
                'worries' => $input['worries'] === '' ? null : $input['worries'],
                'minutes' => $minutes,
                'host_reference' => $grant->hostReference,
                'saved' => $saved,
                'delete_after' => Interview::deleteAfterFor($saved, $now),
            ]);

            foreach (Consent::AT_INTAKE as $statement) {
                Consent::query()->create([
                    'user_id' => $userId,
                    'interview_id' => $interview->id,
                    'statement' => $statement,
                    'version' => (string) config('do-interview.intake.consent_version', '2026-12'),
                    'agreed_at' => $now,
                ]);
            }

            return $interview;
        });

        // The questions are written in the background; the next page waits for them.
        $this->briefs->interviewSaved($interview);

        return redirect()->route($this->routeName($request, 'show'), ['interview' => $interview->id]);
    }

    /**
     * The interview's own page. While the questions are being written it waits and asks `status`;
     * when they are ready it offers the start.
     */
    public function show(Request $request, string $interview, ViewFactory $views): Response
    {
        $record = $this->find($interview);
        $state = $this->state($record);
        $brief = $state === 'ready' ? $record->brief : null;
        // The session page is a route beside this one. Until a host has it, no start is offered.
        $start = $this->routeName($request, 'session');

        $page = $views->make('do-interview::interview', [
            'interview' => $record,
            'state' => $state,
            'questionCount' => $brief === null ? null : count((array) ($brief->brief['questions'] ?? [])),
            'general' => $brief?->source === BriefSource::Fallback,
            'statusUrl' => route($this->routeName($request, 'status'), ['interview' => $record->id]),
            'startUrl' => $state === 'ready' && Route::has($start) ? route($start, ['interview' => $record->id]) : null,
            'createUrl' => route($this->routeName($request, 'create')),
            'keeping' => $this->keeping->forInterview($record, $request),
            'researching' => $state === 'preparing' && (bool) config('do-interview.research.enabled', false),
            'sources' => $state === 'preparing' || $state === 'ready' ? self::sources($record) : [],
        ]);

        return response($page)->header('Cache-Control', 'no-store, private');
    }

    public function status(string $interview): JsonResponse
    {
        $record = $this->find($interview);

        // `researched` lets the waiting page show the sources as soon as research has finished.
        return response()->json(['status' => $this->state($record)] + ($record->research_pack_id !== null ? ['researched' => true] : []))
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * The pages research took this interview's background from, if research ran. None for an
     * interview that ended up with the scenario's own questions: nothing from the web is in those.
     *
     * @return list<array{url: string, site: string}>
     */
    public static function sources(Interview $record): array
    {
        if ($record->content_deleted_at !== null || $record->brief?->source === BriefSource::Fallback) {
            return [];
        }

        return $record->research?->researchPack()->sources() ?? [];
    }

    /**
     * Switch "saved" on or off. It moves the date the interview is deleted on, and nothing else.
     */
    public function saved(Request $request, string $interview): RedirectResponse
    {
        $record = $this->find($interview);
        abort_unless(Gate::allows('do-interview.manage', $record), 403);

        // Nothing is left to keep once the content has gone.
        if ($record->content_deleted_at === null) {
            $record->setSaved($request->boolean('saved'));
        }

        return $this->backTo($request, $record);
    }

    /**
     * Delete the interview's content now. The bare record stays (see ContentRemover).
     */
    public function destroy(Request $request, string $interview, ContentRemover $remover): RedirectResponse
    {
        $record = $this->find($interview);
        abort_unless(Gate::allows('do-interview.manage', $record), 403);

        if ($remover->removeInterview($record)) {
            Log::info('do-interview.content.deleted', ['interview' => $record->id, 'why' => 'request']);
        }

        return $this->backTo($request, $record);
    }

    /**
     * Back to the page the form was on: the feedback of one of the interview's own sessions when
     * the form names it, otherwise the interview's page. Never an address taken from the request.
     */
    private function backTo(Request $request, Interview $record): RedirectResponse
    {
        $from = $request->input('from');
        $feedback = Str::beforeLast($this->routeName($request, 'show'), 'interviews.').'feedback';

        if (is_string($from) && Str::isUlid($from) && Route::has($feedback)
            && Session::query()->whereKey($from)->where('interview_id', $record->id)->exists()) {
            return redirect()->route($feedback, ['session' => $from]);
        }

        return redirect()->route($this->routeName($request, 'show'), ['interview' => $record->id]);
    }

    private function find(string $interview): Interview
    {
        // Looked up here, not by route binding, so it works whatever middleware the host has set.
        $record = Interview::query()->find($interview);
        abort_if($record === null, 404);
        abort_unless(Gate::allows('do-interview.view', $record), 403);

        return $record;
    }

    /** What the page shows: preparing, ready, failed or deleted. */
    private function state(Interview $record): string
    {
        return match (true) {
            $record->content_deleted_at !== null => 'deleted',
            $record->status === InterviewStatus::Ready => 'ready',
            $record->status === InterviewStatus::Failed => 'failed',
            default => 'preparing',
        };
    }

    /**
     * An interview belongs to a signed-in user. The routes ask for a login by default; this holds
     * even if a host has taken that away.
     */
    private function userId(Request $request): string
    {
        $userId = SessionOwner::userIdOf($request->user());
        abort_if($userId === null, 403);

        return $userId;
    }

    /**
     * The kinds of interview on offer: the scenarios named in config that exist in a content path.
     *
     * @return array<string, string> Name => label.
     */
    private function scenarios(): array
    {
        $known = $this->content->scenarioNames();
        $scenarios = [];
        foreach ((array) config('do-interview.intake.scenarios', []) as $name) {
            if (is_string($name) && in_array($name, $known, true)) {
                $scenarios[$name] = Str::headline($name);
            }
        }
        abort_if($scenarios === [], 503, 'No interview scenario is set up.');

        return $scenarios;
    }

    /**
     * @return array{advert: int, cv: int, worries: int}
     */
    private function limits(): array
    {
        $long = max(1, (int) config('do-interview.intake.max_text_characters', 20000));

        return ['advert' => $long, 'cv' => $long, 'worries' => max(1, (int) config('do-interview.intake.max_worries_characters', 2000))];
    }

    /**
     * @return list<string>
     */
    private function requiredTexts(): array
    {
        return array_values(array_intersect(self::TEXTS, (array) config('do-interview.intake.required', ['advert'])));
    }

    /** The minutes the gate is asked for: the host's figure if it set one, otherwise the scenario's own length. */
    private function minutes(string $scenario): int
    {
        $minutes = config('do-interview.intake.minutes');

        return max(1, min(120, is_numeric($minutes) ? (int) $minutes : $this->content->scenario($scenario)->durationMinutes));
    }

    /** A sibling of the current route, so the same controller works under any route name. */
    private function routeName(Request $request, string $action): string
    {
        return Str::beforeLast((string) $request->route()?->getName(), '.').'.'.$action;
    }
}
