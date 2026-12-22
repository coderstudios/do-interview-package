<?php

namespace CoderStudios\DoInterview\Tests\Fixtures;

/**
 * A stretch of transcript with the shape of the spike trial on 2026-12-16, where the candidate got
 * flustered on a question: sound tags split across turns ("[chuckle" with no closer, "] Okay" with
 * no opener, "[chuckle ]"), full stops that arrived after the speaker changed (a turn that is only
 * ".", or ". We'll"), and the candidate's "Thank" / "you" split around the interviewer's "You're
 * welcome". The words are made up; the shape is the trial's.
 */
final class NervousTrialTranscript
{
    /** @return list<array{string, string, int|null, int|null}> */
    public static function turns(): array
    {
        return [
            ['interviewer', 'Describe a problem you solved where the answer wasn\'t obvious at first. [lip smack]', null, null],
            ['user', '[chuckle', null, null],
            ['interviewer', 'Yeah.', null, null],
            ['user', '[groan] Oh no, um', null, null],
            ['interviewer', 'Take your time.', null, null],
            ['user', '[cry ]I, this is so strange', null, null],
            ['interviewer', '[laugh]', null, null],
            ['user', '. [laugh', null, null],
            ['interviewer', 'There\'s no rush.', null, null],
            ['user', '] [laugh ]Okay. Thank', null, null],
            ['interviewer', 'You\'re welcome', null, null],
            ['user', 'you', null, null],
            ['interviewer', '. We\'ll come back to it. Tell me about a time you worked in a team.', null, null],
            ['user', 'Well, er, at school we built a', null, null],
            ['interviewer', 'Right?', null, null],
            ['user', 'bridge out of straws.', null, null],
            ['interviewer', 'Okay.', null, null],
            ['user', '.', null, null],
        ];
    }

    /** What the feedback model reads. @return list<array{string, string, int|null, int|null}> */
    public static function prepared(): array
    {
        return [
            ['interviewer', 'Describe a problem you solved where the answer wasn\'t obvious at first.', null, null],
            ['user', '[chuckle] [groan] Oh no, um', null, null],
            ['interviewer', 'Take your time.', null, null],
            ['user', '[cry] I, this is so strange [laugh]', null, null],
            ['interviewer', 'There\'s no rush.', null, null],
            ['user', '[laugh] Okay. Thank you', null, null],
            ['interviewer', 'We\'ll come back to it. Tell me about a time you worked in a team.', null, null],
            ['user', 'Well, er, at school we built a bridge out of straws.', null, null],
        ];
    }

    /** What the quote check and the counts read. @return list<array{string, string, int|null, int|null}> */
    public static function spoken(): array
    {
        return [
            ['interviewer', 'Describe a problem you solved where the answer wasn\'t obvious at first.', null, null],
            ['user', 'Oh no, um', null, null],
            ['interviewer', 'Take your time.', null, null],
            ['user', 'I, this is so strange', null, null],
            ['interviewer', 'There\'s no rush.', null, null],
            ['user', 'Okay. Thank you', null, null],
            ['interviewer', 'We\'ll come back to it. Tell me about a time you worked in a team.', null, null],
            ['user', 'Well, er, at school we built a bridge out of straws.', null, null],
        ];
    }
}
