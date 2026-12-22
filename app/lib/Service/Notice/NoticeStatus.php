<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeDue;
use OCA\Learning\Db\NoticeVersion;

/**
 * The state of one person for one document of a notice (pure, no storage).
 *
 * Whether a confirmation counts is decided by RequiredDocumentService::evaluateNotice() alone (by
 * the version number it names), the rule of the learner's own list; this class only puts the
 * result next to the frozen due date:
 *  - on_time: confirmed, and the confirmation is not later than the due date (also a
 *    confirmation of the same version from before a re-join);
 *  - late: confirmed after the due date, with the started days of delay;
 *  - overdue: not confirmed and the due date has passed;
 *  - open: not confirmed, the due date has not passed yet (or there is no round yet).
 * A person who left keeps the state reached when leaving (measured at left_at) and the flag
 * left. A file that cannot be read now is a separate marker and never changes the state.
 */
final class NoticeStatus {
    public const ON_TIME = 'on_time';
    public const LATE = 'late';
    public const OPEN = 'open';
    public const OVERDUE = 'overdue';
    public const LEFT = 'left';
    /**
     * Counted and filtered apart like LEFT, never a result of compute(): assigned now, but the
     * account is disabled, so the person cannot confirm (NoticeReportService::build()).
     */
    public const DISABLED = 'disabled';

    /** Worst first: the overall state of a person is the first of these any document has. */
    public const SEVERITY = [self::OVERDUE, self::OPEN, self::LATE, self::ON_TIME];

    private const DAY = 86400;

    /**
     * @param array{confirmed: bool, confirmed_at: int|null} $state evaluateNotice()'s result for the round's version
     * @return array{status: string, left: bool, due_at: int|null, confirmed_at: int|null, days_late: int|null, unavailable: bool}
     */
    public static function compute(?NoticeDue $due, array $state, NoticeAssignment $assignment, int $now, bool $unavailable = false): array {
        $leftAt = $assignment->getLeftAt();
        $left = $leftAt !== null;
        $dueAt = $due !== null ? (int)$due->getDueAt() : null;
        $confirmedAt = $state['confirmed'] ? (int)$state['confirmed_at'] : null;
        $daysLate = null;
        if ($confirmedAt !== null) {
            if ($dueAt === null || $confirmedAt <= $dueAt) {
                $status = self::ON_TIME;
            } else {
                $status = self::LATE;
                $daysLate = (int)ceil(($confirmedAt - $dueAt) / self::DAY);
            }
        } else {
            $measuredAt = $left ? min($now, (int)$leftAt) : $now;
            $status = $dueAt !== null && $measuredAt > $dueAt ? self::OVERDUE : self::OPEN;
        }
        return [
            'status' => $status,
            'left' => $left,
            'due_at' => $dueAt,
            'confirmed_at' => $confirmedAt,
            'days_late' => $daysLate,
            'unavailable' => $unavailable,
        ];
    }

    /**
     * The worst state of a list (overdue > open > late > on_time); null for an empty list.
     *
     * @param list<string|null> $statuses
     */
    public static function overall(array $statuses): ?string {
        foreach (self::SEVERITY as $status) {
            if (in_array($status, $statuses, true)) {
                return $status;
            }
        }
        return null;
    }

    /**
     * Which version a confirmation was for: the newest version published not after it. By time,
     * not by the stored file hash, which may be stale (a storage without checksums).
     *
     * @param list<NoticeVersion> $versions the versions of one document, any order
     */
    public static function versionAt(array $versions, ?int $confirmedAt): ?int {
        if ($confirmedAt === null) {
            return null;
        }
        $found = null;
        foreach ($versions as $version) {
            $no = (int)$version->getVersionNo();
            if ((int)$version->getPublishedAt() <= $confirmedAt && ($found === null || $no > $found)) {
                $found = $no;
            }
        }
        return $found;
    }
}
