<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\LeitnerService;
use OCA\Learning\Service\LernprofilService;
use OCA\Learning\Service\QuestionService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCA\Learning\Service\ForbiddenException;

class TutorScope {
    public function __construct(
        private CourseService $courses,
        private LeitnerService $leitner,
        private LernprofilService $profile,
        private QuestionService $questions,
    ) {
    }

    /** @return list<int> */
    public function poolIdsFor(string $uid, ?int $courseId, ?int $poolId): array {
        return $this->resolve($uid, $courseId, $poolId)['poolIds'];
    }

    /**
     * The filter travels with the pool IDs; [] means no questions, null means unrestricted.
     * IDs come only from the authorized session/start context, never tool arguments.
     * @return array{poolIds:list<int>,questionFilter:?list<int>}
     */
    public function resolve(string $uid, ?int $courseId, ?int $poolId): array {
        $filter = null;
        if ($courseId !== null) {
            try {
                $this->courses->findById($courseId, $uid);
                $course = $this->courses->assertEnrolledInCourse($courseId, $uid);
            } catch (DoesNotExistException|ForbiddenException $e) {
                throw new TutorDeniedException('not_found', 404);
            }
            if (!CourseService::isModeEnabledInConfig($course->getModeConfig(), 'tutor')
                || !CourseService::isModeEnabledInConfig($course->getModeConfig(), 'leitner')) {
                return ['poolIds' => [], 'questionFilter' => []];
            }
            try {
                $context = $poolId === null
                    ? $this->courses->resolveCoursePracticeContext($courseId, $uid)
                    : $this->courses->resolveCoursePoolContext($courseId, $poolId, $uid);
            } catch (DoesNotExistException $e) {
                // A pool that is not (or no longer) part of the course.
                throw new TutorDeniedException('not_found', 404);
            } catch (\Exception $e) {
                // resolveCoursePoolContext() signals the required-pool lock with a bare \Exception;
                // anything more specific (e.g. a database error) must still surface.
                if ($e::class !== \Exception::class) {
                    throw $e;
                }
                throw new TutorDeniedException('not_found', 404);
            }
            $ids = $poolId === null ? $context['pool_ids'] : [$poolId];
            $filter = array_values(array_unique(array_map('intval', $context['question_ids'])));
        } else {
            $ids = $this->profile->resolvePoolIds($uid, null);
            if ($poolId !== null) {
                if (!$this->questions->hasPoolAccess($poolId, $uid)
                    || $this->isLockedWithoutCourse($poolId, $uid)) {
                    throw new TutorDeniedException('not_found', 404);
                }
                $ids = [$poolId];
            }
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $closed = array_merge(
            $this->leitner->getLeitnerClosedPoolIds($uid),
            $this->courses->getPoolIdsClosedForMode($uid, 'tutor', $ids),
        );
        $ids = array_values(array_filter($ids, fn(int $id): bool =>
            !in_array($id, $closed, true) && $this->questions->hasPoolAccess($id, $uid)
            && ($courseId !== null || !$this->isLockedWithoutCourse($id, $uid))));
        return ['poolIds' => $ids, 'questionFilter' => $filter];
    }

    /**
     * Without a course id resolveCoursePoolContext() is skipped, and with it the lock of pools
     * behind outstanding required pools. Same rule as LeitnerService: a pool the user reaches only
     * through courses that lock it stays out; owners and share recipients keep it.
     */
    private function isLockedWithoutCourse(int $poolId, string $uid): bool {
        return !$this->questions->hasDirectPoolAccess($poolId, $uid)
            && $this->courses->isPoolLockedByRequiredPools($poolId, $uid);
    }
}
