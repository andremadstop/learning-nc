<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Share\IManager as IShareManager;

/**
 * Who may use which group and which account when people are added to a course or a notice, and
 * how a group's members are read without pulling a huge one into memory. One rule for course
 * enrolment (CourseEnrollmentService) and for notices (NoticeAssignmentService).
 *
 * - A group is usable like core's GroupPlugin allows sharing with it (group sharing on, not hidden
 *   from collaboration). Adding a group reveals its members, which sharing never does, so whenever
 *   the instance restricts sharing or enumeration ("share only with own groups", enumeration off,
 *   limited to own groups or to the phone book) a non-admin may only use groups they are in
 *   themselves (with "share only with own groups", minus the admin's exclusion list, as in core).
 *   A missing group and a forbidden one look the same.
 * - An account is usable with "share only with own groups" only when it shares one of the
 *   caller's (not excluded) groups, as core's UserPlugin allows for sharing.
 */
class GroupAccessPolicy {
    public function __construct(
        private IGroupManager $groupManager,
        private IShareManager $shareManager,
        private IUserManager $userManager,
    ) {
    }

    /**
     * The group, if the caller may use it; null for a missing or a forbidden group alike.
     */
    public function usableGroup(string $groupId, string $actorId): ?IGroup {
        $group = $this->groupManager->get($groupId);
        if ($group === null) {
            return null;
        }
        if (!$this->shareManager->allowGroupSharing() || $group->hideFromCollaboration()) {
            return null;
        }
        $groupMembersOnly = $this->shareManager->shareWithGroupMembersOnly();
        $restricted = $groupMembersOnly
            || !$this->shareManager->allowEnumeration()
            || $this->shareManager->limitEnumerationToGroups()
            || $this->shareManager->limitEnumerationToPhone();
        if (!$restricted || $this->isAdmin($actorId)) {
            return $group;
        }
        $actor = $this->userManager->get($actorId);
        if ($actor === null) {
            return null;
        }
        $allowed = $this->groupManager->getUserGroupIds($actor);
        if ($groupMembersOnly) {
            $allowed = array_diff($allowed, $this->shareManager->shareWithGroupMembersOnlyExcludeGroupsList());
        }
        return in_array($group->getGID(), $allowed, true) ? $group : null;
    }

    /**
     * May the caller add this account (see the class comment)?
     */
    public function mayUseUser(string $uid, string $actorId): bool {
        if ($uid === $actorId || !$this->shareManager->shareWithGroupMembersOnly() || $this->isAdmin($actorId)) {
            return true;
        }
        $actor = $this->userManager->get($actorId);
        $target = $this->userManager->get($uid);
        if ($actor === null || $target === null) {
            return false;
        }
        $allowed = array_diff(
            $this->groupManager->getUserGroupIds($actor),
            $this->shareManager->shareWithGroupMembersOnlyExcludeGroupsList()
        );
        return array_intersect($allowed, $this->groupManager->getUserGroupIds($target)) !== [];
    }

    public function isAdmin(string $actorId): bool {
        return $actorId !== '' && $this->groupManager->isAdmin($actorId) === true;
    }

    /**
     * The group's members (exact uids), at most $cap + 1 of them: one more than the cap is enough
     * to know the group is too large. With a page size they are read page by page
     * (searchUsers('', $pageSize, $offset)); without one in a single call of $cap + 1.
     *
     * A backend that ignores the offset would return the same page again and again: reading
     * stops as soon as a page brings nobody new.
     *
     * @return list<string>
     */
    public static function memberUids(IGroup $group, int $cap, ?int $pageSize = null): array {
        $cap = max(0, $cap);
        $uids = [];
        if ($pageSize === null) {
            foreach ($group->searchUsers('', $cap + 1) as $user) {
                $uids[$user->getUID()] = true;
            }
            return array_map('strval', array_keys($uids));
        }
        $pageSize = max(1, $pageSize);
        $offset = 0;
        while (count($uids) <= $cap) {
            $page = $group->searchUsers('', $pageSize, $offset);
            $before = count($uids);
            foreach ($page as $user) {
                $uids[$user->getUID()] = true;
            }
            if (count($page) < $pageSize || count($uids) === $before) {
                break;
            }
            $offset += $pageSize;
        }
        return array_map('strval', array_keys($uids));
    }
}
