<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * The single place that changes who is assigned to a notice.
 *
 * learning_course_members stays a pure access mirror; the ledger (learning_notice_assign) holds
 * the assignment periods. Leaving a notice never deletes what the person did: the opens and the
 * confirmations of its documents stay as evidence.
 */
class NoticeAssignmentService {
    public const LEFT_REMOVED = 'removed';

    public function __construct(
        private CourseMemberMapper $courseMemberMapper,
        private NoticeAssignmentMapper $assignmentMapper,
        private IDBConnection $db,
        private ITimeFactory $timeFactory,
    ) {
    }

    /**
     * Removes a member of a notice course (CourseService::removeMember delegates here; the caller
     * has checked that the actor manages the course). Only the access row goes; a learner's open
     * ledger period is closed with the reason 'removed'. A co-instructor has no ledger row.
     * Unlike a normal course, the learner's document opens are NOT deleted.
     */
    public function removeDirect(Course $course, CourseMember $member): void {
        $this->db->beginTransaction();
        try {
            $this->courseMemberMapper->delete($member);
            if ($member->getRole() !== 'instructor') {
                $this->closePeriod((int)$course->getId(), (string)$member->getUserId(), self::LEFT_REMOVED);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function closePeriod(int $courseId, string $userId, string $reason): void {
        try {
            $row = $this->assignmentMapper->findByCourseAndUser($courseId, $userId);
        } catch (DoesNotExistException $e) {
            return;
        }
        if ($row->getLeftAt() !== null) {
            return;
        }
        $row->setLeftAt($this->timeFactory->getTime());
        $row->setLeftReason($reason);
        $this->assignmentMapper->update($row);
    }
}
