<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception as DBException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Mapper for learning_notice_reminders (course type "notice"): the reminder outbox, the
 * learning_recert_reminders pattern.
 *
 * UNIQUE(due_id, slot) gives each reminder slot of a round ('auto:3', 'auto:0', 'manual:<epoch>')
 * exactly one row however often the job runs. A row is a claim (sent_at) until delivered_at
 * proves the delivery; a claim without delivery is retried once it is older than an hour
 * (reclaimStale()). Every write is a statement of its own, never inside a transaction: a UNIQUE
 * violation would poison a PostgreSQL transaction (25P02).
 *
 * @extends QBMapper<NoticeReminder>
 */
class NoticeReminderMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'learning_notice_reminders', NoticeReminder::class);
    }

    /**
     * @return list<NoticeReminder>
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
     * Claims a slot of a round. true = this call inserted the row (the caller sends and then
     * calls markDelivered()), false = the slot was claimed before (delivered, or pending).
     */
    public function insertOnce(int $dueId, int $courseId, string $userId, string $slot, int $sentAt): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->insert($this->getTableName())
            ->values([
                'due_id' => $qb->createNamedParameter($dueId, IQueryBuilder::PARAM_INT),
                'course_id' => $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT),
                'user_id' => $qb->createNamedParameter($userId),
                'slot' => $qb->createNamedParameter($slot),
                'sent_at' => $qb->createNamedParameter($sentAt, IQueryBuilder::PARAM_INT),
                'delivered_at' => $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL),
            ]);
        try {
            $qb->executeStatement();
            return true;
        } catch (DBException $e) {
            if ($e->getReason() === DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * Takes over a claim that was never delivered and is at least an hour old (sent_at <=
     * $staleBefore). A compare-and-set: of two runs that both see the stale claim only the one
     * whose update matches may send; sent_at moves to $now, so the claim is fresh again.
     */
    public function reclaimStale(int $dueId, string $slot, int $now, int $staleBefore): bool {
        $qb = $this->db->getQueryBuilder();
        $affected = $qb->update($this->getTableName())
            ->set('sent_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('due_id', $qb->createNamedParameter($dueId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('slot', $qb->createNamedParameter($slot)))
            ->andWhere($qb->expr()->isNull('delivered_at'))
            ->andWhere($qb->expr()->lte('sent_at', $qb->createNamedParameter($staleBefore, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        return $affected === 1;
    }

    /** The delivery proof of a claim; the first time stays (only while delivered_at IS NULL). */
    public function markDelivered(int $dueId, string $slot, int $deliveredAt): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('delivered_at', $qb->createNamedParameter($deliveredAt, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('due_id', $qb->createNamedParameter($dueId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('slot', $qb->createNamedParameter($slot)))
            ->andWhere($qb->expr()->isNull('delivered_at'));
        $qb->executeStatement();
    }

    /**
     * The claims of some rounds (chunked IN lists).
     *
     * @param list<int> $dueIds
     * @return list<NoticeReminder>
     */
    public function findByDueIds(array $dueIds): array {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $dueIds))), 999) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')
                ->from($this->getTableName())
                ->where($qb->expr()->in('due_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($this->findEntities($qb) as $row) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * When each person of a notice was last reminded (delivered reminders only, any slot).
     *
     * @return array<string, int> uid => delivered_at
     */
    public function lastDeliveredByUser(int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id')
            ->selectAlias($qb->func()->max('delivered_at'), 'last_at')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->isNotNull('delivered_at'))
            ->groupBy('user_id');
        $result = $qb->executeQuery();
        $out = [];
        while (($row = $result->fetch()) !== false) {
            $out[(string)$row['user_id']] = (int)$row['last_at'];
        }
        $result->closeCursor();
        return $out;
    }
}
