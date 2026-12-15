<?php

namespace CoderStudios\DoInterview\Reasoning;

use CoderStudios\DoInterview\Pipeline\Stage;
use InvalidArgumentException;

/**
 * What a reasoning driver is asked to do, without naming a vendor.
 *
 * The instructions are a prompt template, found by name in the content paths under the driver's
 * own folder (`prompts/{driver}/{template}.blade.php`; see ContentRepository). `rules` are the
 * engine's own and are added after the template, so no host template can drop them.
 *
 * `material` is what a person typed or said: a CV, an advert, a transcript. It never passes through
 * the template. The driver sends it apart from the instructions, marked as material to read.
 */
final readonly class StructuredPrompt
{
    /**
     * @param  array<string, mixed>  $data  Values for the template. Never a person's own text: that is material.
     * @param  array<string, string>  $material  Label => text, such as ['transcript' => '...'].
     * @param  list<string>  $rules  Rules that always apply, added after the template.
     * @param  string|null  $sessionId  The iv_sessions row this call is for, if any.
     * @param  string|null  $interviewId  The interview request this call is for, if any.
     */
    public function __construct(
        public Stage $stage,
        public string $template,
        public array $data = [],
        public array $material = [],
        public array $rules = [],
        public ?string $sessionId = null,
        public ?string $interviewId = null,
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9_-]*$/', $template) !== 1) {
            throw new InvalidArgumentException("\"{$template}\" is not a valid prompt template name: use lower-case letters, digits, - and _.");
        }

        foreach (array_keys($material) as $label) {
            if (preg_match('/^[a-z][a-z0-9_-]*$/', (string) $label) !== 1) {
                throw new InvalidArgumentException('Each piece of material needs a label of lower-case letters, digits, - and _.');
            }
        }
    }
}
