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
}
