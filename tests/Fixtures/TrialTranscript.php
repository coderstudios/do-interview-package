<?php

namespace CoderStudios\DoInterview\Tests\Fixtures;

/**
 * A transcript with the shape of the voice trial on 2026-12-15, as the page saves it: the
 * candidate's answer split wherever the interviewer made a listening sound, once in the middle of
 * "hands-on" ("hands" / "Mm-h" / "on"), the interviewer's own "mm-hmm" cut short ("Mm-h",
 * "mm."), and sounds in square brackets. The words are made up; the shape is the trial's.
 */
final class TrialTranscript
{
    /** @return list<array{string, string, int|null, int|null}> speaker, text, start and end in ms */
    public static function turns(): array
    {
        return [
            ['interviewer', "Hello, I'm Sam. I'm an AI interviewer. This is a practice session, and nothing you say here is shared with an employer. Are you ready to begin?", 0, 6000],
            ['user', "[inhale] Yes, I'm ready.", 6500, 7800],
            ['interviewer', 'Tell me a bit about yourself and why this apprenticeship appeals to you.', 8000, 12000],
            ['user', "Um, so I've always liked [click] building things, and I want more", 12500, 17000],
            ['interviewer', 'Mm-hmm.', 16000, 16500],
            ['user', 'hands', 17000, 17300],
            ['interviewer', 'Mm-h', 17300, 17500],
            ['user', 'on experience, er, than I get at school.', 17500, 20000],
            ['interviewer', 'mm.', 19800, 20000],
            ['user', '[clear throat] My uncle runs a garage and I help him at weekends.', 20200, 24000],
            ['interviewer', 'Yeah.', 24000, 24300],
            ['user', "That's where I learned to strip down an engine.", 24300, 26500],
            ['interviewer', 'Okay. What was your part in it?', 27000, 29000],
            ['user', '[clear throat]', 29200, 29800],
            ['user', 'I did the gearbox, um, mostly on my own.', 30000, 33000],
            ['interviewer', 'Thank you. Tell me about a time you worked with other people to get something done.', 33500, 38000],
            ['user', 'Yeah.', 38500, 38800],
            ['interviewer', 'Take your time.', 39000, 40000],
        ];
    }

    /**
     * What the feedback model reads: the same conversation, joined up, with the interviewer's
     * listening sounds gone and the candidate's sounds kept.
     *
     * @return list<array{string, string, int|null, int|null}>
     */
    public static function prepared(): array
    {
        return [
            ['interviewer', "Hello, I'm Sam. I'm an AI interviewer. This is a practice session, and nothing you say here is shared with an employer. Are you ready to begin?", 0, 6000],
            ['user', "[inhale] Yes, I'm ready.", 6500, 7800],
            ['interviewer', 'Tell me a bit about yourself and why this apprenticeship appeals to you.', 8000, 12000],
            ['user', "Um, so I've always liked [click] building things, and I want more hands on experience, er, than I get at school. [clear throat] My uncle runs a garage and I help him at weekends. That's where I learned to strip down an engine.", 12500, 26500],
            ['interviewer', 'Okay. What was your part in it?', 27000, 29000],
            ['user', '[clear throat] I did the gearbox, um, mostly on my own.', 29200, 33000],
            ['interviewer', 'Thank you. Tell me about a time you worked with other people to get something done.', 33500, 38000],
            ['user', 'Yeah.', 38500, 38800],
            ['interviewer', 'Take your time.', 39000, 40000],
        ];
    }

    /**
     * What the quote check and the counts read: only the words.
     *
     * @return list<array{string, string, int|null, int|null}>
     */
    public static function spoken(): array
    {
        return [
            ['interviewer', "Hello, I'm Sam. I'm an AI interviewer. This is a practice session, and nothing you say here is shared with an employer. Are you ready to begin?", 0, 6000],
            ['user', "Yes, I'm ready.", 6500, 7800],
            ['interviewer', 'Tell me a bit about yourself and why this apprenticeship appeals to you.', 8000, 12000],
            ['user', "Um, so I've always liked building things, and I want more hands on experience, er, than I get at school. My uncle runs a garage and I help him at weekends. That's where I learned to strip down an engine.", 12500, 26500],
            ['interviewer', 'Okay. What was your part in it?', 27000, 29000],
            ['user', 'I did the gearbox, um, mostly on my own.', 29200, 33000],
            ['interviewer', 'Thank you. Tell me about a time you worked with other people to get something done.', 33500, 38000],
            ['user', 'Yeah.', 38500, 38800],
            ['interviewer', 'Take your time.', 39000, 40000],
        ];
    }
}
