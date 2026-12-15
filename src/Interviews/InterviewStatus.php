<?php

namespace CoderStudios\DoInterview\Interviews;

enum InterviewStatus: string
{
    /** Saved at intake. Nothing has been prepared yet. */
    case Draft = 'draft';
    /** Its questions are being written. */
    case Preparing = 'preparing';
    case Ready = 'ready';
    case Failed = 'failed';
}
