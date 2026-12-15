<?php

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Brief\BriefSource;
use CoderStudios\DoInterview\Brief\InterviewBrief;
use CoderStudios\DoInterview\Content\ContentRepository;
use CoderStudios\DoInterview\Costs\CostLine;
use CoderStudios\DoInterview\Costs\CostReporter;
use CoderStudios\DoInterview\Costs\InterviewCost;
use CoderStudios\DoInterview\Debriefs\DebriefWriter;
use CoderStudios\DoInterview\Jobs\WriteDebrief;
use CoderStudios\DoInterview\Models\Brief;
use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Models\ProviderRun;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Models\TranscriptTurn;
use CoderStudios\DoInterview\Pipeline\Stage;
use CoderStudios\DoInterview\Sessions\EndReason;
use CoderStudios\DoInterview\Sessions\SessionOwner;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

function costInterview(): Interview
{
    return Interview::query()->create([
        'user_id' => '42',
        'scenario' => 'job-interview',
        'organisation' => 'Northfield Engineering',
        'role' => 'Engineering Technician apprenticeship',
        'minutes' => 15,
        'status' => 'ready',
    ]);
}

function costSession(?Interview $interview = null): Session
{
    return Session::open(new SessionOwner('42'), 'job-interview', 'fake', 'default', 900, null, $interview?->id);
}

/**
 * One row of iv_provider_runs.
 *
 * @param  array<string, mixed>  $overrides
 */
function costRun(string $stage, ?int $micros, array $overrides = []): ProviderRun
{
    return ProviderRun::query()->create($overrides + [
        'stage' => $stage,
        'profile' => 'default',
        'driver' => 'fake',
        'model' => 'fake-1',
        'status' => 'ok',
        'attempts' => 1,
        'duration_ms' => 1000,
        'estimated_cost_micros' => $micros,
        'currency' => $micros === null ? null : 'USD',
    ]);
}

/**
 * A whole interview: its questions, one session and the feedback on it.
 *
 * @return array{Interview, Session}
 */
function costedInterview(int $brief, int $voice, int $debrief, ?string $at = null, string $profile = 'default'): array
{
    $interview = costInterview();
    $session = costSession($interview);
    $more = ['profile' => $profile] + ($at === null ? [] : ['created_at' => $at]);

    costRun('brief', $brief, $more + ['interview_id' => $interview->id]);
    costRun('voice', $voice, $more + ['session_id' => $session->id, 'interview_id' => $interview->id]);
    costRun('debrief', $debrief, $more + ['session_id' => $session->id, 'interview_id' => $interview->id]);

    return [$interview, $session];
}

function costLine(array $lines, string $label): CostLine
{
    return collect($lines)->sole(fn (CostLine $line) => $line->label === $label);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00'));
    $this->reporter = app(CostReporter::class);
});

describe('the cost report', function () {
    it('is empty when no AI call was recorded', function () {
        $report = $this->reporter->report();

        expect($report->isEmpty())->toBeTrue()
            ->and($report->currency)->toBe('USD')
            ->and($report->all)->runs->toBe(0)->interviews->toBe(0)->average->toBeNull()->worst->toBeNull()->worstId->toBeNull()
            ->and($report->all->total->micros)->toBe(0)
            ->and($report->byStage)->toBe([])->and($report->byMonth)->toBe([])->and($report->interviews)->toBe([]);
    });

    it('adds up an interview from its questions, its session and its feedback', function () {
        [$interview, $session] = costedInterview(brief: 30_000, voice: 750_000, debrief: 120_000);

        $report = $this->reporter->report();

        expect($report->all)
            ->runs->toBe(3)->failed->toBe(0)->unpriced->toBe(0)->interviews->toBe(1)->sessions->toBe(1)
            ->worstId->toBe($interview->id)
            ->and($report->all->total->micros)->toBe(900_000)
            ->and($report->all->average?->micros)->toBe(900_000)
            ->and($report->all->worst?->micros)->toBe(900_000)
            ->and($report->interviews)->toHaveCount(1)
            ->and($report->interviews[0])->id->toBe($interview->id)->kind->toBe(InterviewCost::INTERVIEW)->sessions->toBe(1)->runs->toBe(3)
            ->and($report->interviews[0]->total->micros)->toBe(900_000)
            ->and(array_map(fn ($cost) => $cost->micros, $report->interviews[0]->stages))->toBe(['brief' => 30_000, 'voice' => 750_000, 'debrief' => 120_000])
            ->and($session->interview_id)->toBe($interview->id);
    });

    it('finds the interview of a row that only names its session', function () {
        // How voice and feedback rows were written before they carried the interview.
        $interview = costInterview();
        $session = costSession($interview);
        costRun('brief', 30_000, ['interview_id' => $interview->id]);
        costRun('voice', 750_000, ['session_id' => $session->id]);
        costRun('debrief', 120_000, ['session_id' => $session->id]);

        $report = $this->reporter->report();

        expect($report->all->interviews)->toBe(1)
            ->and($report->interviews[0])->id->toBe($interview->id)->kind->toBe(InterviewCost::INTERVIEW)
            ->and($report->interviews[0]->total->micros)->toBe(900_000);
    });

    it('gives the average and the worst cost of an interview, and says which one that was', function () {
        [$dear] = costedInterview(brief: 40_000, voice: 1_500_000, debrief: 160_000);
        [$cheap] = costedInterview(brief: 20_000, voice: 300_000, debrief: 80_000);
        [$middle] = costedInterview(brief: 30_000, voice: 750_000, debrief: 120_000);

        $report = $this->reporter->report();

        expect($report->all)->interviews->toBe(3)->sessions->toBe(3)->worstId->toBe($dear->id)
            ->and($report->all->total->micros)->toBe(3_000_000)
            ->and($report->all->average?->micros)->toBe(1_000_000)
            ->and($report->all->worst?->micros)->toBe(1_700_000)
            // Every interview, dearest first, for a host to set beside its own records.
            ->and(array_map(fn (InterviewCost $cost) => $cost->id, $report->interviews))->toBe([$dear->id, $middle->id, $cheap->id]);
    });

    it('counts every session of an interview that was run more than once', function () {
        [$interview] = costedInterview(brief: 30_000, voice: 750_000, debrief: 120_000);
        $again = costSession($interview);
        costRun('voice', 500_000, ['session_id' => $again->id, 'interview_id' => $interview->id]);
        costRun('debrief', 100_000, ['session_id' => $again->id, 'interview_id' => $interview->id]);

        $report = $this->reporter->report();

        expect($report->all)->interviews->toBe(1)->sessions->toBe(2)
            ->and($report->all->total->micros)->toBe(1_500_000)
            ->and($report->interviews[0])->sessions->toBe(2)->runs->toBe(5)
            ->and($report->interviews[0]->stages['voice']->micros)->toBe(1_250_000);
    });

    it('breaks the cost down by stage, in the order of the pipeline', function () {
        [$dear] = costedInterview(brief: 40_000, voice: 1_500_000, debrief: 160_000);
        costedInterview(brief: 20_000, voice: 300_000, debrief: 80_000);
        // Research ran for one of them only.
        costRun('research', 50_000, ['interview_id' => $dear->id]);

        $report = $this->reporter->report();

        expect(array_map(fn (CostLine $line) => $line->label, $report->byStage))->toBe(['research', 'brief', 'voice', 'debrief'])
            ->and(costLine($report->byStage, 'research'))->runs->toBe(1)->interviews->toBe(1)->sessions->toBe(0)
            ->and(costLine($report->byStage, 'research')->average?->micros)->toBe(50_000)
            ->and(costLine($report->byStage, 'brief'))->runs->toBe(2)->interviews->toBe(2)
            ->and(costLine($report->byStage, 'brief')->total->micros)->toBe(60_000)
            ->and(costLine($report->byStage, 'brief')->average?->micros)->toBe(30_000)
            ->and(costLine($report->byStage, 'brief')->worst?->micros)->toBe(40_000)
            ->and(costLine($report->byStage, 'voice'))->sessions->toBe(2)->worstId->toBe($dear->id)
            ->and(costLine($report->byStage, 'voice')->average?->micros)->toBe(900_000)
            ->and(costLine($report->byStage, 'voice')->worst?->micros)->toBe(1_500_000)
            ->and(costLine($report->byStage, 'debrief')->total->micros)->toBe(240_000);
    });

    it('breaks the cost down by profile', function () {
        costedInterview(brief: 40_000, voice: 1_500_000, debrief: 160_000, profile: 'premium');
        costedInterview(brief: 20_000, voice: 300_000, debrief: 80_000);
        costedInterview(brief: 20_000, voice: 500_000, debrief: 80_000);

        $report = $this->reporter->report();

        expect(array_map(fn (CostLine $line) => $line->label, $report->byProfile))->toBe(['default', 'premium'])
            ->and(costLine($report->byProfile, 'default'))->interviews->toBe(2)->runs->toBe(6)
            ->and(costLine($report->byProfile, 'default')->average?->micros)->toBe(500_000)
            ->and(costLine($report->byProfile, 'default')->worst?->micros)->toBe(600_000)
            ->and(costLine($report->byProfile, 'premium'))->interviews->toBe(1)
            ->and(costLine($report->byProfile, 'premium')->total->micros)->toBe(1_700_000);
    });

    it('breaks the cost down by the month of each call', function () {
        costedInterview(brief: 20_000, voice: 300_000, debrief: 80_000, at: '2026-10-07 09:00:00');
        costedInterview(brief: 20_000, voice: 500_000, debrief: 80_000, at: '2026-11-20 09:00:00');
        // Set up on the last day of November and run on the first of December.
        $straddling = costInterview();
        $session = costSession($straddling);
        costRun('brief', 30_000, ['interview_id' => $straddling->id, 'created_at' => '2026-11-30 23:50:00']);
        costRun('voice', 750_000, ['session_id' => $session->id, 'interview_id' => $straddling->id, 'created_at' => '2026-12-01 00:10:00']);

        $report = $this->reporter->report();

        expect(array_map(fn (CostLine $line) => $line->label, $report->byMonth))->toBe(['2026-10', '2026-11', '2026-12'])
            ->and(costLine($report->byMonth, '2026-10')->total->micros)->toBe(400_000)
            // Each month has what was spent in it: the interview that straddles two is in both.
            ->and(costLine($report->byMonth, '2026-11'))->interviews->toBe(2)->sessions->toBe(1)
            ->and(costLine($report->byMonth, '2026-11')->total->micros)->toBe(630_000)
            ->and(costLine($report->byMonth, '2026-11')->average?->micros)->toBe(315_000)
            ->and(costLine($report->byMonth, '2026-12'))->interviews->toBe(1)->sessions->toBe(1)
            ->and(costLine($report->byMonth, '2026-12')->total->micros)->toBe(750_000)
            // Over the whole period it is one interview.
            ->and($report->all->interviews)->toBe(3)
            ->and($report->all->total->micros)->toBe(1_780_000);
    });

    it('counts a session with no interview as an interview of its own', function () {
        $spike = costSession();
        costRun('voice', 250_000, ['session_id' => $spike->id]);
        costRun('debrief', 50_000, ['session_id' => $spike->id]);
        costedInterview(brief: 30_000, voice: 750_000, debrief: 120_000);

        $report = $this->reporter->report();

        expect($report->all)->interviews->toBe(2)->sessions->toBe(2)
            ->and($report->all->average?->micros)->toBe(600_000)
            ->and($report->interviews[1])->id->toBe($spike->id)->kind->toBe(InterviewCost::SESSION)
            ->and($report->interviews[1]->total->micros)->toBe(300_000);
    });

    it('counts failed calls and calls with no price, and keeps an interview with no costed call out of the averages', function () {
        [$interview] = costedInterview(brief: 30_000, voice: 750_000, debrief: 120_000);
        // A first try at the questions that failed after it was billed, and one that was never answered.
        costRun('brief', 10_000, ['interview_id' => $interview->id, 'status' => 'failed']);
        costRun('brief', null, ['interview_id' => $interview->id, 'status' => 'failed']);
        // A model with no price in config.
        costRun('debrief', null, ['interview_id' => $interview->id]);
        // A session the provider never started: nothing was used, and it is no interview.
        $never = costSession();
        costRun('voice', null, ['session_id' => $never->id, 'status' => 'failed', 'detail' => 'failed_to_start']);

        $report = $this->reporter->report();

        expect($report->all)->runs->toBe(7)->failed->toBe(3)->unpriced->toBe(1)->interviews->toBe(1)->sessions->toBe(1)
            ->and($report->all->total->micros)->toBe(910_000)
            ->and($report->all->average?->micros)->toBe(910_000)
            ->and($report->interviews)->toHaveCount(1)
            ->and(costLine($report->byStage, 'brief'))->runs->toBe(3)->failed->toBe(2)->unpriced->toBe(0)
            ->and(costLine($report->byStage, 'debrief'))->unpriced->toBe(1)
            ->and(costLine($report->byStage, 'voice'))->runs->toBe(2)->failed->toBe(1)->sessions->toBe(1);
    });

    it('keeps to the period: from the first moment given, up to but not including the last', function () {
        costedInterview(brief: 1_000, voice: 1_000, debrief: 1_000, at: '2026-10-31 23:59:59');
        [$first] = costedInterview(brief: 20_000, voice: 300_000, debrief: 80_000, at: '2026-11-01 00:00:00');
        costedInterview(brief: 20_000, voice: 500_000, debrief: 80_000, at: '2026-11-30 23:59:59');
        costedInterview(brief: 2_000, voice: 2_000, debrief: 2_000, at: '2026-12-01 00:00:00');

        $report = $this->reporter->report(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-12-01'));

        expect($report->all)->interviews->toBe(2)->runs->toBe(6)
            ->and($report->all->total->micros)->toBe(1_000_000)
            ->and(array_map(fn (CostLine $line) => $line->label, $report->byMonth))->toBe(['2026-11'])
            ->and($report->from?->toDateString())->toBe('2026-11-01')
            ->and($report->to?->toDateString())->toBe('2026-12-01')
            ->and(collect($report->interviews)->pluck('id'))->toContain($first->id);
    });

    it('can be kept to one profile', function () {
        costedInterview(brief: 40_000, voice: 1_500_000, debrief: 160_000, profile: 'premium');
        costedInterview(brief: 20_000, voice: 300_000, debrief: 80_000);

        $report = $this->reporter->report(profile: 'premium');

        expect($report->profile)->toBe('premium')
            ->and($report->all->interviews)->toBe(1)
            ->and($report->all->total->micros)->toBe(1_700_000)
            ->and(array_map(fn (CostLine $line) => $line->label, $report->byProfile))->toBe(['premium']);
    });

    it('never adds two currencies together', function () {
        costedInterview(brief: 30_000, voice: 750_000, debrief: 120_000);
        costedInterview(brief: 30_000, voice: 750_000, debrief: 120_000);
        $pounds = costInterview();
        costRun('brief', 25_000, ['interview_id' => $pounds->id, 'currency' => 'GBP']);
        // A call with no cost has no currency, and is counted in each.
        costRun('debrief', null, ['interview_id' => $pounds->id]);

        expect($this->reporter->currencies())->toBe(['USD', 'GBP']);

        $dollars = $this->reporter->report();
        $sterling = $this->reporter->report(currency: 'GBP');

        expect($dollars->currency)->toBe('USD')
            ->and($dollars->all)->interviews->toBe(2)->runs->toBe(7)->unpriced->toBe(1)
            ->and($dollars->all->total)->micros->toBe(1_800_000)->currency->toBe('USD')
            ->and($sterling->currency)->toBe('GBP')
            ->and($sterling->all)->interviews->toBe(1)->runs->toBe(2)->unpriced->toBe(1)->worstId->toBe($pounds->id)
            ->and($sterling->all->total)->micros->toBe(25_000)->currency->toBe('GBP')
            ->and($sterling->all->total->format(4))->toBe('£0.0250');
    });

    it('counts a session that ran from its voice row, even when the session row has gone', function () {
        $interview = costInterview();
        costRun('voice', 750_000, ['interview_id' => $interview->id]);
        costRun('voice', null, ['interview_id' => $interview->id, 'status' => 'failed']);

        $report = $this->reporter->report();

        expect($report->all)->sessions->toBe(1)->interviews->toBe(1)
            ->and($report->interviews[0]->sessions)->toBe(1);
    });

    it('puts a costed call that belongs to nothing in the totals, and in no average', function () {
        costedInterview(brief: 30_000, voice: 750_000, debrief: 120_000);
        costRun('brief', 100_000);

        $report = $this->reporter->report();

        expect($report->unattachedRuns)->toBe(1)
            ->and($report->all->interviews)->toBe(1)
            ->and($report->all->total->micros)->toBe(1_000_000)
            ->and($report->all->average?->micros)->toBe(900_000);
    });

    it('reads a large table in pieces and loses nothing between them', function () {
        $session = costSession();
        $rows = array_map(fn (int $i) => [
            'stage' => 'debrief', 'profile' => 'default', 'driver' => 'fake', 'status' => 'ok', 'attempts' => 1,
            'estimated_cost_micros' => 1_000, 'currency' => 'USD', 'session_id' => $session->id,
            'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ], range(1, 2_350));
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('iv_provider_runs')->insert($chunk);
        }

        $report = $this->reporter->report();

        expect($report->all)->runs->toBe(2_350)->interviews->toBe(1)->sessions->toBe(0)
            ->and($report->all->total->micros)->toBe(2_350_000);
    });

    it('holds ids and numbers, and nothing a person typed', function () {
        costedInterview(brief: 30_000, voice: 750_000, debrief: 120_000);

        $json = (string) json_encode($this->reporter->report()->toArray(withInterviews: true));

        expect($json)->not->toContain('Northfield')->not->toContain('Technician')
            ->and(array_keys($this->reporter->report()->toArray()))->toBe(['from', 'to', 'profile', 'currency', 'estimate', 'all', 'by_stage', 'by_profile', 'by_month', 'unattached_runs'])
            ->and(array_keys($this->reporter->report()->toArray(withInterviews: true)['interviews'][0]))->toBe(['id', 'kind', 'total', 'stages', 'sessions', 'runs'])
            ->and($this->reporter->report()->toArray()['all'])->toBe([
                'label' => 'all', 'runs' => 3, 'failed' => 0, 'unpriced' => 0, 'interviews' => 1, 'sessions' => 1,
                'total' => 0.9, 'average' => 0.9, 'worst' => 0.9, 'worst_id' => Interview::query()->sole()->id,
            ]);
    });
});

describe('the rows the report reads', function () {
    it('carry the interview on the voice row and the feedback row', function () {
        config()->set('do-interview.profiles.default.debrief.driver', 'fake');
        $interview = costInterview();
        // Feedback is scored against the interview's own brief.
        Brief::query()->create([
            'interview_id' => $interview->id,
            'brief' => app(ContentRepository::class)->scenario('job-interview')->toArray(),
            'version' => InterviewBrief::VERSION,
            'source' => BriefSource::Generated,
        ]);
        $session = costSession($interview);
        $session->markStarted('fake_1');
        TranscriptTurn::query()->create(['session_id' => $session->id, 'seq' => 0, 'speaker' => 'user', 'start_ms' => 0, 'end_ms' => 20000,
            'text' => 'I have always liked taking things apart. I rebuilt a bike engine with my uncle last summer, and that is why this apprenticeship appeals to me. We had a team of four on the canal project and I kept the plan and checked we hit each deadline.']);
        $this->travel(90)->seconds();
        $session->end(EndReason::Finished);
        $this->travel(11)->seconds();
        (new WriteDebrief($session->id))->handle(app(DebriefWriter::class));

        $runs = ProviderRun::query()->orderBy('id')->get();

        // One voice row, then the feedback's calls (the fake driver's first answer is asked for again).
        expect($runs->first()?->stage)->toBe(Stage::Voice)
            ->and($runs->where('stage', Stage::Debrief)->count())->toBeGreaterThanOrEqual(1)
            ->and($runs->pluck('interview_id')->unique()->all())->toBe([$interview->id])
            ->and($runs->pluck('session_id')->unique()->all())->toBe([$session->id])
            ->and($this->reporter->report()->all)->interviews->toBe(1)->sessions->toBe(1)->worstId->toBe($interview->id);
    });
});

describe('the costs command', function () {
    it('prints the average and the worst, and a table for stages, profiles and months', function () {
        [$dear] = costedInterview(brief: 40_000, voice: 1_500_000, debrief: 160_000, at: '2026-11-20 09:00:00');
        costedInterview(brief: 20_000, voice: 300_000, debrief: 80_000);
        costRun('debrief', null, ['interview_id' => $dear->id]);

        Artisan::call('do-interview:costs');
        $output = Artisan::output();

        expect($output)
            ->toContain('Costs from 1 October 2026 to 15 December 2026, in USD.')
            ->toContain("estimates from list prices, not the providers' bills")
            ->toContain('Interviews: 2. Sessions that ran: 2. Total: $2.10.')
            ->toContain("An interview cost \$1.0500 on average, and \$1.7000 at worst ({$dear->id}).")
            ->toContain('1 AI call(s) have no cost, so these totals are too low.')
            ->toContain('By stage')->toContain('By profile')->toContain('By month')
            ->toContain('2026-11')->toContain('2026-12')
            ->toContain('$1.5000')
            ->not->toContain('Northfield');
        expect(preg_match('/\|\s*voice\s*\|\s*2\s*\|\s*0\s*\|\s*2\s*\|\s*2\s*\|\s*\$1\.80\s*\|\s*\$0\.9000\s*\|\s*\$1\.5000\s*\|/', $output))->toBe(1);
    });

    it('takes a first and a last day, and includes the whole of the last', function () {
        costedInterview(brief: 20_000, voice: 300_000, debrief: 80_000, at: '2026-11-30 23:59:59');
        costedInterview(brief: 2_000, voice: 2_000, debrief: 2_000, at: '2026-12-01 00:00:00');

        Artisan::call('do-interview:costs', ['--from' => '2026-11-01', '--to' => '2026-11-30']);

        expect(Artisan::output())
            ->toContain('Costs from 1 November 2026 to 30 November 2026, in USD.')
            ->toContain('Interviews: 1. Sessions that ran: 1. Total: $0.40.');
    });

    it('prints JSON for a script, with every interview when asked', function () {
        [$interview] = costedInterview(brief: 30_000, voice: 750_000, debrief: 120_000);

        Artisan::call('do-interview:costs', ['--json' => true]);
        $plain = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        Artisan::call('do-interview:costs', ['--json' => true, '--each' => true, '--profile' => 'default']);
        $each = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        expect($plain)->toHaveCount(1)
            ->and($plain[0]['currency'])->toBe('USD')
            ->and($plain[0]['estimate'])->toBeTrue()
            ->and($plain[0]['all']['total'])->toEqual(0.9)
            ->and($plain[0]['by_stage'][1]['label'])->toBe('voice')
            ->and($plain[0])->not->toHaveKey('interviews')
            ->and($each[0]['profile'])->toBe('default')
            ->and($each[0]['interviews'])->toBe([['id' => $interview->id, 'kind' => 'interview', 'total' => 0.9, 'stages' => ['brief' => 0.03, 'voice' => 0.75, 'debrief' => 0.12], 'sessions' => 1, 'runs' => 3]]);
    });

    it('prints a report for each currency', function () {
        costedInterview(brief: 30_000, voice: 750_000, debrief: 120_000);
        costRun('brief', 25_000, ['interview_id' => costInterview()->id, 'currency' => 'GBP']);

        Artisan::call('do-interview:costs');

        expect(Artisan::output())->toContain('in USD.')->toContain('Total: $0.90.')->toContain('in GBP.')->toContain('Total: £0.03.');
    });

    it('says so when nothing was recorded', function () {
        $this->artisan('do-interview:costs', ['--from' => '2026-01-01', '--to' => '2026-01-31'])
            ->expectsOutputToContain('No AI calls were recorded from 1 January 2026 to 31 January 2026.')
            ->assertSuccessful();
    });

    it('refuses dates it cannot read', function (array $options, string $message) {
        $this->artisan('do-interview:costs', $options)->expectsOutputToContain($message)->assertFailed();
    })->with([
        'not a date' => [['--from' => 'last month'], 'Give --from and --to as dates, like 2026-12-01.'],
        'a day that does not exist' => [['--to' => '2026-02-30'], 'Give --from and --to as dates, like 2026-12-01.'],
        'the wrong way round' => [['--from' => '2026-12-10', '--to' => '2026-12-01'], '--to is before --from.'],
    ]);

    it('is not scheduled: a person runs it', function () {
        $scheduled = collect(app(Schedule::class)->events())->map(fn ($event) => $event->command)->implode(' ');

        expect($scheduled)->not->toContain('do-interview:costs')
            ->and(array_keys(Artisan::all()))->toContain('do-interview:costs');
    });
});
