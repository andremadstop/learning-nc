<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\CoursePoolMapper;
use OCA\Learning\Db\CurriculumScopeMapper;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\FeedService;
use OCA\Learning\Service\RoleService;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\XpService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The course list showed the instructor's user id ("by t.mueller7") on a learner's course card.
 * Each enrolled course carries the instructor's display name; an unknown user falls back to the id.
 */
#[AllowMockObjectsWithoutExpectations]
class CourseListInstructorNameTest extends TestCase {
    private function course(int $id, string $instructor): Course {
        $course = new Course();
        $course->setId($id);
        $course->setTitle('Course ' . $id);
        $course->setInstructorId($instructor);
        return $course;
    }

    private function service(): CourseService {
        $byId = [7 => $this->course(7, 'teacher'), 8 => $this->course(8, 'gone')];
        $courses = $this->createMock(CourseMapper::class);
        $courses->method('findById')->willReturnCallback(static fn (int $id) => $byId[$id]);
        $courses->method('findByInstructor')->willReturn([]);
        $members = $this->createMock(CourseMemberMapper::class);
        $members->method('findByUser')->willReturnCallback(static function () {
            $out = [];
            foreach ([7, 8] as $courseId) {
                $m = new CourseMember();
                $m->setCourseId($courseId);
                $m->setUserId('learner');
                $m->setRole('student');
                $out[] = $m;
            }
            return $out;
        });
        $teacher = $this->createMock(IUser::class);
        $teacher->method('getDisplayName')->willReturn('Tina Teacher');
        $users = $this->createMock(IUserManager::class);
        $users->method('get')->willReturnCallback(static fn (string $uid) => $uid === 'teacher' ? $teacher : null);

        return new CourseService(
            $courses,
            $this->createMock(CoursePoolMapper::class),
            $members,
            $this->createMock(RoleService::class),
            new FakeDbConnection(),
            $this->createMock(IGroupManager::class),
            $users,
            $this->createMock(XpService::class),
            $this->createMock(BadgeService::class),
            $this->createMock(StreakService::class),
            $this->createMock(CurriculumScopeMapper::class),
            $this->createMock(FeedService::class)
        );
    }

    public function testEnrolledCoursesCarryTheInstructorsDisplayName(): void {
        $enrolled = $this->service()->findAll('learner')['enrolled'];

        $this->assertSame('Tina Teacher', $enrolled[0]['instructor_display_name']);
        $this->assertSame('gone', $enrolled[1]['instructor_display_name'], 'an unknown user falls back to the id');
    }
}
