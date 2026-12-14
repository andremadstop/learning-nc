<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeVersion;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\ComplianceEventTypes;
use OCA\Learning\Service\CourseEnrollmentService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDueService;
use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticeLock;
use OCA\Learning\Service\ReportPerson;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Who is assigned to a notice, through the one service that changes it:
 *  - a person assigned to a draft gets a ledger row only — no access row and no round, so the
 *    draft stays invisible; publishing (reconcileLocked) adds both;
 *  - in a published notice the access row (role student) and the rounds come at once;
 *  - leaving closes the period and deletes only the access row (opens and confirmations stay);
 *  - coming back reopens the same row with a new start, so new rounds follow;
 *  - the instructors are never assigned; a co-instructor's period is closed ('instructor');
 *  - every change runs under the notice's lock, taken once (it is not re-entrant);
 *  - a concurrent insert (unique violation) is caught outside the transaction and counts as done.
 */
#[AllowMockObjectsWithoutExpectations]
class NoticeAssignmentServiceTest extends TestCase {
    private const NOW = 1_765_000_000;

    /** @var array<string, NoticeAssignment> uid => ledger row (the in-memory table) */
    private array $ledger = [];
    /** @var array<string, CourseMember> uid => access row */
    private array $members = [];
    /** @var list<string> */
    private array $deletedMembers = [];
    /** @var list<array{string, string, array<string, mixed>}> */
    private array $events = [];
    /** @var list<array{list<string>, list<int>}> who got rounds for which documents */
    private array $roundCalls = [];
    private Notice $notice;
    private FakeDbConnection $db;
    private bool $locked = false;
    private int $lockAcquired = 0;
    private ?\Throwable $insertFails = null;
    private bool $mayEnrol = true;

    protected function setUp(): void {
        $this->ledger = [];
        $this->members = [];
        $this->deletedMembers = [];
        $this->events = [];
        $this->roundCalls = [];
        $this->locked = false;
        $this->lockAcquired = 0;
        $this->insertFails = null;
        $this->mayEnrol = true;
        $this->db = new FakeDbConnection();
        $this->notice = Notice::fromRow(['id' => 1, 'course_id' => 42, 'deadline_days' => 10, 'timezone' => 'Europe/Berlin', 'published_at' => null]);
    }

    private function course(): Course {
        return Course::fromRow(['id' => 42, 'instructor_id' => 'owner', 'course_type' => 'notice']);
    }

    private function service(): NoticeAssignmentService {
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);

        $memberMapper = $this->createMock(CourseMemberMapper::class);
        $memberMapper->method('findByCourse')->willReturnCallback(fn (): array => array_values($this->members));
        $memberMapper->method('findByCourseAndUser')->willReturnCallback(function (int $courseId, string $uid): CourseMember {
            return $this->members[$uid] ?? throw new DoesNotExistException('none');
        });
        $memberMapper->method('insert')->willReturnCallback(function (CourseMember $m): CourseMember {
            $this->assertSame(1, $this->db->beginTransactionCalls - $this->db->commitCalls - $this->db->rollBackCalls, 'access row inside the transaction');
            $this->members[(string)$m->getUserId()] = $m;
            return $m;
        });
        $memberMapper->method('delete')->willReturnCallback(function (CourseMember $m): CourseMember {
            unset($this->members[(string)$m->getUserId()]);
            $this->deletedMembers[] = (string)$m->getUserId();
            return $m;
        });

        $ledger = $this->createMock(NoticeAssignmentMapper::class);
        $ledger->method('findByCourse')->willReturnCallback(fn (): array => array_values($this->ledger));
        $ledger->method('findByCourseAndUser')->willReturnCallback(function (int $courseId, string $uid): NoticeAssignment {
            return $this->ledger[$uid] ?? throw new DoesNotExistException('none');
        });
        $ledger->method('insert')->willReturnCallback(function (NoticeAssignment $row): NoticeAssignment {
            if ($this->insertFails !== null) {
                throw $this->insertFails;
            }
            $row->setId(100 + count($this->ledger));
            $this->ledger[(string)$row->getUserId()] = $row;
            return $row;
        });
        $ledger->method('update')->willReturnCallback(function (NoticeAssignment $row): NoticeAssignment {
            $this->ledger[(string)$row->getUserId()] = $row;
            return $row;
        });

        $notices = $this->createMock(NoticeMapper::class);
        $notices->method('findByCourse')->willReturnCallback(fn (): Notice => $this->notice);

        $dues = $this->createMock(NoticeDueService::class);
        $version = NoticeVersion::fromRow(['id' => 5, 'course_id' => 42, 'document_id' => 7, 'version_no' => 1, 'published_at' => 50]);
        $dues->method('currentVersions')->willReturn([7 => $version]);
        $dues->method('createFor')->willReturnCallback(function (Notice $notice, array $rows, array $versions): int {
            $this->assertNotNull($notice->getPublishedAt(), 'rounds only for a published notice');
            $this->roundCalls[] = [array_map(static fn (NoticeAssignment $a): string => (string)$a->getUserId(), $rows), array_keys($versions)];
            return 1;
        });

        $audit = $this->createMock(AuditService::class);
        $audit->method('logComplianceEvent')->willReturnCallback(function (string $event, string $actor, array $context): void {
            $this->events[] = [$event, $actor, $context];
        });

        $users = $this->createMock(IUserManager::class);
        $users->method('get')->willReturnCallback(function (string $uid): ?IUser {
            if ($uid === 'ghost') {
                return null;
            }
            $user = $this->createMock(IUser::class);
            $user->method('getUID')->willReturn($uid);
            $user->method('getDisplayName')->willReturn(ucfirst($uid) . ' Muster');
            return $user;
        });

        $courses = $this->createMock(CourseService::class);
        $courses->method('assertInstructorOfCourse')->willReturnCallback(function (int $courseId, string $actor): Course {
            if (!in_array($actor, ['owner', 'co'], true)) {
                throw new ForbiddenException('No permission');
            }
            return $this->course();
        });

        $enrollment = $this->createMock(CourseEnrollmentService::class);
        $enrollment->method('canonicalUid')->willReturnCallback(static fn (string $typed): ?string => $typed === 'ghost' ? null : strtolower(trim($typed)));
        $enrollment->method('mayEnrolUser')->willReturnCallback(fn (): bool => $this->mayEnrol);

        return new NoticeAssignmentService(
            $memberMapper, $ledger, $this->db, $time, $notices, $dues, $this->lock(), $audit, $users, $courses, $enrollment,
            $this->createMock(LoggerInterface::class),
        );
    }

    /** The real NoticeLock over a provider that refuses a second acquire of a held key. */
    private function lock(): NoticeLock {
        $provider = $this->createMock(ILockingProvider::class);
        $provider->method('acquireLock')->willReturnCallback(function (string $key): void {
            $this->assertSame('learning/notice/42', $key);
            if ($this->locked) {
                throw new LockedException($key); // what Nextcloud does: the lock is not re-entrant
            }
            $this->locked = true;
            $this->lockAcquired++;
        });
        $provider->method('releaseLock')->willReturnCallback(function (): void {
            $this->locked = false;
        });
        return new class($provider) extends NoticeLock {
            protected function waitMs(): int {
                return 0;
            }
        };
    }

    private function row(string $uid, array $fields = []): NoticeAssignment {
        $row = NoticeAssignment::fromRow($fields + [
            'id' => 3, 'course_id' => 42, 'user_id' => $uid, 'direct' => true, 'first_assigned_at' => 100,
            'assigned_at' => 100, 'left_at' => null, 'left_reason' => null, 'detected_by' => 'action',
        ]);
        $this->ledger[$uid] = $row;
        return $row;
    }

    private function member(string $uid, string $role): CourseMember {
        $member = CourseMember::fromRow(['id' => 9, 'course_id' => 42, 'user_id' => $uid, 'role' => $role]);
        $this->members[$uid] = $member;
        return $member;
    }

    private function publish(): void {
        $this->notice->setPublishedAt(200);
    }

    /** @return list<string> */
    private function eventNames(): array {
        return array_map(static fn (array $e): string => $e[0], $this->events);
    }

    // --- assigning -------------------------------------------------------------------------

    public function testADraftGetsTheLedgerRowOnlyNoAccessAndNoRound(): void {
        $result = $this->service()->addAssignees(42, ['Lea'], 'owner');

        $this->assertSame([['member_ref' => ReportPerson::memberRef('lea'), 'display_name' => 'Lea Muster']], $result['added']);
        $row = $this->ledger['lea'];
        $this->assertSame([true, self::NOW, self::NOW, null, 'Lea Muster', 'action'],
            [$row->getDirect(), $row->getFirstAssignedAt(), $row->getAssignedAt(), $row->getLeftAt(), $row->getDisplayName(), $row->getDetectedBy()]);
        $this->assertSame([], $this->members, 'no access row: the draft stays invisible to learners');
        $this->assertSame([], $this->roundCalls, 'no round before publishing');
        $this->assertSame([[ComplianceEventTypes::NOTICE_ASSIGNED, 'lea', ['course_id' => 42, 'via' => 'direct', 'detected_by' => 'action']]], $this->events);
        $this->assertSame(1, $this->lockAcquired);
    }

    public function testAPublishedNoticeGivesAccessAndRoundsAtOnce(): void {
        $this->publish();
        $this->service()->addAssignees(42, ['lea'], 'owner');

        $this->assertSame('student', $this->members['lea']->getRole());
        $this->assertSame([[['lea'], [7]]], $this->roundCalls);
        $this->assertSame(1, $this->db->commitCalls);
    }

    public function testInstructorsAndUnknownAccountsAreNotAssigned(): void {
        $this->member('co', 'instructor');
        $this->mayEnrol = true;
        $result = $this->service()->addAssignees(42, ['owner', 'co', 'ghost'], 'owner');

        $this->assertSame([ReportPerson::memberRef('owner'), ReportPerson::memberRef('co')], array_column($result['instructors'], 'member_ref'));
        $this->assertSame(['ghost'], $result['not_found']);
        $this->assertSame([], $this->ledger);
    }

    public function testAnAccountTheActorMayNotShareWithLooksMissing(): void {
        $this->mayEnrol = false;
        $result = $this->service()->addAssignees(42, ['lea'], 'owner');
        $this->assertSame(['lea'], $result['not_found']);
        $this->assertSame([], $this->ledger);
        $this->assertSame(0, $this->lockAcquired, 'nothing to change, no lock');
    }

    public function testAssigningTwiceChangesNothing(): void {
        $this->publish();
        $this->row('lea');
        $member = $this->member('lea', 'student');
        $result = $this->service()->addAssignees(42, ['lea'], 'owner');

        $this->assertCount(1, $result['already']);
        $this->assertSame([], $this->events, 'no second period');
        $this->assertSame($member, $this->members['lea'], 'the access row stays as it is');
        $this->assertSame(100, $this->ledger['lea']->getAssignedAt(), 'the period keeps its start');
        $this->assertSame([1, 0], [$this->db->commitCalls, $this->db->rollBackCalls], 'only the (idempotent) completion ran');
    }

    public function testAssigningAgainRepairsAPeriodPublishingCouldNotFinish(): void {
        // publishing logged and skipped this person: an open period, but no access row and no round
        $this->publish();
        $this->row('lea');
        $result = $this->service()->addAssignees(42, ['lea'], 'owner');

        $this->assertSame([ReportPerson::memberRef('lea')], array_column($result['already'], 'member_ref'));
        $this->assertSame('student', ($this->members['lea'] ?? null)?->getRole(), 'assigning again gives the access row');
        $this->assertSame([[['lea'], [7]]], $this->roundCalls, 'and the round of the current version');
        $this->assertSame(100, $this->ledger['lea']->getAssignedAt(), 'the period keeps its start');
        $this->assertSame([], $this->events, 'no new period, no event');
    }

    public function testAssigningAgainThroughAGroupRowAlsoCompletesIt(): void {
        $this->publish();
        $this->row('lea', ['direct' => false]);
        $this->service()->addAssignees(42, ['lea'], 'owner');

        $this->assertTrue($this->ledger['lea']->getDirect());
        $this->assertArrayHasKey('lea', $this->members);
        $this->assertSame([[['lea'], [7]]], $this->roundCalls);
    }

    public function testAssigningAgainInADraftGivesNoAccess(): void {
        $this->row('lea');
        $this->service()->addAssignees(42, ['lea'], 'owner');

        $this->assertSame([], $this->members, 'a draft stays invisible');
        $this->assertSame([], $this->roundCalls);
        $this->assertSame(0, $this->db->beginTransactionCalls);
    }

    public function testTooManyPeopleAreRefused(): void {
        try {
            $this->service()->addAssignees(42, array_fill(0, 201, 'x'), 'owner');
            $this->fail('expected too_many');
        } catch (NoticeException $e) {
            $this->assertSame(['too_many', 400, ['max' => 200]], [$e->errorCode(), $e->status(), $e->details()]);
        }
    }

    public function testAStrangerCannotAssign(): void {
        $this->expectException(ForbiddenException::class);
        $this->service()->addAssignees(42, ['lea'], 'stranger');
    }

    public function testComingBackReopensTheSameRowWithANewStart(): void {
        $this->publish();
        $this->row('lea', ['direct' => false, 'left_at' => 150, 'left_reason' => 'removed']);
        $this->service()->addAssignees(42, ['lea'], 'owner');

        $row = $this->ledger['lea'];
        $this->assertSame([3, 100, self::NOW, null, null, true], [$row->getId(), $row->getFirstAssignedAt(), $row->getAssignedAt(), $row->getLeftAt(), $row->getLeftReason(), $row->getDirect()]);
        $this->assertCount(1, $this->ledger, 'the same row, not a second one');
        $this->assertSame([[['lea'], [7]]], $this->roundCalls, 'a new period: new rounds');
        $this->assertSame('student', $this->members['lea']->getRole());
    }

    public function testAConcurrentInsertCountsAsDoneOutsideTheTransaction(): void {
        $this->insertFails = new \OCP\DB\Exception(\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION, 'learn_ntca_crs_usr_uq');
        $result = $this->service()->addAssignees(42, ['lea'], 'owner');

        $this->assertSame([], $result['added']);
        $this->assertCount(1, $result['already']);
        $this->assertSame([1, 0, 1], [$this->db->beginTransactionCalls, $this->db->commitCalls, $this->db->rollBackCalls], 'rolled back, not committed half');
        $this->assertSame([], $this->events);
    }

    public function testAnyOtherDatabaseErrorIsNotSwallowed(): void {
        $this->insertFails = new \OCP\DB\Exception(0, 'gone');
        $this->expectException(\OCP\DB\Exception::class);
        $this->service()->addAssignees(42, ['lea'], 'owner');
    }

    // --- publishing ------------------------------------------------------------------------

    public function testPublishingGivesThePeopleOfTheDraftAccessAndRounds(): void {
        $this->service()->addAssignees(42, ['lea', 'tom'], 'owner');
        $this->assertSame([], $this->members);
        $this->publish();

        // NoticeService::publish holds the lock and calls the *Locked variant
        $this->locked = true;
        $this->service()->reconcileLocked($this->course(), $this->notice);

        $this->assertSame(['lea', 'tom'], array_keys($this->members));
        $this->assertSame([[['lea'], [7]], [['tom'], [7]]], $this->roundCalls);
        $this->assertSame([self::NOW, self::NOW], [$this->ledger['lea']->getAssignedAt(), $this->ledger['tom']->getAssignedAt()], 'the periods keep their start');
    }

    public function testReconcileTwiceChangesNothingTheSecondTime(): void {
        $this->publish();
        $this->row('lea');
        $this->member('lea', 'student');
        $this->service()->reconcile($this->course());
        $this->service()->reconcile($this->course());
        $this->assertSame([], $this->events);
        $this->assertSame([], $this->deletedMembers);
    }

    public function testACoInstructorLeavesTheLedgerButKeepsTheInstructorRow(): void {
        $this->publish();
        $this->row('co');
        $this->member('co', 'instructor');
        $this->service()->reconcile($this->course());

        $this->assertSame(['instructor', self::NOW], [$this->ledger['co']->getLeftReason(), $this->ledger['co']->getLeftAt()]);
        $this->assertSame('instructor', $this->members['co']->getRole(), 'an instructor row is never touched');
        $this->assertSame([ComplianceEventTypes::NOTICE_UNASSIGNED], $this->eventNames());
    }

    // --- leaving ---------------------------------------------------------------------------

    public function testRemovingClosesThePeriodAndOnlyDeletesTheAccessRow(): void {
        $this->publish();
        $this->row('lea');
        $this->member('lea', 'student');
        $this->service()->removeAssignee(42, ReportPerson::memberRef('lea'), 'owner');

        $row = $this->ledger['lea'];
        $this->assertSame([self::NOW, 'removed', 100, false], [$row->getLeftAt(), $row->getLeftReason(), $row->getAssignedAt(), $row->getDirect()]);
        $this->assertSame(['lea'], $this->deletedMembers);
        $this->assertSame([], $this->db->issuedBuilders, 'no raw delete: doc_opens and doc_confirms stay');
        $this->assertSame([[ComplianceEventTypes::NOTICE_UNASSIGNED, 'lea', ['course_id' => 42, 'reason' => 'removed', 'detected_by' => 'action']]], $this->events);
    }

    public function testAnUnknownMemberRefIs404(): void {
        try {
            $this->service()->removeAssignee(42, 'nope', 'owner');
            $this->fail('expected not_found');
        } catch (NoticeException $e) {
            $this->assertSame(['not_found', 404], [$e->errorCode(), $e->status()]);
        }
    }

    public function testSomeoneAssignedThroughAGroupIsNotRemovedDirectly(): void {
        $this->row('lea', ['direct' => false]);
        try {
            $this->service()->removeAssignee(42, ReportPerson::memberRef('lea'), 'owner');
            $this->fail('expected assigned_via_group');
        } catch (NoticeException $e) {
            $this->assertSame(['assigned_via_group', 409], [$e->errorCode(), $e->status()]);
        }
        $this->assertNull($this->ledger['lea']->getLeftAt());
    }

    public function testTheMembersListClosesThePeriodToo(): void {
        $this->publish();
        $this->row('lea');
        $member = $this->member('lea', 'student');
        $this->service()->removeDirect($this->course(), $member);

        $this->assertSame([self::NOW, 'removed'], [$this->ledger['lea']->getLeftAt(), $this->ledger['lea']->getLeftReason()]);
        $this->assertSame(['lea'], $this->deletedMembers);
        $this->assertSame(1, $this->db->commitCalls);
        $this->assertSame([], $this->db->issuedBuilders, 'no raw delete (doc_opens stay)');
        $this->assertSame(1, $this->lockAcquired);
    }

    public function testAnAlreadyClosedPeriodKeepsItsDate(): void {
        $this->row('lea', ['left_at' => 500, 'left_reason' => 'group_left', 'direct' => false]);
        $member = $this->member('lea', 'student');
        $this->service()->removeDirect($this->course(), $member);

        $this->assertSame([500, 'group_left'], [$this->ledger['lea']->getLeftAt(), $this->ledger['lea']->getLeftReason()]);
        $this->assertSame(['lea'], $this->deletedMembers, 'the leftover access row goes');
        $this->assertSame([], $this->events);
    }

    public function testACoInstructorHasNoPeriod(): void {
        $member = $this->member('co', 'instructor');
        $this->service()->removeDirect($this->course(), $member);
        $this->assertSame(['co'], $this->deletedMembers);
        $this->assertSame([], $this->ledger);
        $this->assertSame([], $this->events);
    }

    public function testFailureRollsBackBoth(): void {
        $this->row('lea');
        $member = $this->member('lea', 'student');
        $service = $this->service();
        $this->events = [];
        // the audit write fails after the ledger update: nothing may stay half done
        $audit = new \ReflectionProperty(NoticeAssignmentService::class, 'auditService');
        $failing = $this->createMock(AuditService::class);
        $failing->method('logComplianceEvent')->willThrowException(new \RuntimeException('chain'));
        $audit->setValue($service, $failing);

        try {
            $service->removeDirect($this->course(), $member);
            $this->fail('must throw');
        } catch (\RuntimeException $e) {
            $this->assertSame('chain', $e->getMessage());
        }
        $this->assertSame([1, 0], [$this->db->rollBackCalls, $this->db->commitCalls]);
        $this->assertFalse($this->locked, 'the lock is released after a failure');
    }

    public function testListingNamesHowEachPersonIsAssigned(): void {
        $this->row('lea');
        $this->row('tom', ['id' => 4, 'direct' => false, 'left_at' => 300, 'left_reason' => 'removed', 'display_name' => 'tom@example.org']);
        $list = $this->service()->listAssignees(42, 'owner');

        $this->assertFalse($list['published']);
        $this->assertSame('Europe/Berlin', $list['timezone'], 'the dates are shown in the notice timezone');
        $this->assertSame([], $list['groups']);
        $this->assertSame([ReportPerson::memberRef('lea'), ReportPerson::memberRef('tom')], array_column($list['assignees'], 'member_ref'));
        $this->assertSame(['Lea Muster', ReportPerson::FALLBACK_NAME], array_column($list['assignees'], 'display_name'), 'never an e-mail address');
        $this->assertSame([['direct' => true, 'groups' => []], ['direct' => false, 'groups' => []]], array_column($list['assignees'], 'via'));
        $this->assertSame([null, 300], array_column($list['assignees'], 'left_at'));
    }
}
