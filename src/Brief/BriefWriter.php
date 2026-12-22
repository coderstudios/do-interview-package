<?php

namespace CoderStudios\DoInterview\Brief;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Content\ContentRepository;
use CoderStudios\DoInterview\Contracts\ReasoningProvider;
use CoderStudios\DoInterview\Interviews\InterviewStatus;
use CoderStudios\DoInterview\Jobs\WriteBrief;
use CoderStudios\DoInterview\Models\Brief;
use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Pipeline\Stage;
use CoderStudios\DoInterview\Reasoning\ReasoningException;
use CoderStudios\DoInterview\Reasoning\ReasoningRefused;
use CoderStudios\DoInterview\Reasoning\StructuredPrompt;
use CoderStudios\DoInterview\Research\Researcher;
use CoderStudios\DoInterview\Research\ResearchPack;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes an interview's brief: asks the model for questions from what the person pasted, checks
 * the answer in code, and stores the result. If the answer fails the checks the model is asked
 * once more; after that, or if the model can't be had at all, the interview gets the scenario's
 * own questions (the fallback) and the row says so.
 *
 * With research on, the organisation and the role are looked up first and the pack that comes
 * back is given to the model as background. Research never holds a brief up: without a pack the
 * brief is written as it would be with research off.
 *
 * A brief is written once. Whoever is to write it (the queued job, or the scheduled command)
 * must first claim the interview, so two workers never pay for the same brief. Nothing here logs
 * or throws anything a person pasted: log lines carry ids and short codes.
 */
final class BriefWriter
{
    public const TEMPLATE = 'brief';

    public function __construct(
        private readonly ReasoningProvider $reasoning,
        private readonly ContentRepository $content,
        private readonly BriefBuilder $builder,
        private readonly Config $config,
        private readonly Researcher $researcher,
    ) {}

    /**
     * An interview has been saved at intake: queue the job that writes its brief. Never throws.
     */
    public function interviewSaved(Interview $interview): void
    {
        // A queue that runs jobs inline would make the form's own request wait on a model. There
        // the scheduled command writes the brief instead, within a minute.
        if ($this->queueRunsInline()) {
            return;
        }

        try {
            WriteBrief::dispatch($interview->id)->afterCommit();
        } catch (Throwable $e) {
            // The scheduled command writes it instead.
            Log::error('do-interview.brief.not_queued', ['interview' => $interview->id, 'error' => $e::class]);
        }
    }

    /**
     * Write the brief for an interview, if it is still owed and nobody else is writing it.
     */
    public function write(string $interviewId): void
    {
        $interview = Interview::query()->find($interviewId);

        if ($interview === null || ! $this->claim($interview)) {
            return;
        }

        $this->complete($interview, askModel: true);
    }

    /**
     * Interviews whose brief a worker may take on now: nobody has started, or the worker that did
     * has gone quiet.
     *
     * @return Builder<Interview>
     */
    public function due(): Builder
    {
        return $this->claimable(Interview::query());
    }

    /**
     * Interviews whose every attempt died without an answer get the scenario's own questions, with
     * no further call to a model. Returns how many.
     */
    public function rescueAbandoned(int $limit = 20): int
    {
        $now = CarbonImmutable::now();

        $abandoned = Interview::query()
            ->whereNull('content_deleted_at')
            ->where('status', InterviewStatus::Preparing->value)
            ->where('prepare_attempts', '>=', $this->maxAttempts())
            ->where('preparing_at', '<=', $now->subSeconds($this->staleSeconds()))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($abandoned as $interview) {
            // Taking the row again keeps two runs of the command from both finishing it.
            $taken = Interview::query()
                ->whereKey($interview->getKey())
                ->where('status', InterviewStatus::Preparing->value)
                ->where('preparing_at', '<=', $now->subSeconds($this->staleSeconds()))
                ->update(['preparing_at' => $now, 'updated_at' => $now]) === 1;

            if ($taken) {
                $this->complete($interview, askModel: false, detail: 'gave_up');
            }
        }

        return $abandoned->count();
    }

    public function maxAttempts(): int
    {
        return max(1, (int) $this->config->get('do-interview.brief.max_attempts', 2));
    }

    private function complete(Interview $interview, bool $askModel, string $detail = 'error'): void
    {
        try {
            $seed = $this->content->scenario($interview->scenario);
        } catch (Throwable) {
            // Without the scenario there is no disclosure, no rubric and nothing to fall back on.
            $this->fail($interview, 'no_scenario');

            return;
        }

        $brief = null;
        if ($askModel) {
            [$brief, $detail] = $this->generate($interview, $seed);
        }

        try {
            if ($brief === null) {
                Log::warning('do-interview.brief.fallback', ['interview' => $interview->id, 'detail' => $detail]);
                $this->finish($interview, $this->builder->fallback($seed, $interview), BriefSource::Fallback, $detail);
            } else {
                $this->finish($interview, $brief, BriefSource::Generated, null);
            }
        } catch (Throwable $e) {
            Log::error('do-interview.brief.not_saved', ['interview' => $interview->id, 'error' => $e::class]);
            $this->fail($interview, 'not_saved');
        }
    }

    /**
     * @return array{InterviewBrief|null, string} The brief, or null and a short code for why not.
     */
    private function generate(Interview $interview, InterviewBrief $seed): array
    {
        $tags = BriefBuilder::tags($seed);
        $schema = BriefSchema::schema($tags);
        $rules = BriefSchema::rules(
            $this->builder->questionCount($interview->minutes),
            $interview->minutes,
            $this->builder->maxQuestionCharacters(),
            $this->builder->maxProbes(),
            $this->builder->maxProbeCharacters(),
            $tags,
            $seed->language,
        );

        // Only the first worker to take the brief on does research. If that worker died, the
        // research may be why, and the second goes without. Never throws.
        $research = $interview->prepare_attempts <= 1 ? $this->researcher->forInterview($interview) : null;
        if ($research !== null) {
            $rules[] = BriefSchema::RESEARCH_RULE;
        }

        try {
            $brief = $this->builder->generated($this->reasoning->generate($this->prompt($interview, $seed, $rules, $research), $schema), $seed, $interview);

            // One more try, told what was wrong.
            $brief ??= $this->builder->generated(
                $this->reasoning->generate($this->prompt($interview, $seed, [...$rules, BriefSchema::RETRY_RULE], $research), $schema),
                $seed,
                $interview,
            );

            return [$brief, 'invalid'];
        } catch (ReasoningRefused) {
            return [null, 'refused'];
        } catch (ReasoningException $e) {
            // The driver has already tried twice where trying again could help.
            return [null, $e->detail ?? 'error'];
        } catch (Throwable $e) {
            Log::error('do-interview.brief.failed', ['interview' => $interview->id, 'error' => $e::class]);

            return [null, 'error'];
        }
    }

    /**
     * @param  list<string>  $rules
     */
    private function prompt(Interview $interview, InterviewBrief $seed, array $rules, ?ResearchPack $research = null): StructuredPrompt
    {
        // Everything the person typed or pasted travels as material. The template gets numbers,
        // and the scenario, which is the host's own content.
        $material = ['interview' => (string) json_encode([
            'organisation' => $interview->organisation,
            'role' => $interview->role,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];

        foreach (['advert' => $interview->advert, 'cv' => $interview->cv, 'worries' => $interview->worries] as $label => $text) {
            if ($text !== null && trim($text) !== '') {
                $material[$label] = $text;
            }
        }

        // The pack only: checked facts, the likely format and typical questions. No addresses,
        // and none of the notes the pack was made from.
        if ($research !== null) {
            $material['research'] = (string) json_encode([
                'facts' => array_column($research->facts, 'text'),
                'format' => $research->format,
                'typical_questions' => $research->questions,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return new StructuredPrompt(
            stage: Stage::Brief,
            template: self::TEMPLATE,
            data: [
                'minutes' => $interview->minutes,
                'questionCount' => $this->builder->questionCount($interview->minutes),
                'tags' => BriefBuilder::tags($seed),
                'seed' => $seed,
                'hasAdvert' => isset($material['advert']),
                'hasCv' => isset($material['cv']),
                'hasWorries' => isset($material['worries']),
                'hasResearch' => isset($material['research']),
            ],
            material: $material,
            rules: $rules,
            interviewId: $interview->id,
        );
    }

    /**
     * @param  Builder<Interview>  $query
     * @return Builder<Interview>
     */
    private function claimable(Builder $query): Builder
    {
        $stale = CarbonImmutable::now()->subSeconds($this->staleSeconds());

        return $query
            ->whereNull('content_deleted_at')
            ->where('prepare_attempts', '<', $this->maxAttempts())
            ->where(fn (Builder $either) => $either
                ->where('status', InterviewStatus::Draft->value)
                ->orWhere(fn (Builder $stuck) => $stuck
                    ->where('status', InterviewStatus::Preparing->value)
                    ->where(fn (Builder $when) => $when->whereNull('preparing_at')->orWhere('preparing_at', '<=', $stale))));
    }

    /** Take the interview, if it is free. One update, so only one of two racing workers gets it. */
    private function claim(Interview $interview): bool
    {
        $now = CarbonImmutable::now();

        $claimed = $this->claimable(Interview::query()->whereKey($interview->getKey()))->update([
            'status' => InterviewStatus::Preparing->value,
            'preparing_at' => $now,
            'prepare_attempts' => DB::raw('prepare_attempts + 1'),
            'updated_at' => $now,
        ]) === 1;

        $interview->refresh();

        return $claimed;
    }

    private function finish(Interview $interview, InterviewBrief $brief, BriefSource $source, ?string $detail): void
    {
        DB::transaction(function () use ($interview, $brief, $source, $detail) {
            // The interview may have been deleted while its questions were being written. The row
            // is held while this checks, so a deletion waits and then finds the brief to remove.
            if (! Interview::query()->whereKey($interview->getKey())->whereNull('content_deleted_at')->lockForUpdate()->exists()) {
                return;
            }

            // One brief per interview: a second writer keeps the first one's.
            Brief::query()->firstOrCreate(['interview_id' => $interview->id], [
                'brief' => $brief->toArray(),
                'version' => InterviewBrief::VERSION,
                'source' => $source,
                'detail' => $detail,
            ]);

            Interview::query()
                ->whereKey($interview->getKey())
                ->where('status', InterviewStatus::Preparing->value)
                ->update(['status' => InterviewStatus::Ready->value, 'detail' => null, 'updated_at' => CarbonImmutable::now()]);
        });
    }

    private function fail(Interview $interview, string $detail): void
    {
        Interview::query()
            ->whereKey($interview->getKey())
            ->where('status', InterviewStatus::Preparing->value)
            ->update(['status' => InterviewStatus::Failed->value, 'detail' => $detail, 'updated_at' => CarbonImmutable::now()]);

        Log::warning('do-interview.brief.failed_for_good', ['interview' => $interview->id, 'detail' => $detail]);
    }

    private function queueRunsInline(): bool
    {
        $connection = (string) $this->config->get('queue.default', 'sync');

        return $this->config->get("queue.connections.{$connection}.driver", 'sync') === 'sync';
    }

    /** With research on, a worker is given longer before it is taken to have died. */
    private function staleSeconds(): int
    {
        return max(60, (int) $this->config->get('do-interview.brief.stale_after_seconds', 600)) + $this->researcher->jobSeconds();
    }
}
