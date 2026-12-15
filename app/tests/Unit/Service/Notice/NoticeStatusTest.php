<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeDue;
use OCA\Learning\Db\NoticeVersion;
use OCA\Learning\Service\Notice\NoticeDeadline;
use OCA\Learning\Service\Notice\NoticeStatus;
use OCA\Learning\Service\RequiredDocumentService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The state of a person for one document, against the frozen due date of their round. Whether a
 * confirmation counts is evaluate()'s decision (the exam gate's rule) — the table feeds its real
 * result in, so a change of that rule shows up here too.
 */
class NoticeStatusTest extends TestCase {
    /** Monday 2026-03-02 10:00 Berlin; 10 days → due Thursday 2026-03-12 23:59:59 Berlin. */
    private const START = 1_772_442_000;

    private static function dueAt(): int {
        return NoticeDeadline::dueAt(self::START, 10, 'Europe/Berlin');
    }

    private static function due(?int $dueAt = null): NoticeDue {
        return NoticeDue::fromRow(['id' => 1, 'version_no' => 1, 'period_start' => self::START, 'due_at' => $dueAt ?? self::dueAt()]);
    }

    private static function assignment(?int $leftAt = null, int $assignedAt = self::START): NoticeAssignment {
        return NoticeAssignment::fromRow(['id' => 1, 'user_id' => 'lea', 'assigned_at' => $assignedAt, 'left_at' => $leftAt]);
    }

    /** evaluate() for a confirmation of the file's current version (or none). */
    private static function state(?int $confirmedAt, int $validFrom = 0, string $confirmedVersion = 'v1', ?string $fileVersion = 'v1'): array {
        $latest = $confirmedAt === null ? null : ['confirmed_at' => $confirmedAt, 'doc_version' => $confirmedVersion];
        $file = $fileVersion === null ? null : ['version' => $fileVersion, 'mtime' => 0];
        return RequiredDocumentService::evaluate($latest, $validFrom, $file, false);
    }

    public function testTheDueDateIsTheEndOfTheDayInTheNoticeTimezone(): void {
        $this->assertSame('2026-03-12 23:59:59', (new \DateTimeImmutable('@' . self::dueAt()))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i:s'));
    }

    /**
     * @return array<string, array{0: int|null, 1: int, 2: string, 3: int|null}>
     *         confirmed at (offset from due), now (offset from due), expected status, days late
     */
    public static function timeline(): array {
        return [
            'confirmed exactly at 23:59:59 = on time' => [0, 100, 'on_time', null],
            'confirmed one second later = late, 1 day' => [1, 100, 'late', 1],
            'one full day late = 1 day' => [86400, 100_000, 'late', 1],
            'a day and a second late = 2 days' => [86401, 100_000, 'late', 2],
            'confirmed early = on time' => [-5 * 86400, 100, 'on_time', null],
            'not confirmed, before the due date = open' => [null, -3600, 'open', null],
            'not confirmed, at the due second = open' => [null, 0, 'open', null],
            'not confirmed, one second after = overdue' => [null, 1, 'overdue', null],
        ];
    }

    #[DataProvider('timeline')]
    public function testTheTimeline(?int $confirmedOffset, int $nowOffset, string $status, ?int $daysLate): void {
        $due = self::dueAt();
        $cell = NoticeStatus::compute(
            self::due(),
            self::state($confirmedOffset === null ? null : $due + $confirmedOffset),
            self::assignment(),
            $due + $nowOffset,
        );
        $this->assertSame([$status, $daysLate, false, $due], [$cell['status'], $cell['days_late'], $cell['left'], $cell['due_at']]);
    }

    public function testSomeoneWhoLeftKeepsTheStateReachedWhenLeaving(): void {
        $due = self::dueAt();
        // left before the due date, not confirmed: open at leaving, not overdue later
        $cell = NoticeStatus::compute(self::due(), self::state(null), self::assignment($due - 100), $due + 50 * 86400);
        $this->assertSame(['open', true], [$cell['status'], $cell['left']]);
        // left after the due date: overdue
        $cell = NoticeStatus::compute(self::due(), self::state(null), self::assignment($due + 100), $due + 50 * 86400);
        $this->assertSame(['overdue', true], [$cell['status'], $cell['left']]);
        // confirmed on time, then left: on time, with the flag
        $cell = NoticeStatus::compute(self::due(), self::state($due - 10), self::assignment($due + 100), $due + 50 * 86400);
        $this->assertSame(['on_time', true], [$cell['status'], $cell['left']]);
    }

    public function testARejoinWithAStillValidConfirmationIsOnTime(): void {
        // confirmed in the first period, left, came back: the new round's due date is later,
        // the confirmation of the same version still counts and predates it
        $rejoin = self::START + 30 * 86400;
        $due = NoticeDeadline::dueAt($rejoin, 10, 'Europe/Berlin');
        $cell = NoticeStatus::compute(self::due($due), self::state(self::START + 3600), self::assignment(null, $rejoin), $rejoin + 86400);
        $this->assertSame(['on_time', self::START + 3600], [$cell['status'], $cell['confirmed_at']]);
    }

    public function testANewVersionIsANewRound(): void {
        // v2 published (confirm_after moved) after the v1 confirmation: it no longer counts, even
        // though the file hash did not change (a storage without checksums) — open, not on time
        $v2At = self::START + 5 * 86400;
        $v2Due = NoticeDeadline::dueAt($v2At, 10, 'Europe/Berlin');
        $cell = NoticeStatus::compute(self::due($v2Due), self::state(self::START + 3600, $v2At, 'same', 'same'), self::assignment(), $v2At + 3600);
        $this->assertSame(['open', null], [$cell['status'], $cell['confirmed_at']]);
    }

    public function testAnUnreadableFileIsAMarkerAndNeverOverridesTheState(): void {
        $due = self::dueAt();
        // file now unknown (null): evaluate() keeps the confirmation, the cell gets the marker
        $cell = NoticeStatus::compute(self::due(), self::state($due - 10, 0, 'v1', null), self::assignment(), $due + 10, true);
        $this->assertSame(['on_time', true], [$cell['status'], $cell['unavailable']]);
        $cell = NoticeStatus::compute(self::due(), self::state(null, 0, 'v1', null), self::assignment(), $due + 10, true);
        $this->assertSame(['overdue', true], [$cell['status'], $cell['unavailable']]);
    }

    public function testWithoutARoundAnOpenDocumentIsOpenWithoutDueDate(): void {
        $cell = NoticeStatus::compute(null, self::state(null), self::assignment(), self::START + 99 * 86400);
        $this->assertSame(['open', null], [$cell['status'], $cell['due_at']]);
    }

    public function testTheVersionIsNamedByTimeNotByTheStoredHash(): void {
        $versions = [
            NoticeVersion::fromRow(['version_no' => 1, 'published_at' => 100, 'doc_version' => 'SAME']),
            NoticeVersion::fromRow(['version_no' => 2, 'published_at' => 200, 'doc_version' => 'SAME']),
            NoticeVersion::fromRow(['version_no' => 3, 'published_at' => 300, 'doc_version' => 'SAME']),
        ];
        $this->assertNull(NoticeStatus::versionAt($versions, null));
        $this->assertNull(NoticeStatus::versionAt($versions, 99));
        $this->assertSame(1, NoticeStatus::versionAt($versions, 199));
        // the second of the publication still names the version before (Codex review: the
        // confirmation may have come first; NoticeReportService::noticeValidFrom() agrees)
        $this->assertSame(1, NoticeStatus::versionAt($versions, 200));
        $this->assertSame(2, NoticeStatus::versionAt($versions, 201));
        $this->assertSame(2, NoticeStatus::versionAt($versions, 299), 'the stale hash names every version alike; the time decides');
        $this->assertSame(3, NoticeStatus::versionAt(array_reverse($versions), 5000));
    }

    public function testTheOverallStateIsTheWorst(): void {
        $this->assertSame('overdue', NoticeStatus::overall(['on_time', 'overdue', 'open', 'late']));
        $this->assertSame('open', NoticeStatus::overall(['late', 'open', 'on_time']));
        $this->assertSame('late', NoticeStatus::overall(['on_time', 'late']));
        $this->assertSame('on_time', NoticeStatus::overall(['on_time', null]));
        $this->assertNull(NoticeStatus::overall([]));
    }
}
