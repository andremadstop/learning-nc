<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseVideo;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\Tutor\TutorDeniedException;
use OCA\Learning\Service\Tutor\TutorNavigator;
use OCA\Learning\Service\XpService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class TutorNavigatorTest extends TestCase {
    private CourseService&MockObject $courses;
    private CourseVideoMapper&MockObject $videos;
    private TutorNavigator $navigator;
    private TutorSession $s;
    private Course $course;
    private bool $manages = false;
    private bool $gamification = true;
    private XpService&MockObject $xp;

    protected function setUp(): void {
        $this->s = new TutorSession();
        $this->s->setId(7);
        $this->s->setUserId('learner');
        $this->s->setCourseId(8);
        $this->course = new Course();
        $this->course->setId(8);
        $this->course->setMaterialFolder('/Kurs');
        $this->courses = $this->createMock(CourseService::class);
        $this->courses->method('assertEnrolledInCourse')->willReturn($this->course);
        $this->courses->method('canManageCourse')->willReturnCallback(fn(): bool => $this->manages);
        $this->videos = $this->createMock(CourseVideoMapper::class);
        $this->videos->method('findByCourse')->willReturn([]);
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(static fn(string $t): string => $t);
        $this->xp = $this->createMock(XpService::class);
        $this->xp->method('isGamificationEnabled')->willReturnCallback(fn(): bool => $this->gamification);
        $this->navigator = new TutorNavigator($this->courses, $this->videos, $this->xp, $l10n);
    }

    private function denied(string $view): void {
        try {
            $this->navigator->navigate('learner', $this->s, $view);
            self::fail('Expected view_unavailable for ' . $view);
        } catch (TutorDeniedException $e) {
            self::assertSame(404, $e->http);
            self::assertSame('view_unavailable', $e->error);
        }
    }

    public static function views(): array {
        return [['tutor', 'Tutor', false], ['skill_map', 'Skill map', false], ['course_materials', 'Course materials', true],
            ['course_training', 'Training', true], ['course_leitner', 'Leitner', true], ['course_progress', 'My progress', true]];
    }

    #[DataProvider('views')]
    public function testEveryViewIsAllowedForAnEnrolledLearner(string $view, string $label, bool $course): void {
        [$result, $type, $payload] = $this->navigator->navigate('learner', $this->s, $view);
        self::assertSame(['ui_action' => ['type' => 'navigate', 'view' => $view, 'params' => ['courseId' => $course ? 8 : null], 'label' => $label]], $result);
        self::assertSame('navigated', $type);
        self::assertSame(['view' => $view], $payload);
    }

    public function testCourseViewsNeedTheSessionsCourse(): void {
        $this->s->setCourseId(null);
        foreach (['course_materials', 'course_training', 'course_leitner', 'course_progress'] as $view) {
            $this->denied($view);
        }
        self::assertSame('tutor', $this->navigator->navigate('learner', $this->s, 'tutor')[2]['view']);
        self::assertSame('skill_map', $this->navigator->navigate('learner', $this->s, 'skill_map')[2]['view']);
    }

    public function testModeSwitchedOffIs404(): void {
        $this->course->setModeConfig('{"training":false,"leitner":false}');
        $this->denied('course_training');
        $this->denied('course_leitner');
        self::assertSame('course_progress', $this->navigator->navigate('learner', $this->s, 'course_progress')[2]['view']);
    }

    public function testProgressTabMirrorsTheFrontendRule(): void {
        $this->gamification = false;
        $this->course->setModeConfig('{"leitner":false}');
        $this->course->setCertEnabled(true);
        $this->denied('course_progress'); // no gamification, no Leitner, completion tab: no my-progress tab
        $this->course->setCertEnabled(false);
        self::assertSame('course_progress', $this->navigator->navigate('learner', $this->s, 'course_progress')[2]['view']);
        $this->course->setModeConfig('{"leitner":false,"course_summary":true}');
        $this->denied('course_progress');
        $this->course->setModeConfig('{"course_summary":true}'); // Leitner on
        self::assertSame('course_progress', $this->navigator->navigate('learner', $this->s, 'course_progress')[2]['view']);
        $this->gamification = true;
        $this->course->setModeConfig('{"leitner":false}');
        $this->course->setCertEnabled(true);
        self::assertSame('course_progress', $this->navigator->navigate('learner', $this->s, 'course_progress')[2]['view']);
    }

    public function testNotEnrolledIs404ForAllCourseViews(): void {
        $courses = $this->createMock(CourseService::class);
        $courses->method('assertEnrolledInCourse')->willThrowException(new ForbiddenException('no'));
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        $this->navigator = new TutorNavigator($courses, $this->videos, $this->xp, $l10n);
        foreach (['course_materials', 'course_training', 'course_leitner', 'course_progress'] as $view) {
            $this->denied($view);
        }
        $courses2 = $this->createMock(CourseService::class);
        $courses2->method('assertEnrolledInCourse')->willThrowException(new DoesNotExistException('gone'));
        $this->navigator = new TutorNavigator($courses2, $this->videos, $this->xp, $l10n);
        $this->denied('course_progress');
    }

    public function testInstructorOnlyGetsTheMaterials(): void {
        $this->manages = true;
        $this->denied('course_training');
        $this->denied('course_leitner');
        $this->denied('course_progress');
        self::assertSame('course_materials', $this->navigator->navigate('learner', $this->s, 'course_materials')[2]['view']);
    }

    public function testMaterialsNeedAFolderOrRegisteredVideos(): void {
        $this->course->setMaterialFolder(null);
        $this->denied('course_materials');
        $videos = $this->createMock(CourseVideoMapper::class);
        $videos->method('findByCourse')->willReturn([new CourseVideo()]);
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        $navigator = new TutorNavigator($this->courses, $videos, $this->xp, $l10n);
        self::assertSame('course_materials', $navigator->navigate('learner', $this->s, 'course_materials')[2]['view']);
    }

    public function testUnknownViewIsAnInvalidArgumentAndTheCourseNeverComesFromArgs(): void {
        try {
            $this->navigator->navigate('learner', $this->s, 'exam');
            self::fail('unknown view accepted');
        } catch (TutorDeniedException $e) {
            self::assertSame(400, $e->http);
        }
    }
}
