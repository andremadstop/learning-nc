<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Mapper for learning_notices (course type "notice").
 *
 * @extends QBMapper<Notice>
 */
class NoticeMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'learning_notices', Notice::class);
    }

    /**
     * @param list<int> $courseIds
     * @return list<Notice>
     */
    public function findByCourses(array $courseIds): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique($courseIds)), 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')
                ->from($this->getTableName())
                ->where($qb->expr()->in('course_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($this->findEntities($qb) as $row) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * The settings row of a notice course.
     *
     * @throws DoesNotExistException the course is no notice course (or its row is missing)
     */
    public function findByCourse(int $courseId): Notice {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
        return $this->findEntity($qb);
    }

    /**
     * Publishes a draft: sets published_at/published_by only while it is still NULL, so two
     * concurrent publishes cannot both succeed.
     *
     * @return int 1 = published now, 0 = already published (or no such notice)
     */
    public function markPublished(int $courseId, int $at, string $by): int {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('published_at', $qb->createNamedParameter($at, IQueryBuilder::PARAM_INT))
            ->set('published_by', $qb->createNamedParameter($by))
            ->set('updated_at', $qb->createNamedParameter($at, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->isNull('published_at'));
        return $qb->executeStatement();
    }

    /**
     * The group sync's state: an error code ('group_too_large') with the time it was found, or
     * NULL for both when the sync is fine again. Writes only when it changes.
     */
    public function setSyncError(Notice $notice, ?string $error, int $now): void {
        if ($notice->getSyncError() === $error) {
            return;
        }
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('sync_error', $qb->createNamedParameter($error, $error === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR))
            ->set('sync_error_at', $qb->createNamedParameter($error === null ? null : $now, $error === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter((int)$notice->getCourseId(), IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
        $notice->setSyncError($error);
        $notice->setSyncErrorAt($error === null ? null : $now);
    }

    /**
     * The published notices of courses that are not archived, with a course id above $afterId,
     * lowest first: what the sync job works through (its cursor is the last id done).
     *
     * @return list<int> course ids
     */
    public function findSyncableCourseIds(int $afterId, int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('n.course_id')
            ->from($this->getTableName(), 'n')
            ->innerJoin('n', 'learning_courses', 'c', $qb->expr()->eq('c.id', 'n.course_id'))
            ->where($qb->expr()->isNotNull('n.published_at'))
            ->andWhere($qb->expr()->gt('n.course_id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('c.status'),
                $qb->expr()->neq('c.status', $qb->createNamedParameter('archived')),
            ))
            ->orderBy('n.course_id', 'ASC')
            ->setMaxResults(max(1, $limit));
        $result = $qb->executeQuery();
        $ids = [];
        while (($id = $result->fetchOne()) !== false) {
            $ids[] = (int)$id;
        }
        $result->closeCursor();
        return $ids;
    }

    /**
     * The cooldown of the manual reminder, atomically: sets last_manual_remind_at to $now only
     * when it is unset or older than $cooldownSeconds, so two clicks at the same moment cannot
     * both remind.
     *
     * @return int 1 = claimed, 0 = still cooling down (or no such notice)
     */
    public function claimManualRemind(int $courseId, int $now, int $cooldownSeconds): int {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('last_manual_remind_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('last_manual_remind_at'),
                $qb->expr()->lt('last_manual_remind_at', $qb->createNamedParameter($now - max(0, $cooldownSeconds), IQueryBuilder::PARAM_INT)),
            ));
        return $qb->executeStatement();
    }
}
