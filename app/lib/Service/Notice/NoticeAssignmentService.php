<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\ComplianceEventTypes;
use OCA\Learning\Service\CourseEnrollmentService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ReportPerson;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DBException;
use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * The single place that changes who is assigned to a notice.
 *
 * The ledger (learning_notice_assign) holds one row per person and notice with the current or
 * last assignment period; leaving closes it (left_at, left_reason), coming back reopens the same
 * row with a new start. learning_course_members stays a pure access mirror: a learner row exists
 * while the period is open AND the notice is published, so a draft stays invisible to learners
 * (the course list, the download and the confirmation all go by the member row). Leaving a
 * notice never deletes what the person did: the opens and confirmations of its documents stay
 * as evidence.
 *
 * Who is expected: everyone assigned directly (and, with the group link of a later step, the
 * members of linked groups), minus the owner and the co-instructors. reconcile() makes the
 * ledger, the access mirror and the rounds (NoticeDueService) match that, one short transaction
 * per person, idempotent. Every change runs under the notice's lock (NoticeLock), which is not
 * re-entrant: the public entry points take it once, the *Locked methods expect it.
 */
class NoticeAssignmentService {
    public const LEFT_REMOVED = 'removed';
    public const LEFT_INSTRUCTOR = 'instructor';
    public const DETECTED_ACTION = 'action';
    public const VIA_DIRECT = 'direct';
    /** People per request, as for enrolment (CourseEnrollmentService::MAX_USER_IDS). */
    public const MAX_USER_IDS = 200;

    public function __construct(
        private CourseMemberMapper $courseMemberMapper,
        private NoticeAssignmentMapper $assignmentMapper,
        private IDBConnection $db,
        private ITimeFactory $timeFactory,
        private NoticeMapper $noticeMapper,
        private NoticeDueService $dues,
        private NoticeLock $lock,
        private AuditService $auditService,
        private IUserManager $userManager,
        private CourseService $courseService,
        private CourseEnrollmentService $enrollment,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Assigns people to a notice directly. Each typed id is resolved to the account (exact uid);
     * an account the actor could not share with is reported like a missing one. The owner and
     * the co-instructors are not assigned (they manage the notice).
     *
     * @param list<mixed> $userIds
     * @return array{added: list<array{member_ref: string, display_name: string}>, already: list<array{member_ref: string, display_name: string}>, instructors: list<array{member_ref: string, display_name: string}>, not_found: list<string>}
     * @throws NoticeException too_many (400), invalid_user_ids (400), not_a_notice (404), busy (409)
     */
    public function addAssignees(int $courseId, array $userIds, string $actor): array {
        $course = $this->managedNotice($courseId, $actor);
        if (count($userIds) > self::MAX_USER_IDS) {
            throw new NoticeException('too_many', 400, ['max' => self::MAX_USER_IDS]);
        }
        $result = ['added' => [], 'already' => [], 'instructors' => [], 'not_found' => []];
        $wanted = [];
        foreach ($userIds as $typed) {
            if (!is_string($typed)) {
                throw new NoticeException('invalid_user_ids');
            }
            $uid = $this->enrollment->canonicalUid($typed);
            if ($uid === null || !$this->enrollment->mayEnrolUser($uid, $actor)) {
                $result['not_found'][] = mb_substr(trim($typed), 0, 64);
                continue;
            }
            $wanted[$uid] = true;
        }
        if ($wanted === []) {
            return $result;
        }

        return $this->lock->run($courseId, function () use ($course, $wanted, $result): array {
            $notice = $this->noticeOf($course);
            $instructors = $this->instructorsOf($course);
            $rows = $this->rowsByUser((int)$course->getId());
            // An open period of a published notice is completed again (access row, rounds):
            // assigning a person once more repairs a period that publishing could not finish.
            $versions = $notice->getPublishedAt() !== null ? $this->dues->currentVersions((int)$course->getId()) : null;
            foreach (array_keys($wanted) as $uid) {
                $uid = (string)$uid;
                $entry = ['member_ref' => ReportPerson::memberRef($uid), 'display_name' => ReportPerson::safeDisplayName($this->liveName($uid), $uid)];
                if (isset($instructors[$uid])) {
                    $result['instructors'][] = $entry;
                    continue;
                }
                $row = $rows[$uid] ?? null;
                if ($row !== null && $row->getLeftAt() === null) {
                    if ($row->getDirect() !== true) {
                        // assigned through a group already: now also directly, the period goes on
                        $row->setDirect(true);
                        $this->assignmentMapper->update($row);
                    }
                    if ($versions !== null) {
                        $this->completeOpenPeriod($course, $notice, $row, $versions);
                    }
                    $result['already'][] = $entry;
                    continue;
                }
                if ($this->openPeriod($course, $notice, $uid, $row, self::DETECTED_ACTION)) {
                    $result['added'][] = $entry;
                } else {
                    $result['already'][] = $entry;
                }
            }
            return $result;
        });
    }

    /**
     * Ends the direct assignment of a person, named by the report's member_ref. Someone who is
     * (also) assigned through a group stays until that reason is gone too (409
     * assigned_via_group).
     *
     * @throws NoticeException not_found (404), assigned_via_group (409), busy (409)
     */
    public function removeAssignee(int $courseId, string $memberRef, string $actor): void {
        $course = $this->managedNotice($courseId, $actor);
        $this->lock->run($courseId, function () use ($course, $memberRef): void {
            $row = null;
            foreach ($this->assignmentMapper->findByCourse((int)$course->getId()) as $candidate) {
                if (hash_equals(ReportPerson::memberRef((string)$candidate->getUserId()), $memberRef)) {
                    $row = $candidate;
                    break;
                }
            }
            if ($row === null) {
                throw new NoticeException('not_found', 404);
            }
            if ($row->getLeftAt() !== null) {
                return; // already gone: nothing to do
            }
            if ($row->getDirect() !== true) {
                throw new NoticeException('assigned_via_group', 409);
            }
            $this->closePeriod($course, $row, self::LEFT_REMOVED, self::DETECTED_ACTION);
        });
    }

    /**
     * Removes a member of a notice course through the members list (CourseService::removeMember
     * delegates here; the caller has checked that the actor manages the course). A co-instructor
     * only loses the access row. A learner's period is closed with the reason 'removed' and the
     * access row goes; unlike a normal course, their document opens are NOT deleted.
     */
    public function removeDirect(Course $course, CourseMember $member): void {
        $this->lock->run((int)$course->getId(), function () use ($course, $member): void {
            if ($member->getRole() === 'instructor') {
                $this->courseMemberMapper->delete($member);
                return;
            }
            try {
                $row = $this->assignmentMapper->findByCourseAndUser((int)$course->getId(), (string)$member->getUserId());
            } catch (DoesNotExistException $e) {
                $row = null;
            }
            if ($row === null || $row->getLeftAt() !== null) {
                // no open period: only the access row (a leftover) goes
                $this->courseMemberMapper->delete($member);
                return;
            }
            $this->closePeriod($course, $row, self::LEFT_REMOVED, self::DETECTED_ACTION, $member);
        });
    }

    /**
     * Makes ledger, access mirror and rounds match who is expected (see the class comment).
     * Takes the notice's lock; inside it, call reconcileLocked().
     */
    public function reconcile(Course $course, string $detectedBy = self::DETECTED_ACTION): void {
        $this->lock->run((int)$course->getId(), function () use ($course, $detectedBy): void {
            $this->reconcileLocked($course, $this->noticeOf($course), $detectedBy);
        });
    }

    /**
     * reconcile() for a caller that already holds the notice's lock (publishing). Each person is
     * changed in a short transaction of its own; a person whose change fails is logged and
     * skipped, so one bad row does not stop the others (the next run, or assigning the person
     * again, completes it).
     */
    public function reconcileLocked(Course $course, Notice $notice, string $detectedBy = self::DETECTED_ACTION): void {
        $courseId = (int)$course->getId();
        $instructors = $this->instructorsOf($course);
        $published = $notice->getPublishedAt() !== null;
        $versions = $published ? $this->dues->currentVersions($courseId) : [];
        foreach ($this->assignmentMapper->findByCourse($courseId) as $row) {
            $uid = (string)$row->getUserId();
            $expected = $row->getDirect() === true && !isset($instructors[$uid]);
            try {
                if ($expected && $row->getLeftAt() !== null) {
                    $this->openPeriod($course, $notice, $uid, $row, $detectedBy);
                } elseif (!$expected && $row->getLeftAt() === null) {
                    $reason = isset($instructors[$uid]) ? self::LEFT_INSTRUCTOR : self::LEFT_REMOVED;
                    $this->closePeriod($course, $row, $reason, $detectedBy);
                } elseif ($expected && $published) {
                    $this->completeOpenPeriod($course, $notice, $row, $versions);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Notice reconcile skipped a person: {msg}', ['app' => 'learning', 'msg' => $e->getMessage(), 'course_id' => $courseId]);
            }
        }
    }

    /**
     * The people of a notice as its instructors manage them: every ledger row (open and closed
     * periods), how they are assigned, the state of the group sync, and the notice timezone the
     * dates are shown in.
     *
     * @return array{published: bool, sync_error: string|null, timezone: string, groups: list<array<string, mixed>>, assignees: list<array<string, mixed>>}
     */
    public function listAssignees(int $courseId, string $actor): array {
        $course = $this->managedNotice($courseId, $actor);
        $notice = $this->noticeOf($course);
        $rows = [];
        foreach ($this->assignmentMapper->findByCourse($courseId) as $row) {
            $uid = (string)$row->getUserId();
            $rows[] = [
                'member_ref' => ReportPerson::memberRef($uid),
                'display_name' => ReportPerson::safeDisplayName($row->getDisplayName() ?? $this->liveName($uid), $uid),
                'via' => ['direct' => $row->getDirect() === true, 'groups' => []],
                'first_assigned_at' => $row->getFirstAssignedAt(),
                'assigned_at' => $row->getAssignedAt(),
                'left_at' => $row->getLeftAt(),
                'left_reason' => $row->getLeftReason(),
            ];
        }
        return [
            'published' => $notice->getPublishedAt() !== null,
            'sync_error' => $notice->getSyncError(),
            'timezone' => (string)$notice->getTimezone(),
            'groups' => [],
            'assignees' => $rows,
        ];
    }

    /**
     * Opens (or reopens) a period: ledger row, then, in a published notice, the access row and
     * the rounds of the current versions; audit notice.assigned. One transaction. A concurrent
     * insert of the same row (unique violation) is caught outside it and counts as done.
     *
     * @return bool whether this call opened the period
     */
    private function openPeriod(Course $course, Notice $notice, string $uid, ?NoticeAssignment $row, string $detectedBy): bool {
        $courseId = (int)$course->getId();
        $now = $this->timeFactory->getTime();
        try {
            $this->db->beginTransaction();
            try {
                if ($row === null) {
                    $row = new NoticeAssignment();
                    $row->setCourseId($courseId);
                    $row->setUserId($uid);
                    $row->setFirstAssignedAt($now);
                }
                $row->setDirect(true);
                $row->setDisplayName($this->frozenName($uid));
                $row->setAssignedAt($now);
                $row->setLeftAt(null);
                $row->setLeftReason(null);
                $row->setDetectedBy($detectedBy);
                $row = $row->getId() === null ? $this->assignmentMapper->insert($row) : $this->assignmentMapper->update($row);
                if ($notice->getPublishedAt() !== null) {
                    $this->ensureAccess($courseId, $uid, $now);
                    $this->dues->createFor($notice, [$row], $this->dues->currentVersions($courseId), $now);
                }
                $this->auditService->logComplianceEvent(ComplianceEventTypes::NOTICE_ASSIGNED, $uid, [
                    'course_id' => $courseId,
                    'via' => self::VIA_DIRECT,
                    'detected_by' => $detectedBy,
                ]);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        } catch (DBException $e) {
            if ($e->getReason() !== DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            return false; // another request opened it at the same moment
        }
        return true;
    }

    /**
     * An open period of a published notice that misses its access row or a round (assigned
     * while the notice was a draft, or an earlier run stopped half-way): adds what is missing.
     *
     * @param array<int, \OCA\Learning\Db\NoticeVersion> $versions
     */
    private function completeOpenPeriod(Course $course, Notice $notice, NoticeAssignment $row, array $versions): void {
        $courseId = (int)$course->getId();
        $now = $this->timeFactory->getTime();
        try {
            $this->db->beginTransaction();
            try {
                $this->ensureAccess($courseId, (string)$row->getUserId(), $now);
                $this->dues->createFor($notice, [$row], $versions, $now);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        } catch (DBException $e) {
            if ($e->getReason() !== DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
        }
    }

    /**
     * Closes a period: left_at and the reason, the learner's access row goes (an instructor row
     * is never touched); opens and confirmations stay. Audit notice.unassigned. One transaction.
     */
    private function closePeriod(Course $course, NoticeAssignment $row, string $reason, string $detectedBy, ?CourseMember $member = null): void {
        $courseId = (int)$course->getId();
        $uid = (string)$row->getUserId();
        $this->db->beginTransaction();
        try {
            $row->setLeftAt($this->timeFactory->getTime());
            $row->setLeftReason($reason);
            $row->setDirect(false);
            $this->assignmentMapper->update($row);
            if ($member === null) {
                try {
                    $member = $this->courseMemberMapper->findByCourseAndUser($courseId, $uid);
                } catch (DoesNotExistException $e) {
                    $member = null;
                }
            }
            if ($member !== null && $member->getRole() !== 'instructor') {
                $this->courseMemberMapper->delete($member);
            }
            $this->auditService->logComplianceEvent(ComplianceEventTypes::NOTICE_UNASSIGNED, $uid, [
                'course_id' => $courseId,
                'reason' => $reason,
                'detected_by' => $detectedBy,
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** The learner's access row, only when there is none (an instructor row is never touched). */
    private function ensureAccess(int $courseId, string $uid, int $now): void {
        try {
            $this->courseMemberMapper->findByCourseAndUser($courseId, $uid);
            return;
        } catch (DoesNotExistException $e) {
            // none yet
        }
        $member = new CourseMember();
        $member->setCourseId($courseId);
        $member->setUserId($uid);
        $member->setRole('student');
        $member->setEnrolledAt($now);
        $this->courseMemberMapper->insert($member);
    }

    /**
     * The owner and the co-instructors of the course.
     *
     * @return array<string, true>
     */
    private function instructorsOf(Course $course): array {
        $set = [(string)$course->getInstructorId() => true];
        foreach ($this->courseMemberMapper->findByCourse((int)$course->getId()) as $member) {
            if ($member->getRole() === 'instructor') {
                $set[(string)$member->getUserId()] = true;
            }
        }
        return $set;
    }

    /** @return array<string, NoticeAssignment> uid => ledger row */
    private function rowsByUser(int $courseId): array {
        $rows = [];
        foreach ($this->assignmentMapper->findByCourse($courseId) as $row) {
            $rows[(string)$row->getUserId()] = $row;
        }
        return $rows;
    }

    /**
     * The notice course the actor manages (owner or co-instructor).
     *
     * @throws DoesNotExistException no such course
     * @throws \OCA\Learning\Service\ForbiddenException the actor does not teach it
     * @throws NoticeException 404 'not_a_notice'
     */
    private function managedNotice(int $courseId, string $actor): Course {
        $course = $this->courseService->assertInstructorOfCourse($courseId, $actor);
        if (!NoticePolicy::isNotice($course)) {
            throw new NoticeException('not_a_notice', 404);
        }
        return $course;
    }

    private function noticeOf(Course $course): Notice {
        try {
            return $this->noticeMapper->findByCourse((int)$course->getId());
        } catch (DoesNotExistException $e) {
            throw new NoticeException('not_a_notice', 404);
        }
    }

    private function liveName(string $uid): ?string {
        return $this->userManager->get($uid)?->getDisplayName();
    }

    /** The name kept with the period (at most 255 characters, as the column). */
    private function frozenName(string $uid): ?string {
        $name = $this->liveName($uid);
        return $name === null ? null : mb_substr($name, 0, 255);
    }
}
