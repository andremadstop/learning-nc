<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Mapper for learning_notice_assign (course type "notice").
 *
 * @extends QBMapper<NoticeAssignment>
 */
class NoticeAssignmentMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'learning_notice_assign', NoticeAssignment::class);
    }

    /**
     * The ledger row of one person in one notice, whether the period is open or closed.
     *
     * @throws DoesNotExistException never assigned
     */
    public function findByCourseAndUser(int $courseId, string $userId): NoticeAssignment {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        return $this->findEntity($qb);
    }

    /** How many people are assigned now (open periods, left_at NULL). */
    public function countActive(int $courseId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))
            ->from($this->getTableName())
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->isNull('left_at'));
        $result = $qb->executeQuery();
        $count = (int)$result->fetchOne();
        $result->closeCursor();
        return $count;
    }
    /**
     * Every ledger row of the notice (open and closed periods), oldest first.
     *
     * @return list<NoticeAssignment>
     */
    public function findByCourse(int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        return array_values($this->findEntities($qb));
    }

    /**
     * The open periods of a person, over all notices (the learner's course list).
     *
     * @return list<NoticeAssignment>
     */
    public function findActiveByUser(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->isNull('left_at'));
        return array_values($this->findEntities($qb));
    }
}
