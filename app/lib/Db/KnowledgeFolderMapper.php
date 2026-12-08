<?php
declare(strict_types=1);
namespace OCA\Learning\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<KnowledgeFolder> */
class KnowledgeFolderMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'learning_knowledge_folders', KnowledgeFolder::class);
    }

    /** @throws DoesNotExistException */
    public function findById(int $id): KnowledgeFolder {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        return $this->findEntity($qb);
    }

    /** @return KnowledgeFolder[] */
    public function findByCourse(int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        return $this->findEntities($qb);
    }

    /** @return KnowledgeFolder[] */
    public function findByOwner(string $ownerUid): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('owner_uid', $qb->createNamedParameter($ownerUid)))
            ->orderBy('id', 'ASC');
        return $this->findEntities($qb);
    }

    public function countByCourse(int $courseId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*)'))->from($this->getTableName())
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $count = (int)$result->fetchOne();
        $result->closeCursor();
        return $count;
    }

    public function findByCourseAndFileId(int $courseId, int $fileId): ?KnowledgeFolder {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    /**
     * Folders waiting for an index run, oldest request first.
     *
     * @return KnowledgeFolder[]
     */
    public function findQueued(int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('status', $qb->createNamedParameter('queued')))
            ->orderBy('requested_at', 'ASC')
            ->addOrderBy('id', 'ASC')
            ->setMaxResults($limit);
        return $this->findEntities($qb);
    }

    /**
     * Folders in 'indexing' whose claim is older than $before: the run died (same rule as ChunkingJob).
     *
     * @return KnowledgeFolder[]
     */
    public function findStaleClaims(int $before, int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('status', $qb->createNamedParameter('indexing')))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('claimed_at'),
                $qb->expr()->lt('claimed_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT))
            ))
            ->orderBy('id', 'ASC')
            ->setMaxResults($limit);
        return $this->findEntities($qb);
    }

    /**
     * Folders whose access was not checked since $before (never checked counts as due). Queued ones
     * too: a backlog must not keep serving old chunks past the revocation window.
     *
     * @return KnowledgeFolder[]
     */
    public function findDueForAccessCheck(int $before, int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->in('status', $qb->createNamedParameter(['queued', 'ok', 'error'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('last_checked_at'),
                $qb->expr()->lt('last_checked_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT))
            ))
            // Never checked first on every engine: PostgreSQL sorts NULL last in an ascending order.
            ->orderBy($qb->createFunction('CASE WHEN last_checked_at IS NULL THEN 0 ELSE 1 END'), 'ASC')
            ->addOrderBy('last_checked_at', 'ASC')
            ->setMaxResults($limit);
        return $this->findEntities($qb);
    }

    /**
     * Folders whose content was last indexed before $before and are idle (re-index by age).
     *
     * @return KnowledgeFolder[]
     */
    public function findDueForReindex(int $before, int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('status', $qb->createNamedParameter('ok')))
            ->andWhere($qb->expr()->lt('last_indexed_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)))
            ->orderBy('last_indexed_at', 'ASC')
            ->setMaxResults($limit);
        return $this->findEntities($qb);
    }

    /**
     * Claim a folder for a run: only when its status still is the one the caller read. One
     * UPDATE, so two cron workers cannot both win.
     */
    public function claim(int $id, string $expectedStatus, int $now, ?int $staleBefore = null): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('status', $qb->createNamedParameter('indexing'))
            ->set('claimed_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($expectedStatus)));
        if ($staleBefore !== null) {
            // Reclaiming a dead run: the claim must still be the old one, or another worker won.
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('claimed_at'),
                $qb->expr()->lt('claimed_at', $qb->createNamedParameter($staleBefore, IQueryBuilder::PARAM_INT))
            ));
        }
        return $qb->executeStatement() === 1;
    }
}
