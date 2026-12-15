<?php

namespace CoderStudios\DoInterview\Research;

use CoderStudios\DoInterview\Reasoning\RunUsage;

/**
 * What a search of the web came back with: the model's notes, the pages the search returned, how
 * many searches were made and what the call used. The notes are a model's reading of web pages,
 * so they are untrusted text: they are only ever passed on as material.
 */
final readonly class SearchFindings
{
    /**
     * @param  list<array{url: string, title: string}>  $sources  Every page a search returned.
     */
    public function __construct(
        public string $notes,
        public array $sources,
        public int $searches,
        public RunUsage $usage,
    ) {}
}
