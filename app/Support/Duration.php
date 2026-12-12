<?php

namespace App\Support;

/**
 * A duration in words with the right plural forms: "10 minutes and 35
 * seconds", "90 minutes", "1 minute". $case picks the noun forms:
 * "in" for "complete in ..." (accusative in uk-UA and ru-UA: хвилину,
 * минуту) and "left" for "time left: ..." (nominative: хвилина, минута).
 */
class Duration
{
    public static function words(int $seconds, string $case = 'in'): string
    {
        $m = intdiv(max(0, $seconds), 60);
        $s = max(0, $seconds) % 60;
        $minuteKey = $case === 'left' ? 'app.minuteFormsLeft' : 'app.minuteForms';

        $parts = [];
        if ($m > 0 || $s === 0) {
            $parts[] = $m.' '.Plural::word($m, $minuteKey);
        }
        if ($s > 0) {
            $parts[] = $s.' '.Plural::word($s, $case === 'left' ? 'app.secondFormsLeft' : 'app.secondForms');
        }

        return implode(' '.__('app.timeAnd').' ', $parts);
    }
}
