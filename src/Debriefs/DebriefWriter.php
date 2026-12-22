<?php

namespace CoderStudios\DoInterview\Debriefs;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Brief\InterviewBrief;
use CoderStudios\DoInterview\Content\ContentRepository;
use CoderStudios\DoInterview\Contracts\ReasoningProvider;
use CoderStudios\DoInterview\Events\DebriefFailed;
use CoderStudios\DoInterview\Events\DebriefReady;
use CoderStudios\DoInterview\Jobs\WriteDebrief;
use CoderStudios\DoInterview\Models\Brief;
use CoderStudios\DoInterview\Models\Debrief;
use CoderStudios\DoInterview\Models\Session;
use CoderStudios\DoInterview\Pipeline\RunStatus;
use CoderStudios\DoInterview\Pipeline\Stage;
use CoderStudios\DoInterview\Reasoning\ReasoningException;
use CoderStudios\DoInterview\Reasoning\ReasoningRefused;
use CoderStudios\DoInterview\Reasoning\StructuredPrompt;
use CoderStudios\DoInterview\Support\HostEvents;
use CoderStudios\DoInterview\Voice\Transcript;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes the feedback on a session: counts the delivery, asks the model for the report, checks
 * every quote against the transcript, and stores the result.
 *
 * A debrief is written once. Whoever is to write it (the queued job, or the scheduled command
 * when the job never ran) must first claim the row, so two workers never pay for the same report.
 * Nothing here logs or throws anything a person said: log lines carry ids and short codes.
 */
final class DebriefWriter
{
    public const TEMPLATE = 'debrief';

    public function __construct(
        private readonly ReasoningProvider $reasoning,
        private readonly ContentRepository $content,
        private readonly Config $config,
    ) {}

    /**
     * A session has ended: record that feedback is owed, and queue the job that writes it. The job
     * is delayed a little, because the page's last words can arrive just after the end. Never throws.
     */
    public function sessionEnded(Session $session): void
    {
        // A session that never started has nothing to judge, one that was replaced was abandoned,
        // and one whose content has been deleted has nothing left to read.
        if (! $this->config->get('do-interview.debrief.enabled', true)
            || $session->content_deleted_at !== null
            || $session->end_reason?->completed() !== true) {
            return;
        }

        try {
            Debrief::query()->firstOrCreate(['session_id' => $session->id]);
        } catch (Throwable $e) {
            Log::error('do-interview.debrief.not_started', ['session' => $session->id, 'error' => $e::class]);

            return;
        }

        try {
            WriteDebrief::dispatch($session->id)->delay(CarbonImmutable::now()->addSeconds($this->waitSeconds()));
        } catch (Throwable $e) {
            // The scheduled command writes it instead.
            Log::error('do-interview.debrief.not_queued', ['session' => $session->id, 'error' => $e::class]);
        }
    }

    /**
     * Write the debrief for a session, if it is still owed and nobody else is writing it.
     */
    public function write(string $sessionId): void
    {
        $debrief = Debrief::query()->where('session_id', $sessionId)->first();
        $session = $debrief?->session;

        if ($debrief === null || $session === null || $session->ended_at === null || $debrief->status !== DebriefStatus::Pending) {
            return;
        }

        // A queue that can't delay a job (the sync driver) runs this as the session ends, before
        // the last turns are in. Leave it to the scheduled command.
        if (CarbonImmutable::now()->lessThan($session->ended_at->addSeconds($this->waitSeconds()))) {
            return;
        }

        if (! $this->claim($debrief)) {
            return;
        }

        try {
            [$status, $report, $detail] = $this->produce($session);
            $this->finish($debrief, $status, $report, $detail);
        } catch (ReasoningRefused) {
            // Asking again would be declined again.
            $this->finish($debrief, DebriefStatus::Failed, null, 'refused');
        } catch (ReasoningException $e) {
            // An answer cut off at the output limit would be cut off again, and billed again.
            $this->giveUpOrRelease($debrief, $e->detail ?? 'error', final: $e->status === RunStatus::Truncated);
        } catch (Throwable $e) {
            Log::error('do-interview.debrief.failed', ['session' => $session->id, 'error' => $e::class]);
            $this->giveUpOrRelease($debrief, 'error');
        }
    }

    /**
     * Pending debriefs that a worker may take on now: the session ended long enough ago, and no
     * worker holds the row, or the one that did has gone quiet.
     *
     * @return Builder<Debrief>
     */
    public function due(): Builder
    {
        $now = CarbonImmutable::now();

        return Debrief::query()
            ->where('status', DebriefStatus::Pending->value)
            ->where(fn (Builder $query) => $query->whereNull('started_at')->orWhere('started_at', '<=', $now->subSeconds($this->staleSeconds())))
            ->whereHas('session', fn (Builder $query) => $query->where('ended_at', '<=', $now->subSeconds($this->waitSeconds())));
    }

    /**
     * Mark as failed the debriefs whose every attempt died without an answer. One at a time, so
     * the host hears about each.
     */
    public function failAbandoned(): int
    {
        $abandoned = Debrief::query()
            ->where('status', DebriefStatus::Pending->value)
            ->where('attempts', '>=', $this->maxAttempts())
            ->where('started_at', '<=', CarbonImmutable::now()->subSeconds($this->staleSeconds()))
            ->get();

        return $abandoned->filter(fn (Debrief $debrief) => $this->finish($debrief, DebriefStatus::Failed, null, 'gave_up'))->count();
    }

    public function maxAttempts(): int
    {
        return max(1, (int) $this->config->get('do-interview.debrief.max_attempts', 2));
    }

    /**
     * @return array{DebriefStatus, array<string, mixed>|null, string|null}
     */
    private function produce(Session $session): array
    {
        // Joined up, for everything below. The model reads it with the candidate's sounds; the
        // counts and the quote check read only the words. The stored turns are not changed.
        $transcript = FeedbackTranscript::prepare($session->transcript(), (array) $this->config->get('do-interview.debrief.acknowledgements', []));
        $spoken = FeedbackTranscript::spoken($transcript);
        $delivery = Delivery::fromTranscript($spoken, (array) $this->config->get('do-interview.debrief.fillers', []));

        if ($delivery->words < max(1, (int) $this->config->get('do-interview.debrief.min_words', 40))) {
            return [DebriefStatus::TooShort, null, null];
        }

        try {
            $brief = $this->briefFor($session);
        } catch (Throwable) {
            return [DebriefStatus::Failed, null, 'no_brief'];
        }

        $quotes = new QuoteCheck($spoken);
        $prompt = $this->prompt($session, $brief, $transcript, $delivery, DebriefSchema::rules($delivery));
        $raw = $this->reasoning->generate($prompt, DebriefSchema::schema());

        if (DebriefReport::quotesNotSaid($raw, $quotes) > 0) {
            try {
                $raw = $this->reasoning->generate(
                    $this->prompt($session, $brief, $transcript, $delivery, [...DebriefSchema::rules($delivery), DebriefSchema::QUOTE_RETRY_RULE]),
                    DebriefSchema::schema(),
                );
            } catch (ReasoningException) {
                // The first answer was paid for and is usable: its unsaid quotes are dropped below.
            }
        }

        return [DebriefStatus::Ready, DebriefReport::build($raw, $brief, $delivery, $quotes), null];
    }

    /**
     * The brief the session was run from: the interview's own, or the scenario for a session that
     * belongs to no interview (the spike). An interview whose brief has gone has nothing to score
     * against, so that throws.
     */
    private function briefFor(Session $session): InterviewBrief
    {
        if ($session->interview_id === null) {
            return $this->content->scenario($session->scenario);
        }

        return Brief::query()->where('interview_id', $session->interview_id)->firstOrFail()->interviewBrief();
    }

    /**
     * @param  list<string>  $rules
     */
    private function prompt(Session $session, InterviewBrief $brief, Transcript $transcript, Delivery $delivery, array $rules): StructuredPrompt
    {
        // The brief may have been written from a person's CV and an advert, so it travels as
        // material, like the transcript. The template gets numbers and config words only.
        return new StructuredPrompt(
            stage: Stage::Debrief,
            template: self::TEMPLATE,
            data: [
                'questionCount' => count($brief->questions),
                'minutes' => $brief->durationMinutes,
                'delivery' => $delivery,
            ],
            material: [
                'interview' => (string) json_encode([
                    'organisation' => $brief->organisation,
                    'role' => $brief->role,
                    'questions' => array_map(fn (array $q) => ['id' => $q['id'], 'text' => $q['text'], 'rubric_tags' => $q['rubric_tags']], $brief->questions),
                    'rubric' => $brief->rubric,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'transcript' => $this->transcriptText($transcript),
            ],
            rules: $rules,
            sessionId: $session->id,
            interviewId: $session->interview_id,
        );
    }

    /** One line a turn. A cap on its length bounds what one debrief can cost. */
    private function transcriptText(Transcript $transcript): string
    {
        $limit = max(1000, (int) $this->config->get('do-interview.debrief.max_transcript_characters', 80000));
        $lines = [];
        $length = 0;

        foreach ($transcript->turns as $turn) {
            $line = ($turn['speaker'] === 'user' ? 'Candidate: ' : 'Interviewer: ').trim((string) preg_replace('/\s+/u', ' ', $turn['text']));
            $length += mb_strlen($line) + 1;
            if ($length > $limit) {
                $lines[] = '[The transcript was cut here because of its length.]';
                break;
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /** Take the row, if it is free. One update, so only one of two racing workers gets it. */
    private function claim(Debrief $debrief): bool
    {
        $now = CarbonImmutable::now();

        $claimed = Debrief::query()
            ->whereKey($debrief->getKey())
            ->where('status', DebriefStatus::Pending->value)
            ->where('attempts', '<', $this->maxAttempts())
            ->where(fn (Builder $query) => $query->whereNull('started_at')->orWhere('started_at', '<=', $now->subSeconds($this->staleSeconds())))
            ->update(['started_at' => $now, 'attempts' => DB::raw('attempts + 1'), 'updated_at' => $now]) === 1;

        $debrief->refresh();

        return $claimed;
    }

    /**
     * Settle a debrief, once: the update only matches a row that is still pending, so of two
     * callers one changes it and tells the host. Returns whether this call was that one.
     *
     * @param  array<string, mixed>|null  $report
     */
    private function finish(Debrief $debrief, DebriefStatus $status, ?array $report, ?string $detail): bool
    {
        $settled = Debrief::query()
            ->whereKey($debrief->getKey())
            ->where('status', DebriefStatus::Pending->value)
            ->update([
                'status' => $status->value,
                'detail' => $detail,
                'report' => $report === null ? null : json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => CarbonImmutable::now(),
            ]) === 1;

        if (! $settled) {
            return false;
        }

        if ($status === DebriefStatus::Failed) {
            Log::warning('do-interview.debrief.failed_for_good', ['session' => $debrief->session_id, 'detail' => $detail]);
        }

        $session = $debrief->session?->withoutRelations();
        if ($session !== null) {
            HostEvents::fire($debrief, $status === DebriefStatus::Ready ? new DebriefReady($session) : new DebriefFailed($session, $status, $detail));
        }

        return true;
    }

    /** After a failure: fail for good when the attempts are spent, otherwise free the row for another try. */
    private function giveUpOrRelease(Debrief $debrief, string $detail, bool $final = false): void
    {
        if ($final || $debrief->attempts >= $this->maxAttempts()) {
            $this->finish($debrief, DebriefStatus::Failed, null, $detail);

            return;
        }

        Debrief::query()
            ->whereKey($debrief->getKey())
            ->where('status', DebriefStatus::Pending->value)
            ->update(['started_at' => null, 'detail' => $detail, 'updated_at' => CarbonImmutable::now()]);
    }

    private function waitSeconds(): int
    {
        return max(0, (int) $this->config->get('do-interview.debrief.wait_seconds', 10));
    }

    private function staleSeconds(): int
    {
        return max(60, (int) $this->config->get('do-interview.debrief.stale_after_seconds', 900));
    }
}
