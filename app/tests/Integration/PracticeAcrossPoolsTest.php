<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Service\DataExportService;
use OCA\Learning\Service\LeitnerService;
use OCA\Learning\Service\LernprofilService;
use OCA\Learning\Service\TrainingService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * A course practice attempt spans every pool of its course but is stored on one anchor pool (the
 * lowest pool id); its own question list says which pools it really touches. What a running
 * graded exam withholds, and who may still read or answer the attempt, has to follow those pools,
 * not the anchor alone. Also: existing Leitner cards of a pool behind outstanding required pools.
 *
 * Runs against the real database (pgsql and mysql) and the real DI container.
 */
final class PracticeAcrossPoolsTest extends TestCase {
	private const LEARNER = 'pap-learner';
	private const TEACHER = 'pap-teacher';
	private const MARK = 'PracticeAcrossPools';

	private IDBConnection $db;
	private TrainingService $training;
	private int $courseId = 0;
	private int $anchorPool = 0;
	private int $otherPool = 0;
	/** @var array<int, array{right: int, wrong: int}> question id => answer ids */
	private array $answers = [];
	/** @var array<int, int> pool id => question id */
	private array $questionOfPool = [];

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
		$this->training = Server::get(TrainingService::class);
		$this->cleanUp();

		$this->anchorPool = $this->pool('A');
		$this->otherPool = $this->pool('B');
		$this->assertLessThan($this->otherPool, $this->anchorPool);
		$this->questionOfPool[$this->anchorPool] = $this->question($this->anchorPool);
		$this->questionOfPool[$this->otherPool] = $this->question($this->otherPool);

		$this->courseId = $this->insert('learning_courses', [
			'title' => self::MARK . ' course',
			'instructor_id' => self::TEACHER,
			'created_at' => time(),
			'updated_at' => time(),
			'practice_enabled' => true,
			'practice_questions' => 2,
			'practice_pass_percent' => 50,
		]);
		foreach ([$this->anchorPool, $this->otherPool] as $poolId) {
			$this->insert('learning_course_pools', ['course_id' => $this->courseId, 'pool_id' => $poolId, 'required' => 0]);
		}
		$this->insert('learning_course_members', ['course_id' => $this->courseId, 'user_id' => self::LEARNER, 'role' => 'student', 'enrolled_at' => time()]);
	}

	protected function tearDown(): void {
		$this->cleanUp();
	}

	// ─── export: withholding follows the pool of the question ─────────────────

	public function testTheExportWithholdsTheAnswerAndScoreOfAPracticeAttemptTouchingTheExamPool(): void {
		$sessionId = $this->startPracticeWithBothQuestions();
		$this->answerRight($sessionId, $this->anchorPool);
		$this->answerRight($sessionId, $this->otherPool);
		$this->openGradedExam($this->otherPool);

		$export = Server::get(DataExportService::class)->exportForUser(self::LEARNER);

		$sessions = array_column($export['sessions'], 'score', 'id');
		$this->assertArrayHasKey($sessionId, $sessions);
		$this->assertNull($sessions[$sessionId], 'the score holds the answer taken on the exam pool');
		$correct = [];
		foreach ($export['answers'] as $row) {
			if ($row['session_id'] === $sessionId) {
				$correct[$row['question_id']] = $row['correct'];
			}
		}
		$this->assertCount(2, $correct);
		$this->assertNull($correct[$this->questionOfPool[$this->otherPool]], 'the question of the exam pool');
		$this->assertTrue($correct[$this->questionOfPool[$this->anchorPool]], 'the question of the other pool keeps it');
	}

	// ─── completion and status: practice first, then the graded exam ──────────

	public function testAPracticeAttemptCompletedDuringAGradedExamOnAnOverlappingPoolWithholdsItsScore(): void {
		$sessionId = $this->startPracticeWithBothQuestions();
		$this->openGradedExam($this->otherPool);
		$this->answerRight($sessionId, $this->otherPool);

		$result = $this->training->completeSession($sessionId, self::LEARNER);

		$this->assertNull($result['correct_answers']);
		$this->assertNull($result['score_percentage']);
		$this->assertArrayHasKey('passed', $result);
		$this->assertNull($result['passed']);
		$this->assertTrue($result['review_withheld']);
		$this->assertArrayNotHasKey('auto_note', $result);
		// The XP of an exam-mode attempt grows with every correct answer.
		$this->assertArrayHasKey('xp_earned', $result);
		$this->assertNull($result['xp_earned']);
		// So does the level change: near a level boundary it tells how much XP, so how many
		// correct answers, the attempt brought.
		$this->assertArrayHasKey('level_before', $result);
		$this->assertNull($result['level_before']);
		$this->assertArrayHasKey('level_after', $result);
		$this->assertNull($result['level_after']);

		$again = $this->training->completeSession($sessionId, self::LEARNER);
		$this->assertNull($again['correct_answers']);
		$this->assertNull($again['score_percentage']);
		$this->assertNull($again['passed']);

		$status = $this->training->getSessionStatus($sessionId, self::LEARNER);
		$this->assertTrue($status['completed']);
		$this->assertNull($status['correct_answers']);
	}

	public function testAPracticeAttemptCompletedWithoutAGradedExamShowsItsScore(): void {
		$sessionId = $this->startPracticeWithBothQuestions();
		$this->answerRight($sessionId, $this->otherPool);

		$result = $this->training->completeSession($sessionId, self::LEARNER);

		$this->assertSame(1, $result['correct_answers']);
		$this->assertTrue($result['passed']);
		$this->assertSame(1, $this->training->getSessionStatus($sessionId, self::LEARNER)['correct_answers']);
	}

	// ─── access: every pool of the attempt, not only the anchor ───────────────

	public function testWithAccessToTheAnchorOnlyTheAttemptsQuestionsAreNeitherServedNorAnswered(): void {
		$sessionId = $this->startPracticeWithBothQuestions();
		// The anchor stays reachable through a direct share; the course membership goes.
		$this->insert('learning_pool_shares', [
			'pool_id' => $this->anchorPool, 'shared_with' => self::LEARNER, 'share_type' => 'user',
			'permission' => 'read', 'created_by' => self::TEACHER,
		]);
		$this->assertArrayHasKey('questions', $this->training->getSessionStatus($sessionId, self::LEARNER, null, true));
		$this->removeMembership();

		$this->assertRefused(fn () => $this->training->getSessionStatus($sessionId, self::LEARNER, null, true));
		$this->assertRefused(fn () => $this->training->submitBatch($sessionId, [[
			'questionId' => $this->questionOfPool[$this->otherPool],
			'answerId' => $this->answers[$this->questionOfPool[$this->otherPool]]['right'],
		]], self::LEARNER));
		$this->assertSame(0, $this->countAnswers($sessionId));

		$result = $this->training->completeSession($sessionId, self::LEARNER);
		$this->assertSame([], $result['review'], 'the review holds the answers of the withdrawn pool');
		$this->assertTrue($result['review_withheld']);
	}

	// ─── an earlier graded exam: its review, not its score ─────────────────────

	public function testTheReviewOfAnEarlierGradedExamIsWithheldWhileAnotherRunsOnItsPool(): void {
		$earlier = $this->completedGradedExam($this->anchorPool);
		$this->assertNotSame([], $this->training->completeSession($earlier, self::LEARNER)['review']);
		$this->openGradedExam($this->anchorPool);

		$result = $this->training->completeSession($earlier, self::LEARNER);

		$this->assertSame([], $result['review'], 'the review holds the answer key of the running exam');
		$this->assertTrue($result['review_withheld']);
		// The learner's own result of the earlier exam stays readable.
		$this->assertSame(1, $result['correct_answers']);
	}

	public function testTheReviewOfAnEarlierGradedExamIsWithheldOnceItsPoolIsOutOfReach(): void {
		$earlier = $this->completedGradedExam($this->anchorPool);
		$this->removeMembership();

		$result = $this->training->completeSession($earlier, self::LEARNER);

		$this->assertSame([], $result['review']);
		$this->assertTrue($result['review_withheld']);
		$this->assertSame(1, $result['correct_answers']);
	}

	// ─── the wrong-answer counter follows the question's pool ─────────────────

	public function testWrongAnswersOfAPracticeAttemptCountForTheirQuestionsPoolNotTheAnchor(): void {
		$sessionId = $this->startPracticeWithBothQuestions();
		$questionId = $this->questionOfPool[$this->otherPool];
		$this->training->submitBatch($sessionId, [[
			'questionId' => $questionId,
			'answerId' => $this->answers[$questionId]['wrong'],
		]], self::LEARNER);

		$count = new \ReflectionMethod(TrainingService::class, 'countRecentWrongAnswersOnPool');
		$this->assertSame(0, $count->invoke($this->training, self::LEARNER, $this->anchorPool));
		$this->assertSame(1, $count->invoke($this->training, self::LEARNER, $this->otherPool));
	}

	// ─── a pool of the open attempt leaves the course ─────────────────────────

	public function testAnOpenAttemptWithAPoolThatLeftTheCourseIsReplacedByANewDraw(): void {
		$staleId = $this->startPracticeWithBothQuestions();
		$this->answerRight($staleId, $this->anchorPool);
		// The instructor takes pool B out of the course; the learner stays a member.
		$qb = $this->db->getQueryBuilder();
		$qb->delete('learning_course_pools')
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('pool_id', $qb->createNamedParameter($this->otherPool, IQueryBuilder::PARAM_INT)))
			->executeStatement();

		$start = $this->training->startPracticeExam($this->courseId, self::LEARNER);

		$newId = (int)$start['session_id'];
		$this->assertNotSame($staleId, $newId, 'the attempt that can no longer be answered is not resumed');
		$this->assertSame([], $this->ids('learning_sessions', 'id', [$staleId], 'int'), 'the stale attempt is discarded');
		$this->assertSame(0, $this->countAnswers($staleId));
		$this->answerRight($newId, $this->anchorPool);
		$result = $this->training->completeSession($newId, self::LEARNER);
		$this->assertSame(1, $result['correct_answers']);
	}

	// ─── learning history and profile: no accuracy of the exam pools ──────────

	public function testTheLearningHistoryLeavesOutTheAccuracyOfSessionsOnARunningExamPool(): void {
		$practiceId = $this->startPracticeWithBothQuestions();
		$this->answerRight($practiceId, $this->anchorPool);
		$this->answerRight($practiceId, $this->otherPool);
		$this->training->completeSession($practiceId, self::LEARNER);
		// An unrelated pool with a training session that got half right.
		$unrelated = $this->pool('C');
		$this->insert('learning_sessions', [
			'pool_id' => $unrelated, 'user_id' => self::LEARNER, 'mode' => 'training',
			'started_at' => time() - 60, 'completed_at' => time(), 'total_questions' => 2, 'correct_answers' => 1,
		]);
		$profile = Server::get(LernprofilService::class);
		$this->assertSame(75.0, $this->todayOf($profile->getLernhistorie(self::LEARNER, 7))['accuracy']);

		// The exam runs on pool B, not on the anchor pool the attempt is stored on.
		$this->openGradedExam($this->otherPool);

		$today = $this->todayOf($profile->getLernhistorie(self::LEARNER, 7));
		$this->assertSame(50.0, $today['accuracy'], 'only the unrelated session counts');
		$this->assertSame(2, $today['sessions_count']);
		$this->assertSame(4, $today['questions_answered']);
		$this->assertSame(2, $today['scored_questions']);
	}

	public function testTheProfileLeavesOutTheTrainingAccuracyOfARunningExamPool(): void {
		foreach ([$this->anchorPool, $this->otherPool] as $poolId) {
			$this->insert('learning_sessions', [
				'pool_id' => $poolId, 'user_id' => self::LEARNER, 'mode' => 'training',
				'started_at' => time() - 60, 'completed_at' => time(), 'total_questions' => 2, 'correct_answers' => 2,
			]);
		}
		$profile = Server::get(LernprofilService::class);
		$profile->invalidateCache(self::LEARNER);
		$this->assertSame(1, $this->profilePool($profile, $this->otherPool)['training_sessions']);

		$this->openGradedExam($this->otherPool);
		$profile->invalidateCache(self::LEARNER);

		$pool = $this->profilePool($profile, $this->otherPool);
		$this->assertSame(0, $pool['training_sessions']);
		$this->assertSame(0.0, $pool['training_accuracy']);
		$other = $this->profilePool($profile, $this->anchorPool);
		$this->assertSame(1, $other['training_sessions'], 'a pool without a running exam keeps its sessions');
		$this->assertSame(100.0, $other['training_accuracy']);
	}

	// ─── Leitner: existing cards, then a required pool becomes outstanding ────

	public function testExistingLeitnerCardsAreLockedOnceARequiredPoolIsOutstanding(): void {
		$required = $this->pool('R');
		$this->question($required);
		$this->insert('learning_course_pools', ['course_id' => $this->courseId, 'pool_id' => $required, 'required' => 0]);
		$questionId = $this->questionOfPool[$this->otherPool];
		$itemId = $this->insert('learning_leitner_items', [
			'user_id' => self::LEARNER, 'pool_id' => $this->otherPool, 'question_id' => $questionId,
			'box' => 1, 'next_review' => time() - 60, 'correct_count' => 0, 'incorrect_count' => 3,
		]);
		$leitner = Server::get(LeitnerService::class);
		$this->assertContains($itemId, array_map('intval', array_column($leitner->getSmartQueue(self::LEARNER, 50), 'id')));
		$this->assertSame(1, $leitner->getQueueCount(self::LEARNER));
		$this->assertSame(1, $leitner->getRemediationCount(self::LEARNER));

		$qb = $this->db->getQueryBuilder();
		$qb->update('learning_course_pools')
			->set('required', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->set('required_enforced', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('pool_id', $qb->createNamedParameter($required, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		// The service is shared in the container and memoises per request; a new request starts empty.
		$this->forgetRequestMemos($leitner);

		$this->assertSame([], $leitner->getSmartQueue(self::LEARNER, 50));
		$this->assertSame([], $leitner->getRemediationQueue(self::LEARNER, 50));
		$this->assertSame(0, $leitner->getQueueCount(self::LEARNER));
		$this->assertSame(0, $leitner->getRemediationCount(self::LEARNER));
		$this->expectExceptionMessage('Required pools must be completed first');
		$leitner->answerQuestion($itemId, $this->answers[$questionId]['right'], self::LEARNER, null, null, null, null, true);
	}

	// ─── helpers ─────────────────────────────────────────────────────────────

	private function startPracticeWithBothQuestions(): int {
		$start = $this->training->startPracticeExam($this->courseId, self::LEARNER);
		$sessionId = (int)$start['session_id'];
		$qb = $this->db->getQueryBuilder();
		$qb->select('pool_id', 'question_order_json')->from('learning_sessions')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		$this->assertSame($this->anchorPool, (int)$row['pool_id'], 'the attempt is stored on the lowest pool id');
		$this->assertEqualsCanonicalizing(array_values($this->questionOfPool), json_decode((string)$row['question_order_json'], true));
		return $sessionId;
	}

	/** @return array<string, mixed> */
	private function todayOf(array $history): array {
		$days = array_column($history['history'], null, 'date');
		$this->assertArrayHasKey(date('Y-m-d'), $days);
		return $days[date('Y-m-d')];
	}

	/** @return array<string, mixed> */
	private function profilePool(LernprofilService $profile, int $poolId): array {
		$pools = array_column($profile->aggregateProfile(self::LEARNER)['pools'], null, 'pool_id');
		$this->assertArrayHasKey($poolId, $pools);
		return $pools[$poolId];
	}

	private function forgetRequestMemos(LeitnerService $leitner): void {
		foreach (['poolReachable', 'poolExamRunning', 'leitnerClosedPoolIds'] as $memo) {
			(new \ReflectionProperty(LeitnerService::class, $memo))->setValue($leitner, []);
		}
	}

	private function assertRefused(callable $call): void {
		$refusal = null;
		try {
			$call();
		} catch (\Exception $e) {
			$refusal = $e->getMessage();
		}
		$this->assertSame('Pool not found or no access', $refusal);
	}

	private function answerRight(int $sessionId, int $poolId): void {
		$questionId = $this->questionOfPool[$poolId];
		$result = $this->training->submitBatch($sessionId, [[
			'questionId' => $questionId,
			'answerId' => $this->answers[$questionId]['right'],
		]], self::LEARNER);
		$this->assertCount(1, $result);
		$this->assertArrayNotHasKey('error', $result[0], json_encode($result) ?: '');
	}

	private function openGradedExam(int $poolId): void {
		$this->insert('learning_sessions', [
			'pool_id' => $poolId, 'user_id' => self::LEARNER, 'mode' => 'exam',
			'started_at' => time(), 'total_questions' => 1, 'correct_answers' => 0,
		]);
	}

	/** A graded course exam on the pool, completed with one right answer. */
	private function completedGradedExam(int $poolId): int {
		$sessionId = $this->insert('learning_sessions', [
			'pool_id' => $poolId, 'user_id' => self::LEARNER, 'mode' => 'exam', 'course_id' => $this->courseId,
			'started_at' => time() - 600, 'completed_at' => time() - 60, 'total_questions' => 1, 'correct_answers' => 1,
		]);
		$questionId = $this->questionOfPool[$poolId];
		$this->insert('learning_user_answers', [
			'session_id' => $sessionId, 'question_id' => $questionId, 'answer_id' => $this->answers[$questionId]['right'],
			'is_correct' => true, 'answered_at' => time() - 300,
		]);
		return $sessionId;
	}

	private function removeMembership(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('learning_course_members')
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter(self::LEARNER)))
			->executeStatement();
	}

	private function countAnswers(int $sessionId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('learning_user_answers')
			->where($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		return count($rows);
	}

	private function pool(string $label): int {
		return $this->insert('learning_pools', [
			'user_id' => self::TEACHER, 'name' => self::MARK . ' ' . $label, 'review_status' => 'published',
			'created_at' => time(), 'updated_at' => time(),
		]);
	}

	private function question(int $poolId): int {
		$questionId = $this->insert('learning_questions', [
			'pool_id' => $poolId, 'user_id' => self::TEACHER, 'text' => self::MARK . ' question of ' . $poolId,
			'review_status' => 'published', 'created_at' => time(), 'updated_at' => time(),
		]);
		$this->answers[$questionId] = [
			'right' => $this->insert('learning_answers', ['question_id' => $questionId, 'text' => 'right', 'is_correct' => true]),
			'wrong' => $this->insert('learning_answers', ['question_id' => $questionId, 'text' => 'wrong', 'is_correct' => false]),
		];
		return $questionId;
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

	/** @return list<int> */
	private function ids(string $table, string $column, array $values, string $type = 'str'): array {
		if ($values === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from($table)->where($qb->expr()->in($column, $qb->createNamedParameter(
			$values,
			$type === 'int' ? IQueryBuilder::PARAM_INT_ARRAY : IQueryBuilder::PARAM_STR_ARRAY
		)));
		$result = $qb->executeQuery();
		$ids = array_map('intval', $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();
		return $ids;
	}

	private function deleteIn(string $table, string $column, array $values, string $type = 'int'): void {
		if ($values === []) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter(
			$values,
			$type === 'int' ? IQueryBuilder::PARAM_INT_ARRAY : IQueryBuilder::PARAM_STR_ARRAY
		)))->executeStatement();
	}

	private function cleanUp(): void {
		$users = [self::LEARNER, self::TEACHER];
		$this->deleteIn('learning_user_answers', 'session_id', $this->ids('learning_sessions', 'user_id', $users));
		$this->deleteIn('learning_sessions', 'user_id', $users, 'str');
		$this->deleteIn('learning_leitner_items', 'user_id', $users, 'str');
		$courseIds = $this->ids('learning_courses', 'instructor_id', [self::TEACHER]);
		$this->deleteIn('learning_course_pools', 'course_id', $courseIds);
		$this->deleteIn('learning_course_members', 'course_id', $courseIds);
		$this->deleteIn('learning_courses', 'id', $courseIds);
		$poolIds = $this->ids('learning_pools', 'user_id', [self::TEACHER]);
		$this->deleteIn('learning_pool_shares', 'pool_id', $poolIds);
		$questionIds = $this->ids('learning_questions', 'pool_id', $poolIds, 'int');
		$this->deleteIn('learning_answers', 'question_id', $questionIds);
		$this->deleteIn('learning_questions', 'id', $questionIds);
		$this->deleteIn('learning_pools', 'id', $poolIds);
	}
}
