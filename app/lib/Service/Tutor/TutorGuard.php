<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

use OCA\Learning\Db\TutorEvent;
use OCA\Learning\Db\TutorEventMapper;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ExamLock;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\GeminiService;
use OCA\Learning\Service\Llm\ConsentService;
use OCA\Learning\Service\TelosService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use OCP\IDBConnection;

class TutorGuard {
    public function __construct(
        private IConfig $config,
        private GeminiService $ai,
        private TelosService $telos,
        private ConsentService $consent,
        private IDBConnection $db,
        private CourseService $courses,
        private TutorEventMapper $events,
    ) {
    }

    public function assert(string $uid, TutorSession $s, bool $needsAi): void {
        if ($s->getUserId() !== $uid) {
            throw new TutorDeniedException('not_found', 404);
        }
        if ($s->getStatus() !== 'open') {
            throw new TutorDeniedException('session_closed', 409);
        }
        if ($s->getLastActivityAt() <= time() - 7200) {
            $this->close($s, 'expired', null);
            throw new TutorDeniedException('session_closed', 409);
        }
        if ($this->config->getAppValue('learning', 'tutor_enabled', 'yes') !== 'yes') {
            throw new TutorDeniedException('disabled', 404);
        }
        // Even a deterministic tool belongs to the AI feature. needsAi documents callers,
        // but false must never turn into an availability bypass.
        if (!$this->ai->isAvailable()) {
            throw new TutorDeniedException('ai_unavailable', 503);
        }
        if (!$this->telos->hasAiConsent($uid) || $this->consent->epoch($uid) !== $s->getConsentEpoch()) {
            throw new TutorDeniedException('consent_required', 403);
        }
        if (ExamLock::activePoolIds($this->db, $uid) !== []) {
            $this->close($s, 'locked', 'exam_active');
            throw new TutorDeniedException('exam_active', 423);
        }
        if ($s->getCourseId() !== null) {
            try {
                $course = $this->courses->assertEnrolledInCourse($s->getCourseId(), $uid);
            } catch (DoesNotExistException|ForbiddenException $e) {
                throw new TutorDeniedException('course_closed', 403);
            }
            if (!CourseService::isModeEnabledInConfig($course->getModeConfig(), 'tutor')) {
                throw new TutorDeniedException('course_closed', 403);
            }
        }
        if ($s->getPoolId() !== null && in_array($s->getPoolId(),
            $this->courses->getPoolIdsClosedForMode($uid, 'tutor', [$s->getPoolId()]), true)) {
            throw new TutorDeniedException('course_closed', 403);
        }
    }

    private function close(TutorSession $s, string $status, ?string $reason): void {
        // start() checks a transient session before closing or creating any persisted session.
        if (!$s->getId()) {
            $s->setStatus($status);
            $s->setLockedReason($reason);
            return;
        }
        for ($attempt = 0; ; $attempt++) {
            $this->db->beginTransaction();
            try {
                $qb = $this->db->getQueryBuilder();
                $qb->update('learning_tutor_sessions')
                    ->set('status', $qb->createNamedParameter($status))
                    ->set('locked_reason', $qb->createNamedParameter($reason))
                    ->where($qb->expr()->eq('id', $qb->createNamedParameter($s->getId())))
                    ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($s->getUserId())))
                    ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('open')));
                if ($qb->executeStatement() === 1 && $reason !== null) {
                    $event = new TutorEvent();
                    $event->setSessionId($s->getId());
                    $event->setUserId($s->getUserId());
                    $event->setSeq($this->events->getNextSeq($s->getId()));
                    $event->setType('locked');
                    $event->setPayloadJson(json_encode(['reason' => $reason], JSON_THROW_ON_ERROR));
                    $event->setCreatedAt(time());
                    $this->events->insert($event);
                }
                $this->db->commit();
                $s->setStatus($status);
                $s->setLockedReason($reason);
                return;
            } catch (\Throwable $e) {
                $this->db->rollBack();
                if ($attempt === 0 && $e instanceof \OCP\DB\Exception
                    && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    continue;
                }
                throw $e;
            }
        }
    }
}
