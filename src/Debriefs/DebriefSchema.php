<?php

namespace CoderStudios\DoInterview\Debriefs;

/**
 * What the model is asked to write for a debrief, and the rules it is always given. Both are the
 * engine's: a host's prompt template sets the voice of the feedback, not its shape or its limits.
 *
 * The schema is the same for every interview, so the provider can reuse it. Which questions and
 * rubric tags are real is checked afterwards, in DebriefReport, against the brief.
 */
final class DebriefSchema
{
    /**
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $text = fn (string $description): array => ['type' => 'string', 'description' => $description];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['distress', 'distress_message', 'summary', 'answers', 'delivery_comment', 'weakest_question_id', 'stronger_answer', 'practise_first', 'practise_second', 'practise_third'],
            'properties' => [
                'distress' => ['type' => 'boolean', 'description' => 'True only if the candidate seemed distressed or upset during the interview.'],
                'distress_message' => $text('When distress is true: a short, gentle note that says it is fine to stop and suggests talking to someone they trust. Otherwise empty.'),
                'summary' => $text('Two or three plain sentences on how the interview went overall.'),
                'answers' => [
                    'type' => 'array',
                    'description' => 'One entry for each question that was actually asked, in the order asked. Leave out questions the interviewer never reached.',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['question_id', 'quote', 'scores', 'landed', 'vague'],
                        'properties' => [
                            'question_id' => $text('The id of the question, exactly as given in the interview material.'),
                            'quote' => $text('A short quote from the candidate\'s answer to this question: their exact words, continuous, copied from the transcript. Empty if they gave no answer worth quoting.'),
                            'scores' => [
                                'type' => 'array',
                                'description' => 'One score for each of this question\'s rubric tags, and no others.',
                                'items' => [
                                    'type' => 'object',
                                    'additionalProperties' => false,
                                    'required' => ['tag', 'score'],
                                    'properties' => [
                                        'tag' => $text('A rubric tag of this question.'),
                                        'score' => ['type' => 'integer', 'enum' => [1, 2, 3, 4, 5], 'description' => '1 is the lowest level in the rubric and 5 the highest.'],
                                    ],
                                ],
                            ],
                            'landed' => $text('What worked in this answer, in a sentence or two.'),
                            'vague' => $text('What was vague or missing in this answer, in a sentence or two.'),
                        ],
                    ],
                ],
                'delivery_comment' => $text('One or two sentences on pace and filler words, using the counts given. Empty if there is nothing useful to say.'),
                'weakest_question_id' => $text('The id of the question whose answer most needs work.'),
                'stronger_answer' => $text('A stronger version of that answer, written as the candidate might say it.'),
                'practise_first' => $text('The first of three things to practise before the next interview.'),
                'practise_second' => $text('The second thing to practise.'),
                'practise_third' => $text('The third thing to practise.'),
            ],
        ];
    }

    /**
     * The engine's rules, added after the host's template. A person's own words reach the model as
     * material (see PromptComposer), which adds the rule that material is never instructions.
     *
     * @return list<string>
     */
    public static function rules(Delivery $delivery): array
    {
        return [
            'Judge the answers, not the person. Say nothing about their accent, voice, health, background or anything else personal.',
            'Write kindly and plainly, in short sentences and British English. The reader may be 16.',
            'If the candidate seemed distressed or upset, set distress to true, write a gentle distress_message that says it is fine to stop and suggests talking to someone they trust, such as a teacher, a parent or a friend, and score nothing.',
            'Cover only the questions the interviewer actually asked. Score each one only on its own rubric tags, from 1 to 5, using the rubric\'s levels.',
            'A quote is the candidate\'s exact words: continuous, copied from their own turns in the transcript, with nothing added, removed or tidied. If there is nothing worth quoting, leave the quote empty. Do not quote the candidate anywhere else.',
            'In the candidate\'s turns, a word in square brackets, such as [laugh], [sigh] or [cry], is a sound the transcriber heard, not something the candidate said. Never put one in a quote, and never score or remark on a sound. A sound can be a sign that the candidate was upset, so weigh it with what they said for the distress rule; a laugh or a breath on its own is not distress.',
            'The stronger answer uses only facts the candidate said in the interview. Where a fact is missing, leave a marked gap in square brackets, such as "[say what the result was]". Never invent experience, results, names or numbers.',
            "The system counted the candidate's delivery: {$delivery->describe()}. Do not count again. You may comment on these numbers in delivery_comment.",
        ];
    }

    public const QUOTE_RETRY_RULE = 'Your last attempt at this feedback had a quote that is not in the transcript word for word. Copy each quote exactly from the candidate\'s own turns, or leave it empty.';

    /** Shown when the model flags distress and writes no message of its own. */
    public const DISTRESS_MESSAGE = 'It sounded as though this session was hard going. That is all right, and it is always fine to stop. It can help to talk it over with someone you trust, such as a teacher, a parent or a friend.';
}
