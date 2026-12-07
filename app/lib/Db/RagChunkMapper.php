<?php
declare(strict_types=1);
namespace OCA\Learning\Db;

use OCA\Learning\Service\RagImportService;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/** @extends QBMapper<RagChunk> */
class RagChunkMapper extends QBMapper {

    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'learning_rag_chunks', RagChunk::class);
    }

    /**
     * @throws \OCP\AppFramework\Db\DoesNotExistException
     */
    public function findById(int $id): RagChunk {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        return $this->findEntity($qb);
    }

    /**
     * Find all chunks for a given course.
     *
     * @return RagChunk[]
     */
    public function findByCourseId(int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId)))
            ->orderBy('document_id', 'ASC')
            ->addOrderBy('chunk_index', 'ASC');
        return $this->findEntities($qb);
    }

    /**
     * Search chunks by keywords with relevance scoring.
     *
     * Each keyword is matched case-insensitively against text and chapter columns.
     * Chapter matches receive higher weight (2) than text matches (1).
     *
     * @param int $courseId Course to search within
     * @param string[] $keywords Pre-extracted search keywords
     * @param int $limit Maximum results to return
     * @param bool $includeKnowledgeFolders Chunks of knowledge folders are for the tutor only: left
     *        out unless the caller asks, and then only those whose folder row exists in this course
     * @return array<array{chunk: RagChunk, relevance: int}> Ranked results
     */
    public function searchByKeywords(int $courseId, array $keywords, int $limit = 5, bool $includeKnowledgeFolders = false): array {
        if (empty($keywords)) {
            return [];
        }

        $qb = $this->db->getQueryBuilder();

        // Build relevance score expression: sum of keyword matches
        $scoreParts = [];
        $orConditions = [];
        $paramIndex = 0;

        foreach ($keywords as $keyword) {
            $paramName = 'kw_' . $paramIndex;
            $pattern = '%' . $this->db->escapeLikeParameter(mb_strtolower($keyword)) . '%';
            $qb->setParameter($paramName, $pattern);

            // Text match = 1 point
            $scoreParts[] = 'CASE WHEN LOWER(text) LIKE :' . $paramName . ' THEN 1 ELSE 0 END';
            // Chapter match = 2 points
            $scoreParts[] = 'CASE WHEN LOWER(chapter) LIKE :' . $paramName . ' THEN 2 ELSE 0 END';

            // OR condition: match in text OR chapter
            $orConditions[] = $qb->expr()->like(
                $qb->createFunction('LOWER(text)'),
                $qb->createNamedParameter($pattern)
            );
            $orConditions[] = $qb->expr()->like(
                $qb->createFunction('LOWER(chapter)'),
                $qb->createNamedParameter($pattern)
            );

            $paramIndex++;
        }

        $relevanceExpr = '(' . implode(' + ', $scoreParts) . ')';

        // Two steps (ids first, then IN) so the query is the same on MySQL and PostgreSQL.
        $folderIds = $includeKnowledgeFolders ? $this->knowledgeFolderIds($courseId) : [];
        $notKnowledge = $qb->expr()->neq('source_type', $qb->createNamedParameter(RagImportService::SOURCE_TYPE_KNOWLEDGE_FOLDER));
        $sourceFilter = $folderIds === []
            ? $notKnowledge
            : $qb->expr()->orX(
                $notKnowledge,
                $qb->expr()->in('knowledge_folder_id', $qb->createNamedParameter($folderIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY))
            );

        $qb->select('*')
            ->addSelect($qb->createFunction($relevanceExpr . ' AS relevance'))
            ->from($this->getTableName())
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('approved')))
            ->andWhere($sourceFilter)
            ->andWhere($qb->expr()->orX(...$orConditions))
            ->orderBy($qb->createFunction($relevanceExpr), 'DESC')
            ->addOrderBy('chunk_index', 'ASC')
            ->setMaxResults($limit);

        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();

        $entities = [];
        foreach ($rows as $row) {
            $relevance = (int)$row['relevance'];
            unset($row['relevance']);
            /** @var RagChunk $chunk */
            $chunk = $this->mapRowToEntity($row);
            $entities[] = [
                'chunk' => $chunk,
                'relevance' => $relevance,
            ];
        }

        return $entities;
    }

    /** @return list<int> */
    private function knowledgeFolderIds(int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('learning_knowledge_folders')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $ids = array_map(static fn(array $row): int => (int)$row['id'], $result->fetchAll());
        $result->closeCursor();
        return array_values($ids);
    }

    /**
     * Delete the chunks of one knowledge folder (course-scoped, so an id of another course deletes nothing).
     *
     * @return int Number of affected rows
     */
    public function deleteByKnowledgeFolder(int $folderId, int $courseId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('knowledge_folder_id', $qb->createNamedParameter($folderId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        return $qb->executeStatement();
    }

    /**
     * Delete the chunks of knowledge folders by folder id only (account deletion, where the
     * folders' rows go next, and the orphan sweep).
     *
     * @param list<int> $folderIds
     */
    public function deleteByKnowledgeFolderIds(array $folderIds): int {
        if ($folderIds === []) {
            return 0;
        }
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->in('knowledge_folder_id', $qb->createNamedParameter($folderIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        return $qb->executeStatement();
    }

    /**
     * Delete knowledge-folder chunks whose folder row is gone (a removal that raced an index run).
     *
     * @return int Number of affected rows
     */
    public function deleteOrphanKnowledgeChunks(?int $createdBefore = null): int {
        $folders = $this->db->getQueryBuilder();
        $folders->select('id')->from('learning_knowledge_folders');
        $result = $folders->executeQuery();
        $known = array_map(static fn(array $row): int => (int)$row['id'], $result->fetchAll());
        $result->closeCursor();

        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('source_type', $qb->createNamedParameter(RagImportService::SOURCE_TYPE_KNOWLEDGE_FOLDER)));
        if ($createdBefore !== null) {
            // Grace period: a folder created and indexed by another worker after the id read above
            // must not lose its fresh chunks.
            $qb->andWhere($qb->expr()->lt('created_at', $qb->createNamedParameter($createdBefore, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        }
        if ($known !== []) {
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('knowledge_folder_id'),
                $qb->expr()->notIn('knowledge_folder_id', $qb->createNamedParameter($known, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY))
            ));
        }
        return $qb->executeStatement();
    }

    /**
     * Delete all chunks for a given document (for re-chunking).
     *
     * @return int Number of affected rows
     */
    public function deleteByDocumentId(int $documentId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('document_id', $qb->createNamedParameter($documentId)));
        return $qb->executeStatement();
    }

    /**
     * Delete chunks by source file name, document ID, and course ID.
     *
     * Optional source-type and user scoping keeps instructor imports separate
     * from student swarm contributions even when titles match.
     *
     * @return int Number of affected rows
     */
    public function deleteBySourceFileAndDocumentIdAndCourseId(
        string $sourceFile,
        int $documentId,
        int $courseId,
        ?string $sourceType = null,
        ?string $userId = null
    ): int {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('source_file', $qb->createNamedParameter($sourceFile)))
            ->andWhere($qb->expr()->eq('document_id', $qb->createNamedParameter($documentId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));

        if ($sourceType !== null) {
            $qb->andWhere($qb->expr()->eq('source_type', $qb->createNamedParameter($sourceType)));
        }

        if ($userId !== null) {
            $qb->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        }

        return $qb->executeStatement();
    }

    /**
     * Find chunks by course and status (for moderation).
     *
     * @return RagChunk[]
     */
    public function findByCourseIdAndStatus(int $courseId, string $status, int $limit = 50): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)))
            ->orderBy('created_at', 'DESC')
            ->setMaxResults($limit);
        return $this->findEntities($qb);
    }

    /**
     * Find chunks contributed by a specific user in a course.
     *
     * @return RagChunk[]
     */
    public function findByUserIdAndCourseId(string $userId, int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->orderBy('created_at', 'DESC');
        return $this->findEntities($qb);
    }

    /**
     * Count chunks by user in a course (for quota enforcement).
     */
    public function countByUserIdAndCourseId(string $userId, int $courseId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*)'))
            ->from($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $count = (int) $result->fetchOne();
        $result->closeCursor();
        return $count;
    }

    /**
     * Find web-imported knowledge sources grouped by source file.
     *
     * Returns aggregated data (not entity mapping) for the instructor's overview.
     *
     * @return array<int, array{source_file: string, chunk_count: int, token_count: int, created_at: int}>
     */
    public function findWebImportsByCourseId(int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('source_file'))
            ->addSelect($qb->createFunction('COUNT(*) AS chunk_count'))
            ->addSelect($qb->createFunction('SUM(token_count) AS token_count'))
            ->addSelect($qb->createFunction('MIN(created_at) AS created_at'))
            ->from($this->getTableName())
            ->where($qb->expr()->eq('document_id', $qb->createNamedParameter(-1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('source_type', $qb->createNamedParameter('web')))
            ->groupBy('source_file')
            ->orderBy('created_at', 'DESC');

        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();

        return array_map(function (array $row): array {
            return [
                'source_file' => $row['source_file'],
                'chunk_count' => (int) $row['chunk_count'],
                'token_count' => (int) $row['token_count'],
                'created_at' => (int) $row['created_at'],
            ];
        }, $rows);
    }
}
