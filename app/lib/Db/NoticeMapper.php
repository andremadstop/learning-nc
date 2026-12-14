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
}
