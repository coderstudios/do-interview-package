<?php

namespace CoderStudios\DoInterview\Pipeline;

/**
 * The stages of the pipeline. Each has its own driver, model and effort in the pipeline profile,
 * and every AI call is recorded against one.
 */
enum Stage: string
{
    case Research = 'research';
    case Brief = 'brief';
    case Voice = 'voice';
    case Debrief = 'debrief';
}
