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
 * for requests without a course id. Course 7 has the required pool 41 and the pool 42.
 */
#[AllowMockObjectsWithoutExpectations]
final class CourseRequiredPoolLockTest extends TestCase {
    private function coursePool(int $poolId, bool $required): CoursePool {
        $cp = new CoursePool();
        $cp->setCourseId(7);
        $cp->setPoolId($poolId);
        $cp->setRequired($required);
        $cp->setRequiredEnforced($required);
        return $cp;
    }

    /** @param array<string, string> $roles uid => member role ('owner' = the course's instructor, no member row) */
    private function service(bool $requiredPoolDone, array $roles = ['learner' => 'student', 'teacher' => 'owner']): CourseService {
        $course = new Course();
        $course->setId(7);
        $course->setInstructorId('teacher');
        $courses = $this->createMock(CourseMapper::class);
        $courses->method('findById')->willReturn($course);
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
        $pools->method('findByPool')->willReturnCallback(fn (int $poolId): array => [$this->coursePool($poolId, $poolId === 41)]);
        $pools->method('findByCourse')->willReturn([$this->coursePool(41, true), $this->coursePool(42, false)]);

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
}
