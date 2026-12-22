<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Service\CsvExportL10n;
use OCA\Learning\Service\CsvFormulaGuard;

/**
 * The report of a notice as CSV (pure): one line per person and document of
 * NoticeReportService::build(), the same call and filters as the table, so the file holds the
 * numbers the instructors see. People who left are in it with the day and the reason, people
 * with a disabled account with a note in the last column.
 *
 * Every cell goes through CsvFormulaGuard (names, document and group titles are typed by people).
 * Times are ISO 8601 with the offset of the notice's timezone, followed by the same times as Unix
 * seconds at the end of the line. body() is the CSV without the BOM: the canonical form a later
 * document can name by its hash.
 */
final class NoticeReportCsv {
    /** Written by AuditService::logEvent() (outside the chain), context {course_id, format, rows}. */
    public const AUDIT_EVENT = 'notice.report.exported';

    public function __construct(
        private CsvExportL10n $l10n,
    ) {
    }

    /**
     * The CSV of a report from NoticeReportService::build(), without the BOM.
     *
     * @param array<string, mixed> $report
     */
    public function body(array $report): string {
        return implode("\n", $this->lines($report));
    }

    /**
     * The header and one line per person and document.
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    public function lines(array $report): array {
        $zone = new \DateTimeZone(NoticeDeadline::timezone((string)($report['timezone'] ?? '')));
        $documents = [];
        foreach ((array)($report['documents'] ?? []) as $doc) {
            $documents[(int)$doc['document_id']] = $doc;
        }
        $groupNames = [];
        foreach ((array)($report['groups'] ?? []) as $group) {
            $groupNames[(string)$group['group_id']] = (string)$group['display_name'];
        }

        $lines = [CsvFormulaGuard::line($this->l10n->noticeHeader())];
        foreach ((array)($report['rows'] ?? []) as $row) {
            $via = $this->l10n->noticeVia(
                ($row['via']['direct'] ?? false) === true,
                array_map(static fn ($id): string => $groupNames[(string)$id] ?? (string)$id, array_values((array)($row['via']['groups'] ?? []))),
            );
            $assignedAt = self::int($row['assigned_at'] ?? null);
            $leftAt = self::int($row['left_at'] ?? null);
            $remindedAt = self::int($row['last_reminded_at'] ?? null);
            foreach ((array)($row['documents'] ?? []) as $cell) {
                $doc = $documents[(int)$cell['document_id']] ?? [];
                $dueAt = self::int($cell['due_at'] ?? null);
                $confirmedAt = self::int($cell['confirmed_at'] ?? null);
                $lines[] = CsvFormulaGuard::line([
                    (string)$row['display_name'],
                    $via,
                    self::iso($assignedAt, $zone),
                    self::iso($leftAt, $zone),
                    $leftAt !== null ? $this->l10n->noticeLeftReason(isset($row['left_reason']) ? (string)$row['left_reason'] : null) : '',
                    (string)($doc['title'] ?? ''),
                    isset($doc['version_no']) ? (string)(int)$doc['version_no'] : '',
                    (string)($doc['content_sha256_short'] ?? ''),
                    self::iso($dueAt, $zone),
                    $this->l10n->noticeStatus(isset($cell['status']) ? (string)$cell['status'] : null),
                    self::iso($confirmedAt, $zone),
                    isset($cell['confirmed_version_no']) ? (string)(int)$cell['confirmed_version_no'] : '',
                    isset($cell['days_late']) ? (string)(int)$cell['days_late'] : '',
                    self::iso($remindedAt, $zone),
                    self::epoch($assignedAt),
                    self::epoch($leftAt),
                    self::epoch($dueAt),
                    self::epoch($confirmedAt),
                    self::epoch($remindedAt),
                    ($row['account_disabled'] ?? false) === true ? $this->l10n->noticeStatus(NoticeStatus::DISABLED) : '',
                ]);
            }
        }
        return $lines;
    }

    /** learning-notice-<courseId>-<yyyymmdd>.csv, the day in the notice's timezone. */
    public static function fileName(int $courseId, int $now, string $timezone): string {
        $day = (new \DateTimeImmutable('@' . $now))
            ->setTimezone(new \DateTimeZone(NoticeDeadline::timezone($timezone)))
            ->format('Ymd');
        return 'learning-notice-' . $courseId . '-' . $day . '.csv';
    }

    private static function int(mixed $value): ?int {
        return $value === null || $value === '' ? null : (int)$value;
    }

    /** ISO 8601 with the offset of the zone (never date(), which is UTC in Nextcloud). */
    private static function iso(?int $epoch, \DateTimeZone $zone): string {
        return $epoch === null ? '' : (new \DateTimeImmutable('@' . $epoch))->setTimezone($zone)->format(DATE_ATOM);
    }

    private static function epoch(?int $epoch): string {
        return $epoch === null ? '' : (string)$epoch;
    }
}
