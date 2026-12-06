<?php
declare(strict_types=1);

namespace OCA\Learning\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @extends QBMapper<QuestionTag> */
class QuestionTagMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'learning_question_tags', QuestionTag::class);
    }

    /**
     * @return QuestionTag[]
     */
    public function findByQuestion(int $questionId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)))
           ->orderBy('kind', 'ASC')
           ->addOrderBy('tag_key', 'ASC');
        return $this->findEntities($qb);
    }

    /**
     * @param list<int> $questionIds
     * @return QuestionTag[]
     */
    public function findByQuestions(array $questionIds): array {
        if ($questionIds === []) {
            return [];
        }
        $results = [];
        foreach (array_chunk($questionIds, 999) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')
               ->from($this->getTableName())
               ->where($qb->expr()->in('question_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
               ->orderBy('question_id', 'ASC')
               ->addOrderBy('kind', 'ASC')
               ->addOrderBy('tag_key', 'ASC');
            $results = array_merge($results, $this->findEntities($qb));
        }
        return $results;
    }

    /**
     * @return QuestionTag[]
     */
    public function findByTagKey(string $tagKey): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('tag_key', $qb->createNamedParameter($tagKey)))
           ->orderBy('question_id', 'ASC');
        return $this->findEntities($qb);
    }

    /**
     * @return QuestionTag[]
     */
    public function findByKind(string $kind): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))
           ->orderBy('question_id', 'ASC')
           ->addOrderBy('tag_key', 'ASC');
        return $this->findEntities($qb);
    }

    public function deleteByQuestion(int $questionId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
           ->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    /**
     * @param list<int> $questionIds
     */
    public function deleteByQuestions(array $questionIds): void {
        if ($questionIds === []) {
            return;
        }
        foreach (array_chunk($questionIds, 999) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete($this->getTableName())
               ->where($qb->expr()->in('question_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            $qb->executeStatement();
        }
    }

    public function deleteByPool(int $poolId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')
           ->from('learning_questions')
           ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
        $res = $qb->executeQuery();
        $qIds = array_map('intval', array_column($res->fetchAll(), 'id'));
        $res->closeCursor();
        if ($qIds !== []) {
            $this->deleteByQuestions($qIds);
        }
    }
}
