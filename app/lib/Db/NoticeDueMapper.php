<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Mapper for learning_notice_dues (course type "notice").
 *
 * @extends QBMapper<NoticeDue>
 */
class NoticeDueMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'learning_notice_dues', NoticeDue::class);
    }

    /**
     * @param list<int> $courseIds
     * @return list<NoticeDue>
     */
    public function findByCoursesAndUser(array $courseIds, string $uid): array {
        $out = [];
        // Leave one parameter for the learner id.
        foreach (array_chunk(array_values(array_unique($courseIds)), 999) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')
                ->from($this->getTableName())
                ->where($qb->expr()->in('course_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
                ->orderBy('id', 'ASC');
            foreach ($this->findEntities($qb) as $due) {
                $out[] = $due;
            }
        }
        return $out;
    }

    /**
     * @return list<NoticeDue>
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
     * The rounds of some people in one notice (chunked IN lists).
     *
     * @param list<string> $userIds
     * @return list<NoticeDue>
     */
    public function findByCourseAndUsers(int $courseId, array $userIds): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique($userIds)), 999) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')
                ->from($this->getTableName())
                ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->in('user_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))
                ->orderBy('id', 'ASC');
            foreach ($this->findEntities($qb) as $due) {
                $out[] = $due;
            }
        }
        return $out;
    }

    /**
     * The rounds whose due date lies in [$from, $to] (learn_ntcd_due_idx), of published notices
     * of courses that are not archived: the candidates of the automatic reminders. Whether a
     * round is current and still open is decided by the caller.
     *
     * @return list<NoticeDue>
     */
    public function findDueBetween(int $from, int $to): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('d.*')
            ->from($this->getTableName(), 'd')
            ->innerJoin('d', 'learning_notices', 'n', $qb->expr()->eq('n.course_id', 'd.course_id'))
            ->innerJoin('d', 'learning_courses', 'c', $qb->expr()->eq('c.id', 'd.course_id'))
            ->where($qb->expr()->gte('d.due_at', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->lte('d.due_at', $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->isNotNull('n.published_at'))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('c.status'),
                $qb->expr()->neq('c.status', $qb->createNamedParameter('archived')),
            ))
            ->orderBy('d.course_id', 'ASC')
            ->addOrderBy('d.id', 'ASC');
        return array_values($this->findEntities($qb));
    }
}
