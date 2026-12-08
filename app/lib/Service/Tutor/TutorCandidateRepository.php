<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Tutor;

use OCA\Learning\Service\FsrsService;
use OCA\Learning\Service\PoolJsonFormat;
use OCA\Learning\Service\QuestionTagService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class TutorCandidateRepository {
    public function __construct(
        private IDBConnection $db,
        private FsrsService $fsrs,
        private QuestionTagService $tags,
    ) {
    }

    /** @param list<int> $poolIds @param ?list<int> $questionFilter @param list<int> $excludeQids @return list<Candidate> */
    public function load(string $uid, array $poolIds, ?array $questionFilter, array $excludeQids): array {
        $rows = $this->rows($uid, $poolIds, $questionFilter, $excludeQids, 400);
        $tags = $this->tags->tagsForQuestions(array_values(array_map(static fn(array $r): int => (int)$r['question_id'], $rows)));
        $now = time();
        return array_map(function (array $r) use ($tags, $now): Candidate {
            $qid = (int)$r['question_id'];
            return new Candidate(
                $qid, (int)$r['pool_id'], isset($r['item_id']) ? (int)$r['item_id'] : null,
                $r['type'], $this->retrievability($r, $now),
                isset($r['item_id'], $r['next_review']) && (int)$r['next_review'] <= $now,
                (int)($r['box'] ?? 0), self::objective($r), $tags[$qid]['concepts'] ?? [],
                mb_strlen($r['text']), preg_match('/which of the following|all of the above|none of the above/i', $r['text']) === 1,
            );
        }, $rows);
    }

    /**
     * Unbounded reads are for aggregate mastery, not card selection. Only trusted scope IDs.
     * Objective is a single tag per question (QuestionTagService enforces that); concepts are
     * read separately so joining twelve concepts cannot consume twelve places in the 400 limit.
     * @param list<int> $poolIds @param ?list<int> $questionFilter @param list<int> $excludeQids
     * @return list<array<string,mixed>>
     */
    public function rows(string $uid, array $poolIds, ?array $questionFilter = null, array $excludeQids = [], ?int $limit = null): array {
        if ($poolIds === [] || $questionFilter === []) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $e = $qb->expr();
        $qb->select('q.pool_id', 'q.text', 'q.chapter_key', 'li.box', 'li.next_review',
            'li.last_reviewed', 'li.stability', 'li.correct_count', 'li.incorrect_count')
            ->selectAlias('q.question_type', 'type')->selectAlias('q.id', 'question_id')->selectAlias('li.id', 'item_id')
            ->selectAlias('tag.tag_key', 'objective')
            ->from('learning_questions', 'q')
            ->leftJoin('q', 'learning_leitner_items', 'li', $e->andX(
                $e->eq('li.question_id', 'q.id'), $e->eq('li.user_id', $qb->createNamedParameter($uid)),
            ))
            ->leftJoin('q', 'learning_question_tags', 'tag', $e->andX(
                $e->eq('tag.question_id', 'q.id'), $e->eq('tag.kind', $qb->createNamedParameter('objective')),
            ))
            ->where($e->in('q.pool_id', $qb->createNamedParameter($poolIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($e->neq('q.question_type', $qb->createNamedParameter('pbq')))
            // Same NULL order on MySQL and PG; new questions follow scheduled items.
            ->orderBy($qb->createFunction('CASE WHEN li.next_review IS NULL THEN 1 ELSE 0 END'), 'ASC')
            ->addOrderBy('li.next_review', 'ASC')->addOrderBy('q.id', 'ASC');
        if ($questionFilter !== null) {
            $qb->andWhere($e->in('q.id', $qb->createNamedParameter($questionFilter, IQueryBuilder::PARAM_INT_ARRAY)));
        }
        if ($excludeQids !== []) {
            $qb->andWhere($e->notIn('q.id', $qb->createNamedParameter($excludeQids, IQueryBuilder::PARAM_INT_ARRAY)));
        }
        if ($limit !== null) {
            $qb->setMaxResults($limit);
        }
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        return $rows;
    }

    public static function objective(array $row): string {
        return $row['objective'] ?? self::fallbackObjective($row['chapter_key'] ?? null, (int)$row['pool_id']);
    }

    /**
     * The objective of an untagged question: its chapter key, or the pool. A chapter key is free text
     * ('Kapitel 1'), but objectives travel into event payloads that accept key-safe strings only, so a
     * key that is not safe is normalized (lowercase, hyphens) or, failing that, becomes a stable hash key.
     */
    public static function fallbackObjective(?string $chapterKey, int $poolId): string {
        $key = (string)$chapterKey;
        if ($key === '') {
            return 'pool:' . $poolId;
        }
        if (preg_match('/^[a-zA-Z0-9_.:\-]{1,64}$/D', $key) === 1) {
            return $key;
        }
        // Readable first ('Kapitel 1' -> 'kapitel-1': the learner sees and types this key); a hash only
        // for keys that stay unsafe after normalizing (umlauts, punctuation, over 64 characters).
        $normalized = PoolJsonFormat::normalizeTagKey($key);
        return $normalized ?? 'ch:' . substr(sha1($key), 0, 16);
    }

    public function retrievability(array $row, int $now): ?float {
        if (!isset($row['item_id'])) {
            return null;
        }
        return $this->fsrs->calculateRetrievability(
            (float)($row['stability'] ?? 0.1),
            isset($row['last_reviewed']) ? max(0, $now - (int)$row['last_reviewed']) / 86400 : 0.0,
        );
    }
}
