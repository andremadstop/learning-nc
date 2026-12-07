<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<TutorPreference> */
class TutorPreferenceMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'learning_tutor_prefs', TutorPreference::class);
    }

    /** @return TutorPreference[] */
    public function findByUser(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->orderBy('updated_at', 'DESC')
            ->addOrderBy('id', 'DESC');
        return $this->findEntities($qb);
    }

    /** Own row only: another user's id is simply "not found". */
    public function findOwned(string $userId, int $id): ?TutorPreference {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    /** @return TutorPreference[] every status of one scope and key */
    public function findByScopeKey(string $userId, int $courseId, string $key): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('pref_key', $qb->createNamedParameter($key)));
        return $this->findEntities($qb);
    }

    public function findByValue(string $userId, int $courseId, string $key, string $hash): ?TutorPreference {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('pref_key', $qb->createNamedParameter($key)))
            ->andWhere($qb->expr()->eq('value_hash', $qb->createNamedParameter($hash)));
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    /** @return TutorPreference[] applied rows of the global scope and, when given, of one course */
    public function findApplied(string $userId, ?int $courseId): array {
        $scopes = $courseId === null || $courseId === 0 ? [0] : [0, $courseId];
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('applied')))
            ->andWhere($qb->expr()->in('course_id', $qb->createNamedParameter($scopes, IQueryBuilder::PARAM_INT_ARRAY)));
        return $this->findEntities($qb);
    }

    public function countByUser(string $userId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))->from($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $result = $qb->executeQuery();
        $n = (int)$result->fetchOne();
        $result->closeCursor();
        return $n;
    }

    public function findOldestSuggested(string $userId): ?TutorPreference {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('suggested')))
            ->orderBy('updated_at', 'ASC')->addOrderBy('id', 'ASC')
            ->setMaxResults(1);
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    /**
     * Create the row when it does not exist and return the stored one. insertIgnoreConflict never
     * raises a unique violation, which would poison a PostgreSQL transaction (25P02).
     */
    public function create(TutorPreference $row): TutorPreference {
        $values = [
            'user_id' => $row->getUserId(),
            'course_id' => $row->getCourseId(),
            'pref_key' => $row->getPrefKey(),
            'pref_value' => $row->getPrefValue(),
            'value_hash' => $row->getValueHash(),
            'status' => $row->getStatus(),
            'source' => $row->getSource(),
            'evidence_json' => $row->getEvidenceJson(),
            'session_count' => $row->getSessionCount(),
            'created_at' => $row->getCreatedAt(),
            'updated_at' => $row->getUpdatedAt(),
            'applied_at' => $row->getAppliedAt(),
        ];
        // NULL columns keep their default.
        $this->db->insertIgnoreConflict($this->getTableName(), array_filter($values, static fn($v): bool => $v !== null));
        $stored = $this->findByValue($row->getUserId(), $row->getCourseId(), $row->getPrefKey(), $row->getValueHash());
        if ($stored === null) {
            throw new \RuntimeException('Tutor preference row missing after insert');
        }
        return $stored;
    }

    public function save(TutorPreference $row): TutorPreference {
        return $this->update($row);
    }

    public function remove(TutorPreference $row): void {
        $this->delete($row);
    }

    /** @return int number of rows removed */
    public function deleteByUser(string $userId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        return $qb->executeStatement();
    }
}
