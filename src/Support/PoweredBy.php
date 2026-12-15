<?php

namespace CoderStudios\DoInterview\Support;

/**
 * The "Powered by" line a host may show under the intake form and the feedback. Off by default.
 *
 * It is plain attribution. The address is the host's own setting and goes out exactly as written:
 * nothing about the person, the interview or the page is added to it.
 */
final class PoweredBy
{
    /**
     * @return array{label: string, url: string|null}|null Null when the line is off.
     */
    public static function line(): ?array
    {
        if (! (bool) config('do-interview.powered_by.enabled', false)) {
            return null;
        }

        $label = Text::oneLine((string) config('do-interview.powered_by.label', ''), 80);
        if ($label === '') {
            return null;
        }

        $url = config('do-interview.powered_by.url');
        $scheme = is_string($url) && filter_var($url, FILTER_VALIDATE_URL) !== false ? strtolower((string) parse_url($url, PHP_URL_SCHEME)) : null;

        // Only a web address becomes a link. Anything else and the line is shown as plain words.
        return ['label' => $label, 'url' => in_array($scheme, ['https', 'http'], true) ? $url : null];
    }
}
