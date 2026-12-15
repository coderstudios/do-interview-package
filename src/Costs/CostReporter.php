<?php

namespace CoderStudios\DoInterview\Costs;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Models\ProviderRun;
use CoderStudios\DoInterview\Pipeline\RunStatus;
use CoderStudios\DoInterview\Pipeline\Stage;
use CoderStudios\DoInterview\Support\Money;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;

/**
 * Adds up iv_provider_runs into a cost report: the average and the worst cost of an interview,
 * by stage, by profile and by month. A host can call this for its own pages; the command
 * `do-interview:costs` prints it.
 *
 * The adding up is done here, not in SQL, so it reads the same on every database. It reads the
 * rows of the period once, a thousand at a time, and holds one small entry for each interview:
 * give it a period, not the whole table, once the table is large.
 */
final class CostReporter
{
    private const RUNS = 'iv_provider_runs';

    private const SESSIONS = 'iv_sessions';

    /**
     * @param  DateTimeInterface|null  $from  The first moment to include. Null for no start.
     * @param  DateTimeInterface|null  $to  The first moment to leave out. Null for no end.
     * @param  string|null  $profile  Only calls made under this pipeline profile.
     * @param  string|null  $currency  Costs are never added across currencies. Null picks the one
     *                                 the period has most calls in.
     */
    public function report(?DateTimeInterface $from = null, ?DateTimeInterface $to = null, ?string $profile = null, ?string $currency = null): CostReport
    {
        $from = $from === null ? null : CarbonImmutable::instance($from);
        $to = $to === null ? null : CarbonImmutable::instance($to);
        $currency ??= $this->currencies($from, $to, $profile)[0] ?? 'USD';

        $all = $this->blank();
        $stages = $profiles = $months = $interviews = [];
        $unattached = 0;

        $rows = $this->runs($from, $to, $profile)
            // Calls with no cost have no currency. They are counted in every currency's report.
            ->where(fn (Builder $query) => $query->where(self::RUNS.'.currency', $currency)->orWhereNull(self::RUNS.'.estimated_cost_micros'))
            ->select([
                self::RUNS.'.id',
                self::RUNS.'.stage',
                self::RUNS.'.profile',
                self::RUNS.'.status',
                self::RUNS.'.estimated_cost_micros',
                self::RUNS.'.session_id',
                self::RUNS.'.interview_id',
                self::RUNS.'.created_at',
                // A voice or feedback call recorded before the row carried its interview is found through its session.
                self::SESSIONS.'.interview_id as session_interview_id',
            ])
            ->lazyById(1000, self::RUNS.'.id', 'id');

        foreach ($rows as $row) {
            $stage = (string) $row->stage;
            $micros = $row->estimated_cost_micros === null ? null : (int) $row->estimated_cost_micros;
            $failed = $row->status === RunStatus::Failed->value;
            $sessionId = $row->session_id === null ? null : (string) $row->session_id;
            $interviewId = $row->interview_id ?? $row->session_interview_id;
            // The interview, or for a session from a fixed scenario, the session itself.
            $unit = $interviewId !== null ? (string) $interviewId : $sessionId;
            $kind = $interviewId !== null ? InterviewCost::INTERVIEW : InterviewCost::SESSION;
            // One voice row is written for each session, and one that was answered is a session that ran.
            $ran = $stage === Stage::Voice->value && $row->status === RunStatus::Ok->value;

            $month = substr((string) $row->created_at, 0, 7);
            $stages[$stage] ??= $this->blank();
            $profiles[(string) $row->profile] ??= $this->blank();
            $months[$month] ??= $this->blank();

            $this->tally($all, $micros, $failed, $unit, $ran);
            $this->tally($stages[$stage], $micros, $failed, $unit, $ran);
            $this->tally($profiles[(string) $row->profile], $micros, $failed, $unit, $ran);
            $this->tally($months[$month], $micros, $failed, $unit, $ran);

            if ($unit === null) {
                $unattached += (int) ($micros !== null);

                continue;
            }

            $interviews[$unit] ??= ['kind' => $kind, 'micros' => 0, 'priced' => false, 'stages' => [], 'sessions' => 0, 'runs' => 0];
            $interviews[$unit]['runs']++;
            if ($micros !== null) {
                $interviews[$unit]['priced'] = true;
                $interviews[$unit]['micros'] += $micros;
                $interviews[$unit]['stages'][$stage] = ($interviews[$unit]['stages'][$stage] ?? 0) + $micros;
            }
            $interviews[$unit]['sessions'] += (int) $ran;
        }

        ksort($profiles);
        ksort($months);
        $order = array_flip(array_map(fn (Stage $stage) => $stage->value, Stage::cases()));
        uksort($stages, fn (string $a, string $b) => ($order[$a] ?? 99) <=> ($order[$b] ?? 99));

        // An interview none of whose calls has a cost would only pull the averages down.
        $interviews = array_filter($interviews, fn (array $interview) => $interview['priced']);
        uasort($interviews, fn (array $a, array $b) => $b['micros'] <=> $a['micros']);

        $list = [];
        foreach ($interviews as $id => $interview) {
            $list[] = new InterviewCost(
                id: (string) $id,
                kind: $interview['kind'],
                total: new Money($interview['micros'], $currency),
                stages: array_map(fn (int $micros) => new Money($micros, $currency), $interview['stages']),
                sessions: $interview['sessions'],
                runs: $interview['runs'],
            );
        }

        $lines = fn (array $group): array => array_map(
            fn (string $label) => $this->line($label, $group[$label], $currency),
            array_map(strval(...), array_keys($group)),
        );

        return new CostReport(
            from: $from,
            to: $to,
            profile: $profile,
            currency: $currency,
            all: $this->line('all', $all, $currency),
            byStage: $lines($stages),
            byProfile: $lines($profiles),
            byMonth: $lines($months),
            interviews: $list,
            unattachedRuns: $unattached,
        );
    }

    /**
     * The currencies the period's costs are in, the one with most calls first. A host that prices
     * everything in one currency has one.
     *
     * @return list<string>
     */
    public function currencies(?DateTimeInterface $from = null, ?DateTimeInterface $to = null, ?string $profile = null): array
    {
        $counts = $this->runs($from, $to, $profile)
            ->whereNotNull(self::RUNS.'.currency')
            ->whereNotNull(self::RUNS.'.estimated_cost_micros')
            ->groupBy(self::RUNS.'.currency')
            ->selectRaw(self::RUNS.'.currency as currency, count(*) as runs')
            ->pluck('runs', 'currency')
            ->all();

        arsort($counts);

        return array_map(strval(...), array_keys($counts));
    }

    private function runs(?DateTimeInterface $from, ?DateTimeInterface $to, ?string $profile): Builder
    {
        return ProviderRun::query()->toBase()
            ->leftJoin(self::SESSIONS, self::SESSIONS.'.id', '=', self::RUNS.'.session_id')
            ->when($from !== null, fn (Builder $query) => $query->where(self::RUNS.'.created_at', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->where(self::RUNS.'.created_at', '<', $to))
            ->when($profile !== null, fn (Builder $query) => $query->where(self::RUNS.'.profile', $profile));
    }

    /**
     * @return array{runs: int, failed: int, unpriced: int, micros: int, units: array<string, int>, sessions: int}
     */
    private function blank(): array
    {
        return ['runs' => 0, 'failed' => 0, 'unpriced' => 0, 'micros' => 0, 'units' => [], 'sessions' => 0];
    }

    /**
     * Add one call to a line. By reference, so that a long list of interviews is never copied.
     *
     * @param  array{runs: int, failed: int, unpriced: int, micros: int, units: array<string, int>, sessions: int}  $line
     */
    private function tally(array &$line, ?int $micros, bool $failed, ?string $unit, bool $ran): void
    {
        $line['runs']++;
        $line['failed'] += (int) $failed;
        $line['unpriced'] += (int) ($micros === null && ! $failed);
        $line['micros'] += $micros ?? 0;

        if ($micros !== null && $unit !== null) {
            $line['units'][$unit] = ($line['units'][$unit] ?? 0) + $micros;
        }
        $line['sessions'] += (int) $ran;
    }

    /**
     * @param  array{runs: int, failed: int, unpriced: int, micros: int, units: array<string, int>, sessions: int}  $sums
     */
    private function line(string $label, array $sums, string $currency): CostLine
    {
        $interviews = count($sums['units']);
        $worst = $interviews === 0 ? null : max($sums['units']);

        return new CostLine(
            label: $label,
            runs: $sums['runs'],
            failed: $sums['failed'],
            unpriced: $sums['unpriced'],
            interviews: $interviews,
            sessions: $sums['sessions'],
            total: new Money($sums['micros'], $currency),
            // Over the interviews' own calls: a costed call that belongs to no interview is in the total only.
            average: $interviews === 0 ? null : new Money((int) round(array_sum($sums['units']) / $interviews), $currency),
            worst: $worst === null ? null : new Money($worst, $currency),
            worstId: $worst === null ? null : (string) array_search($worst, $sums['units'], true),
        );
    }
}
