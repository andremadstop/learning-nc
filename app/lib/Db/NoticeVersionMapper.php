<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Mapper for learning_notice_versions (course type "notice").
 *
 * @extends QBMapper<NoticeVersion>
 */
class NoticeVersionMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'learning_notice_versions', NoticeVersion::class);
    }

    /**
     * @param list<int> $courseIds
     * @return array<int, array<int, NoticeVersion>> course id => document id => newest version
     */
    public function latestByCourses(array $courseIds): array {
        $latest = [];
        foreach (array_chunk(array_values(array_unique($courseIds)), 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')
                ->from($this->getTableName())
                ->where($qb->expr()->in('course_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->orderBy('id', 'ASC');
            foreach ($this->findEntities($qb) as $version) {
                $courseId = (int)$version->getCourseId();
                $documentId = (int)$version->getDocumentId();
                if (!isset($latest[$courseId][$documentId]) || (int)$version->getVersionNo() > (int)$latest[$courseId][$documentId]->getVersionNo()) {
                    $latest[$courseId][$documentId] = $version;
                }
            }
        }
        return $latest;
    }

    /**
     * @return list<NoticeVersion>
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
     * The versions of one document of the course, newest first.
     *
     * @return list<NoticeVersion>
     */
    public function findByDocument(int $courseId, int $documentId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('document_id', $qb->createNamedParameter($documentId, IQueryBuilder::PARAM_INT)))
            ->orderBy('version_no', 'DESC');
        return array_values($this->findEntities($qb));
    }

    /** The newest version of one document of the course, or null when it has none. */
    public function findLatest(int $courseId, int $documentId): ?NoticeVersion {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('document_id', $qb->createNamedParameter($documentId, IQueryBuilder::PARAM_INT)))
            ->orderBy('version_no', 'DESC')
            ->setMaxResults(1);
        $found = $this->findEntities($qb);
        return $found[0] ?? null;
    }

    /**
     * The newest version of every document of the course.
     *
     * @return array<int, NoticeVersion> document id => newest version
     */
    public function latestByCourse(int $courseId): array {
        $latest = [];
        foreach ($this->findByCourse($courseId) as $version) {
            $documentId = (int)$version->getDocumentId();
            if (!isset($latest[$documentId]) || (int)$version->getVersionNo() > (int)$latest[$documentId]->getVersionNo()) {
                $latest[$documentId] = $version;
            }
        }
        return $latest;
    }
}
