<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\XpService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;

/**
 * The navigate tool: the model may only name a view from a fixed list. The course is always the
 * session's, never an argument, and the server decides whether the learner has that view.
 */
class TutorNavigator {
    private const COURSE_VIEWS = ['course_materials', 'course_training', 'course_leitner', 'course_progress'];

    public function __construct(
        private CourseService $courses,
        private CourseVideoMapper $videos,
        private XpService $xp,
        private IL10N $l10n,
    ) {
    }

    /** @return array{0: array, 1: string, 2: array} */
    public function navigate(string $uid, TutorSession $s, string $view): array {
        $label = match ($view) {
            'tutor' => $this->l10n->t('Tutor'),
            'skill_map' => $this->l10n->t('Skill map'),
            'course_materials' => $this->l10n->t('Course materials'),
            'course_training' => $this->l10n->t('Training'),
            'course_leitner' => $this->l10n->t('Leitner'),
            'course_progress' => $this->l10n->t('My progress'),
            default => throw new TutorDeniedException('invalid_args', 400),
        };
        $courseId = null;
        if (in_array($view, self::COURSE_VIEWS, true)) {
            $courseId = $this->assertCourseView($uid, $s, $view);
        }
        return [['ui_action' => ['type' => 'navigate', 'view' => $view, 'params' => ['courseId' => $courseId], 'label' => $label]],
            'navigated', ['view' => $view]];
    }

    private function assertCourseView(string $uid, TutorSession $s, string $view): int {
        $courseId = $s->getCourseId();
        if ($courseId === null) {
            throw new TutorDeniedException('view_unavailable', 404);
        }
        try {
            $course = $this->courses->assertEnrolledInCourse($courseId, $uid);
        } catch (ForbiddenException | DoesNotExistException) {
            throw new TutorDeniedException('view_unavailable', 404);
        }
        // Instructors have a different tab set: they only get the materials.
        $manages = $this->courses->canManageCourse($courseId, $uid);
        $ok = match ($view) {
            'course_materials' => trim((string)$course->getMaterialFolder()) !== '' || $this->videos->findByCourse($courseId) !== [],
            'course_training' => !$manages && CourseService::isModeEnabledInConfig($course->getModeConfig(), 'training'),
            'course_leitner' => !$manages && CourseService::isModeEnabledInConfig($course->getModeConfig(), 'leitner'),
            default => !$manages && $this->hasProgressTab($course),
        };
        if (!$ok) {
            throw new TutorDeniedException('view_unavailable', 404);
        }
        return $courseId;
    }

    /**
     * Mirror of courseView.js learnerHasProgressTab: with gamification and Leitner both off and a
     * completion tab (certificate or released summary) the learner has no "my-progress" tab.
     */
    private function hasProgressTab(\OCA\Learning\Db\Course $course): bool {
        $config = json_decode((string)$course->getModeConfig(), true);
        $completionTab = $course->getCertEnabled() === true || (is_array($config) && ($config['course_summary'] ?? false) === true);
        return $this->xp->isGamificationEnabled()
            || CourseService::isModeEnabledInConfig($course->getModeConfig(), 'leitner')
            || !$completionTab;
    }
}
