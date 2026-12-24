<?php
declare(strict_types=1);
namespace OCA\Learning\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<Question> */
class QuestionMapper extends QBMapper {
    /** What an exam or training draw needs to know about a question. */
    private const DRAW_COLUMNS = ['id', 'pool_id', 'question_type', 'difficulty'];

    /** Ids per IN list; Nextcloud logs an error above this. */
    private const IDS_PER_QUERY = 1000;

    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'learning_questions', Question::class);
    }

    private function applyBookQuestionOrder(IQueryBuilder $qb): void {
        // Keep handbook-tagged questions in chapter order and push untagged items to the end.
        $qb->orderBy($qb->createFunction('COALESCE(chapter_order, 999999)'), 'ASC')
           ->addOrderBy('created_at', 'ASC')
           ->addOrderBy('id', 'ASC');
    }

    public function findByPool(int $poolId, string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $this->applyBookQuestionOrder($qb);
        return $this->findEntities($qb);
    }

    public function findByPoolId(int $poolId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
        $this->applyBookQuestionOrder($qb);
        return $this->findEntities($qb);
    }

    /**
     * The questions of a pool to draw from, in pool order, with DRAW_COLUMNS only: a large pool must
     * not be read in full to pick a few questions. Never serialize or save these; load the drawn
     * ones with findByIds().
     *
     * @return list<Question>
     */
    public function findDrawCandidatesByPoolId(int $poolId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select(...self::DRAW_COLUMNS)
           ->from($this->getTableName())
           ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
        $this->applyBookQuestionOrder($qb);
        return array_values($this->findEntities($qb));
    }

    /**
     * Like findDrawCandidatesByPoolId(), for the given questions in the given order.
     *
     * @return list<Question>
     */
    public function findDrawCandidatesByIds(array $questionIds): array {
        return $this->loadByIds($questionIds, self::DRAW_COLUMNS);
    }

    public function findByPoolIdPaged(int $poolId, int $limit = 50, int $offset = 0): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)))
           ->setMaxResults($limit)
           ->setFirstResult($offset);
        $this->applyBookQuestionOrder($qb);
        return $this->findEntities($qb);
    }

    public function findByIds(array $questionIds): array {
        return $this->loadByIds($questionIds, ['*']);
    }

    /**
     * @param non-empty-list<string> $columns
     * @return list<Question> in the order of the ids
     */
    private function loadByIds(array $questionIds, array $columns): array {
        $questionIds = array_values(array_unique(array_filter(array_map('intval', $questionIds), static fn(int $id): bool => $id > 0)));
        if ($questionIds === []) {
            return [];
        }

        $byId = [];
        foreach (array_chunk($questionIds, self::IDS_PER_QUERY) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select(...$columns)
               ->from($this->getTableName())
               ->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($this->findEntities($qb) as $entity) {
                $byId[$entity->getId()] = $entity;
            }
        }

        $ordered = [];
        foreach ($questionIds as $questionId) {
            if (isset($byId[$questionId])) {
                $ordered[] = $byId[$questionId];
            }
        }

        return $ordered;
    }

    public function countByPoolId(int $poolId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*) as cnt'))
           ->from($this->getTableName())
           ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return (int)($row['cnt'] ?? 0);
    }

    public function find(int $id, string $userId): Question {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        return $this->findEntity($qb);
    }

    public function findById(int $id): Question {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        return $this->findEntity($qb);
    }

    public function createOrUpdate(Question $question): Question {
        $now = time();
        if ($question->getId()) {
            $question->setUpdatedAt($now);
            return $this->update($question);
        } else {
            $question->setCreatedAt($now);
            $question->setUpdatedAt($now);
            return $this->insert($question);
        }
    }

    /**
     * Question ids of a pool in the order the pool's question list pages through them
     * (findByPoolIdPaged), so a search hit can be placed on its page (2026-11 audit #108).
     *
     * @return list<int>
     */
    public function findIdsInPoolOrder(int $poolId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
        $this->applyBookQuestionOrder($qb);
        $result = $qb->executeQuery();
        $ids = [];
        while (($row = $result->fetch()) !== false) {
            $ids[] = (int)$row['id'];
        }
        $result->closeCursor();
        return $ids;
    }

    /**
     * @param int|null $poolId only questions of this pool; the access joins still apply, so a pool
     *                         the user cannot see yields nothing
     * @param bool     $idOnly     only the question whose ID is the (numeric) query, without the
     *                             text matches (GitHub #98, see QuestionService::search())
     */
    public function searchByText(string $query, string $userId, int $limit = 50, ?int $poolId = null, bool $idOnly = false): array {
        $qb = $this->db->getQueryBuilder();
        $expr = $qb->expr();
        // GitHub #98: selectDistinct() takes one argument (string or list) and silently dropped a
        // second one, so pool_name never reached the search results ("in {pool}").
        $qb->selectDistinct("q.*")
           ->selectAlias("p.name", "pool_name")
           ->from($this->getTableName(), "q")
           ->innerJoin("q", "learning_pools", "p", $qb->expr()->eq("q.pool_id", "p.id"))
           ->leftJoin("p", "learning_pool_shares", "s", $expr->andX(
               $expr->eq("s.pool_id", "p.id"),
               $expr->eq("s.shared_with", $qb->createNamedParameter($userId)),
               $expr->eq("s.share_type", $qb->createNamedParameter("user"))
           ))
           ->leftJoin("p", "learning_course_pools", "cp", $expr->eq("cp.pool_id", "p.id"))
           ->leftJoin("cp", "learning_courses", "c", $expr->eq("cp.course_id", "c.id"))
           ->leftJoin("c", "learning_course_members", "cm", $expr->andX(
               $expr->eq("cm.course_id", "c.id"),
               $expr->eq("cm.user_id", $qb->createNamedParameter($userId))
           ))
           // Pool owner, not question author (audit #150, same rule as QuestionSearchProvider).
           ->where($expr->orX(
               $expr->eq("p.user_id", $qb->createNamedParameter($userId)),
               $expr->isNotNull("s.id"),
               $expr->eq("c.instructor_id", $qb->createNamedParameter($userId)),
               $expr->isNotNull("cm.id")
           ))
           ->andWhere(
               $idOnly
                   ? $expr->eq("q.id", $qb->createNamedParameter((int)$query, IQueryBuilder::PARAM_INT))
                   : (ctype_digit($query)
                   ? $expr->orX(
                       $expr->eq("q.id", $qb->createNamedParameter((int)$query, IQueryBuilder::PARAM_INT)),
                       $qb->expr()->iLike("q.text", $qb->createNamedParameter("%" . $this->db->escapeLikeParameter($query) . "%"))
                   )
                   : $qb->expr()->iLike("q.text", $qb->createNamedParameter("%" . $this->db->escapeLikeParameter($query) . "%")))
           )
           ->orderBy("q.created_at", "DESC")
           ->setMaxResults($limit);
        if ($poolId !== null) {
            $qb->andWhere($expr->eq("q.pool_id", $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
        }
        return $qb->executeQuery()->fetchAll();
    }
}
