<?php

namespace App\Support;

use Carbon\CarbonInterface;
use DateTimeZone;

/**
 * How staff and audit pages show a record time. Stored times are UTC; this only
 * converts them for display, and never changes what is stored.
 *
 * Each time is shown in the program's reference zone (America/New_York), plus
 * the viewer's own zone when it differs, for example:
 *   2026-12-10 21:15 EST · 02:15 CVT (Dec 11)
 *
 * The viewer's zone is the device's zone (a "tz" cookie set by public/js/app.js).
 * It is for display only. Zones are always names (America/New_York), never
 * fixed offsets, so daylight saving time is handled.
 */
final class AuditTime
{
    public const REFERENCE_ZONE = 'America/New_York';

    public const VIEWER_COOKIE = 'tz';

    /** Zones whose tz database abbreviation is only a number (Cape Verde is "-01"). */
    private const ABBREVIATIONS = [
        'Atlantic/Cape_Verde' => 'CVT',
    ];

    public static function show(?CarbonInterface $at, ?string $viewerZone = null): string
    {
        if ($at === null) {
            return '';
        }

        $reference = $at->copy()->setTimezone(self::REFERENCE_ZONE);
        $text = $reference->format('Y-m-d H:i').' '.self::abbreviation($reference);

        $viewerZone ??= self::viewerZone();
        if ($viewerZone === null || $viewerZone === self::REFERENCE_ZONE) {
            return $text;
        }

        $local = $at->copy()->setTimezone($viewerZone);
        $text .= ' · '.$local->format('H:i').' '.self::abbreviation($local);
        if ($local->toDateString() !== $reference->toDateString()) {
            $text .= ' ('.$local->format('M j').')';
        }

        return $text;
    }

    /** The viewer's device zone, when it is a valid zone name. */
    public static function viewerZone(): ?string
    {
        $zone = request()?->cookie(self::VIEWER_COOKIE);

        return is_string($zone) && in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : null;
    }

    private static function abbreviation(CarbonInterface $at): string
    {
        $abbreviation = $at->format('T');
        if (! preg_match('/^[+-]\d/', $abbreviation)) {
            return $abbreviation;
        }

        return self::ABBREVIATIONS[$at->getTimezone()->getName()] ?? $at->getTimezone()->getName();
    }
}
