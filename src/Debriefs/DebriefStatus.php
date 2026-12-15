<?php

namespace CoderStudios\DoInterview\Debriefs;

enum DebriefStatus: string
{
    /** Waiting to be written, or being written. */
    case Pending = 'pending';
    case Ready = 'ready';
    /** The person said too little to judge. No AI call was made. */
    case TooShort = 'too_short';
    case Failed = 'failed';
}
