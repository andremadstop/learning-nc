<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<TutorMisconception> */
class TutorMisconceptionMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'learning_tutor_miscon', TutorMisconception::class);
    }

    public function findByUserQuestionAndConcept(string $userId, int $questionId, string $conceptHash): ?TutorMisconception {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->eq('concept_hash', $qb->createNamedParameter($conceptHash)));
        try {
            return $this->findEntity($qb);
        } catch (\OCP\AppFramework\Db\DoesNotExistException) {
            return null;
        }
    }

    /**
     * @return TutorMisconception[]
     */
    public function findByUser(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->orderBy('last_seen', 'DESC');
        return $this->findEntities($qb);
    }

    /**
     * @return TutorMisconception[]
     */
    public function findActiveByUser(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->isNull('resolved_at'))
           ->orderBy('seen_count', 'DESC')
           ->addOrderBy('last_seen', 'DESC');
        return $this->findEntities($qb);
    }

    /** Own row only: another user's id is simply "not found". */
    public function findOwned(string $userId, int $id): ?TutorMisconception {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        try {
            return $this->findEntity($qb);
        } catch (\OCP\AppFramework\Db\DoesNotExistException) {
            return null;
        }
    }

    /** @return int number of rows removed */
    public function deleteByUser(string $userId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        return $qb->executeStatement();
    }

    /**
     * Removes the copies a misconception leaves outside its own table, so "delete" really deletes:
     * the concept key in 'misconception' event payloads, the open_misconceptions /
     * misconceptions_before snapshot in the goal of the user's sessions, and the open_misconceptions
     * in stored tool results (get_learner_state receipts, also under result.goal). The sessions and the
     * other events stay (learning history). Call inside the caller's transaction.
     *
     * A single delete matches by concept key, so a second misconception with the same concept (another
     * question) loses its copies too. That is deliberate: the key is what the copies carry, and the
     * live rows of the other question stay.
     *
     * @param ?string $concept null = every misconception of the user
     * @param ?int $id row id of the single misconception, with $concept
     */
    public function scrubCopies(string $userId, ?string $concept = null, ?int $id = null): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'goal_json')->from('learning_tutor_sessions')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->isNotNull('goal_json'));
        $result = $qb->executeQuery();
        $sessions = $result->fetchAll();
        $result->closeCursor();
        foreach ($sessions as $row) {
            $goal = json_decode((string)$row['goal_json'], true);
            if (!is_array($goal)) {
                continue;
            }
            $clean = self::scrubGoal($goal, $concept, $id);
            if ($clean !== $goal) {
                $update = $this->db->getQueryBuilder();
                $update->update('learning_tutor_sessions')
                    ->set('goal_json', $update->createNamedParameter(json_encode($clean, JSON_THROW_ON_ERROR)))
                    ->where($update->expr()->eq('id', $update->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
                $update->executeStatement();
            }
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'payload_json')->from('learning_tutor_events')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('type', $qb->createNamedParameter('misconception')));
        $result = $qb->executeQuery();
        $events = $result->fetchAll();
        $result->closeCursor();
        foreach ($events as $row) {
            $payload = json_decode((string)($row['payload_json'] ?? ''), true);
            if (!is_array($payload)) {
                continue;
            }
            $clean = self::scrubPayload($payload, $concept);
            if ($clean !== $payload) {
                $update = $this->db->getQueryBuilder();
                $update->update('learning_tutor_events')
                    ->set('payload_json', $update->createNamedParameter(json_encode($clean, JSON_THROW_ON_ERROR)))
                    ->where($update->expr()->eq('id', $update->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
                $update->executeStatement();
            }
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'result_json')->from('learning_tutor_events')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->like('result_json', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter('open_misconceptions') . '%')));
        $result = $qb->executeQuery();
        $receipts = $result->fetchAll();
        $result->closeCursor();
        foreach ($receipts as $row) {
            $stored = json_decode((string)($row['result_json'] ?? ''), true);
            if (!is_array($stored)) {
                continue;
            }
            $clean = self::scrubResult($stored, $concept, $id);
            if ($clean !== $stored) {
                $update = $this->db->getQueryBuilder();
                $update->update('learning_tutor_events')
                    ->set('result_json', $update->createNamedParameter(json_encode($clean, JSON_THROW_ON_ERROR)))
                    ->where($update->expr()->eq('id', $update->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
                $update->executeStatement();
            }
        }
    }

    /**
     * A stored tool result that lists open misconceptions (get_learner_state): the top-level list and
     * the one inside result.goal.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public static function scrubResult(array $result, ?string $concept, ?int $id): array {
        $result = self::scrubGoal($result, $concept, $id);
        if (isset($result['goal']) && is_array($result['goal'])) {
            $result['goal'] = self::scrubGoal($result['goal'], $concept, $id);
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $goal
     * @return array<string, mixed>
     */
    public static function scrubGoal(array $goal, ?string $concept, ?int $id): array {
        if (isset($goal['open_misconceptions']) && is_array($goal['open_misconceptions'])) {
            $goal['open_misconceptions'] = $concept === null ? [] : array_values(array_filter(
                $goal['open_misconceptions'],
                static fn($m): bool => !is_array($m) || ($m['concept'] ?? null) !== $concept,
            ));
        }
        if (isset($goal['misconceptions_before']) && is_array($goal['misconceptions_before'])) {
            $goal['misconceptions_before'] = $concept === null || $id === null ? [] : array_values(array_filter(
                $goal['misconceptions_before'],
                static fn($before): bool => $before !== $id,
            ));
        }
        return $goal;
    }

    /**
     * The concept key of a 'misconception' event; source and count stay (rate limit, statistics).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function scrubPayload(array $payload, ?string $concept): array {
        if (isset($payload['concept']) && ($concept === null || $payload['concept'] === $concept)) {
            unset($payload['concept']);
        }
        return $payload;
    }
}
