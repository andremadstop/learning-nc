<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\CoursePoolMapper;
use OCA\Learning\Db\CurriculumScopeMapper;
use OCA\Learning\Db\Notice;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\FeedService;
use OCA\Learning\Service\Notice\CourseTypeException;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeService;
use OCA\Learning\Service\RoleService;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\XpService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCP\Files\Folder;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Course type "notice" in CourseService: what create() sets up, that the type never changes
 * afterwards, how a member leaves, and that deleting the course takes the notice tables along.
 */
#[AllowMockObjectsWithoutExpectations]
class CourseServiceNoticeTest extends TestCase {
    private CourseMapper $courseMapper;
    private CourseMemberMapper $memberMapper;
    private NoticeService $notices;
    private NoticeDocumentService $documents;
    private NoticeAssignmentService $assignments;
    private FakeDbConnection $db;
    private CourseService $service;
    /** @var list<Course> */
    private array $inserted = [];

    protected function setUp(): void {
        $this->courseMapper = $this->createMock(CourseMapper::class);
        $this->courseMapper->method('insert')->willReturnCallback(function (Course $c): Course {
            $c->setId(42);
            $this->inserted[] = $c;
            return $c;
        });
        $this->memberMapper = $this->createMock(CourseMemberMapper::class);
        $roles = $this->createMock(RoleService::class);
        $roles->method('isInstructor')->willReturn(true);
        $this->db = new FakeDbConnection();
        $this->service = new CourseService(
            $this->courseMapper,
            $this->createMock(CoursePoolMapper::class),
            $this->memberMapper,
            $roles,
            $this->db,
            $this->createMock(IGroupManager::class),
            $this->createMock(IUserManager::class),
            $this->createMock(XpService::class),
            $this->createMock(BadgeService::class),
            $this->createMock(StreakService::class),
            $this->createMock(CurriculumScopeMapper::class),
            $this->createMock(FeedService::class),
        );
        $this->notices = $this->createMock(NoticeService::class);
        $this->notices->method('createFor')->willReturn(new Notice());
        $this->documents = $this->createMock(NoticeDocumentService::class);
        $this->documents->method('ensureFolder')->willReturn($this->createMock(Folder::class));
        $this->assignments = $this->createMock(NoticeAssignmentService::class);
        $this->service->useNoticeServices($this->notices, $this->documents, $this->assignments);
    }

    public function testNoticeIsCreatedWithItsFixedDefaultsRowAndFolder(): void {
        $this->notices->expects($this->once())->method('createFor')
            ->with($this->callback(fn (Course $c): bool => $c->getId() === 42), 10);
        $this->documents->expects($this->once())->method('ensureFolder')
            ->with($this->callback(fn (Course $c): bool => $c->getId() === 42));

        $course = $this->service->create('Hausordnung', null, null, 'owner', 'notice');

        $this->assertSame('notice', $course->getCourseType());
        $this->assertFalse($course->getCertEnabled());
        $this->assertFalse($course->getVideoGateEnabled());
        $this->assertFalse($course->getReconfirmPerCycle());
        $this->assertTrue($course->getOpenBeforeConfirm());
        $modes = json_decode((string)$course->getModeConfig(), true);
        $this->assertNotEmpty($modes);
        $this->assertSame([], array_keys(array_filter($modes)), 'every mode is off');
        $this->assertNull($course->getExamAttemptLimit(), 'no exam limit on a notice');
        $this->assertSame('notice', $course->jsonSerialize()['course_type']);
        // course row and notice row in one transaction (the folder follows after the commit)
        $this->assertSame(1, $this->db->beginTransactionCalls);
        $this->assertSame(1, $this->db->commitCalls);
        $this->assertSame(0, $this->db->rollBackCalls);
    }

    public function testNoticeKeepsTheDeadlineItWasCreatedWith(): void {
        $this->notices->expects($this->once())->method('createFor')->with($this->anything(), 30);
        $this->service->create('Hausordnung', null, null, 'owner', 'notice', 30);
    }

    public function testInvalidDeadlineCreatesNothing(): void {
        $this->courseMapper->expects($this->never())->method('insert');
        $this->expectException(\InvalidArgumentException::class);
        $this->service->create('Hausordnung', null, null, 'owner', 'notice', 366);
    }

    public function testNoticeWithACourseGroupCreatesNothing(): void {
        $this->courseMapper->expects($this->never())->method('insert');
        $this->expectException(CourseTypeException::class);
        $this->service->create('Hausordnung', null, 'staff', 'owner', 'notice');
    }

    public function testFailedFolderRemovesTheCommittedCourseAgain(): void {
        $documents = $this->createMock(NoticeDocumentService::class);
        $documents->method('ensureFolder')->willThrowException(new \RuntimeException('no home'));
        $this->service->useNoticeServices(null, $documents);
        $this->courseMapper->expects($this->once())->method('delete')
            ->with($this->callback(fn (Course $c): bool => $c->getId() === 42));

        try {
            $this->service->create('Hausordnung', null, null, 'owner', 'notice');
            $this->fail('the creation must fail');
        } catch (\RuntimeException $e) {
            $this->assertSame('no home', $e->getMessage());
        }
        // first transaction: course + notice row, committed before the files layer runs;
        // second: the compensation removes both rows again
        $this->assertSame(2, $this->db->beginTransactionCalls);
        $this->assertSame(2, $this->db->commitCalls);
        $this->assertSame(0, $this->db->rollBackCalls);
        $deletes = array_values(array_filter($this->db->issuedBuilders, static fn ($qb): bool => $qb->operation === 'delete'));
        $this->assertCount(1, $deletes);
        $this->assertSame('learning_notices', $deletes[0]->table);
        $this->assertSame(42, $deletes[0]->namedParameters[0]['value']);
    }

    public function testFolderIsMadeOnlyAfterTheCommit(): void {
        $documents = $this->createMock(NoticeDocumentService::class);
        $documents->expects($this->once())->method('ensureFolder')->willReturnCallback(function (): Folder {
            $this->assertSame(1, $this->db->commitCalls, 'the files layer must not run inside the course transaction');
            $this->assertFalse($this->db->inTransaction());
            return $this->createMock(Folder::class);
        });
        $this->service->useNoticeServices(null, $documents);

        $this->service->create('Hausordnung', null, null, 'owner', 'notice');
    }

    public function testFailedSettingsRowRollsBackBeforeAFolderExists(): void {
        $notices = $this->createMock(NoticeService::class);
        $notices->method('createFor')->willThrowException(new \RuntimeException('db'));
        $documents = $this->createMock(NoticeDocumentService::class);
        $documents->expects($this->never())->method('ensureFolder');
        $this->service->useNoticeServices($notices, $documents);

        $this->expectException(\RuntimeException::class);
        try {
            $this->service->create('Hausordnung', null, null, 'owner', 'notice');
        } finally {
            $this->assertSame(1, $this->db->rollBackCalls);
            $this->assertSame(0, $this->db->commitCalls);
        }
    }

    public function testFailedCommitMakesNoFolder(): void {
        $documents = $this->createMock(NoticeDocumentService::class);
        $documents->expects($this->never())->method('ensureFolder');
        $this->service->useNoticeServices(null, $documents);
        $db = $this->createMock(\OCP\IDBConnection::class);
        $db->method('commit')->willThrowException(new \RuntimeException('commit'));
        $db->expects($this->once())->method('rollBack');
        $this->replaceDb($db);

        $this->expectExceptionMessage('commit');
        $this->service->create('Hausordnung', null, null, 'owner', 'notice');
    }

    public function testNormalCoursesGetTheTypeCourseAndNoNoticeParts(): void {
        $this->notices->expects($this->never())->method('createFor');
        $this->documents->expects($this->never())->method('ensureFolder');

        $it = $this->service->create('Netz', null, null, 'owner');
        $mandatory = $this->service->create('Brandschutz', null, null, 'owner', 'mandatory', 14);

        $this->assertSame('course', $it->getCourseType());
        $this->assertSame('course', $mandatory->getCourseType());
        $this->assertTrue($mandatory->getCertEnabled(), 'the mandatory profile is untouched');
        $this->assertSame(0, $this->db->beginTransactionCalls);
    }

    public function testUpdateNeverWritesTheCourseType(): void {
        // As loaded from the database: no field is marked as changed.
        $stored = Course::fromRow(['id' => 42, 'instructor_id' => 'owner', 'title' => 'Alt', 'status' => 'active', 'course_type' => 'notice']);
        $this->courseMapper->method('findById')->willReturn($stored);
        $written = null;
        $this->courseMapper->method('update')->willReturnCallback(function (Course $c) use (&$written): Course {
            $written = $c;
            return $c;
        });

        $this->service->update(42, 'Neu', 'Text', 'archived', 'owner', '');

        $this->assertNotNull($written);
        $changed = array_keys($written->getUpdatedFields());
        $this->assertContains('title', $changed);
        $this->assertNotContains('courseType', $changed, 'update() must not write course_type');
        $this->assertSame('notice', $written->getCourseType());
    }

    public function testRemovingAMemberOfANoticeKeepsTheOpens(): void {
        $course = Course::fromRow(['id' => 42, 'instructor_id' => 'owner', 'course_type' => 'notice']);
        $member = CourseMember::fromRow(['id' => 9, 'course_id' => 42, 'user_id' => 'lea', 'role' => 'student']);
        $this->courseMapper->method('findById')->willReturn($course);
        $this->memberMapper->method('findById')->willReturn($member);
        $this->assignments->expects($this->once())->method('removeDirect')->with($course, $member);
        $this->memberMapper->expects($this->never())->method('delete');

        $this->service->removeMember(42, '9', 'owner');

        $this->assertSame([], $this->db->issuedBuilders, 'no delete of learning_doc_opens');
    }

    public function testRemovingAMemberOfANormalCourseIsUnchanged(): void {
        $course = Course::fromRow(['id' => 42, 'instructor_id' => 'owner', 'course_type' => 'course']);
        $member = CourseMember::fromRow(['id' => 9, 'course_id' => 42, 'user_id' => 'lea', 'role' => 'student']);
        $this->courseMapper->method('findById')->willReturn($course);
        $this->memberMapper->method('findById')->willReturn($member);
        $this->assignments->expects($this->never())->method('removeDirect');
        $this->memberMapper->expects($this->once())->method('delete');

        $this->service->removeMember(42, '9', 'owner');

        $this->assertSame('learning_doc_opens', $this->db->issuedBuilders[0]->table ?? null);
    }

    public function testDeletingACourseTakesEveryNoticeTable(): void {
        $tables = (new \ReflectionClassConstant(CourseService::class, 'COURSE_SCOPED_TABLES'))->getValue();
        foreach (['learning_notices', 'learning_notice_versions', 'learning_notice_groups', 'learning_notice_assign', 'learning_notice_periods', 'learning_notice_dues', 'learning_notice_reminders'] as $table) {
            $this->assertContains($table, $tables);
        }
    }

    private function replaceDb(\OCP\IDBConnection $db): void {
        $prop = new \ReflectionProperty(CourseService::class, 'db');
        $prop->setValue($this->service, $db);
    }
}
