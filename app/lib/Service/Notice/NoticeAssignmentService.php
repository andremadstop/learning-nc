<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeGroup;
use OCA\Learning\Db\NoticeGroupMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\ComplianceEventTypes;
use OCA\Learning\Service\CourseEnrollmentService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\GroupAccessPolicy;
use OCA\Learning\Service\ReportPerson;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DBException;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * The single place that changes who is assigned to a notice.
 *
 * The ledger (learning_notice_assign) holds one row per person and notice with the current or
 * last assignment period; leaving closes it (left_at, left_reason), coming back reopens the same
 * row with a new start and keeps the ended period in learning_notice_periods.
 * learning_course_members stays a pure access mirror: a learner row exists while the period is open AND the notice is published, so a draft stays invisible to learners
 * (the course list, the download and the confirmation all go by the member row). Leaving a
 * notice never deletes what the person did: the opens and confirmations of its documents stay
 * as evidence.
 *
 * Who is expected: everyone assigned directly, plus the members of the linked groups
 * (learning_notice_groups), minus the owner and the co-instructors. Groups are followed
 * continuously: whoever joins a linked group is assigned, whoever leaves it leaves the notice
 * ('group_left'), unless they are also assigned directly or through another group. The ledger
 * records only whether a person is assigned directly; through which groups is read live.
 *
 * reconcile() makes the ledger, the access mirror and the rounds (NoticeDueService) match that,
 * one short transaction per person, idempotent. Safety rules:
 *  - a group above notice_max_group_members (default 5000) blocks the whole notice: nothing is
 *    written, sync_error = 'group_too_large' is shown until the group is small enough or unlinked;
 *  - a linked group that cannot be resolved (a directory that does not answer) removes nobody.
 *    Only when its deletion was announced (GroupDeletedEvent) or the sync job did not find it in
 *    two runs in a row is it treated as gone: its link goes and its members leave
 *    ('group_deleted').
 *
 * Every change runs under the notice's lock (NoticeLock), which is not re-entrant: the public
 * entry points take it once, the *Locked methods expect it. The group listeners and the sync job
 * only try it (tryRun) and leave a busy notice to the next run.
 */
class NoticeAssignmentService {
    public const LEFT_REMOVED = 'removed';
    public const LEFT_INSTRUCTOR = 'instructor';
    public const LEFT_GROUP_LEFT = 'group_left';
    public const LEFT_GROUP_UNLINKED = 'group_unlinked';
    public const LEFT_GROUP_DELETED = 'group_deleted';
    public const DETECTED_ACTION = 'action';
    public const DETECTED_EVENT = 'event';
    public const DETECTED_JOB = 'job';
    public const VIA_DIRECT = 'direct';
    public const VIA_GROUP = 'group';
    /** People per request, as for enrolment (CourseEnrollmentService::MAX_USER_IDS). */
    public const MAX_USER_IDS = 200;
    /** Groups per request, as for enrolment (CourseEnrollmentService::MAX_GROUP_IDS). */
    public const MAX_GROUP_IDS = 20;
    public const DEFAULT_MAX_GROUP_MEMBERS = 5000;
    /** Members read per call when a group is read page by page. */
    public const GROUP_PAGE_SIZE = 500;
    /** Job runs in a row a linked group must be missing before its members leave. */
    public const GONE_AFTER_RUNS = 2;
    public const SYNC_GROUP_TOO_LARGE = 'group_too_large';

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
        private NoticeGroupMapper $groupMapper,
        private IGroupManager $groupManager,
        private GroupAccessPolicy $groupAccess,
        private IAppConfig $appConfig,
        private CourseMapper $courseMapper,
        private ?NoticeNotificationQueue $notifications = null,
    ) {
    }

    /**
     * Assigns people directly and links groups. Each typed id is resolved to the account (exact
     * uid); an account the actor could not share with is reported like a missing one. A group is
     * linked only if the actor may use it (GroupAccessPolicy, checked once now; the link is
     * trusted afterwards) and is stored under its canonical id; its members follow from then on.
     * The owner and the co-instructors are not assigned (they manage the notice).
     *
     * @param list<mixed> $userIds
     * @param list<mixed> $groupIds
     * @return array{added: list<array{member_ref: string, display_name: string}>, already: list<array{member_ref: string, display_name: string}>, instructors: list<array{member_ref: string, display_name: string}>, not_found: list<string>, groups_linked: list<array{group_id: string, display_name: string}>, groups_already: list<array{group_id: string, display_name: string}>, groups_unavailable: list<string>, group_members_added: int, sync_error: string|null}
     * @throws NoticeException too_many (400), too_many_groups (400), invalid_user_ids (400),
     *         invalid_group_ids (400), not_a_notice (404), busy (409)
     */
    public function addAssignees(int $courseId, array $userIds, string $actor, array $groupIds = []): array {
        $course = $this->managedNotice($courseId, $actor);
        if (count($userIds) > self::MAX_USER_IDS) {
            throw new NoticeException('too_many', 400, ['max' => self::MAX_USER_IDS]);
        }
        if (count($groupIds) > self::MAX_GROUP_IDS) {
            throw new NoticeException('too_many_groups', 400, ['max' => self::MAX_GROUP_IDS]);
        }
        $result = [
            'added' => [], 'already' => [], 'instructors' => [], 'not_found' => [],
            'groups_linked' => [], 'groups_already' => [], 'groups_unavailable' => [],
            'group_members_added' => 0, 'sync_error' => null,
        ];
        $wanted = [];
        foreach ($userIds as $typed) {
            if (!is_string($typed)) {
                throw new NoticeException('invalid_user_ids');
            }
            $uid = $this->enrollment->canonicalUid($typed);
            if ($uid === null || !$this->groupAccess->mayUseUser($uid, $actor)) {
                $result['not_found'][] = mb_substr(trim($typed), 0, 64);
                continue;
            }
            $wanted[$uid] = true;
        }
        /** @var array<string, IGroup> $groups canonical gid => group */
        $groups = [];
        foreach ($groupIds as $typed) {
            if (!is_string($typed)) {
                throw new NoticeException('invalid_group_ids');
            }
            $group = trim($typed) === '' ? null : $this->groupAccess->usableGroup($typed, $actor);
            if ($group === null) {
                $result['groups_unavailable'][] = mb_substr(trim($typed), 0, 64);
                continue;
            }
            $groups[$group->getGID()] = $group;
        }
        if ($wanted === [] && $groups === []) {
            return $result;
        }

        return $this->lock->run($courseId, function () use ($course, $wanted, $groups, $result, $actor): array {
            $courseId = (int)$course->getId();
            $notice = $this->noticeOf($course);
            $linked = [];
            foreach ($this->groupMapper->findByCourse($courseId) as $link) {
                $linked[(string)$link->getGroupId()] = $link;
            }
            $newLinks = 0;
            foreach ($groups as $gid => $group) {
                $gid = (string)$gid;
                $entry = ['group_id' => $gid, 'display_name' => self::groupName($group)];
                if (isset($linked[$gid])) {
                    if ($linked[$gid]->getUnlinkRequestedAt() !== null && !self::isGone($linked[$gid])) {
                        // linked again before its waiting unlink ran: it stays linked
                        $linked[$gid]->setUnlinkRequestedAt(null);
                        $this->groupMapper->update($linked[$gid]);
                        $result['groups_linked'][] = $entry;
                        $newLinks++;
                        continue;
                    }
                    $result['groups_already'][] = $entry;
                    continue;
                }
                $link = new NoticeGroup();
                $link->setCourseId($courseId);
                $link->setGroupId($gid);
                $link->setLinkedBy($actor);
                $link->setLinkedAt($this->timeFactory->getTime());
                $link->setMissingSince(null);
                $link->setMissingRuns(0);
                $link->setUnlinkRequestedAt(null);
                try {
                    $this->groupMapper->insert($link); // no transaction around it (unique violation)
                } catch (DBException $e) {
                    if ($e->getReason() !== DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                        throw $e;
                    }
                    $result['groups_already'][] = $entry;
                    continue;
                }
                $result['groups_linked'][] = $entry;
                $newLinks++;
            }

            if ($wanted !== []) {
                $instructors = $this->instructorsOf($course);
                $rows = $this->rowsByUser($courseId);
                // An open period of a published notice is completed again (access row, rounds):
                // assigning a person once more repairs a period that publishing could not finish.
                $versions = $notice->getPublishedAt() !== null ? $this->dues->currentVersions($courseId) : null;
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
                    if ($this->openPeriod($course, $notice, $uid, $row, self::DETECTED_ACTION, true)) {
                        $result['added'][] = $entry;
                    } else {
                        $result['already'][] = $entry;
                    }
                }
            }

            if ($newLinks > 0) {
                $result['group_members_added'] = $this->reconcileLocked($course, $notice, self::DETECTED_ACTION)['opened'];
            }
            $result['sync_error'] = $notice->getSyncError();
            return $result;
        });
    }

    /**
     * Ends the direct assignment of a person, named by the report's member_ref. Someone who is
     * also in a linked group stays, now through the group only; someone assigned only through a
     * group cannot be removed here (409 assigned_via_group with the group ids): unlink the group
     * or take them out of it.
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
            $this->endDirectLocked($course, $row);
        });
    }

    /**
     * Removes a member of a notice course through the members list (CourseService::removeMember
     * delegates here; the caller has checked that the actor manages the course). A co-instructor
     * loses the access row; one who is in a linked group is then assigned through it. A learner's direct assignment ends as with removeAssignee(); a
     * closed period takes the access row with it, but unlike a normal course their document opens
     * are NOT deleted.
     *
     * @throws NoticeException assigned_via_group (409), busy (409)
     */
    public function removeDirect(Course $course, CourseMember $member): void {
        $this->lock->run((int)$course->getId(), function () use ($course, $member): void {
            if ($member->getRole() === 'instructor') {
                $this->courseMemberMapper->delete($member);
                // no longer an instructor: still in a linked group, they are assigned through it now
                $this->reconcileUserLocked($course, $this->noticeOf($course), (string)$member->getUserId(), self::DETECTED_ACTION);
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
            $this->endDirectLocked($course, $row, $member);
        });
    }

    /**
     * The direct reason of an open period ends. Still in a linked group: the period goes on
     * through it. Only through a group: 409 with the groups. Otherwise the period closes.
     */
    private function endDirectLocked(Course $course, NoticeAssignment $row, ?CourseMember $member = null): void {
        $groups = $this->linkedGroupsOf($course, (string)$row->getUserId());
        if ($row->getDirect() !== true) {
            throw new NoticeException('assigned_via_group', 409, ['groups' => $groups]);
        }
        if ($groups !== []) {
            $row->setDirect(false);
            $this->assignmentMapper->update($row);
            return;
        }
        $this->closePeriod($course, $row, self::LEFT_REMOVED, self::DETECTED_ACTION, $member);
    }

    /**
     * Unlinks a group: its members leave the notice ('group_unlinked') unless they are assigned
     * directly or through another linked group.
     *
     * The reason 'group_unlinked' exists only while the link does, so the link is first marked
     * (unlink_requested_at) and then removed by the reconcile that closes its people. While another
     * linked group does not answer or is too large nobody can leave: the marked link then stays,
     * explains nobody any more, and the first run that can close people removes it (with the same
     * reason). The unlinked group itself may be unreadable or too large: then everyone it leaves
     * unexplained leaves as unlinked.
     *
     * @return array{opened: int, closed: int, pending: bool} pending = the link waits for such a run
     * @throws NoticeException not_found (404), not_a_notice (404), busy (409)
     */
    public function unlinkGroup(int $courseId, string $groupId, string $actor): array {
        $course = $this->managedNotice($courseId, $actor);
        return $this->lock->run($courseId, function () use ($course, $groupId): array {
            $link = null;
            foreach ($this->groupMapper->findByCourse((int)$course->getId()) as $candidate) {
                if ((string)$candidate->getGroupId() === $groupId) {
                    $link = $candidate;
                    break;
                }
            }
            if ($link === null) {
                throw new NoticeException('not_found', 404);
            }
            if ($link->getUnlinkRequestedAt() === null) {
                $link->setUnlinkRequestedAt($this->timeFactory->getTime());
                $this->groupMapper->update($link);
            }
            $stats = $this->reconcileLocked($course, $this->noticeOf($course), self::DETECTED_ACTION);
            $pending = false;
            foreach ($this->groupMapper->findByCourse((int)$course->getId()) as $candidate) {
                if ((string)$candidate->getGroupId() === $groupId) {
                    $pending = true;
                }
            }
            return $stats + ['pending' => $pending];
        });
    }

    /**
     * Makes ledger, access mirror and rounds match who is expected (see the class comment).
     * Takes the notice's lock; inside it, call reconcileLocked().
     *
     * @return array{opened: int, closed: int}
     */
    public function reconcile(Course $course, string $detectedBy = self::DETECTED_ACTION): array {
        return $this->lock->run((int)$course->getId(), function () use ($course, $detectedBy): array {
            return $this->reconcileLocked($course, $this->noticeOf($course), $detectedBy);
        });
    }

    /**
     * reconcile() for a caller that already holds the notice's lock (publishing, linking, the
     * sync job). Each person is changed in a short transaction of its own; a person whose change
     * fails is logged and skipped, so one bad row does not stop the others (the next run, or
     * assigning the person again, completes it).
     *
     * Only a run of the sync job (detectedBy 'job') counts a missing group's runs: a click on
     * "sync now" or a group event must never bring a flapping group closer to "gone".
     *
     * @param list<string> $deletedGroupIds groups whose deletion was announced (GroupDeletedEvent)
     * @return array{opened: int, closed: int}
     */
    public function reconcileLocked(Course $course, Notice $notice, string $detectedBy = self::DETECTED_ACTION, array $deletedGroupIds = []): array {
        $courseId = (int)$course->getId();
        $now = $this->timeFactory->getTime();
        $stats = ['opened' => 0, 'closed' => 0];

        // 1. Read the linked groups (no person is changed before all of them were read).
        $members = []; // uid => list of linked group ids
        $tooLarge = false;
        $unresolved = false;
        $gone = [];
        $unlinking = []; // links whose unlink waits for this run (unlink_requested_at)
        /** @var array<string, true> $unlinkedMembers members of the groups being unlinked */
        $unlinkedMembers = [];
        $unlinkedUnknown = false; // a group being unlinked cannot be read completely
        $touched = [];
        $cap = $this->maxGroupMembers();
        foreach ($this->groupMapper->findByCourse($courseId) as $link) {
            $gid = (string)$link->getGroupId();
            $deleted = in_array($gid, $deletedGroupIds, true) || self::isGone($link);
            if (!$deleted && $link->getUnlinkRequestedAt() !== null) {
                // explains nobody any more; who it leaves unexplained leaves as unlinked
                $unlinking[] = $link;
                $group = $this->groupManager->get($gid);
                $uids = $group !== null ? GroupAccessPolicy::memberUids($group, $cap, self::GROUP_PAGE_SIZE) : [];
                if ($group === null || count($uids) > $cap) {
                    $unlinkedUnknown = true;
                } else {
                    $unlinkedMembers += array_fill_keys($uids, true);
                }
                continue;
            }
            $group = $deleted ? null : $this->groupManager->get($gid);
            if ($group === null) {
                $runs = (int)$link->getMissingRuns();
                if ($detectedBy === self::DETECTED_JOB && !$deleted) {
                    $link->setMissingRuns(++$runs);
                    if ($link->getMissingSince() === null) {
                        $link->setMissingSince($now);
                    }
                    $touched[] = $link;
                }
                if ($deleted || $runs >= self::GONE_AFTER_RUNS) {
                    $gone[] = $link;
                } else {
                    $unresolved = true;
                }
                continue;
            }
            if ((int)$link->getMissingRuns() !== 0 || $link->getMissingSince() !== null) {
                $link->setMissingRuns(0);
                $link->setMissingSince(null);
                $touched[] = $link;
            }
            $uids = GroupAccessPolicy::memberUids($group, $cap, self::GROUP_PAGE_SIZE);
            if (count($uids) > $cap) {
                $tooLarge = true;
                continue;
            }
            foreach ($uids as $uid) {
                $members[$uid][] = $gid;
            }
        }
        foreach ($touched as $link) {
            $this->groupMapper->update($link);
        }

        // 2. A group above the limit blocks the notice: no person is changed (never half a sync).
        // A marked unlink stays marked until a run can close its people.
        if ($tooLarge) {
            $this->noticeMapper->setSyncError($notice, self::SYNC_GROUP_TOO_LARGE, $now);
            $this->logger->warning('Notice {course}: a linked group is larger than {cap} people; nobody is synced until it is smaller or unlinked', [
                'app' => 'learning', 'course' => $courseId, 'cap' => $cap,
            ]);
            return $stats;
        }
        $this->noticeMapper->setSyncError($notice, null, $now);
        if (!$unresolved) {
            // while another group does not answer nobody leaves, so a gone or unlinked link stays
            // until then: its members must still leave with its reason when that run comes
            foreach (array_merge($gone, $unlinking) as $link) {
                $this->groupMapper->delete($link);
            }
        }

        // 3. Make the ledger match.
        $instructors = $this->instructorsOf($course);
        $published = $notice->getPublishedAt() !== null;
        $versions = $published ? $this->dues->currentVersions($courseId) : [];
        $rows = $this->rowsByUser($courseId);
        foreach (array_keys($members) as $uid) {
            $uid = (string)$uid;
            $row = $rows[$uid] ?? null;
            if (isset($instructors[$uid]) || ($row !== null && $row->getLeftAt() === null)) {
                continue;
            }
            try {
                if ($this->openPeriod($course, $notice, $uid, $row, $detectedBy, false)) {
                    $stats['opened']++;
                }
            } catch (\Throwable $e) {
                $this->skipped($courseId, $e);
            }
            unset($rows[$uid]);
        }
        foreach ($rows as $uid => $row) {
            $uid = (string)$uid;
            $instructor = isset($instructors[$uid]);
            $expected = !$instructor && ($row->getDirect() === true || isset($members[$uid]));
            try {
                if ($expected && $row->getLeftAt() !== null) {
                    if ($this->openPeriod($course, $notice, $uid, $row, $detectedBy, $row->getDirect() === true)) {
                        $stats['opened']++;
                    }
                } elseif (!$expected && $row->getLeftAt() === null) {
                    if ($instructor) {
                        $reason = self::LEFT_INSTRUCTOR;
                    } elseif ($unresolved) {
                        continue; // a group that does not answer: nobody is removed this time
                    } elseif (isset($unlinkedMembers[$uid]) || $unlinkedUnknown) {
                        // an unlinked group that cannot be read: nothing else explains a leave in this run
                        $reason = self::LEFT_GROUP_UNLINKED;
                    } elseif ($gone !== []) {
                        $reason = self::LEFT_GROUP_DELETED;
                    } else {
                        $reason = self::LEFT_GROUP_LEFT;
                    }
                    $this->closePeriod($course, $row, $reason, $detectedBy);
                    $stats['closed']++;
                } elseif ($expected && $published) {
                    $this->completeOpenPeriod($course, $notice, $row, $versions);
                }
            } catch (\Throwable $e) {
                $this->skipped($courseId, $e);
            }
        }
        return $stats;
    }

    /**
     * A link whose group is gone for good: its deletion was announced (markGone) or the job did
     * not find it in GONE_AFTER_RUNS runs in a row. A group created again under the same id is a
     * different group, never linked by an instructor: such a link stays gone until a run deletes it.
     */
    public static function isGone(NoticeGroup $link): bool {
        return (int)$link->getMissingRuns() >= self::GONE_AFTER_RUNS;
    }

    /**
     * A person joined or left a group (UserAddedEvent, UserRemovedEvent): every notice linked to
     * that group checks this one person, under its lock if it is free now. A busy notice is left
     * to the sync job. Never throws: a group change of an administrator must not fail because of
     * a notice.
     */
    public function onGroupMembershipChanged(string $groupId, string $uid): void {
        try {
            $links = $this->groupMapper->findByGroup($groupId);
        } catch (\Throwable $e) {
            $this->logger->warning('Notice group change could not be read: {msg}', ['app' => 'learning', 'msg' => $e->getMessage()]);
            return;
        }
        foreach ($links as $link) {
            $courseId = (int)$link->getCourseId();
            try {
                $course = $this->syncableCourse($courseId);
                if ($course === null) {
                    continue;
                }
                $done = $this->lock->tryRun($courseId, function () use ($course, $uid): void {
                    $this->reconcileUserLocked($course, $this->noticeOf($course), $uid, self::DETECTED_EVENT);
                });
                if (!$done) {
                    $this->logger->info('Notice {course} is busy; the sync job takes over the group change', ['app' => 'learning', 'course' => $courseId]);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Notice {course}: a group change could not be applied, the sync job retries: {msg}', [
                    'app' => 'learning', 'course' => $courseId, 'msg' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * A group was deleted (GroupDeletedEvent): its links are marked gone at once, without a lock,
     * and every linked notice is reconciled if it is free now; a busy one is closed by the sync
     * job's next run (the mark makes it treat the group as gone). Never throws.
     */
    public function onGroupDeleted(string $groupId): void {
        try {
            $links = $this->groupMapper->findByGroup($groupId);
            if ($links === []) {
                return;
            }
            $this->groupMapper->markGone($groupId, self::GONE_AFTER_RUNS, $this->timeFactory->getTime());
        } catch (\Throwable $e) {
            $this->logger->warning('Notice: a deleted group could not be marked: {msg}', ['app' => 'learning', 'msg' => $e->getMessage()]);
            return;
        }
        foreach ($links as $link) {
            $courseId = (int)$link->getCourseId();
            try {
                $course = $this->syncableCourse($courseId);
                if ($course === null) {
                    continue;
                }
                $this->lock->tryRun($courseId, function () use ($course, $groupId): void {
                    $this->reconcileLocked($course, $this->noticeOf($course), self::DETECTED_EVENT, [$groupId]);
                });
            } catch (\Throwable $e) {
                $this->logger->warning('Notice {course}: a deleted group could not be applied, the sync job retries: {msg}', [
                    'app' => 'learning', 'course' => $courseId, 'msg' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * reconcile() for one person (the group listeners' fast path; the caller holds the lock).
     * A notice blocked by a too large group is left alone (the job owns it), and so is one whose
     * linked group of this person has grown above the limit since (the flag is set here, nobody is
     * written). A linked group that does not answer, one that is gone or one whose unlink waits
     * (their people leave through the full reconcile, with the reason of that link) keeps everyone
     * it might explain.
     */
    public function reconcileUserLocked(Course $course, Notice $notice, string $uid, string $detectedBy): void {
        if ($notice->getSyncError() !== null) {
            return;
        }
        $user = $this->userManager->get($uid);
        if ($user === null) {
            return; // a deleted account: UserDeletedListener removes its rows
        }
        $courseId = (int)$course->getId();
        $userGroups = $this->groupManager->getUserGroupIds($user);
        $inGroup = false;
        $unresolved = false;
        $cap = $this->maxGroupMembers();
        foreach ($this->groupMapper->findByCourse($courseId) as $link) {
            $gid = (string)$link->getGroupId();
            if (self::isGone($link) || $link->getUnlinkRequestedAt() !== null) {
                $unresolved = true; // explains nobody; who leaves through it is closed by a full run
                continue;
            }
            $group = $this->groupManager->get($gid);
            if ($group === null) {
                $unresolved = true;
                continue;
            }
            if (in_array($gid, $userGroups, true)) {
                if (self::groupSize($group, $cap) > $cap) {
                    $this->noticeMapper->setSyncError($notice, self::SYNC_GROUP_TOO_LARGE, $this->timeFactory->getTime());
                    return;
                }
                $inGroup = true;
            }
        }
        try {
            $row = $this->assignmentMapper->findByCourseAndUser($courseId, $uid);
        } catch (DoesNotExistException $e) {
            $row = null;
        }
        $instructor = isset($this->instructorsOf($course)[$uid]);
        $direct = $row !== null && $row->getLeftAt() === null && $row->getDirect() === true;
        $expected = !$instructor && ($direct || $inGroup);
        if ($expected && ($row === null || $row->getLeftAt() !== null)) {
            $this->openPeriod($course, $notice, $uid, $row, $detectedBy, false);
        } elseif ($expected && $row !== null && $notice->getPublishedAt() !== null) {
            $this->completeOpenPeriod($course, $notice, $row, $this->dues->currentVersions($courseId));
        } elseif (!$expected && $row !== null && $row->getLeftAt() === null) {
            if ($instructor) {
                $this->closePeriod($course, $row, self::LEFT_INSTRUCTOR, $detectedBy);
            } elseif (!$unresolved) {
                $this->closePeriod($course, $row, self::LEFT_GROUP_LEFT, $detectedBy);
            }
        }
    }

    /**
     * The people of a notice as its instructors manage them: every ledger row (open and closed
     * periods), how they are assigned (directly, through which linked groups), the linked groups,
     * the state of the group sync, and the notice timezone the dates are shown in.
     *
     * @return array{published: bool, sync_error: string|null, sync_error_at: int|null, max_group_members: int, timezone: string, groups: list<array<string, mixed>>, assignees: list<array<string, mixed>>}
     */
    public function listAssignees(int $courseId, string $actor): array {
        $course = $this->managedNotice($courseId, $actor);
        $notice = $this->noticeOf($course);
        [$groups, $byUser] = $this->linkedGroups($courseId);
        $pending = array_fill_keys($this->pendingAccess($notice), true);
        $rows = [];
        foreach ($this->assignmentMapper->findByCourse($courseId) as $row) {
            $uid = (string)$row->getUserId();
            $rows[] = [
                'member_ref' => ReportPerson::memberRef($uid),
                'display_name' => ReportPerson::safeDisplayName($row->getDisplayName() ?? $this->liveName($uid), $uid),
                'via' => ['direct' => $row->getDirect() === true, 'groups' => $row->getLeftAt() === null ? ($byUser[$uid] ?? []) : []],
                'first_assigned_at' => $row->getFirstAssignedAt(),
                'assigned_at' => $row->getAssignedAt(),
                'left_at' => $row->getLeftAt(),
                'left_reason' => $row->getLeftReason(),
                'access_pending' => isset($pending[$uid]),
            ];
        }
        return [
            'published' => $notice->getPublishedAt() !== null,
            'sync_error' => $notice->getSyncError(),
            'sync_error_at' => $notice->getSyncErrorAt(),
            'max_group_members' => $this->maxGroupMembers(),
            'timezone' => (string)$notice->getTimezone(),
            'groups' => $groups,
            'assignees' => $rows,
        ];
    }

    /**
     * Who is assigned to the published notice but still has no access row: setting it up failed
     * (it is logged). Every reconcile tries again; their deadline starts with the access. A failed
     * read is an error, never "nobody".
     *
     * @return list<string> user ids
     */
    public function pendingAccess(Notice $notice): array {
        if ($notice->getPublishedAt() === null) {
            return [];
        }
        $courseId = (int)$notice->getCourseId();
        $access = [];
        foreach ($this->courseMemberMapper->findByCourse($courseId) as $member) {
            $access[(string)$member->getUserId()] = true;
        }
        $pending = [];
        foreach ($this->assignmentMapper->findByCourse($courseId) as $row) {
            if ($row->getLeftAt() === null && !isset($access[(string)$row->getUserId()])) {
                $pending[] = (string)$row->getUserId();
            }
        }
        return $pending;
    }

    /**
     * Through which linked groups each person is assigned right now (the report's "via"). Best
     * effort for a read path: a group that cannot be read is left out.
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, list<string>>} the linked groups, uid => group ids
     */
    public function linkedGroups(int $courseId): array {
        $groups = [];
        $byUser = [];
        $cap = $this->maxGroupMembers();
        foreach ($this->groupMapper->findByCourse($courseId) as $link) {
            $gid = (string)$link->getGroupId();
            $group = null;
            $count = null;
            try {
                $group = self::isGone($link) ? null : $this->groupManager->get($gid);
                if ($group !== null) {
                    $uids = GroupAccessPolicy::memberUids($group, $cap, self::GROUP_PAGE_SIZE);
                    $count = count($uids);
                    if ($link->getUnlinkRequestedAt() === null) {
                        foreach (array_slice($uids, 0, $cap) as $uid) {
                            $byUser[$uid][] = $gid;
                        }
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Notice {course}: a linked group could not be read: {msg}', ['app' => 'learning', 'course' => $courseId, 'msg' => $e->getMessage()]);
            }
            $groups[] = [
                'group_id' => $gid,
                'display_name' => $group !== null ? self::groupName($group) : $gid,
                'available' => $group !== null,
                'member_count' => $count,
                'too_large' => $count !== null && $count > $cap,
                'linked_at' => $link->getLinkedAt(),
                'missing_since' => $link->getMissingSince(),
                // unlinked, waiting for a run that can close its people (another group blocks)
                'unlink_pending' => $link->getUnlinkRequestedAt() !== null,
            ];
        }
        return [$groups, $byUser];
    }

    /**
     * How many members a group has, as far as the limit needs to know: the backend's count when it
     * gives one, else the members read page by page up to one above the limit.
     */
    private static function groupSize(IGroup $group, int $cap): int {
        $count = $group->count('');
        if (is_int($count)) {
            return $count;
        }
        return count(GroupAccessPolicy::memberUids($group, $cap, self::GROUP_PAGE_SIZE));
    }

    /**
     * The linked groups (resolvable now, not gone, not being unlinked) a person is in.
     *
     * @return list<string>
     */
    private function linkedGroupsOf(Course $course, string $uid): array {
        $user = $this->userManager->get($uid);
        if ($user === null) {
            return [];
        }
        $userGroups = $this->groupManager->getUserGroupIds($user);
        $in = [];
        foreach ($this->groupMapper->findByCourse((int)$course->getId()) as $link) {
            $gid = (string)$link->getGroupId();
            if (in_array($gid, $userGroups, true) && !self::isGone($link) && $link->getUnlinkRequestedAt() === null && $this->groupManager->get($gid) !== null) {
                $in[] = $gid;
            }
        }
        return $in;
    }

    /**
     * Opens (or reopens) a period: ledger row, then, in a published notice, the access row and
     * the rounds of the current versions; audit notice.assigned. One transaction. A concurrent
     * insert of the same row (unique violation) is caught outside it and counts as done. In a
     * published notice the person's bell is noted after the commit (NoticeNotificationQueue).
     *
     * @param bool $direct assigned directly (true) or through a linked group (false)
     * @return bool whether this call opened the period
     */
    private function openPeriod(Course $course, Notice $notice, string $uid, ?NoticeAssignment $row, string $detectedBy, bool $direct): bool {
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
                } elseif ($row->getLeftAt() !== null) {
                    $this->assignmentMapper->keepEndedPeriod($row, $now);
                }
                $row->setDirect($direct);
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
                // the group's id is not logged: contexts carry ids, hashes and numbers, a group id is a name
                $this->auditService->logComplianceEvent(ComplianceEventTypes::NOTICE_ASSIGNED, $uid, [
                    'course_id' => $courseId,
                    'via' => $direct ? self::VIA_DIRECT : self::VIA_GROUP,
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
        if ($notice->getPublishedAt() !== null) {
            // committed: the bell goes out once the notice's lock is released (NoticeLock)
            $this->notifications?->assigned($courseId, $uid);
        }
        return true;
    }

    /**
     * An open period of a published notice that misses its access row or a round (assigned
     * while the notice was a draft, or an earlier run stopped half-way): adds what is missing.
     * Access given here starts the missing rounds now, not at the publication the person missed.
     * New rounds note the person's "please confirm" bell, sent after the lock is released.
     *
     * @param array<int, \OCA\Learning\Db\NoticeVersion> $versions
     */
    private function completeOpenPeriod(Course $course, Notice $notice, NoticeAssignment $row, array $versions): void {
        $courseId = (int)$course->getId();
        $now = $this->timeFactory->getTime();
        try {
            $this->db->beginTransaction();
            try {
                $given = $this->ensureAccess($courseId, (string)$row->getUserId(), $now);
                $inserted = $this->dues->createFor($notice, [$row], $versions, $now, $given ? $now : null);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        } catch (DBException $e) {
            if ($e->getReason() !== DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            return;
        }
        // Only when rounds were missing (publishing a draft, a repair): the sync job completes
        // every open period on every run and must not ring anybody's bell again.
        if ($inserted > 0) {
            $this->notifications?->assigned($courseId, (string)$row->getUserId());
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
            $row->setDetectedBy($detectedBy); // how the latest change of the period was found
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

    /**
     * The learner's access row, only when there is none (an instructor row is never touched).
     *
     * @return bool whether this call gave the access
     */
    private function ensureAccess(int $courseId, string $uid, int $now): bool {
        try {
            $this->courseMemberMapper->findByCourseAndUser($courseId, $uid);
            return false;
        } catch (DoesNotExistException $e) {
            // none yet
        }
        $member = new CourseMember();
        $member->setCourseId($courseId);
        $member->setUserId($uid);
        $member->setRole('student');
        $member->setEnrolledAt($now);
        $this->courseMemberMapper->insert($member);
        return true;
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
     * The most members a linked group may have (app value notice_max_group_members, default
     * 5000). Larger ones block the notice's sync instead of syncing half of them.
     */
    public function maxGroupMembers(): int {
        try {
            $max = $this->appConfig->getValueInt('learning', 'notice_max_group_members', self::DEFAULT_MAX_GROUP_MEMBERS);
        } catch (\Throwable $e) {
            // stored with another type (occ config:app:set --type=string): read it as text
            $max = (int)$this->appConfig->getValueString('learning', 'notice_max_group_members', (string)self::DEFAULT_MAX_GROUP_MEMBERS);
        }
        return $max > 0 ? $max : self::DEFAULT_MAX_GROUP_MEMBERS;
    }

    /**
     * A notice course the group sync works on, or null: not a notice, archived, or gone.
     */
    public function syncableCourse(int $courseId): ?Course {
        try {
            $course = $this->courseMapper->findById($courseId);
        } catch (DoesNotExistException $e) {
            return null;
        }
        if (!NoticePolicy::isNotice($course) || $course->getStatus() === 'archived') {
            return null;
        }
        return $course;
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

    public function noticeOf(Course $course): Notice {
        try {
            return $this->noticeMapper->findByCourse((int)$course->getId());
        } catch (DoesNotExistException $e) {
            throw new NoticeException('not_a_notice', 404);
        }
    }

    private function skipped(int $courseId, \Throwable $e): void {
        $this->logger->warning('Notice reconcile skipped a person: {msg}', ['app' => 'learning', 'msg' => $e->getMessage(), 'course_id' => $courseId]);
    }

    private static function groupName(IGroup $group): string {
        $name = $group->getDisplayName();
        return $name !== '' ? $name : $group->getGID();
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
