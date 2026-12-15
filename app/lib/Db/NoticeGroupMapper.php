<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Mapper for learning_notice_groups (course type "notice").
 *
 * @extends QBMapper<NoticeGroup>
 */
class NoticeGroupMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'learning_notice_groups', NoticeGroup::class);
    }

    /**
     * @return list<NoticeGroup>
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
     * Every link of a group, over all notices (the group listeners; index learn_ntcg_gid_idx).
     * Group ids are compared exactly: the canonical id is stored when the group is linked.
     *
     * @return list<NoticeGroup>
     */
    public function findByGroup(string $groupId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)))
            ->orderBy('course_id', 'ASC');
        return array_values($this->findEntities($qb));
    }

    /**
     * Marks every link of a deleted group as gone (missing_runs at least $runs, missing_since set
     * if it was not), without taking a notice's lock: the next reconcile of each notice then
     * closes the periods its members had through it.
     *
     * @return int links marked
     */
    public function markGone(string $groupId, int $runs, int $now): int {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('missing_runs', $qb->createNamedParameter($runs, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)))
            ->andWhere($qb->expr()->lt('missing_runs', $qb->createNamedParameter($runs, IQueryBuilder::PARAM_INT)));
        $marked = $qb->executeStatement();
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('missing_since', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('group_id', $qb->createNamedParameter($groupId)))
            ->andWhere($qb->expr()->isNull('missing_since'));
        $qb->executeStatement();
        return $marked;
    }
}
