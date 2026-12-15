<?php

namespace CoderStudios\DoInterview\Console;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Costs\CostLine;
use CoderStudios\DoInterview\Costs\CostReport;
use CoderStudios\DoInterview\Costs\CostReporter;
use CoderStudios\DoInterview\Support\Money;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/**
 * Prints what the AI calls cost, from iv_provider_runs: the average and the worst cost of an
 * interview, by stage, by profile and by month. Estimates from list prices, and ids and numbers
 * only. Run it by hand; it is not scheduled.
 */
final class ReportCosts extends Command
{
    protected $signature = 'do-interview:costs
        {--from= : The first day to include, as YYYY-MM-DD. Default: the first day of the month two months ago}
        {--to= : The last day to include, as YYYY-MM-DD. Default: today}
        {--profile= : Only calls made under this pipeline profile}
        {--json : Print JSON instead of tables}
        {--each : With --json, list what every interview cost}';

    protected $description = 'Report what interviews cost, from the record of every AI call';

    public function handle(CostReporter $reporter): int
    {
        try {
            $from = $this->day('from') ?? CarbonImmutable::now()->startOfMonth()->subMonthsNoOverflow(2);
            // The whole of the last day.
            $to = ($this->day('to') ?? CarbonImmutable::now()->startOfDay())->addDay();
        } catch (Throwable) {
            $this->error('Give --from and --to as dates, like 2026-12-01.');

            return self::FAILURE;
        }

        if ($to->lessThanOrEqualTo($from)) {
            $this->error('--to is before --from.');

            return self::FAILURE;
        }

        $profile = $this->option('profile');
        $profile = is_string($profile) && $profile !== '' ? $profile : null;

        // One report for each currency: costs are never added across them.
        $currencies = $reporter->currencies($from, $to, $profile);
        $reports = array_map(fn (string $currency) => $reporter->report($from, $to, $profile, $currency), $currencies === [] ? ['USD'] : $currencies);

        if ($this->option('json')) {
            $this->line((string) json_encode(
                array_map(fn (CostReport $report) => $report->toArray((bool) $this->option('each')), $reports),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ));

            return self::SUCCESS;
        }

        $period = $from->format('j F Y').' to '.$to->subDay()->format('j F Y').($profile === null ? '' : ", profile {$profile}");

        foreach ($reports as $report) {
            $this->show($report, $period);
        }

        return self::SUCCESS;
    }

    private function show(CostReport $report, string $period): void
    {
        if ($report->isEmpty()) {
            $this->info("No AI calls were recorded from {$period}.");

            return;
        }

        $all = $report->all;
        $this->info("Costs from {$period}, in {$report->currency}. These are estimates from list prices, not the providers' bills.");
        $this->line("Interviews: {$all->interviews}. Sessions that ran: {$all->sessions}. Total: {$all->total->format(2)}.");

        if ($all->average !== null && $all->worst !== null) {
            $this->line("An interview cost {$all->average->format(4)} on average, and {$all->worst->format(4)} at worst ({$all->worstId}).");
        }
        if ($all->failed > 0) {
            $this->line("{$all->failed} AI call(s) failed.");
        }
        if ($all->unpriced > 0) {
            $this->warn("{$all->unpriced} AI call(s) have no cost, so these totals are too low. Give the model a price in config.");
        }
        if ($report->unattachedRuns > 0) {
            $this->line("{$report->unattachedRuns} costed call(s) belong to no interview or session. They are in the totals and in no average.");
        }

        foreach (['Stage' => $report->byStage, 'Profile' => $report->byProfile, 'Month' => $report->byMonth] as $column => $lines) {
            $this->newLine();
            $this->line('By '.strtolower($column));
            $this->table(
                [$column, 'Calls', 'Failed', 'Interviews', 'Sessions', 'Total', 'Average', 'Worst'],
                array_map(fn (CostLine $line) => [
                    $line->label,
                    $line->runs,
                    $line->failed,
                    $line->interviews,
                    $line->sessions,
                    $line->total->format(2),
                    $this->money($line->average),
                    $this->money($line->worst),
                ], $lines),
            );
        }

        $this->line('A session with no interview counts as an interview. "Average" and "Worst" are for one interview, from the calls in that line only.');
    }

    private function money(?Money $amount): string
    {
        return $amount === null ? '-' : $amount->format(4);
    }

    private function day(string $option): ?CarbonImmutable
    {
        $value = $this->option($option);

        if (! is_string($value) || $value === '') {
            return null;
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('Not a date.');
        }

        return CarbonImmutable::create((int) $parts[1], (int) $parts[2], (int) $parts[3]);
    }
}
