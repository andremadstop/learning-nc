<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

/**
 * Time rules of notices (pure): the timezone of a notice and the deadline arithmetic.
 *
 * Deadlines are calendar days of a named zone: "10 days" ends at 23:59:59 local time on the tenth
 * day after the start, whatever daylight saving does in between. Never N × 86400 seconds.
 */
final class NoticeDeadline {
    public const FALLBACK_TIMEZONE = 'UTC';
    /** Local time of an automatic reminder on its day. */
    public const REMINDER_HOUR = 9;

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

    /**
     * The end of a round: 23:59:59 local time, $days calendar days after the local day of
     * $startsAt, as an absolute epoch. 0 days = the end of the start day. An unknown zone counts
     * as UTC (timezone()), so a damaged snapshot never stops the deadline from being computed.
     */
    public static function dueAt(int $startsAt, int $days, string $timezone): int {
        $zone = new \DateTimeZone(self::timezone($timezone));
        return (new \DateTimeImmutable('@' . $startsAt))
            ->setTimezone($zone)
            ->modify('+' . max(0, $days) . ' days')
            ->setTime(23, 59, 59)
            ->getTimestamp();
    }

    /**
     * When the reminder "$daysBefore days before the due day" fires: 09:00 local time on that
     * day, as an absolute epoch. 0 = 09:00 on the due day itself.
     */
    public static function reminderAt(int $dueAt, int $daysBefore, string $timezone): int {
        $zone = new \DateTimeZone(self::timezone($timezone));
        return (new \DateTimeImmutable('@' . $dueAt))
            ->setTimezone($zone)
            ->modify('-' . max(0, $daysBefore) . ' days')
            ->setTime(self::REMINDER_HOUR, 0, 0)
            ->getTimestamp();
    }
}
