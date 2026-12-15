<?php

namespace CoderStudios\DoInterview\Pipeline;

/**
 * How an AI call ended, as recorded in iv_provider_runs.
 */
enum RunStatus: string
{
    case Ok = 'ok';
    /** The provider declined to answer. */
    case Refused = 'refused';
    /** The answer ran into the output limit and is incomplete. */
    case Truncated = 'truncated';
    case Failed = 'failed';
}
