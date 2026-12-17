<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Db\Course;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\LeitnerService;
use OCA\Learning\Service\LernprofilService;
use OCA\Learning\Service\QuestionService;
use OCA\Learning\Service\Tutor\TutorDeniedException;
use OCA\Learning\Service\Tutor\TutorScope;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class TutorScopeTest extends TestCase {
    private function setupScope(): array {
        $courses = $this->createMock(CourseService::class);
        $leitner = $this->createMock(LeitnerService::class);
        $profile = $this->createMock(LernprofilService::class);
        $questions = $this->createMock(QuestionService::class);
        return [new TutorScope($courses, $leitner, $profile, $questions), $courses, $leitner, $profile, $questions];
    }

    public function testCombinesAllAccessiblePoolsButSubtractsClosedModesAndRechecksAccess(): void {
        [$scope, $courses, $leitner, $profile, $questions] = $this->setupScope();
        $profile->expects($this->once())->method('resolvePoolIds')->with('alice', null)->willReturn([1, '2', 3, 4, 1, 5]);
        $leitner->method('getLeitnerClosedPoolIds')->with('alice')->willReturn([2]);
        $courses->method('getPoolIdsClosedForMode')->with('alice', 'tutor', [1, 2, 3, 4, 5])->willReturn([3]);
        $questions->method('hasPoolAccess')->willReturnCallback(static fn(int $id): bool => $id !== 4);
        $this->assertSame(['poolIds' => [1, 5], 'questionFilter' => null], $scope->resolve('alice', null, null));
    }

    public function testCourseQuestionFilterSurvivesIncludingEmptyFilter(): void {
        foreach ([[10, 12], []] as $filter) {
            [$scope, $courses, $leitner, , $questions] = $this->setupScope();
            $course = new Course();
            $course->setModeConfig('{}');
            $courses->expects($this->once())->method('findById')->with(7, 'alice')->willReturn([]);
            $courses->expects($this->once())->method('assertEnrolledInCourse')->with(7, 'alice')->willReturn($course);
            $courses->method('resolveCoursePracticeContext')->with(7, 'alice')->willReturn(['pool_ids' => [1], 'question_ids' => $filter]);
            $courses->method('getPoolIdsClosedForMode')->willReturn([]);
            $leitner->method('getLeitnerClosedPoolIds')->willReturn([]);
            $questions->method('hasPoolAccess')->willReturn(true);
            $this->assertSame(['poolIds' => [1], 'questionFilter' => $filter], $scope->resolve('alice', 7, null));
        }
    }

    public function testExplicitPoolUsesCoursePoolContext(): void {
        [$scope, $courses, $leitner, , $questions] = $this->setupScope();
        $courses->method('findById')->willReturn([]);
        $courses->method('assertEnrolledInCourse')->willReturn(new Course());
        $courses->expects($this->once())->method('resolveCoursePoolContext')->with(7, 1, 'alice')->willReturn(['question_ids' => [12]]);
        $courses->expects($this->never())->method('resolveCoursePracticeContext');
        $courses->method('getPoolIdsClosedForMode')->willReturn([]);
        $leitner->method('getLeitnerClosedPoolIds')->willReturn([]);
        $questions->method('hasPoolAccess')->willReturn(true);
        $this->assertSame(['poolIds' => [1], 'questionFilter' => [12]], $scope->resolve('alice', 7, 1));
    }

    public function testForeignCourseIsNotFoundBeforeQuestionsAreResolved(): void {
        [$scope, $courses] = $this->setupScope();
        $courses->method('findById')->willReturn([]);
        $courses->method('assertEnrolledInCourse')->willThrowException(new ForbiddenException());
        $courses->expects($this->never())->method('resolveCoursePracticeContext');
        try {
            $scope->resolve('alice', 7, null);
            $this->fail('foreign course was accepted');
        } catch (TutorDeniedException $e) {
            $this->assertSame(['not_found', 404], [$e->error, $e->http]);
        }
    }

    public function testExplicitForeignPoolIsNotFound(): void {
        [$scope, , , $profile, $questions] = $this->setupScope();
        $profile->method('resolvePoolIds')->willReturn([1]);
        $questions->method('hasPoolAccess')->with(99, 'alice')->willReturn(false);
        $this->expectException(TutorDeniedException::class);
        $this->expectExceptionCode(404);
        $scope->poolIdsFor('alice', null, 99);
    }

    public function testClosedCourseModesExcludeTheWholeContextEvenForAnInstructor(): void {
        foreach (['tutor', 'leitner'] as $mode) {
            [$scope, $courses] = $this->setupScope();
            $course = new Course();
            $course->setModeConfig(json_encode([$mode => false]));
            $courses->method('findById')->willReturn([]);
            $courses->method('assertEnrolledInCourse')->willReturn($course);
            $courses->expects($this->never())->method('resolveCoursePracticeContext');
            $this->assertSame(['poolIds' => [], 'questionFilter' => []], $scope->resolve('alice', 7, null));
        }
    }

    public function testPoolsLockedBehindRequiredPoolsAreDroppedWithoutCourse(): void {
        [$scope, $courses, $leitner, $profile, $questions] = $this->setupScope();
        $profile->method('resolvePoolIds')->willReturn([1, 2, 3]);
        $leitner->method('getLeitnerClosedPoolIds')->willReturn([]);
        $courses->method('getPoolIdsClosedForMode')->willReturn([]);
        $questions->method('hasPoolAccess')->willReturn(true);
        // Pool 3 is shared with alice directly: its course lock does not apply to her.
        $questions->method('hasDirectPoolAccess')->willReturnCallback(static fn(int $id): bool => $id === 3);
        $courses->method('isPoolLockedByRequiredPools')->willReturnCallback(static fn(int $id): bool => $id !== 1);
        $this->assertSame(['poolIds' => [1, 3], 'questionFilter' => null], $scope->resolve('alice', null, null));
    }

    public function testExplicitPoolLockedBehindRequiredPoolsIsNotFound(): void {
        [$scope, $courses, , $profile, $questions] = $this->setupScope();
        $profile->method('resolvePoolIds')->willReturn([1, 2]);
        $questions->method('hasPoolAccess')->willReturn(true);
        $questions->method('hasDirectPoolAccess')->willReturn(false);
        $courses->method('isPoolLockedByRequiredPools')->with(2, 'alice')->willReturn(true);
        try {
            $scope->resolve('alice', null, 2);
            $this->fail('locked pool was accepted');
        } catch (TutorDeniedException $e) {
            $this->assertSame(['not_found', 404], [$e->error, $e->http]);
        }
    }

    public function testCourseScopeLeavesTheLockToTheCourseContext(): void {
        [$scope, $courses, $leitner, , $questions] = $this->setupScope();
        $courses->method('findById')->willReturn([]);
        $courses->method('assertEnrolledInCourse')->willReturn(new Course());
        $courses->method('resolveCoursePracticeContext')->willReturn(['pool_ids' => [1], 'question_ids' => [12]]);
        $courses->method('getPoolIdsClosedForMode')->willReturn([]);
        $leitner->method('getLeitnerClosedPoolIds')->willReturn([]);
        $questions->method('hasPoolAccess')->willReturn(true);
        $courses->expects($this->never())->method('isPoolLockedByRequiredPools');
        $this->assertSame(['poolIds' => [1], 'questionFilter' => [12]], $scope->resolve('alice', 7, null));
    }

    public function testLockedCoursePoolIsNotFoundInsteadOfAServerError(): void {
        foreach ([new \Exception('Required pools must be completed first: A'), new \OCP\AppFramework\Db\DoesNotExistException('')] as $error) {
            [$scope, $courses] = $this->setupScope();
            $courses->method('findById')->willReturn([]);
            $courses->method('assertEnrolledInCourse')->willReturn(new Course());
            $courses->method('resolveCoursePoolContext')->willThrowException($error);
            try {
                $scope->resolve('alice', 7, 1);
                $this->fail('locked course pool was accepted');
            } catch (TutorDeniedException $e) {
                $this->assertSame(['not_found', 404], [$e->error, $e->http]);
            }
        }
    }

    public function testOtherCourseContextErrorsStillSurface(): void {
        [$scope, $courses] = $this->setupScope();
        $courses->method('findById')->willReturn([]);
        $courses->method('assertEnrolledInCourse')->willReturn(new Course());
        $courses->method('resolveCoursePoolContext')->willThrowException(new \RuntimeException('database unavailable'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('database unavailable');
        $scope->resolve('alice', 7, 1);
    }
}
