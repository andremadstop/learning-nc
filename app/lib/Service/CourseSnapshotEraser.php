<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Removes one person from learning_course_snapshots: their own course summaries are deleted, and
 * course archives lose their member entry and learning figures. The archive itself stays, it is the
 * course's backup.
 *
 * Used when an account is deleted (UserDeletedListener) and by occ learning:snapshots:clean for
 * accounts deleted before this existed.
 */
class CourseSnapshotEraser {
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public function __construct(private readonly IDBConnection $db) {
    }

    public function eraseUser(string $userId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete('learning_course_snapshots')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('snapshot_kind', $qb->createNamedParameter(CourseSummaryService::SNAPSHOT_KIND)));
        $qb->executeStatement();

        foreach ($this->archiveIdsNaming($userId) as $id) {
            $this->eraseFromArchive($id, $userId);
        }

        // The creator of an archive: the column is NOT NULL, so the name is emptied.
        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_course_snapshots')
            ->set('user_id', $qb->createNamedParameter(''))
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('snapshot_kind', $qb->createNamedParameter(CourseArchiveService::SNAPSHOT_KIND)));
        $qb->executeStatement();
    }

    /**
     * Every user id the snapshots name: owners of summaries, creators, members and instructors of
     * archives.
     *
     * @return list<string>
     */
    public function namedUserIds(): array {
        $ids = [];
        $qb = $this->db->getQueryBuilder();
        $qb->selectDistinct('user_id')->from('learning_course_snapshots');
        $result = $qb->executeQuery();
        while (($uid = $result->fetchOne()) !== false) {
            $ids[(string)$uid] = true;
        }
        $result->closeCursor();

        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('learning_course_snapshots')
            ->where($qb->expr()->eq('snapshot_kind', $qb->createNamedParameter(CourseArchiveService::SNAPSHOT_KIND)));
        foreach ($this->fetchIds($qb) as $id) {
            $archive = $this->readArchive($id);
            if ($archive === null) {
                continue;
            }
            foreach (is_array($archive->members ?? null) ? $archive->members : [] as $member) {
                $ids[self::idOf($member, 'user_id')] = true;
            }
            $ids[self::idOf($archive->course ?? null, 'instructor_id')] = true;
        }
        unset($ids[''], $ids[CourseArchiveService::SYSTEM_ACTOR]);
        return array_map('strval', array_keys($ids));
    }

    /**
     * Archives whose text contains the id as a JSON string. Only a pre-selection, so that not every
     * archive is decoded; what is removed is decided on the decoded entry.
     *
     * @return list<int>
     */
    private function archiveIdsNaming(string $userId): array {
        // the flags of CourseArchiveService::insertSnapshot(), so the id is escaped as stored there
        $needle = (string)json_encode($userId, JSON_UNESCAPED_UNICODE);
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('learning_course_snapshots')
            ->where($qb->expr()->eq('snapshot_kind', $qb->createNamedParameter(CourseArchiveService::SNAPSHOT_KIND)))
            ->andWhere($qb->expr()->iLike('snapshot_data', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($needle) . '%')));
        return $this->fetchIds($qb);
    }

    /** @return list<int> */
    private function fetchIds(IQueryBuilder $qb): array {
        $ids = [];
        $result = $qb->executeQuery();
        while (($id = $result->fetchOne()) !== false) {
            $ids[] = (int)$id;
        }
        $result->closeCursor();
        return $ids;
    }

    private function eraseFromArchive(int $id, string $userId): void {
        $archive = $this->readArchive($id);
        if ($archive === null) {
            return;
        }
        if (is_array($archive->members ?? null)) {
            $archive->members = array_values(array_filter(
                $archive->members,
                static fn (mixed $member): bool => !self::isSameUser(self::idOf($member, 'user_id'), $userId)
            ));
        }
        if (($archive->student_stats ?? null) instanceof \stdClass) {
            foreach (array_keys(get_object_vars($archive->student_stats)) as $uid) {
                if (self::isSameUser((string)$uid, $userId)) {
                    unset($archive->student_stats->{$uid});
                }
            }
        }
        if (self::isSameUser(self::idOf($archive->course ?? null, 'instructor_id'), $userId)) {
            $archive->course->instructor_id = null;
        }

        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_course_snapshots')
            ->set('snapshot_data', $qb->createNamedParameter(json_encode($archive, self::JSON_FLAGS)))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    /** Decoded to objects: as arrays, an empty object would be written back as a list. */
    private function readArchive(int $id): ?\stdClass {
        $qb = $this->db->getQueryBuilder();
        $qb->select('snapshot_data')->from('learning_course_snapshots')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $json = $result->fetchOne();
        $result->closeCursor();
        $archive = is_string($json) ? json_decode($json) : null;
        return $archive instanceof \stdClass ? $archive : null;
    }

    /**
     * Without regard to case, as Nextcloud treats user ids: archives from before the repair step
     * CanonicalizeMemberUserIds can name the account "alice" as "Alice".
     */
    private static function isSameUser(string $stored, string $userId): bool {
        return mb_strtolower($stored) === mb_strtolower($userId);
    }

    private static function idOf(mixed $entry, string $key): string {
        $value = $entry instanceof \stdClass ? ($entry->{$key} ?? null) : null;
        return is_string($value) || is_int($value) ? (string)$value : '';
    }
}
