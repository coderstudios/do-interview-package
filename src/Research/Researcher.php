<?php

namespace CoderStudios\DoInterview\Research;

use Carbon\CarbonImmutable;
use CoderStudios\DoInterview\Contracts\ResearchProvider;
use CoderStudios\DoInterview\Models\CachedResearch;
use CoderStudios\DoInterview\Models\Interview;
use CoderStudios\DoInterview\Reasoning\ReasoningException;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Gets the research for an interview: a stored pack for the same organisation, role and kind of
 * interview if there is one that has not expired, otherwise a new one, which is stored for the
 * next person. It never throws and never holds an interview up: with research switched off, or
 * when it fails, times out or finds nothing with a source, there is simply no pack.
 *
 * Only the organisation, the role and the scenario's name are sent. Log lines carry ids and
 * short codes.
 */
final class Researcher
{
    public function __construct(
        private readonly ResearchProvider $research,
        private readonly Config $config,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->config->get('do-interview.research.enabled', false);
    }

    /** Seconds a job that may also do research is given on top of its own time. */
    public function jobSeconds(): int
    {
        return $this->enabled() ? max(0, (int) $this->config->get('do-interview.research.job_seconds', 300)) : 0;
    }

    public function forInterview(Interview $interview): ?ResearchPack
    {
        if (! $this->enabled() || $interview->content_deleted_at !== null) {
            return null;
        }

        $organisation = trim((string) $interview->organisation);
        $role = trim((string) $interview->role);
        if ($organisation === '' || $role === '') {
            return null;
        }

        try {
            $now = CarbonImmutable::now();
            $key = CachedResearch::keyFor($organisation, $role, $interview->scenario);
            $stored = CachedResearch::query()->where('key', $key)->where('expires_at', '>', $now)->orderByDesc('id')->first();

            if ($stored === null) {
                $pack = $this->research->research(new ResearchRequest($organisation, $role, $interview->scenario, $interview->id));

                // Nothing is stored for a search that found nothing: the next person's may do better.
                if ($pack->isEmpty()) {
                    Log::info('do-interview.research.empty', ['interview' => $interview->id]);

                    return null;
                }

                $stored = CachedResearch::query()->create([
                    'key' => $key,
                    'scenario' => $interview->scenario,
                    'pack' => $pack->toArray(),
                    'expires_at' => $now->addDays(max(1, (int) $this->config->get('do-interview.research.cache_days', 14))),
                ]);
            }

            $pack = $stored->researchPack();
            if ($pack->isEmpty()) {
                return null;
            }

            // Not for an interview that was deleted while the search ran.
            $linked = Interview::query()->whereKey($interview->getKey())->whereNull('content_deleted_at')->update(['research_pack_id' => $stored->id]);

            return $linked === 1 ? $pack : null;
        } catch (ReasoningException $e) {
            Log::warning('do-interview.research.failed', ['interview' => $interview->id, 'detail' => $e->detail ?? 'error']);
        } catch (Throwable $e) {
            // The class only: a database error message can quote the row.
            Log::error('do-interview.research.failed', ['interview' => $interview->id, 'error' => $e::class]);
        }

        return null;
    }
}
