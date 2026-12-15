<?php

namespace CoderStudios\DoInterview\Documents;

/**
 * Why an uploaded file was not used. The person is told in plain words (see DocumentText).
 */
enum Refusal: string
{
    /** The upload did not arrive whole. */
    case NotUploaded = 'not_uploaded';
    /** The file is bigger than the limit. */
    case TooBig = 'too_big';
    /** Not a kind of file that can be read here. */
    case Unsupported = 'unsupported';
    /** An older Word file (.doc), or a Word file locked with a password. */
    case OldWord = 'old_word';
    /** A PDF locked with a password. */
    case Locked = 'locked';
    case TooManyPages = 'too_many_pages';
    /** More text than the form's limit. */
    case TooLong = 'too_long';
    /** No text to read: a scan or a photo, most often. */
    case NoText = 'no_text';
    /** The file is damaged, or reading it failed or took too long. */
    case Unreadable = 'unreadable';
}
