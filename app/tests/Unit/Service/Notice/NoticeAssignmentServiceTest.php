<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Removing a directly assigned person from a notice: the member row goes, the assignment period
 * is closed (left_at, left_reason) and stays as evidence; nothing else is deleted.
 */
#[AllowMockObjectsWithoutExpectations]
class NoticeAssignmentServiceTest extends TestCase {
    private const NOW = 1_765_000_000;

    private function service(CourseMemberMapper $members, NoticeAssignmentMapper $ledger, FakeDbConnection $db): NoticeAssignmentService {
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        return new NoticeAssignmentService($members, $ledger, $db, $time);
    }

    private function course(): Course {
        return Course::fromRow(['id' => 42, 'instructor_id' => 'owner', 'course_type' => 'notice']);
    }

    private function member(string $role): CourseMember {
        return CourseMember::fromRow(['id' => 9, 'course_id' => 42, 'user_id' => 'lea', 'role' => $role]);
    }

    public function testClosesTheOpenPeriodAndKeepsTheRow(): void {
        $row = NoticeAssignment::fromRow(['id' => 3, 'course_id' => 42, 'user_id' => 'lea', 'assigned_at' => 100, 'left_at' => null]);
        $ledger = $this->createMock(NoticeAssignmentMapper::class);
        $ledger->method('findByCourseAndUser')->with(42, 'lea')->willReturn($row);
        $ledger->expects($this->once())->method('update')->with($row);
        $ledger->expects($this->never())->method('delete');
        $members = $this->createMock(CourseMemberMapper::class);
        $members->expects($this->once())->method('delete');
        $db = new FakeDbConnection();

        $this->service($members, $ledger, $db)->removeDirect($this->course(), $this->member('student'));

        $this->assertSame(self::NOW, $row->getLeftAt());
        $this->assertSame('removed', $row->getLeftReason());
        $this->assertSame(100, $row->getAssignedAt());
        $this->assertSame(1, $db->commitCalls);
        $this->assertSame([], $db->issuedBuilders, 'no raw delete (doc_opens stay)');
    }

    public function testAnAlreadyClosedPeriodKeepsItsDate(): void {
        $row = NoticeAssignment::fromRow(['id' => 3, 'course_id' => 42, 'user_id' => 'lea', 'left_at' => 500, 'left_reason' => 'group_left']);
        $ledger = $this->createMock(NoticeAssignmentMapper::class);
        $ledger->method('findByCourseAndUser')->willReturn($row);
        $ledger->expects($this->never())->method('update');

        $this->service($this->createMock(CourseMemberMapper::class), $ledger, new FakeDbConnection())
            ->removeDirect($this->course(), $this->member('student'));

        $this->assertSame(500, $row->getLeftAt());
        $this->assertSame('group_left', $row->getLeftReason());
    }

    public function testWithoutALedgerRowOnlyTheMemberGoes(): void {
        $ledger = $this->createMock(NoticeAssignmentMapper::class);
        $ledger->method('findByCourseAndUser')->willThrowException(new DoesNotExistException('none'));
        $ledger->expects($this->never())->method('update');
        $members = $this->createMock(CourseMemberMapper::class);
        $members->expects($this->once())->method('delete');

        $this->service($members, $ledger, new FakeDbConnection())->removeDirect($this->course(), $this->member('student'));
    }

    public function testACoInstructorHasNoPeriod(): void {
        $ledger = $this->createMock(NoticeAssignmentMapper::class);
        $ledger->expects($this->never())->method('findByCourseAndUser');
        $members = $this->createMock(CourseMemberMapper::class);
        $members->expects($this->once())->method('delete');

        $this->service($members, $ledger, new FakeDbConnection())->removeDirect($this->course(), $this->member('instructor'));
    }

    public function testFailureRollsBackBoth(): void {
        $ledger = $this->createMock(NoticeAssignmentMapper::class);
        $ledger->method('findByCourseAndUser')->willReturn(NoticeAssignment::fromRow(['id' => 3, 'left_at' => null]));
        $ledger->method('update')->willThrowException(new \RuntimeException('db'));
        $db = new FakeDbConnection();

        try {
            $this->service($this->createMock(CourseMemberMapper::class), $ledger, $db)
                ->removeDirect($this->course(), $this->member('student'));
            $this->fail('must throw');
        } catch (\RuntimeException $e) {
            $this->assertSame('db', $e->getMessage());
        }
        $this->assertSame(1, $db->rollBackCalls);
        $this->assertSame(0, $db->commitCalls);
    }
}
