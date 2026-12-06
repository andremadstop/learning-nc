<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Db\Answer;
use OCA\Learning\Db\AnswerMapper;
use OCA\Learning\Db\Pool;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Db\Question;
use OCA\Learning\Db\QuestionMapper;
use OCA\Learning\Db\QuestionTag;
use OCA\Learning\Db\QuestionTagMapper;
use OCA\Learning\Service\PoolService;
use OCA\Learning\Service\QuestionService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * S4: Deleting a question or its pool cascades to learning_question_tags.
 */
final class QuestionDeleteTagsTest extends TestCase {
    private const OWNER = 'qtag-owner';

    private IDBConnection $db;
    private int $poolId = 0;
    private int $q1Id = 0;
    private int $q2Id = 0;

    protected function setUp(): void {
        $this->db = Server::get(IDBConnection::class);
        $this->cleanUp();

        $pool = new Pool();
        $pool->setUserId(self::OWNER);
        $pool->setName('Tag Cascade Test Pool');
        $pool->setCreatedAt(time());
        $pool->setUpdatedAt(time());
        $this->poolId = (int)Server::get(PoolMapper::class)->createOrUpdate($pool)->getId();

        $q1 = new Question();
        $q1->setPoolId($this->poolId);
        $q1->setUserId(self::OWNER);
        $q1->setText('Question 1 with tags');
        $q1->setDifficulty('medium');
        $q1->setCreatedAt(time());
        $q1->setUpdatedAt(time());
        $this->q1Id = (int)Server::get(QuestionMapper::class)->createOrUpdate($q1)->getId();

        $a1 = new Answer();
        $a1->setQuestionId($this->q1Id);
        $a1->setText('Answer 1');
        $a1->setIsCorrect(true);
        $a1->setPosition(0);
        Server::get(AnswerMapper::class)->insert($a1);

        $q2 = new Question();
        $q2->setPoolId($this->poolId);
        $q2->setUserId(self::OWNER);
        $q2->setText('Question 2 with tags');
        $q2->setDifficulty('easy');
        $q2->setCreatedAt(time());
        $q2->setUpdatedAt(time());
        $this->q2Id = (int)Server::get(QuestionMapper::class)->createOrUpdate($q2)->getId();

        $a2 = new Answer();
        $a2->setQuestionId($this->q2Id);
        $a2->setText('Answer 2');
        $a2->setIsCorrect(true);
        $a2->setPosition(0);
        Server::get(AnswerMapper::class)->insert($a2);

        $tagMapper = Server::get(QuestionTagMapper::class);

        $tag1 = new QuestionTag();
        $tag1->setQuestionId($this->q1Id);
        $tag1->setKind('objective');
        $tag1->setTagKey('2.4');
        $tagMapper->insert($tag1);

        $tag2 = new QuestionTag();
        $tag2->setQuestionId($this->q1Id);
        $tag2->setKind('concept');
        $tag2->setTagKey('dns_tcp');
        $tagMapper->insert($tag2);

        $tag3 = new QuestionTag();
        $tag3->setQuestionId($this->q2Id);
        $tag3->setKind('objective');
        $tag3->setTagKey('1.3');
        $tagMapper->insert($tag3);
    }

    protected function tearDown(): void {
        $this->cleanUp();
    }

    public function testDeletingAQuestionRemovesItsTagsWhileOtherTagsRemain(): void {
        $this->assertSame(2, $this->countTagsForQuestion($this->q1Id));
        $this->assertSame(1, $this->countTagsForQuestion($this->q2Id));

        Server::get(QuestionService::class)->delete($this->q1Id, self::OWNER);

        $this->assertSame(0, $this->countTagsForQuestion($this->q1Id), 'tags of deleted question must be gone');
        $this->assertSame(1, $this->countTagsForQuestion($this->q2Id), 'tags of other question must remain');
    }

    public function testDeletingAPoolRemovesAllTagsForItsQuestions(): void {
        $this->assertSame(2, $this->countTagsForQuestion($this->q1Id));
        $this->assertSame(1, $this->countTagsForQuestion($this->q2Id));

        Server::get(PoolService::class)->delete($this->poolId, self::OWNER);

        $this->assertSame(0, $this->countTagsForQuestion($this->q1Id), 'tags of q1 must be gone after pool deletion');
        $this->assertSame(0, $this->countTagsForQuestion($this->q2Id), 'tags of q2 must be gone after pool deletion');
        $this->poolId = 0;
    }

    private function countTagsForQuestion(int $questionId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))
           ->from('learning_question_tags')
           ->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $n = (int)$result->fetchOne();
        $result->closeCursor();
        return $n;
    }

    private function cleanUp(): void {
        if ($this->poolId > 0) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('id')->from('learning_questions')->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($this->poolId, IQueryBuilder::PARAM_INT)));
            $res = $qb->executeQuery();
            $qIds = array_map('intval', array_column($res->fetchAll(), 'id'));
            $res->closeCursor();

            if ($qIds !== []) {
                $delTags = $this->db->getQueryBuilder();
                $delTags->delete('learning_question_tags')->where($delTags->expr()->in('question_id', $delTags->createNamedParameter($qIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();

                $delAns = $this->db->getQueryBuilder();
                $delAns->delete('learning_answers')->where($delAns->expr()->in('question_id', $delAns->createNamedParameter($qIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();

                $delQ = $this->db->getQueryBuilder();
                $delQ->delete('learning_questions')->where($delQ->expr()->in('id', $delQ->createNamedParameter($qIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
            }

            $delPool = $this->db->getQueryBuilder();
            $delPool->delete('learning_pools')->where($delPool->expr()->eq('id', $delPool->createNamedParameter($this->poolId, IQueryBuilder::PARAM_INT)))->executeStatement();
            $this->poolId = 0;
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('learning_pools')->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::OWNER)));
        $res = $qb->executeQuery();
        $pools = array_map('intval', array_column($res->fetchAll(), 'id'));
        $res->closeCursor();

        foreach ($pools as $pId) {
            $qQb = $this->db->getQueryBuilder();
            $qQb->select('id')->from('learning_questions')->where($qQb->expr()->eq('pool_id', $qQb->createNamedParameter($pId, IQueryBuilder::PARAM_INT)));
            $r = $qQb->executeQuery();
            $qIds = array_map('intval', array_column($r->fetchAll(), 'id'));
            $r->closeCursor();

            if ($qIds !== []) {
                $d = $this->db->getQueryBuilder();
                $d->delete('learning_question_tags')->where($d->expr()->in('question_id', $d->createNamedParameter($qIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
                $d = $this->db->getQueryBuilder();
                $d->delete('learning_answers')->where($d->expr()->in('question_id', $d->createNamedParameter($qIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
                $d = $this->db->getQueryBuilder();
                $d->delete('learning_questions')->where($d->expr()->in('id', $d->createNamedParameter($qIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
            }

            $d = $this->db->getQueryBuilder();
            $d->delete('learning_pools')->where($d->expr()->eq('id', $d->createNamedParameter($pId, IQueryBuilder::PARAM_INT)))->executeStatement();
        }
    }
}
