<?php

namespace CoderStudios\DoInterview\Brief;

enum BriefSource: string
{
    /** Written by a model from what the person pasted, and passed the engine's checks. */
    case Generated = 'generated';
    /** The scenario's own questions, used because no generated brief could be had. */
    case Fallback = 'fallback';
}
