<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The exam-oracle lock outside TrainingService (audit #56): while a counting exam runs on a pool,
 * the question APIs, Leitner and the AI explanation withhold correct answers and explanations.
 *
 * "Runs" means: mode 'exam', no exam_kind (practice attempts never count and must not lock a
 * pool), not completed, and — for a timed exam — not past its deadline plus the grace period for
 * the final batch. Before, the three copies of this check only looked at completed_at, so an exam
 * whose tab was closed locked the pool until something happened to run through a TrainingService
 * path that closes it.
 *
 * Read-only by design: a read path must not complete the session or write the
 * exam_timeout_auto_complete audit event; TrainingService::closeExpiredExamSessionIfNeeded()
 * stays the one place that does.
 */
final class ExamLock {
    private function __construct() {
    }

    public static function isActiveOnPool(IDBConnection $db, int $poolId, string $userId, ?int $now = null): bool {
        $now ??= time();
        $qb = $db->getQueryBuilder();
        $qb->select('id', 'started_at', 'time_limit_seconds')
           ->from('learning_sessions')
           ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
           ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->eq('mode', $qb->createNamedParameter('exam')))
           ->andWhere($qb->expr()->isNull('exam_kind'))
           ->andWhere($qb->expr()->isNull('completed_at'));
        $result = $qb->executeQuery();
        $active = false;
        while (($row = $result->fetch()) !== false) {
            if (self::isRunning($row, $now)) {
                $active = true;
                break;
            }
        }
        $result->closeCursor();
        return $active;
    }

    /**
     * The pools on which $userId has a running counting exam — the set form of isActiveOnPool()
     * for read paths that filter many pools at once (Lernprofil cheat sheet, story skill checks).
     *
     * @return list<int>
     */
    public static function activePoolIds(IDBConnection $db, string $userId, ?int $now = null): array {
        $now ??= time();
        $qb = $db->getQueryBuilder();
        $qb->select('pool_id', 'started_at', 'time_limit_seconds')
           ->from('learning_sessions')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->eq('mode', $qb->createNamedParameter('exam')))
           ->andWhere($qb->expr()->isNull('exam_kind'))
           ->andWhere($qb->expr()->isNull('completed_at'));
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        $ids = [];
        foreach ($rows as $row) {
            if (self::isRunning($row, $now)) {
                $ids[(int)$row['pool_id']] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * An open counting exam still runs unless its time limit (plus the submit grace period) is
     * over. An untimed exam runs until it is completed.
     *
     * @param array<string, mixed> $session
     */
    public static function isRunning(array $session, int $now): bool {
        $timeLimit = isset($session['time_limit_seconds']) ? (int)$session['time_limit_seconds'] : 0;
        $startedAt = isset($session['started_at']) ? (int)$session['started_at'] : 0;
        if ($timeLimit <= 0 || $startedAt <= 0) {
            return true;
        }
        return $now <= $startedAt + $timeLimit + TrainingService::EXAM_SUBMIT_GRACE_SECONDS;
    }

    /**
     * The pools each practice attempt touches: its anchor pool and the pools of its question
     * list (see TrainingService::sessionPoolIds()). For read paths that withhold the score of
     * every session on a pool with a running exam (data export, learning history).
     *
     * @param list<array<string, mixed>> $rows learning_sessions rows with question_order_json
     * @return array<int, list<int>> session id => pool ids, practice attempts only
     */
    public static function practiceSessionPools(IDBConnection $db, array $rows): array {
        $questionsBySession = [];
        foreach ($rows as $row) {
            if (($row['mode'] ?? null) !== 'exam' || ($row['exam_kind'] ?? null) === null) {
                continue;
            }
            $decoded = json_decode((string)($row['question_order_json'] ?? ''), true);
            $questionsBySession[(int)$row['id']] = is_array($decoded) ? array_map('intval', $decoded) : [];
        }
        if ($questionsBySession === []) {
            return [];
        }
        $poolOfQuestion = [];
        $questionIds = array_values(array_unique(array_merge(...array_values($questionsBySession))));
        foreach (array_chunk($questionIds, 1000) as $chunk) {
            $qb = $db->getQueryBuilder();
            $qb->select('id', 'pool_id')
                ->from('learning_questions')
                ->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            foreach ($result->fetchAll() as $question) {
                $poolOfQuestion[(int)$question['id']] = (int)$question['pool_id'];
            }
            $result->closeCursor();
        }
        $pools = [];
        foreach ($rows as $row) {
            $sessionId = (int)$row['id'];
            if (!isset($questionsBySession[$sessionId])) {
                continue;
            }
            $ids = [(int)$row['pool_id'] => true];
            foreach ($questionsBySession[$sessionId] as $questionId) {
                if (isset($poolOfQuestion[$questionId])) {
                    $ids[$poolOfQuestion[$questionId]] = true;
                }
            }
            $pools[$sessionId] = array_keys($ids);
        }
        return $pools;
    }
}
