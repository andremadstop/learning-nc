<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\CoursePool;
use OCA\Learning\Db\CoursePoolMapper;
use OCA\Learning\Db\CurriculumScopeMapper;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\FeedService;
use OCA\Learning\Service\RoleService;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\XpService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * CourseService::isPoolLockedByRequiredPools(): the required-pool lock of resolveCoursePoolContext()
 * for requests without a course id. Course 7 has the required pool 41 and the pool 42. In the
 * two-course cases, course 8 carries pool 42 as well, without a required pool.
 */
#[AllowMockObjectsWithoutExpectations]
final class CourseRequiredPoolLockTest extends TestCase {
    private function coursePool(int $poolId, bool $required, int $courseId = 7): CoursePool {
        $cp = new CoursePool();
        $cp->setCourseId($courseId);
        $cp->setPoolId($poolId);
        $cp->setRequired($required);
        $cp->setRequiredEnforced($required);
        return $cp;
    }

    /**
     * @param array<string, string> $roles uid => member role ('owner' = the course's instructor, no member row)
     * @param list<int>|null $poolCourses the courses carrying pool 42, in the order findByPool() returns them;
     *                                    null = only course 7
     * @param string $course8Instructor the instructor of course 8
     */
    private function service(bool $requiredPoolDone, array $roles = ['learner' => 'student', 'teacher' => 'owner'], ?array $poolCourses = null, string $course8Instructor = 'teacher'): CourseService {
        $courses = $this->createMock(CourseMapper::class);
        $courses->method('findById')->willReturnCallback(static function (int $id) use ($course8Instructor): Course {
            $course = new Course();
            $course->setId($id);
            $course->setInstructorId($id === 8 ? $course8Instructor : 'teacher');
            return $course;
        });
        $members = $this->createMock(CourseMemberMapper::class);
        $members->method('findByCourseAndUser')->willReturnCallback(static function (int $courseId, string $uid) use ($roles): CourseMember {
            if (!isset($roles[$uid]) || $roles[$uid] === 'owner') {
                throw new DoesNotExistException('no member');
            }
            $m = new CourseMember();
            $m->setCourseId($courseId);
            $m->setUserId($uid);
            $m->setRole($roles[$uid]);
            return $m;
        });
        $pools = $this->createMock(CoursePoolMapper::class);
        $pools->method('findByPool')->willReturnCallback(fn (int $poolId): array => $poolId === 42 && $poolCourses !== null
            ? array_map(fn (int $courseId): CoursePool => $this->coursePool(42, false, $courseId), $poolCourses)
            : [$this->coursePool($poolId, $poolId === 41)]);
        $pools->method('findByCourse')->willReturnCallback(fn (int $courseId): array => $courseId === 8
            ? [$this->coursePool(42, false, 8)]
            : [$this->coursePool(41, true), $this->coursePool(42, false)]);

        // every pool has the one question 1; the user answered it only when $requiredPoolDone
        $builders = [];
        for ($i = 0; $i < 40; $i++) {
            $builders[] = new class($requiredPoolDone) extends FakeQueryBuilder {
                public function __construct(private bool $done) {
                    parent::__construct();
                }
                public function executeQuery(): FakeResult {
                    $table = (string)($this->from['table'] ?? '');
                    if ($table === 'learning_questions') {
                        return FakeResult::fromFetchAll([['id' => 1]]);
                    }
                    return FakeResult::fromFetchAll($this->done ? [['question_id' => 1]] : []);
                }
            };
        }

        return new CourseService(
            $courses,
            $pools,
            $members,
            $this->createMock(RoleService::class),
            new FakeDbConnection($builders),
            $this->createMock(IGroupManager::class),
            $this->createMock(IUserManager::class),
            $this->createMock(XpService::class),
            $this->createMock(BadgeService::class),
            $this->createMock(StreakService::class),
            $this->createMock(CurriculumScopeMapper::class),
            $this->createMock(FeedService::class)
        );
    }

    public function testAPoolBehindAnOutstandingRequiredPoolIsLockedForALearner(): void {
        $this->assertTrue($this->service(false)->isPoolLockedByRequiredPools(42, 'learner'));
    }

    public function testTheRequiredPoolItselfStaysOpen(): void {
        $this->assertFalse($this->service(false)->isPoolLockedByRequiredPools(41, 'learner'));
    }

    public function testThePoolOpensOnceTheRequiredPoolIsDone(): void {
        $this->assertFalse($this->service(true)->isPoolLockedByRequiredPools(42, 'learner'));
    }

    public function testTheInstructorIsNeverLocked(): void {
        $this->assertFalse($this->service(false)->isPoolLockedByRequiredPools(42, 'teacher'));
    }

    public function testAUserOutsideTheCourseIsNotLockedByIt(): void {
        $this->assertFalse($this->service(false)->isPoolLockedByRequiredPools(42, 'stranger'));
    }

    /**
     * Two courses carry the pool: course 7 locks it, course 8 (no required pool) leaves it open.
     * One open way in is enough, whichever course findByPool() names first.
     *
     * @return array<string, array{list<int>}>
     */
    public static function bothOrders(): array {
        return ['locking course first' => [[7, 8]], 'open course first' => [[8, 7]]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bothOrders')]
    public function testASecondCourseThatLeavesThePoolOpenWins(array $order): void {
        $this->assertFalse($this->service(false, ['learner' => 'student', 'teacher' => 'owner'], $order)->isPoolLockedByRequiredPools(42, 'learner'));
    }

    /** The user teaches course 8: an instructor of any course carrying the pool is never locked. */
    #[\PHPUnit\Framework\Attributes\DataProvider('bothOrders')]
    public function testInstructorOfASecondCourseIsNotLocked(array $order): void {
        $this->assertFalse($this->service(false, ['learner' => 'student', 'teacher' => 'owner'], $order, 'learner')->isPoolLockedByRequiredPools(42, 'learner'));
    }

    /** Control: with only the locking course the same learner is locked. */
    public function testOnlyTheLockingCourseLocks(): void {
        $this->assertTrue($this->service(false, ['learner' => 'student', 'teacher' => 'owner'], [7])->isPoolLockedByRequiredPools(42, 'learner'));
    }
}
