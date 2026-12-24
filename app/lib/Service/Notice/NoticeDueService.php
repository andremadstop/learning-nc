<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Db\CourseDocumentMapper;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeDue;
use OCA\Learning\Db\NoticeDueMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeVersion;
use OCA\Learning\Db\NoticeVersionMapper;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * The rounds of a notice (learning_notice_dues, insert only): one row per person, document,
 * version and assignment period, with the due date frozen when the round starts.
 *
 * A round starts at the latest of: the start of the person's assignment period, the publication
 * of the document version and the publication of the notice; for someone whose access could only be
 * set up later (publishing failed for them), with that access: days without it never count. Who has
 * no access yet gets no round, also not of a new version. Its due date is the end of the
 * day deadline_days calendar days later in the notice's timezone, both taken from the notice
 * when the round is created (a later change of the deadline applies to new rounds only).
 *
 * No lock and no transaction of its own: the callers hold the notice's lock (NoticeLock) and
 * their transaction. Under the lock the rows already there are read first and only the missing
 * ones are inserted, so creating rounds twice inserts nothing the second time and never relies
 * on a unique violation, which would poison the caller's transaction on PostgreSQL.
 */
class NoticeDueService {
    public function __construct(
        private NoticeDueMapper $dueMapper,
        private NoticeAssignmentMapper $assignmentMapper,
        private NoticeVersionMapper $versionMapper,
        private CourseDocumentMapper $documentMapper,
        private NoticeMapper $noticeMapper,
        private CourseMemberMapper $memberMapper,
    ) {
    }

    /** When a round starts (see the class comment). */
    public static function startsAt(int $periodStart, int $versionPublishedAt, int $noticePublishedAt): int {
        return max($periodStart, $versionPublishedAt, $noticePublishedAt);
    }

    /**
     * The newest version of every document the notice still lists.
     *
     * @return array<int, NoticeVersion> document id => newest version
     */
    public function currentVersions(int $courseId): array {
        $listed = [];
        foreach ($this->documentMapper->findByCourseId($courseId) as $doc) {
            $listed[(int)$doc->getId()] = true;
        }
        return array_filter(
            $this->versionMapper->latestByCourse($courseId),
            static fn (int $documentId): bool => isset($listed[$documentId]),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Batch equivalent of currentVersions(), with the same listed-document filter.
     *
     * @param list<int> $courseIds
     * @return array<int, array<int, NoticeVersion>> course id => document id => newest version
     */
    public function currentVersionsByCourses(array $courseIds): array {
        $listed = [];
        foreach ($this->documentMapper->findByCourseIds($courseIds) as $doc) {
            $listed[(int)$doc->getCourseId()][(int)$doc->getId()] = true;
        }
        $out = [];
        foreach ($this->versionMapper->latestByCourses($courseIds) as $courseId => $versions) {
            $out[$courseId] = array_filter(
                $versions,
                static fn (int $documentId): bool => isset($listed[$courseId][$documentId]),
                ARRAY_FILTER_USE_KEY,
            );
        }
        return $out;
    }

    /**
     * Creates the missing rounds of the given open assignment periods for the given versions.
     * Nothing while the notice is a draft.
     *
     * @param list<NoticeAssignment> $assignments closed periods are skipped
     * @param array<int, NoticeVersion> $versions document id => the version the rounds are for
     * @param int|null $accessAt the access of these people was set up just now, at this time: their new
     *        rounds start no earlier. Null = they had access already. Existing rounds never change.
     * @return int rounds inserted
     */
    public function createFor(Notice $notice, array $assignments, array $versions, int $now, ?int $accessAt = null): int {
        $publishedAt = $notice->getPublishedAt();
        if ($publishedAt === null || $versions === []) {
            return 0;
        }
        $active = array_values(array_filter($assignments, static fn (NoticeAssignment $a): bool => $a->getLeftAt() === null));
        if ($active === []) {
            return 0;
        }
        $courseId = (int)$notice->getCourseId();
        $existing = [];
        foreach ($this->dueMapper->findByCourseAndUsers($courseId, array_map(static fn (NoticeAssignment $a): string => (string)$a->getUserId(), $active)) as $due) {
            $existing[self::key((string)$due->getUserId(), (int)$due->getDocumentId(), (int)$due->getVersionNo(), (int)$due->getPeriodStart())] = true;
        }
        $days = (int)$notice->getDeadlineDays();
        $timezone = NoticeDeadline::timezone((string)$notice->getTimezone());
        $inserted = 0;
        foreach ($active as $assignment) {
            $uid = (string)$assignment->getUserId();
            $periodStart = (int)$assignment->getAssignedAt();
            foreach ($versions as $documentId => $version) {
                $versionNo = (int)$version->getVersionNo();
                $key = self::key($uid, (int)$documentId, $versionNo, $periodStart);
                if (isset($existing[$key])) {
                    continue;
                }
                $startsAt = max(self::startsAt($periodStart, (int)$version->getPublishedAt(), (int)$publishedAt), $accessAt ?? 0);
                $due = new NoticeDue();
                $due->setCourseId($courseId);
                $due->setUserId($uid);
                $due->setDocumentId((int)$documentId);
                $due->setVersionNo($versionNo);
                $due->setPeriodStart($periodStart);
                $due->setStartsAt($startsAt);
                $due->setDueAt(NoticeDeadline::dueAt($startsAt, $days, $timezone));
                $due->setDeadlineDays($days);
                $due->setTimezone($timezone);
                $due->setCreatedAt($now);
                $this->dueMapper->insert($due);
                $existing[$key] = true;
                $inserted++;
            }
        }
        return $inserted;
    }

    /**
     * The rounds of a new document version for everyone assigned now who has access (upload into a
     * published notice, new version). Who still waits for access gets the round together with it
     * (NoticeAssignmentService::completeOpenPeriod()); it would run unseen otherwise.
     * Runs inside the caller's transaction and under its lock.
     *
     * @return int rounds inserted
     */
    public function createForVersion(int $courseId, NoticeVersion $version, int $now): int {
        try {
            $notice = $this->noticeMapper->findByCourse($courseId);
        } catch (DoesNotExistException $e) {
            return 0;
        }
        if ($notice->getPublishedAt() === null) {
            return 0;
        }
        $access = [];
        foreach ($this->memberMapper->findByCourse($courseId) as $member) {
            $access[(string)$member->getUserId()] = true;
        }
        $active = array_values(array_filter(
            $this->assignmentMapper->findByCourse($courseId),
            static fn (NoticeAssignment $a): bool => $a->getLeftAt() === null && isset($access[(string)$a->getUserId()]),
        ));
        return $this->createFor($notice, $active, [(int)$version->getDocumentId() => $version], $now);
    }

    /**
     * The round a person's state is measured against for one document: the round of the given
     * version in the person's current (or last) assignment period; a person who left before that
     * version has none, so their newest round in that period counts (the state they reached).
     *
     * @param list<NoticeDue> $dues the rounds of this person and document
     */
    public static function currentRound(array $dues, NoticeAssignment $assignment, int $currentVersionNo): ?NoticeDue {
        $periodStart = (int)$assignment->getAssignedAt();
        $best = null;
        foreach ($dues as $due) {
            if ((int)$due->getPeriodStart() !== $periodStart || (int)$due->getVersionNo() > $currentVersionNo) {
                continue;
            }
            if ((int)$due->getVersionNo() === $currentVersionNo) {
                return $due;
            }
            if ($assignment->getLeftAt() !== null && ($best === null || (int)$due->getVersionNo() > (int)$best->getVersionNo())) {
                $best = $due;
            }
        }
        return $best;
    }

    private static function key(string $uid, int $documentId, int $versionNo, int $periodStart): string {
        return $uid . "\0" . $documentId . "\0" . $versionNo . "\0" . $periodStart;
    }
}
