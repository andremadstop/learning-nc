<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<TutorEvent> */
class TutorEventMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'learning_tutor_events', TutorEvent::class);
    }

    /**
     * @return TutorEvent[]
     */
    public function findBySession(int $sessionId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)))
           ->orderBy('seq', 'ASC');
        return $this->findEntities($qb);
    }

    public function findBySessionAndCallId(int $sessionId, string $callId): ?TutorEvent {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->eq('call_id', $qb->createNamedParameter($callId)));
        try {
            return $this->findEntity($qb);
        } catch (\OCP\AppFramework\Db\DoesNotExistException) {
            return null;
        }
    }

    public function getNextSeq(int $sessionId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->max('seq'))
           ->from($this->getTableName())
           ->where($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $val = $result->fetchOne();
        $result->closeCursor();
        return $val !== false && $val !== null ? (int)$val + 1 : 1;
    }
}
