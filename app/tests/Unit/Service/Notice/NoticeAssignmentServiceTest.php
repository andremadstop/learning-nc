<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeGroup;
use OCA\Learning\Db\NoticeGroupMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeVersion;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\ComplianceEventTypes;
use OCA\Learning\Service\CourseEnrollmentService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\GroupAccessPolicy;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDueService;
use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticeLock;
use OCA\Learning\Service\Notice\NoticeNotificationQueue;
use OCA\Learning\Service\ReportPerson;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Share\IManager as IShareManager;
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
    /** @var list<int|null> since when the access exists, as told to each createFor() (null = it was there) */
    private array $accessAt = [];
    /** createFor() fails (the database), like a publish that skips a person */
    private bool $roundsFail = false;
    private Notice $notice;
    private FakeDbConnection $db;
    private bool $locked = false;
    private int $lockAcquired = 0;
    private ?\Throwable $insertFails = null;
    private bool $mayEnrol = true;
    /** @var array<string, list<string>> gid => member uids (the directory) */
    private array $groups = [];
    /** @var array<string, NoticeGroup> gid => link of course 42 */
    private array $links = [];
    /** @var list<string> gids whose links were deleted */
    private array $unlinked = [];
    private int $cap = 5000;
    /** restricted enumeration: a non-admin may use only groups they are in */
    private bool $enumerationRestricted = false;
    /** @var list<array{string, int, int}> searchUsers calls: gid, limit, offset */
    private array $groupReads = [];
    private ?string $syncError = null;
    /** rounds createFor() reports as inserted (0 = the person had them all already) */
    private int $roundsInserted = 1;
    /** @var list<array{int, string, int}> bells noted: course, uid, open transactions at that moment */
    private array $noted = [];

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
        $this->groups = [];
        $this->links = [];
        $this->unlinked = [];
        $this->cap = 5000;
        $this->enumerationRestricted = false;
        $this->groupReads = [];
        $this->syncError = null;
        $this->roundsInserted = 1;
        $this->noted = [];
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
        $notices->method('setSyncError')->willReturnCallback(function (Notice $notice, ?string $error): void {
            $notice->setSyncError($error);
            $this->syncError = $error;
        });

        $dues = $this->createMock(NoticeDueService::class);
        $version = NoticeVersion::fromRow(['id' => 5, 'course_id' => 42, 'document_id' => 7, 'version_no' => 1, 'published_at' => 50]);
        $dues->method('currentVersions')->willReturn([7 => $version]);
        $dues->method('createFor')->willReturnCallback(function (Notice $notice, array $rows, array $versions, int $now, ?int $accessAt = null): int {
            if ($this->roundsFail) {
                throw new \RuntimeException('db down');
            }
            $this->accessAt[] = $accessAt;
            $this->assertNotNull($notice->getPublishedAt(), 'rounds only for a published notice');
            $this->roundCalls[] = [array_map(static fn (NoticeAssignment $a): string => (string)$a->getUserId(), $rows), array_keys($versions)];
            return $this->roundsInserted;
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

        $groupManager = $this->createMock(IGroupManager::class);
        $groupManager->method('get')->willReturnCallback(fn (string $gid): ?IGroup => isset($this->groups[$gid]) ? $this->group($gid) : null);
        $groupManager->method('getUserGroupIds')->willReturnCallback(function (IUser $user): array {
            $in = [];
            foreach ($this->groups as $gid => $uids) {
                if (in_array($user->getUID(), $uids, true)) {
                    $in[] = (string)$gid;
                }
            }
            return $in;
        });
        $groupManager->method('isAdmin')->willReturn(false);

        // the real rule (GroupAccessPolicy) over the instance's sharing settings
        $share = $this->createMock(IShareManager::class);
        $share->method('allowGroupSharing')->willReturn(true);
        $share->method('shareWithGroupMembersOnly')->willReturnCallback(fn (): bool => !$this->mayEnrol);
        $share->method('shareWithGroupMembersOnlyExcludeGroupsList')->willReturn([]);
        $share->method('allowEnumeration')->willReturnCallback(fn (): bool => !$this->enumerationRestricted);
        $share->method('limitEnumerationToGroups')->willReturn(false);
        $share->method('limitEnumerationToPhone')->willReturn(false);
        $policy = new GroupAccessPolicy($groupManager, $share, $users);

        $groupMapper = $this->createMock(NoticeGroupMapper::class);
        $groupMapper->method('findByCourse')->willReturnCallback(fn (): array => array_values($this->links));
        $groupMapper->method('findByGroup')->willReturnCallback(fn (string $gid): array => isset($this->links[$gid]) ? [$this->links[$gid]] : []);
        $groupMapper->method('insert')->willReturnCallback(function (NoticeGroup $link): NoticeGroup {
            $this->assertSame(0, $this->db->beginTransactionCalls - $this->db->commitCalls - $this->db->rollBackCalls, 'a link is inserted outside any transaction');
            $link->setId(500 + count($this->links));
            $this->links[(string)$link->getGroupId()] = $link;
            return $link;
        });
        $groupMapper->method('update')->willReturnCallback(function (NoticeGroup $link): NoticeGroup {
            $this->links[(string)$link->getGroupId()] = $link;
            return $link;
        });
        $groupMapper->method('delete')->willReturnCallback(function (NoticeGroup $link): NoticeGroup {
            unset($this->links[(string)$link->getGroupId()]);
            $this->unlinked[] = (string)$link->getGroupId();
            return $link;
        });
        $groupMapper->method('markGone')->willReturnCallback(function (string $gid, int $runs, int $now): int {
            if (!isset($this->links[$gid])) {
                return 0;
            }
            $this->links[$gid]->setMissingRuns(max($runs, $this->links[$gid]->getMissingRuns()));
            $this->links[$gid]->setMissingSince($this->links[$gid]->getMissingSince() ?? $now);
            return 1;
        });

        $config = $this->createMock(IAppConfig::class);
        $config->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default): int => $key === 'notice_max_group_members' ? $this->cap : $default);

        $courseMapper = $this->createMock(CourseMapper::class);
        $courseMapper->method('findById')->willReturnCallback(fn (): Course => $this->course());

        $queue = $this->createMock(NoticeNotificationQueue::class);
        $queue->method('assigned')->willReturnCallback(function (int $courseId, string $uid): void {
            $this->noted[] = [$courseId, $uid, $this->db->beginTransactionCalls - $this->db->commitCalls - $this->db->rollBackCalls];
        });

        return new NoticeAssignmentService(
            $memberMapper, $ledger, $this->db, $time, $notices, $dues, $this->lock(), $audit, $users, $courses, $enrollment,
            $this->createMock(LoggerInterface::class), $groupMapper, $groupManager, $policy, $config, $courseMapper, $queue,
        );
    }

    /** A group of the directory, read page by page (searchUsers with limit and offset). */
    private function group(string $gid): IGroup {
        $group = $this->createMock(IGroup::class);
        $group->method('getGID')->willReturn($gid);
        $group->method('getDisplayName')->willReturn('Team ' . $gid);
        $group->method('hideFromCollaboration')->willReturn(false);
        $group->method('count')->willReturnCallback(fn (): int => count($this->groups[$gid] ?? []));
        $group->method('getUsers')->willReturnCallback(function (): array {
            $this->fail('a group is read only bounded, through searchUsers()');
        });
        $group->method('searchUsers')->willReturnCallback(function (string $search, ?int $limit = null, ?int $offset = null) use ($gid): array {
            $this->assertNotNull($limit, 'never without a limit');
            $this->groupReads[] = [$gid, $limit, (int)$offset];
            return array_map(function (string $uid): IUser {
                $user = $this->createMock(IUser::class);
                $user->method('getUID')->willReturn($uid);
                return $user;
            }, array_slice($this->groups[$gid] ?? [], (int)$offset, $limit));
        });
        return $group;
    }

    /** A group linked to the notice (as addAssignees stores it). */
    private function link(string $gid, array $fields = []): NoticeGroup {
        $link = NoticeGroup::fromRow($fields + [
            'id' => 600 + count($this->links), 'course_id' => 42, 'group_id' => $gid, 'linked_by' => 'owner',
            'linked_at' => 100, 'missing_since' => null, 'missing_runs' => 0, 'unlink_requested_at' => null,
        ]);
        $this->links[$gid] = $link;
        return $link;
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

    /** Their deadline starts with the access, not with the publication they missed. */
    public function testARepairThatGivesTheAccessStartsTheRoundsNow(): void {
        $this->publish();
        $this->row('lea');
        $this->service()->reconcile($this->course());
        $this->assertSame([self::NOW], $this->accessAt);
    }

    public function testCompletingSomeoneWhoHasAccessDoesNotMoveTheStart(): void {
        $this->publish();
        $this->row('lea');
        $this->member('lea', 'student');
        $this->service()->reconcile($this->course());
        $this->assertSame([null], $this->accessAt);
    }

    /** Without the access row a person sees nothing: the overview names them, the next run tries again. */
    public function testWhoStillHasNoAccessIsNamedUntilARunGivesIt(): void {
        $this->row('lea');
        $this->row('tom', ['id' => 4, 'direct' => false, 'left_at' => 150]);
        $this->assertSame([], $this->service()->pendingAccess($this->notice), 'nobody has access to a draft yet');
        $this->assertSame([false, false], array_column($this->service()->listAssignees(42, 'owner')['assignees'], 'access_pending'));

        $this->publish();
        $this->roundsFail = true;
        $this->service()->reconcile($this->course());
        $this->assertSame(1, $this->db->rollBackCalls);
        $this->members = []; // the rollback
        $this->assertSame(['lea'], $this->service()->pendingAccess($this->notice), 'who left waits for nothing');
        $this->assertSame([true, false], array_column($this->service()->listAssignees(42, 'owner')['assignees'], 'access_pending'));

        $this->roundsFail = false;
        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);
        $this->assertSame([], $this->service()->pendingAccess($this->notice));
        $this->assertSame([self::NOW], $this->accessAt);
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

    // --- notifications (WP5) ------------------------------------------------------------------

    public function testAnAssignmentOfAPublishedNoticeNotesTheBellAfterItsCommit(): void {
        $this->publish();
        $this->service()->addAssignees(42, ['lea'], 'owner');
        $this->assertSame([[42, 'lea', 0]], $this->noted, 'noted once, with no transaction open');
    }

    public function testADraftNotesNoBell(): void {
        $this->service()->addAssignees(42, ['lea'], 'owner');
        $this->assertSame([], $this->noted);
    }

    public function testPublishingNotesTheBellOfEveryoneAssignedToTheDraft(): void {
        $this->service()->addAssignees(42, ['lea', 'tom'], 'owner');
        $this->publish();
        $this->locked = true;
        $this->service()->reconcileLocked($this->course(), $this->notice);
        $this->assertSame([[42, 'lea', 0], [42, 'tom', 0]], $this->noted);
    }

    /** The sync job completes every open period on every run: without a new round, no bell. */
    public function testARunThatCreatesNoRoundNotesNoBell(): void {
        $this->publish();
        $this->row('lea');
        $this->member('lea', 'student');
        $this->roundsInserted = 0;
        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);
        $this->assertNotSame([], $this->roundCalls, 'the period was completed');
        $this->assertSame([], $this->noted);
    }

    public function testAPeriodThatWasNotOpenedNotesNoBell(): void {
        $this->publish();
        $this->insertFails = new \OCP\DB\Exception(\OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION, 'learn_ntca_crs_usr_uq');
        $this->service()->addAssignees(42, ['lea'], 'owner');
        $this->assertSame([], $this->noted);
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

    // --- groups (WP4) ----------------------------------------------------------------------

    /** @return array<string, array{?int, ?string, ?bool}> uid => [left_at, left_reason, direct] */
    private function ledgerState(): array {
        $state = [];
        foreach ($this->ledger as $uid => $row) {
            $state[$uid] = [$row->getLeftAt(), $row->getLeftReason(), $row->getDirect()];
        }
        ksort($state);
        return $state;
    }

    public function testLinkingAGroupAssignsItsMembersWithAccessAndARoundFromNow(): void {
        $this->publish();
        $this->groups['staff'] = ['lea', 'tom', 'owner'];
        $result = $this->service()->addAssignees(42, [], 'owner', ['Staff ', 'staff']);

        $this->assertSame([['group_id' => 'staff', 'display_name' => 'Team staff']], $result['groups_linked']);
        $this->assertSame(['Staff'], $result['groups_unavailable'], 'ids are compared exactly, never guessed');
        $this->assertSame(2, $result['group_members_added']);
        $this->assertSame(['owner', 'owner'], [$this->links['staff']->getLinkedBy(), $this->course()->getInstructorId()]);
        $this->assertSame(['lea' => [null, null, false], 'tom' => [null, null, false]], $this->ledgerState(), 'the owner is not assigned');
        $this->assertSame([self::NOW, self::NOW], [$this->ledger['lea']->getAssignedAt(), $this->ledger['tom']->getAssignedAt()]);
        $this->assertSame(['lea', 'tom'], array_keys($this->members), 'access rows');
        $this->assertSame([[['lea'], [7]], [['tom'], [7]]], $this->roundCalls, 'a round each, starting now');
        $this->assertSame(['course_id' => 42, 'via' => 'group', 'detected_by' => 'action'], $this->events[0][2], 'no group id in the chain');
        $this->assertSame(1, $this->lockAcquired, 'linking and reconciling under one lock');
    }

    public function testJoiningAGroupThroughTheEventAssignsThePersonNow(): void {
        $this->publish();
        $this->link('staff');
        $this->groups['staff'] = ['lea'];
        $this->service()->onGroupMembershipChanged('staff', 'lea');

        $this->assertSame(['lea' => [null, null, false]], $this->ledgerState());
        $this->assertSame(['event', self::NOW], [$this->ledger['lea']->getDetectedBy(), $this->ledger['lea']->getAssignedAt()]);
        $this->assertSame('student', $this->members['lea']->getRole());
        $this->assertSame([[['lea'], [7]]], $this->roundCalls);
    }

    public function testLeavingTheGroupClosesThePeriodAndOnlyDeletesTheAccessRow(): void {
        $this->publish();
        $this->link('staff');
        $this->groups['staff'] = ['tom'];
        $this->row('lea', ['direct' => false]);
        $this->member('lea', 'student');
        $this->service()->onGroupMembershipChanged('staff', 'lea');

        $this->assertSame([self::NOW, 'group_left', false], $this->ledgerState()['lea']);
        $this->assertSame(['lea'], $this->deletedMembers);
        $this->assertSame([], $this->db->issuedBuilders, 'no raw delete: doc_opens and doc_confirms stay');
        $this->assertSame([[ComplianceEventTypes::NOTICE_UNASSIGNED, 'lea', ['course_id' => 42, 'reason' => 'group_left', 'detected_by' => 'event']]], $this->events);
        $this->assertSame('event', $this->ledger['lea']->getDetectedBy(), 'the ledger says how the leaving was found');
    }

    public function testDirectAndGroupStaysUntilBothReasonsAreGone(): void {
        $this->publish();
        $this->link('staff');
        $this->groups['staff'] = ['lea'];
        $this->row('lea', ['direct' => true]);
        $this->member('lea', 'student');

        // the direct reason goes first: still assigned through the group
        $this->service()->removeAssignee(42, ReportPerson::memberRef('lea'), 'owner');
        $this->assertSame([null, null, false], $this->ledgerState()['lea']);
        $this->assertSame([], $this->deletedMembers);
        // then the group: gone
        $this->groups['staff'] = [];
        $this->service()->reconcile($this->course());
        $this->assertSame([self::NOW, 'group_left', false], $this->ledgerState()['lea']);
    }

    public function testGroupAndDirectStaysUntilBothReasonsAreGone(): void {
        $this->publish();
        $this->link('staff');
        $this->groups['staff'] = [];
        $this->row('lea', ['direct' => true]);
        $this->member('lea', 'student');

        // the group reason goes first (she left the group): still assigned directly
        $this->service()->reconcile($this->course());
        $this->service()->onGroupMembershipChanged('staff', 'lea');
        $this->assertSame([null, null, true], $this->ledgerState()['lea']);
        // then the direct one: gone
        $this->service()->removeAssignee(42, ReportPerson::memberRef('lea'), 'owner');
        $this->assertSame([self::NOW, 'removed', false], $this->ledgerState()['lea']);
    }

    public function testSomeoneOnlyInAGroupNamesTheGroupWhenRemovedDirectly(): void {
        $this->link('staff');
        $this->groups['staff'] = ['lea'];
        $this->row('lea', ['direct' => false]);
        try {
            $this->service()->removeAssignee(42, ReportPerson::memberRef('lea'), 'owner');
            $this->fail('expected assigned_via_group');
        } catch (NoticeException $e) {
            $this->assertSame(['assigned_via_group', 409, ['groups' => ['staff']]], [$e->errorCode(), $e->status(), $e->details()]);
        }
        $this->assertSame([null, null, false], $this->ledgerState()['lea']);
    }

    public function testTheMembersListCannotRemoveSomeoneAssignedThroughAGroup(): void {
        $this->publish();
        $this->link('staff');
        $this->groups['staff'] = ['lea'];
        $this->row('lea', ['direct' => false]);
        $member = $this->member('lea', 'student');
        try {
            $this->service()->removeDirect($this->course(), $member);
            $this->fail('expected assigned_via_group');
        } catch (NoticeException $e) {
            $this->assertSame('assigned_via_group', $e->errorCode());
        }
        $this->assertSame([], $this->deletedMembers, 'otherwise the next sync would open a new period at once');
    }

    public function testRejoiningReopensTheSameRow(): void {
        $this->publish();
        $this->link('staff');
        $this->groups['staff'] = ['lea'];
        $this->row('lea', ['direct' => false, 'left_at' => 150, 'left_reason' => 'group_left']);
        $this->service()->onGroupMembershipChanged('staff', 'lea');

        $row = $this->ledger['lea'];
        $this->assertSame([3, 100, self::NOW, null, null, false], [$row->getId(), $row->getFirstAssignedAt(), $row->getAssignedAt(), $row->getLeftAt(), $row->getLeftReason(), $row->getDirect()]);
        $this->assertCount(1, $this->ledger);
        $this->assertSame([[['lea'], [7]]], $this->roundCalls, 'a new period: new rounds');
    }

    public function testAMissingGroupRemovesNobodyOnTheFirstJobRunAndMarksThemLeftOnTheSecond(): void {
        $this->publish();
        $this->link('staff'); // the directory does not answer for it
        $this->row('lea', ['direct' => false]);
        $this->member('lea', 'student');

        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);
        $this->assertSame([null, null, false], $this->ledgerState()['lea'], 'first run: nobody is removed');
        $this->assertSame([1, self::NOW], [$this->links['staff']->getMissingRuns(), $this->links['staff']->getMissingSince()]);
        $this->assertSame([], $this->events);

        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);
        $this->assertSame([self::NOW, 'group_deleted', false], $this->ledgerState()['lea'], 'second run in a row: gone');
        $this->assertSame(['staff'], $this->unlinked, 'and so is the link');
        $this->assertSame(['lea'], $this->deletedMembers);
    }

    public function testAGoneGroupWaitsWhileAnotherDoesNotAnswerAndItsPeopleStillLeaveAsDeleted(): void {
        $this->publish();
        $this->link('staff', ['missing_runs' => 2, 'missing_since' => 90]); // gone
        $this->link('board');                                                 // does not answer (first run)
        $this->row('lea', ['direct' => false]);
        $this->member('lea', 'student');

        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);
        $this->assertSame([null, null, false], $this->ledgerState()['lea'], 'nobody leaves while a group does not answer');
        $this->assertSame([], $this->unlinked, 'the gone link stays until then');

        $this->groups['board'] = ['tom']; // board answers again; lea is in none of them
        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);
        $this->assertSame([self::NOW, 'group_deleted', false], $this->ledgerState()['lea'], 'still the reason of the deleted group');
        $this->assertSame(['staff'], $this->unlinked);
    }

    public function testOnlyTheJobCountsTheRunsOfAMissingGroup(): void {
        $this->publish();
        $this->link('staff');
        $this->row('lea', ['direct' => false]);
        // "sync now" clicked again and again, and a group event: never closer to "gone"
        for ($i = 0; $i < 3; $i++) {
            $this->service()->reconcile($this->course());
        }
        $this->service()->onGroupMembershipChanged('staff', 'lea');
        $this->assertSame([0, null], [$this->links['staff']->getMissingRuns(), $this->links['staff']->getMissingSince()]);
        $this->assertSame([null, null, false], $this->ledgerState()['lea']);
    }

    public function testAGroupThatAnswersAgainStartsCountingAfresh(): void {
        $this->publish();
        $this->link('staff', ['missing_runs' => 1, 'missing_since' => 90]);
        $this->groups['staff'] = ['lea'];
        $this->row('lea', ['direct' => false]);
        $this->member('lea', 'student');
        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);
        $this->assertSame([0, null], [$this->links['staff']->getMissingRuns(), $this->links['staff']->getMissingSince()]);
        $this->assertSame([null, null, false], $this->ledgerState()['lea']);
    }

    public function testADeletedGroupsMembersLeaveAtOnce(): void {
        $this->publish();
        $this->link('staff');
        $this->link('board');
        $this->groups['board'] = ['tom'];
        $this->row('lea', ['direct' => false]);
        $this->row('tom', ['id' => 4, 'direct' => false]);
        $this->service()->onGroupDeleted('staff');

        $this->assertSame([self::NOW, 'group_deleted', false], $this->ledgerState()['lea']);
        $this->assertSame([null, null, false], $this->ledgerState()['tom'], 'still in another linked group');
        $this->assertSame(['staff'], $this->unlinked);
    }

    public function testAnAnnouncedDeletionWinsOverAGroupManagerThatStillAnswers(): void {
        $this->publish();
        $this->link('staff');
        $this->groups['staff'] = ['lea']; // a cached group object, still resolvable in this request
        $this->row('lea', ['direct' => false]);
        $this->service()->reconcileLocked($this->course(), $this->notice, 'event', ['staff']);

        $this->assertSame([self::NOW, 'group_deleted', false], $this->ledgerState()['lea']);
        $this->assertSame(['staff'], $this->unlinked, 'the link goes');
    }

    public function testAGroupDeletedWhileTheNoticeIsBusyIsClosedByTheNextRun(): void {
        $this->publish();
        $this->link('staff');
        $this->row('lea', ['direct' => false]);
        $this->locked = true; // somebody else holds the notice
        $this->service()->onGroupDeleted('staff');
        $this->assertSame([null, null, false], $this->ledgerState()['lea'], 'not now');
        $this->assertSame(2, $this->links['staff']->getMissingRuns(), 'but marked gone without the lock');

        $this->locked = false;
        $this->service()->reconcile($this->course()); // any run, also "sync now"
        $this->assertSame([self::NOW, 'group_deleted', false], $this->ledgerState()['lea']);
    }

    public function testUnlinkingAGroupLetsItsMembersLeave(): void {
        $this->publish();
        $this->link('staff');
        $this->link('board');
        $this->groups['staff'] = ['lea', 'tom', 'ida'];
        $this->groups['board'] = ['tom'];
        $this->row('lea', ['direct' => false]);
        $this->row('tom', ['id' => 4, 'direct' => false]);
        $this->row('ida', ['id' => 5, 'direct' => true]);
        $result = $this->service()->unlinkGroup(42, 'staff', 'owner');

        $this->assertSame(['opened' => 0, 'closed' => 1, 'pending' => false], $result);
        $this->assertSame([self::NOW, 'group_unlinked', false], $this->ledgerState()['lea']);
        $this->assertSame([null, null, false], $this->ledgerState()['tom'], 'still in board');
        $this->assertSame([null, null, true], $this->ledgerState()['ida'], 'still assigned directly');
        $this->assertSame(['staff'], $this->unlinked);
    }

    public function testUnlinkingAGroupThatIsNotLinkedIs404(): void {
        try {
            $this->service()->unlinkGroup(42, 'staff', 'owner');
            $this->fail('expected not_found');
        } catch (NoticeException $e) {
            $this->assertSame(['not_found', 404], [$e->errorCode(), $e->status()]);
        }
    }

    public function testUnlinkingAGroupTheDirectoryDoesNotAnswerForLetsItsPeopleLeaveAsUnlinked(): void {
        $this->publish();
        $this->link('staff'); // the chip "nicht erreichbar" with its unlink button
        $this->link('board');
        $this->groups['board'] = ['tom'];
        $this->row('lea', ['direct' => false]);
        $this->row('tom', ['id' => 4, 'direct' => false]);
        $this->row('ida', ['id' => 5, 'direct' => true]);
        $result = $this->service()->unlinkGroup(42, 'staff', 'owner');

        $this->assertSame(['opened' => 0, 'closed' => 1, 'pending' => false], $result);
        $this->assertSame([self::NOW, 'group_unlinked', false], $this->ledgerState()['lea'], 'unlinked, not "left the group"');
        $this->assertSame([null, null, false], $this->ledgerState()['tom']);
        $this->assertSame([null, null, true], $this->ledgerState()['ida']);
        $this->assertSame([[ComplianceEventTypes::NOTICE_UNASSIGNED, 'lea', ['course_id' => 42, 'reason' => 'group_unlinked', 'detected_by' => 'action']]], $this->events);
        $this->assertSame(['staff'], $this->unlinked);
    }

    public function testUnlinkingAGroupAboveTheLimitLetsItsPeopleLeaveAsUnlinked(): void {
        $this->publish();
        $this->cap = 3;
        $this->link('huge');
        $this->groups['huge'] = ['a', 'b', 'c', 'd', 'lea'];
        $this->row('lea', ['direct' => false]);
        $this->syncError = 'group_too_large';
        $this->notice->setSyncError('group_too_large');
        $this->service()->unlinkGroup(42, 'huge', 'owner');

        $this->assertSame([self::NOW, 'group_unlinked', false], $this->ledgerState()['lea']);
        $this->assertNull($this->syncError, 'the notice syncs again');
        $this->assertSame(['huge'], $this->unlinked);
    }

    public function testAnUnlinkWaitsWhileAnotherGroupDoesNotAnswerAndKeepsItsReason(): void {
        $this->publish();
        $this->link('staff');
        $this->link('board'); // does not answer
        $this->groups['staff'] = ['lea'];
        $this->row('lea', ['direct' => false]);
        $this->member('lea', 'student');

        $result = $this->service()->unlinkGroup(42, 'staff', 'owner');
        $this->assertSame(['opened' => 0, 'closed' => 0, 'pending' => true], $result);
        $this->assertSame([], $this->unlinked, 'the link stays, marked, while nobody can leave');
        $this->assertSame(self::NOW, $this->links['staff']->getUnlinkRequestedAt());
        $this->assertSame([null, null, false], $this->ledgerState()['lea']);
        $this->assertSame([], $this->events);

        // a group event meanwhile neither closes her as "group_left" nor follows the marked link
        $this->service()->onGroupMembershipChanged('staff', 'lea');
        $this->assertSame([null, null, false], $this->ledgerState()['lea']);
        $this->groups['staff'][] = 'newbie';
        $this->service()->onGroupMembershipChanged('staff', 'newbie');
        $this->assertArrayNotHasKey('newbie', $this->ledger, 'an unlinked group assigns nobody');

        // the other group answers again: the run that can close people gives the unlink's reason
        $this->groups['board'] = ['tom'];
        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);
        $this->assertSame([self::NOW, 'group_unlinked', false], $this->ledgerState()['lea']);
        $this->assertSame(['staff'], $this->unlinked);
        $this->assertContains([ComplianceEventTypes::NOTICE_UNASSIGNED, 'lea', ['course_id' => 42, 'reason' => 'group_unlinked', 'detected_by' => 'job']], $this->events);
    }

    public function testAnUnlinkWaitsWhileAnotherGroupIsAboveTheLimit(): void {
        $this->publish();
        $this->cap = 3;
        $this->link('staff');
        $this->link('huge');
        $this->groups['staff'] = ['lea'];
        $this->groups['huge'] = ['a', 'b', 'c', 'd'];
        $this->row('lea', ['direct' => false]);

        $this->assertTrue($this->service()->unlinkGroup(42, 'staff', 'owner')['pending']);
        $this->assertSame([], $this->unlinked);
        $this->assertSame([null, null, false], $this->ledgerState()['lea']);
        $this->assertSame('group_too_large', $this->syncError);

        $this->groups['huge'] = ['a'];
        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);
        $this->assertSame([self::NOW, 'group_unlinked', false], $this->ledgerState()['lea']);
        $this->assertSame(['staff'], $this->unlinked);
    }

    public function testTwoGroupsAboveTheLimitCanBothBeUnlinked(): void {
        $this->publish();
        $this->cap = 3;
        $this->link('huge1');
        $this->link('huge2');
        $this->groups['huge1'] = ['a', 'b', 'c', 'lea'];
        $this->groups['huge2'] = ['d', 'e', 'f', 'tom'];
        $this->row('lea', ['direct' => false]);
        $this->row('tom', ['id' => 4, 'direct' => false]);
        $this->row('ida', ['id' => 5, 'direct' => true]);

        $this->assertTrue($this->service()->unlinkGroup(42, 'huge1', 'owner')['pending'], 'huge2 still blocks');
        $result = $this->service()->unlinkGroup(42, 'huge2', 'owner');

        $this->assertSame(['opened' => 0, 'closed' => 2, 'pending' => false], $result, 'no deadlock: the second unlink frees both');
        $this->assertSame([self::NOW, 'group_unlinked', false], $this->ledgerState()['lea']);
        $this->assertSame([self::NOW, 'group_unlinked', false], $this->ledgerState()['tom']);
        $this->assertSame([null, null, true], $this->ledgerState()['ida']);
        $this->assertNull($this->syncError);
        $this->assertSame([], $this->links);
    }

    public function testLinkingAGroupAgainCancelsItsWaitingUnlink(): void {
        $this->publish();
        $this->link('staff', ['unlink_requested_at' => 150]);
        $this->link('board'); // does not answer
        $this->groups['staff'] = ['lea'];
        $this->row('lea', ['direct' => false]);
        $result = $this->service()->addAssignees(42, [], 'owner', ['staff']);

        $this->assertSame([['group_id' => 'staff', 'display_name' => 'Team staff']], $result['groups_linked']);
        $this->assertNull($this->links['staff']->getUnlinkRequestedAt());
        $this->groups['board'] = [];
        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);
        $this->assertSame([null, null, false], $this->ledgerState()['lea'], 'still assigned through staff');
        $this->assertSame([], $this->unlinked);
    }

    public function testAWaitingUnlinkIsShownAndExplainsNobody(): void {
        $this->link('staff', ['unlink_requested_at' => 150]);
        $this->groups['staff'] = ['lea'];
        $this->row('lea', ['direct' => false]);
        $list = $this->service()->listAssignees(42, 'owner');

        $this->assertTrue($list['groups'][0]['unlink_pending']);
        $this->assertSame([], $list['assignees'][0]['via']['groups']);
    }

    public function testAGroupCreatedAgainUnderTheIdOfADeletedOneIsNotFollowed(): void {
        $this->publish();
        $this->link('staff', ['missing_runs' => 2, 'missing_since' => 90]); // its deletion was announced
        $this->groups['staff'] = ['newbie'];                                // a new group, same id
        $this->row('lea', ['direct' => false]);
        $this->member('lea', 'student');

        // the event path: the new group's member is not assigned through the old link
        $this->service()->onGroupMembershipChanged('staff', 'newbie');
        $this->assertArrayNotHasKey('newbie', $this->ledger);
        $this->assertSame([null, null, false], $this->ledgerState()['lea'], 'the fast path leaves the reason to the full run');

        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);
        $this->assertSame([self::NOW, 'group_deleted', false], $this->ledgerState()['lea'], 'deleted, not "left the group"');
        $this->assertArrayNotHasKey('newbie', $this->ledger, 'nobody of the new group is assigned');
        $this->assertSame(['staff'], $this->unlinked);
    }

    public function testTheEventPathChecksTheLimitOfTheGroupBeforeAssigning(): void {
        $this->publish();
        $this->cap = 3;
        $this->link('staff');
        $this->groups['staff'] = ['a', 'b', 'c', 'lea']; // grew above the limit since the last run
        $this->service()->onGroupMembershipChanged('staff', 'lea');

        $this->assertArrayNotHasKey('lea', $this->ledger, 'above the limit: no write');
        $this->assertSame([], $this->events);
        $this->assertSame('group_too_large', $this->syncError);
    }

    public function testATooLargeGroupBlocksTheNoticeWithoutWritingAnything(): void {
        $this->publish();
        $this->cap = 3;
        $this->link('staff');
        $this->link('huge');
        $this->groups['staff'] = ['lea'];
        $this->groups['huge'] = ['a', 'b', 'c', 'd', 'e', 'f', 'g'];
        $this->row('tom', ['direct' => false]); // in no group any more
        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);

        $this->assertSame('group_too_large', $this->syncError);
        $this->assertSame(['tom' => [null, null, false]], $this->ledgerState(), 'nobody added, nobody removed');
        $this->assertSame([], $this->events);
        $this->assertSame([['huge', 500, 0]], array_values(array_filter($this->groupReads, static fn (array $r): bool => $r[0] === 'huge')), 'one page told it all');

        // the event path leaves a blocked notice alone too
        $this->groups['staff'][] = 'ida';
        $this->service()->onGroupMembershipChanged('staff', 'ida');
        $this->assertArrayNotHasKey('ida', $this->ledger);

        // smaller again: the flag goes, people are synced
        $this->groups['huge'] = ['a'];
        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);
        $this->assertNull($this->syncError);
        $this->assertSame([self::NOW, 'group_left', false], $this->ledgerState()['tom']);
        $this->assertSame([null, null, false], $this->ledgerState()['lea']);
    }

    public function testAGroupTheActorMayNotUseIsRefused(): void {
        $this->enumerationRestricted = true; // non-admins may use only their own groups
        $this->groups['board'] = ['lea'];
        $this->groups['own'] = ['owner', 'tom'];
        $result = $this->service()->addAssignees(42, [], 'owner', ['board', 'own']);

        $this->assertSame(['board'], $result['groups_unavailable']);
        $this->assertSame(['own'], array_keys($this->links));
        $this->assertArrayNotHasKey('lea', $this->ledger);
    }

    public function testReconcilingTwiceChangesNothingTheSecondTime(): void {
        $this->publish();
        $this->link('staff');
        $this->groups['staff'] = ['lea', 'tom'];
        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);
        $events = count($this->events);
        $rows = $this->ledgerState();
        $this->service()->reconcile($this->course(), NoticeAssignmentService::DETECTED_JOB);
        $this->assertSame($events, count($this->events));
        $this->assertSame($rows, $this->ledgerState());
        $this->assertSame([], $this->deletedMembers);
    }

    public function testABusyNoticeIsLeftToTheJobWithoutAnError(): void {
        $this->publish();
        $this->link('staff');
        $this->groups['staff'] = ['lea'];
        $this->locked = true;
        $this->service()->onGroupMembershipChanged('staff', 'lea');
        $this->assertSame([], $this->ledger);
    }

    public function testAGroupMemberWhoBecomesCoInstructorLeaves(): void {
        $this->publish();
        $this->link('staff');
        $this->groups['staff'] = ['lea'];
        $this->row('lea', ['direct' => false]);
        $this->member('lea', 'instructor');
        $this->service()->reconcile($this->course());
        $this->assertSame([self::NOW, 'instructor', false], $this->ledgerState()['lea']);
        $this->assertSame('instructor', $this->members['lea']->getRole());
    }

    public function testACoInstructorRemovedWhileInALinkedGroupIsAssignedThroughIt(): void {
        $this->publish();
        $this->link('staff');
        $this->groups['staff'] = ['lea'];
        $this->row('lea', ['direct' => false, 'left_at' => 150, 'left_reason' => 'instructor']);
        $member = $this->member('lea', 'instructor');
        $this->service()->removeDirect($this->course(), $member);

        $this->assertSame([null, null, false], $this->ledgerState()['lea'], 'a new period through the group');
        $this->assertSame(['action', self::NOW], [$this->ledger['lea']->getDetectedBy(), $this->ledger['lea']->getAssignedAt()]);
        $this->assertSame('student', $this->members['lea']->getRole(), 'the instructor row went, a learner row came');
        $this->assertSame([[['lea'], [7]]], $this->roundCalls);
        $this->assertSame(1, $this->lockAcquired, 'one lock for both steps');
    }

    public function testListingNamesTheGroupsOfEachPerson(): void {
        $this->link('staff');
        $this->link('gone', ['missing_runs' => 1, 'missing_since' => 90]);
        $this->groups['staff'] = ['lea'];
        $this->row('lea', ['direct' => true]);
        $list = $this->service()->listAssignees(42, 'owner');

        $this->assertSame(['direct' => true, 'groups' => ['staff']], $list['assignees'][0]['via']);
        $this->assertSame(
            [['staff', 'Team staff', true, 1, null], ['gone', 'gone', false, null, 90]],
            array_map(static fn (array $g): array => [$g['group_id'], $g['display_name'], $g['available'], $g['member_count'], $g['missing_since']], $list['groups']),
        );
    }
}
