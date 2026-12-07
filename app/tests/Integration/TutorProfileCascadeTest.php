<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Db\TutorPreference;
use OCA\Learning\Db\TutorPreferenceMapper;
use OCA\Learning\Listener\UserDeletedListener;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\PoolService;
use OCA\Learning\Service\QuestionService;
use OCA\Learning\Service\Tutor\TutorStyleStats;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\Server;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;

/**
 * S20 on the real database (pgsql and mysql): the unique index and insertIgnoreConflict of the
 * preference table, the anonymous style counters, and everything that must clean them up.
 */
final class TutorProfileCascadeTest extends TestCase {
    private const USER = 'tpc-learner';
    private const OTHER = 'tpc-other';
    private const MARK = 'Tutor profile cascade';

    private IDBConnection $db;
    private TutorPreferenceMapper $prefs;
    private int $poolId = 0;
    private int $qA = 0;
    private int $qB = 0;
    private int $courseId = 0;

    protected function setUp(): void {
        $this->db = Server::get(IDBConnection::class);
        $this->prefs = Server::get(TutorPreferenceMapper::class);
        $this->cleanUp();
        $now = time();
        $this->poolId = $this->insert('learning_pools', ['user_id' => self::USER, 'name' => self::MARK . ' pool', 'review_status' => 'published', 'created_at' => $now, 'updated_at' => $now]);
        foreach (['qA', 'qB'] as $prop) {
            $this->$prop = $this->insert('learning_questions', ['pool_id' => $this->poolId, 'user_id' => self::USER, 'text' => self::MARK . ' question',
                'review_status' => 'published', 'created_at' => $now, 'updated_at' => $now]);
            $this->insert('learning_answers', ['question_id' => $this->$prop, 'text' => 'a', 'is_correct' => true]);
        }
        $this->courseId = $this->insert('learning_courses', ['title' => self::MARK . ' course', 'instructor_id' => self::USER, 'created_at' => $now, 'updated_at' => $now]);
    }

    protected function tearDown(): void {
        $this->cleanUp();
    }

    private function row(string $user, int $course, string $key, string $value, string $status = 'suggested'): TutorPreference {
        $now = time();
        $r = new TutorPreference();
        $r->setUserId($user);
        $r->setCourseId($course);
        $r->setPrefKey($key);
        $r->setPrefValue($value);
        $r->setValueHash(sha1($value));
        $r->setStatus($status);
        $r->setSource('tutor');
        $r->setEvidenceJson('[{"session":1,"text":"quote","at":' . $now . '}]');
        $r->setSessionCount(1);
        $r->setCreatedAt($now);
        $r->setUpdatedAt($now);
        return $r;
    }

    private function tally(string $table, string $column, int|string $value): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))->from($table)
            ->where($qb->expr()->eq($column, $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR)));
        $result = $qb->executeQuery();
        $n = (int)$result->fetchOne();
        $result->closeCursor();
        return $n;
    }

    public function testCreateIsIdempotentOnTheUniqueIndexAndNeverRaises(): void {
        $first = $this->prefs->create($this->row(self::USER, 0, 'pace', 'slow'));
        $again = $this->prefs->create($this->row(self::USER, 0, 'pace', 'slow'));
        $this->assertSame($first->getId(), $again->getId());
        $this->assertSame(1, $this->tally('learning_tutor_prefs', 'user_id', self::USER));
        // another value, another scope, another user: own rows
        $this->prefs->create($this->row(self::USER, 0, 'pace', 'fast'));
        $this->prefs->create($this->row(self::USER, $this->courseId, 'pace', 'slow'));
        $this->prefs->create($this->row(self::OTHER, 0, 'pace', 'slow'));
        $this->assertSame(3, $this->tally('learning_tutor_prefs', 'user_id', self::USER));
        $this->assertCount(2, $this->prefs->findByScopeKey(self::USER, 0, 'pace'));
        $this->assertSame([], $this->prefs->findByUser('nobody'));
    }

    public function testAppliedRowsOfOneScopeAndOwnedLookup(): void {
        $a = $this->prefs->create($this->row(self::USER, 0, 'brevity', 'short', 'applied'));
        $this->prefs->create($this->row(self::USER, $this->courseId, 'brevity', 'detailed', 'applied'));
        $this->prefs->create($this->row(self::USER, 0, 'pace', 'slow'));
        $this->assertCount(1, $this->prefs->findApplied(self::USER, null));
        $this->assertCount(2, $this->prefs->findApplied(self::USER, $this->courseId));
        $this->assertNotNull($this->prefs->findOwned(self::USER, $a->getId()));
        $this->assertNull($this->prefs->findOwned(self::OTHER, $a->getId()), 'a foreign id is simply not found');
        $this->assertSame('pace', $this->prefs->findOldestSuggested(self::USER)?->getPrefKey());
        $this->assertSame(3, $this->prefs->countByUser(self::USER));
    }

    public function testStyleCounterIncrementsAtomicallyAndStaysAnonymous(): void {
        $db = $this->db;
        $stats = new TutorStyleStats($db);
        $history = [
            $this->event('card_issued', $this->qA, ['obj' => 'o1']),
            $this->event('answer_checked', $this->qA, ['correct' => false]),
            $this->event('turn', $this->qA, ['style' => 'steps', 'obj' => 'o1']),
        ];
        $stats->attribute($history, $this->qB, 'o1', true);
        $stats->attribute($history, $this->qB, 'o1', false);
        $qb = $db->getQueryBuilder();
        $qb->select('*')->from('learning_q_style_stats')->where($qb->expr()->eq('question_id', $qb->createNamedParameter($this->qA, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        $this->assertCount(1, $rows);
        $this->assertSame(['id', 'question_id', 'style', 'attempts', 'hits'], array_keys($rows[0]), 'no user, no time, no text');
        $this->assertSame([2, 1, 'steps'], [(int)$rows[0]['attempts'], (int)$rows[0]['hits'], $rows[0]['style']]);
    }

    public function testBestStyleNeedsTwoStylesAtFiveAttempts(): void {
        $this->stat($this->qA, 'analogy', 10, 3);
        $stats = new TutorStyleStats($this->db);
        $this->assertNull($stats->bestStyle($this->qA));
        $this->stat($this->qA, 'example', 10, 9);
        $this->stat($this->qA, 'steps', 4, 4);
        $this->assertSame('example', $stats->bestStyle($this->qA));
    }

    public function testDeletingAQuestionOrItsPoolRemovesItsStyleCounters(): void {
        $this->stat($this->qA, 'analogy', 5, 2);
        $this->stat($this->qB, 'analogy', 5, 2);
        Server::get(QuestionService::class)->delete($this->qA, self::USER);
        $this->assertSame(0, $this->tally('learning_q_style_stats', 'question_id', $this->qA));
        $this->assertSame(1, $this->tally('learning_q_style_stats', 'question_id', $this->qB));
        Server::get(PoolService::class)->delete($this->poolId, self::USER);
        $this->assertSame(0, $this->tally('learning_q_style_stats', 'question_id', $this->qB));
        $this->poolId = 0;
    }

    public function testDeletingACourseRemovesItsPreferencesAndKeepsTheGlobalOnes(): void {
        $this->prefs->create($this->row(self::USER, $this->courseId, 'pace', 'slow', 'applied'));
        $global = $this->prefs->create($this->row(self::USER, 0, 'pace', 'fast', 'applied'));
        Server::get(CourseService::class)->delete($this->courseId, self::USER);
        $this->courseId = 0;
        $rows = $this->prefs->findByUser(self::USER);
        $this->assertCount(1, $rows);
        $this->assertSame($global->getId(), $rows[0]->getId());
    }

    public function testADeletedUserLosesPreferencesButTheAnonymousCountersStay(): void {
        $this->prefs->create($this->row(self::USER, 0, 'pace', 'slow'));
        $this->prefs->create($this->row(self::OTHER, 0, 'pace', 'slow'));
        $this->stat($this->qA, 'analogy', 5, 2);
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn(self::USER);
        Server::get(UserDeletedListener::class)->handle(new UserDeletedEvent($user));
        $this->assertSame(0, $this->tally('learning_tutor_prefs', 'user_id', self::USER));
        $this->assertSame(1, $this->tally('learning_tutor_prefs', 'user_id', self::OTHER));
        $this->assertSame(1, $this->tally('learning_q_style_stats', 'question_id', $this->qA));
    }

    // ─── helpers ─────────────────────────────────────────────────────────────

    private function event(string $type, int $qid, array $payload): \OCA\Learning\Db\TutorEvent {
        $e = new \OCA\Learning\Db\TutorEvent();
        $e->setType($type);
        $e->setQuestionId($qid);
        $e->setPayloadJson(json_encode($payload));
        return $e;
    }

    private function stat(int $question, string $style, int $attempts, int $hits): void {
        $this->insert('learning_q_style_stats', ['question_id' => $question, 'style' => $style, 'attempts' => $attempts, 'hits' => $hits]);
    }

    /** @param array<string, int|string|bool> $values */
    private function insert(string $table, array $values): int {
        $qb = $this->db->getQueryBuilder();
        $params = [];
        foreach ($values as $column => $value) {
            $type = is_bool($value) ? IQueryBuilder::PARAM_BOOL : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
            $params[$column] = $qb->createNamedParameter($value, $type);
        }
        $qb->insert($table)->values($params)->executeStatement();
        return $qb->getLastInsertId();
    }

    private function cleanUp(): void {
        foreach (['learning_tutor_prefs'] as $table) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete($table)->where($qb->expr()->in('user_id', $qb->createNamedParameter([self::USER, self::OTHER], IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement();
        }
        $pools = $this->db->getQueryBuilder();
        $pools->select('id')->from('learning_pools')->where($pools->expr()->eq('name', $pools->createNamedParameter(self::MARK . ' pool')));
        $poolIds = array_map('intval', $pools->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
        if ($poolIds !== []) {
            $questions = $this->db->getQueryBuilder();
            $questions->select('id')->from('learning_questions')->where($questions->expr()->in('pool_id', $questions->createNamedParameter($poolIds, IQueryBuilder::PARAM_INT_ARRAY)));
            $questionIds = array_map('intval', $questions->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
            if ($questionIds !== []) {
                foreach (['learning_answers', 'learning_question_tags', 'learning_q_style_stats'] as $table) {
                    $qb = $this->db->getQueryBuilder();
                    $qb->delete($table)->where($qb->expr()->in('question_id', $qb->createNamedParameter($questionIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
                }
            }
            foreach (['learning_questions' => 'pool_id', 'learning_pools' => 'id'] as $table => $column) {
                $qb = $this->db->getQueryBuilder();
                $qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter($poolIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
            }
        }
        $courses = $this->db->getQueryBuilder();
        $courses->select('id')->from('learning_courses')->where($courses->expr()->like('title', $courses->createNamedParameter(self::MARK . '%')));
        $courseIds = array_map('intval', $courses->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
        foreach ($courseIds as $id) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete('learning_courses')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
        }
    }
}
