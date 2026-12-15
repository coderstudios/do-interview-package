<?php

namespace CoderStudios\DoInterview\Research;

/**
 * What research is asked to look up: an organisation, a role and the kind of interview. There is
 * no place here for a CV, an advert or anything else about the person, so none can be sent to a
 * web search, and a pack made from a request is safe to share between people.
 */
final readonly class ResearchRequest
{
    /**
     * @param  string|null  $interviewId  The interview this run is recorded against, if any.
     */
    public function __construct(
        public string $organisation,
        public string $role,
        public string $scenario,
        public ?string $interviewId = null,
    ) {}
}
