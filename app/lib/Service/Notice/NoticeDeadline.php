<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

/**
 * Time rules of notices (pure). For now the timezone of a notice; the deadline arithmetic
 * follows with the publishing step.
 */
final class NoticeDeadline {
    public const FALLBACK_TIMEZONE = 'UTC';

    /**
     * The first candidate that is a valid timezone identifier ('Europe/Berlin'), else 'UTC'.
     * Callers pass the app value notice_timezone, then the system value default_timezone.
     *
     * Deliberately never date_default_timezone_get(): Nextcloud sets the PHP default to UTC on
     * every request, so it would always win and hide the configured zone. Offsets ('+02:00') and
     * abbreviations ('CET') are refused: deadlines are calendar days of a named zone with its
     * daylight saving rules.
     */
    public static function timezone(?string ...$candidates): string {
        $known = \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC);
        foreach ($candidates as $candidate) {
            $candidate = trim((string)$candidate);
            if ($candidate !== '' && in_array($candidate, $known, true)) {
                return $candidate;
            }
        }
        return self::FALLBACK_TIMEZONE;
    }
}
