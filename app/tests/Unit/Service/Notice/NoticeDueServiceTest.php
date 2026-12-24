<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Db\CourseDocument;
use OCA\Learning\Db\CourseDocumentMapper;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeDue;
use OCA\Learning\Db\NoticeDueMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeVersion;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\Notice\NoticeDeadline;
use OCA\Learning\Service\Notice\NoticeDueService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The rounds of a notice: frozen when created, never recalculated.
 *  - a round starts at the latest of period start, version and notice publication;
 *  - deadline days and timezone are snapshots: a later change applies to new rounds only;
 *  - creating twice inserts nothing the second time (no reliance on a unique violation);
 *  - a draft gets none, a closed period gets none;
 *  - someone whose access came later than the publication starts with the access;
 *  - a new version gives a round only to who has access (the others get it with their access);
 *  - a re-join (new period start) and a new version each get a round of their own.
 */
#[AllowMockObjectsWithoutExpectations]
class NoticeDueServiceTest extends TestCase {
    private const NOW = 1_772_442_000;

    /** @var list<NoticeDue> */
    private array $stored = [];
    /** @var list<string> who has an access row (learning_course_members) */
    private array $withAccess = ['lea', 'gone'];

    private function service(?NoticeAssignmentMapper $ledger = null, ?NoticeMapper $notices = null): NoticeDueService {
        $dues = $this->createMock(NoticeDueMapper::class);
        $dues->method('findByCourseAndUsers')->willReturnCallback(fn (): array => $this->stored);
        $dues->method('insert')->willReturnCallback(function (NoticeDue $due): NoticeDue {
            $this->stored[] = $due;
            return $due;
        });
        $docs = $this->createMock(CourseDocumentMapper::class);
        $docs->method('findByCourseId')->willReturn([CourseDocument::fromRow(['id' => 7]), CourseDocument::fromRow(['id' => 8])]);
        $versions = $this->createMock(NoticeVersionMapper::class);
        $versions->method('latestByCourse')->willReturn([7 => self::version(7, 2, 50), 8 => self::version(8, 1, 40), 9 => self::version(9, 1, 40)]);
        $members = $this->createMock(CourseMemberMapper::class);
        $members->method('findByCourse')->willReturnCallback(fn (): array => array_map(
            static fn (string $uid): CourseMember => CourseMember::fromRow(['id' => 1, 'course_id' => 42, 'user_id' => $uid, 'role' => 'student']),
            $this->withAccess,
        ));
        return new NoticeDueService($dues, $ledger ?? $this->createMock(NoticeAssignmentMapper::class), $versions, $docs, $notices ?? $this->createMock(NoticeMapper::class), $members);
    }

    private static function notice(?int $publishedAt = 1000, int $days = 10, string $tz = 'Europe/Berlin'): Notice {
        return Notice::fromRow(['id' => 1, 'course_id' => 42, 'deadline_days' => $days, 'timezone' => $tz, 'published_at' => $publishedAt]);
    }

    private static function version(int $documentId, int $no, int $publishedAt): NoticeVersion {
        return NoticeVersion::fromRow(['id' => $documentId * 10 + $no, 'course_id' => 42, 'document_id' => $documentId, 'version_no' => $no, 'published_at' => $publishedAt]);
    }

    private static function assignment(string $uid, int $assignedAt, ?int $leftAt = null): NoticeAssignment {
        return NoticeAssignment::fromRow(['id' => 1, 'course_id' => 42, 'user_id' => $uid, 'assigned_at' => $assignedAt, 'left_at' => $leftAt]);
    }

    public function testOnlyListedDocumentsHaveACurrentVersion(): void {
        $current = $this->service()->currentVersions(42);
        $this->assertSame([7, 8], array_keys($current));
        $this->assertSame(2, $current[7]->getVersionNo());
    }

    public function testARoundStartsAtTheLatestOfItsThreeMoments(): void {
        $this->assertSame(300, NoticeDueService::startsAt(300, 200, 100));
        $this->assertSame(300, NoticeDueService::startsAt(100, 300, 200));
        $this->assertSame(300, NoticeDueService::startsAt(100, 200, 300));
    }

    public function testRoundsAreFrozenWithTheirSnapshot(): void {
        $start = self::NOW;
        $n = $this->service()->createFor(self::notice(1000), [self::assignment('lea', $start)], [7 => self::version(7, 2, 50)], self::NOW);

        $this->assertSame(1, $n);
        $due = $this->stored[0];
        $this->assertSame(['lea', 7, 2, $start, $start, 10, 'Europe/Berlin', self::NOW],
            [$due->getUserId(), $due->getDocumentId(), $due->getVersionNo(), $due->getPeriodStart(), $due->getStartsAt(), $due->getDeadlineDays(), $due->getTimezone(), $due->getCreatedAt()]);
        $this->assertSame(NoticeDeadline::dueAt($start, 10, 'Europe/Berlin'), $due->getDueAt());
    }

    public function testCreatingTwiceInsertsNothingTheSecondTime(): void {
        $service = $this->service();
        $args = [self::notice(), [self::assignment('lea', self::NOW), self::assignment('tom', self::NOW)], [7 => self::version(7, 2, 50), 8 => self::version(8, 1, 40)], self::NOW];
        $this->assertSame(4, $service->createFor(...$args));
        $this->assertSame(0, $service->createFor(...$args));
        $this->assertCount(4, $this->stored);
    }

    public function testADeadlineChangeAppliesOnlyToNewRounds(): void {
        $service = $this->service();
        $service->createFor(self::notice(1000, 10), [self::assignment('lea', self::NOW)], [7 => self::version(7, 1, 50)], self::NOW);
        $firstDue = $this->stored[0]->getDueAt();

        // the deadline goes to 30 days; then a new version starts a new round
        $later = self::NOW + 86400;
        $service->createFor(self::notice(1000, 30), [self::assignment('lea', self::NOW)], [7 => self::version(7, 2, $later)], $later);

        $this->assertSame($firstDue, $this->stored[0]->getDueAt(), 'the running round keeps its due date');
        $this->assertSame(10, $this->stored[0]->getDeadlineDays());
        $this->assertSame([30, NoticeDeadline::dueAt($later, 30, 'Europe/Berlin')], [$this->stored[1]->getDeadlineDays(), $this->stored[1]->getDueAt()]);
    }

    public function testARejoinGetsARoundOfItsOwn(): void {
        $service = $this->service();
        $service->createFor(self::notice(), [self::assignment('lea', self::NOW)], [7 => self::version(7, 1, 50)], self::NOW);
        $back = self::NOW + 40 * 86400;
        $service->createFor(self::notice(), [self::assignment('lea', $back)], [7 => self::version(7, 1, 50)], $back);

        $this->assertCount(2, $this->stored);
        $this->assertSame([$back, NoticeDeadline::dueAt($back, 10, 'Europe/Berlin')], [$this->stored[1]->getPeriodStart(), $this->stored[1]->getDueAt()]);
    }

    public function testADraftAndAClosedPeriodGetNoRound(): void {
        $service = $this->service();
        $this->assertSame(0, $service->createFor(self::notice(null), [self::assignment('lea', self::NOW)], [7 => self::version(7, 1, 50)], self::NOW));
        $this->assertSame(0, $service->createFor(self::notice(), [self::assignment('lea', self::NOW, self::NOW + 5)], [7 => self::version(7, 1, 50)], self::NOW));
        $this->assertSame([], $this->stored);
    }

    public function testAssignedBeforePublishingStartsAtThePublication(): void {
        $this->service()->createFor(self::notice(self::NOW), [self::assignment('lea', self::NOW - 5 * 86400)], [7 => self::version(7, 1, self::NOW - 6 * 86400)], self::NOW);
        $this->assertSame([self::NOW - 5 * 86400, self::NOW], [$this->stored[0]->getPeriodStart(), $this->stored[0]->getStartsAt()]);
    }

    public function testANewVersionGivesEveryoneAssignedNowARound(): void {
        $ledger = $this->createMock(NoticeAssignmentMapper::class);
        $ledger->method('findByCourse')->willReturn([self::assignment('lea', 100), self::assignment('gone', 100, 200)]);
        $notices = $this->createMock(NoticeMapper::class);
        $notices->method('findByCourse')->willReturn(self::notice(150));

        $this->assertSame(1, $this->service($ledger, $notices)->createForVersion(42, self::version(7, 3, self::NOW), self::NOW));
        $this->assertSame(['lea', 3, self::NOW], [$this->stored[0]->getUserId(), $this->stored[0]->getVersionNo(), $this->stored[0]->getStartsAt()]);
    }

    /** Assigned in the draft, but publishing could not set up the access: days without it do not count. */
    public function testARoundStartsWithTheAccessWhenThatCameLater(): void {
        $access = self::NOW + 6 * 86400;
        $args = [self::notice(self::NOW), [self::assignment('lea', self::NOW - 86400)], [7 => self::version(7, 1, self::NOW - 86400)], $access, $access];
        $this->assertSame(1, $this->service()->createFor(...$args));
        $this->assertSame([$access, NoticeDeadline::dueAt($access, 10, 'Europe/Berlin')], [$this->stored[0]->getStartsAt(), $this->stored[0]->getDueAt()]);
        $this->assertSame(self::NOW - 86400, $this->stored[0]->getPeriodStart(), 'the period keeps its start');
    }

    /** The access row was lost and given again: the round exists, its deadline goes on. */
    public function testAccessGivenAgainNeverRestartsARunningRound(): void {
        $service = $this->service();
        $service->createFor(self::notice(1000), [self::assignment('lea', self::NOW)], [7 => self::version(7, 1, 50)], self::NOW);
        $due = $this->stored[0]->getDueAt();
        $later = self::NOW + 5 * 86400;
        $this->assertSame(0, $service->createFor(self::notice(1000), [self::assignment('lea', self::NOW)], [7 => self::version(7, 1, 50)], $later, $later));
        $this->assertCount(1, $this->stored);
        $this->assertSame($due, $this->stored[0]->getDueAt());
    }

    /** Someone still without access gets no round of a new version: it would run while they cannot read it. */
    public function testANewVersionStartsNoRoundForSomeoneWithoutAccess(): void {
        $ledger = $this->createMock(NoticeAssignmentMapper::class);
        $ledger->method('findByCourse')->willReturn([self::assignment('lea', 100), self::assignment('tom', 100)]);
        $notices = $this->createMock(NoticeMapper::class);
        $notices->method('findByCourse')->willReturn(self::notice(150));

        $this->assertSame(1, $this->service($ledger, $notices)->createForVersion(42, self::version(7, 3, self::NOW), self::NOW));
        $this->assertSame(['lea'], array_map(static fn (NoticeDue $d): string => (string)$d->getUserId(), $this->stored));
    }

    public function testTheCurrentRoundFollowsThePeriodAndTheVersion(): void {
        $dues = [
            NoticeDue::fromRow(['id' => 1, 'version_no' => 1, 'period_start' => 100]),
            NoticeDue::fromRow(['id' => 2, 'version_no' => 2, 'period_start' => 100]),
            NoticeDue::fromRow(['id' => 3, 'version_no' => 2, 'period_start' => 500]),
        ];
        $this->assertSame(3, NoticeDueService::currentRound($dues, self::assignment('lea', 500), 2)?->getId(), 'the round of the current period');
        $this->assertNull(NoticeDueService::currentRound($dues, self::assignment('lea', 500), 3), 'an active person without the round of the current version has none yet');
        $this->assertSame(2, NoticeDueService::currentRound($dues, self::assignment('lea', 100, 300), 3)?->getId(), 'who left before v3 keeps the last round');
    }
}
