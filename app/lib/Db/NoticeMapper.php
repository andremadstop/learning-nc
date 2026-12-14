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
}
