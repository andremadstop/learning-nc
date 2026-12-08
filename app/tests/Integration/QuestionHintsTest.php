<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\QuestionHintService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * S20 review hints for course leads, against the real database (pgsql and mysql): the thresholds
 * live in SQL. A wrong option at >= 50 % of >= 20 answers of single-choice questions, chosen by
 * >= 5 distinct students of THIS course; nothing else may produce a hint.
 */
final class QuestionHintsTest extends TestCase {
	private const TEACHER = 'qh-teacher';
	private const CO = 'qh-co-instructor';
	private const MARK = 'Question hints S20';

	private IDBConnection $db;
	private int $courseId = 0;
	private int $otherCourseId = 0;
	private int $poolId = 0;
	private int $questionId = 0;
	private int $right = 0;
	private int $wrong = 0;
	private int $otherWrong = 0;
	/** @var list<string> */
	private array $users = [];

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
		$this->cleanUp();
		$now = time();
		$this->poolId = $this->insert('learning_pools', ['user_id' => self::TEACHER, 'name' => self::MARK . ' pool', 'review_status' => 'published', 'created_at' => $now, 'updated_at' => $now]);
		[$this->questionId, $this->right, $this->wrong, $this->otherWrong] = $this->question('single');

		$this->courseId = $this->course(self::MARK . ' course');
		$this->otherCourseId = $this->course(self::MARK . ' other course');
		foreach (['s1', 's2', 's3', 's4', 's5', 's6'] as $s) {
			$this->member($this->courseId, 'qh-' . $s, 'student');
		}
		$this->member($this->courseId, self::CO, 'instructor');
		$this->member($this->otherCourseId, 'qh-outsider', 'student');
		Server::get(ICacheFactory::class)->createDistributed('learning')->remove('qhints_' . $this->courseId);
	}

	protected function tearDown(): void {
		$this->cleanUp();
	}

	private function hints(): array {
		Server::get(ICacheFactory::class)->createDistributed('learning')->remove('qhints_' . $this->courseId);
		return Server::get(QuestionHintService::class)->forCourse($this->courseId, self::TEACHER);
	}

	/** s1..s5 pick the wrong option $each times each in total; s6 answers right to reach $total answers. */
	private function seed(int $wrongPicks, int $choosers, int $total, ?int $question = null, ?int $wrongId = null, ?int $rightId = null): void {
		$question ??= $this->questionId;
		$wrongId ??= $this->wrong;
		$rightId ??= $this->right;
		for ($i = 0; $i < $wrongPicks; $i++) {
			$this->answer('qh-s' . (1 + $i % $choosers), $wrongId, false, $question);
		}
		for ($i = 0; $i < $total - $wrongPicks; $i++) {
			$this->answer('qh-s6', $rightId, true, $question);
		}
	}

	public function testAWrongOptionAtHalfOfTwentyFourAnswersByFiveStudentsIsAHint(): void {
		$this->seed(12, 5, 24);
		$result = $this->hints();
		$this->assertCount(1, $result['hints']);
		$hint = $result['hints'][0];
		$this->assertSame($this->questionId, $hint['question_id']);
		$this->assertSame($this->poolId, $hint['pool_id']);
		$this->assertSame(50, $hint['option_share']);
		$this->assertSame(20, $hint['answers'], 'answers are bucketed to tens');
		$this->assertSame('wrong one', $hint['option_text']);
		$this->assertSame(self::MARK . ' question', $hint['question_text']);
	}

	public function testOnlyFourDistinctChoosersIsNoHint(): void {
		$this->seed(12, 4, 24);
		$this->assertSame([], $this->hints()['hints']);
	}

	public function testAnOptionEveryStudentChoseIsNoHint(): void {
		// qh-s1..s6 all picked the wrong option: the hint would describe each of them
		$this->seed(24, 6, 24);
		$this->assertSame([], $this->hints()['hints']);
	}

	public function testNineteenAnswersIsNoHint(): void {
		$this->seed(10, 5, 19);
		$this->assertSame([], $this->hints()['hints']);
	}

	public function testFortyEightPercentIsNoHint(): void {
		$this->seed(12, 5, 25);
		$this->assertSame([], $this->hints()['hints']);
	}

	public function testAnInstructorAndAnotherCoursesStudentDoNotMakeTheFifthChooser(): void {
		$this->seed(12, 4, 24);
		for ($i = 0; $i < 6; $i++) {
			$this->answer(self::CO, $this->wrong, false);
			$this->answer('qh-outsider', $this->wrong, false);
		}
		// 12 + 12 wrong of 36 answers by students and others, but only four students chose it
		$this->assertSame([], $this->hints()['hints']);
	}

	public function testOtherCoursesAnswersDoNotCountTowardsTheShare(): void {
		// 5 students choose the wrong option 4 times each (20 of 44 = 45 %) ...
		$this->seed(20, 5, 44);
		// ... the outsider's wrong answers must not lift it above 50 %
		for ($i = 0; $i < 10; $i++) {
			$this->answer('qh-outsider', $this->wrong, false);
		}
		$this->assertSame([], $this->hints()['hints']);
	}

	public function testAMultipleChoiceQuestionIsExcluded(): void {
		[$multi, $multiRight, $multiWrong] = $this->question('multi');
		$this->seed(12, 5, 24, $multi, $multiWrong, $multiRight);
		$this->assertSame([], $this->hints()['hints']);
	}

	public function testAFixedAnswerKeyClearsTheHint(): void {
		$this->seed(12, 5, 24);
		$this->assertCount(1, $this->hints()['hints']);
		$qb = $this->db->getQueryBuilder();
		$qb->update('learning_answers')->set('is_correct', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($this->wrong, IQueryBuilder::PARAM_INT)))->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->update('learning_answers')->set('is_correct', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($this->right, IQueryBuilder::PARAM_INT)))->executeStatement();
		$this->assertSame([], $this->hints()['hints'], 'the option is the current key now; the old picks are the right answer');
	}

	public function testConceptsOnlyWithFiveDistinctLearnersAndOnlyTagKeys(): void {
		$this->seed(12, 5, 24);
		$this->tag($this->questionId, 'concept', 'seg');
		$this->tag($this->questionId, 'concept', 'few');
		foreach (['s1', 's2', 's3', 's4', 's5'] as $s) {
			$this->misconception('qh-' . $s, 'seg');
			$this->misconception('qh-' . $s, 'untagged');
		}
		foreach (['s1', 's2', 's3', 's4'] as $s) {
			$this->misconception('qh-' . $s, 'few');
		}
		$this->misconception(self::CO, 'few');
		$this->assertSame(['seg'], $this->hints()['hints'][0]['concepts']);
	}

	public function testObservationsOfAnotherCourseAndResolvedOnesDoNotCount(): void {
		$this->seed(12, 5, 24);
		$this->tag($this->questionId, 'concept', 'seg');
		$this->tag($this->questionId, 'concept', 'other');
		$this->tag($this->questionId, 'concept', 'done');
		foreach (['s1', 's2', 's3', 's4', 's5'] as $s) {
			$this->misconception('qh-' . $s, 'seg');
			// The same pool seen through another course, and an observation the learner has outgrown.
			$this->misconception('qh-' . $s, 'other', $this->courseId + 100000);
			$this->misconception('qh-' . $s, 'done', null, time());
		}
		$this->assertSame(['seg'], $this->hints()['hints'][0]['concepts']);
	}

	public function testConceptsAloneNeverMakeAHint(): void {
		$this->tag($this->questionId, 'concept', 'seg');
		foreach (['s1', 's2', 's3', 's4', 's5'] as $s) {
			$this->misconception('qh-' . $s, 'seg');
		}
		$this->assertSame([], $this->hints()['hints']);
	}

	public function testTheResponseHasNoUserOrNoteKeysAndNoLearnerNames(): void {
		$this->seed(12, 5, 24);
		$this->tag($this->questionId, 'concept', 'seg');
		foreach (['s1', 's2', 's3', 's4', 's5'] as $s) {
			$this->misconception('qh-' . $s, 'seg');
		}
		$result = $this->hints();
		$keys = [];
		array_walk_recursive($result, static function ($v, $k) use (&$keys): void {
			$keys[] = (string)$k;
		});
		foreach ($keys as $key) {
			$this->assertDoesNotMatchRegularExpression('/user|uid|learner|note|name|session|member/i', $key);
		}
		$this->assertStringNotContainsString('qh-s', json_encode($result));
		$this->assertStringNotContainsString('note qh', json_encode($result));
	}

	public function testAStudentOfTheCourseGetsNothing(): void {
		$this->expectException(ForbiddenException::class);
		Server::get(QuestionHintService::class)->forCourse($this->courseId, 'qh-s1');
	}

	// ─── helpers ─────────────────────────────────────────────────────────────

	/** @return array{0: int, 1: int, 2: int, 3: int} question id, right answer, wrong answer, other wrong answer */
	private function question(string $type): array {
		$now = time();
		$q = $this->insert('learning_questions', [
			'pool_id' => $this->poolId, 'user_id' => self::TEACHER, 'text' => self::MARK . ' question', 'question_type' => $type,
			'review_status' => 'published', 'created_at' => $now, 'updated_at' => $now,
		]);
		$right = $this->insert('learning_answers', ['question_id' => $q, 'text' => 'right one', 'is_correct' => true]);
		$wrong = $this->insert('learning_answers', ['question_id' => $q, 'text' => 'wrong one', 'is_correct' => false]);
		$other = $this->insert('learning_answers', ['question_id' => $q, 'text' => 'other wrong', 'is_correct' => false]);
		return [$q, $right, $wrong, $other];
	}

	private function course(string $title): int {
		$now = time();
		$id = $this->insert('learning_courses', ['title' => $title, 'instructor_id' => self::TEACHER, 'created_at' => $now, 'updated_at' => $now]);
		$this->insert('learning_course_pools', ['course_id' => $id, 'pool_id' => $this->poolId]);
		return $id;
	}

	private function member(int $courseId, string $user, string $role): void {
		$this->users[] = $user;
		$this->insert('learning_course_members', ['course_id' => $courseId, 'user_id' => $user, 'role' => $role, 'enrolled_at' => time()]);
	}

	/** One session per answer: (session_id, question_id) is unique. */
	private function answer(string $user, int $answerId, bool $correct, ?int $question = null): void {
		$now = time();
		$sessionId = $this->insert('learning_sessions', [
			'pool_id' => $this->poolId, 'user_id' => $user, 'mode' => 'training', 'started_at' => $now - 600,
			'completed_at' => $now - 60, 'total_questions' => 1, 'correct_answers' => $correct ? 1 : 0,
		]);
		$this->insert('learning_user_answers', [
			'session_id' => $sessionId, 'question_id' => $question ?? $this->questionId, 'answer_id' => $answerId,
			'is_correct' => $correct, 'answered_at' => $now - 300,
		]);
	}

	private function tag(int $questionId, string $kind, string $key): void {
		$this->insert('learning_question_tags', ['question_id' => $questionId, 'kind' => $kind, 'tag_key' => $key]);
	}

	private function misconception(string $user, string $concept, ?int $courseId = null, ?int $resolvedAt = null): void {
		$now = time();
		$values = [
			'user_id' => $user, 'course_id' => $courseId ?? $this->courseId, 'concept_key' => $concept, 'concept_hash' => sha1($concept), 'question_id' => $this->questionId,
			'source' => 'model', 'note' => 'note ' . $user, 'seen_count' => 1, 'first_seen' => $now, 'last_seen' => $now, 'correct_streak' => 0,
		];
		if ($resolvedAt !== null) {
			$values['resolved_at'] = $resolvedAt;
		}
		$this->insert('learning_tutor_miscon', $values);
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
		$users = array_merge(['qh-s1', 'qh-s2', 'qh-s3', 'qh-s4', 'qh-s5', 'qh-s6', 'qh-outsider', self::CO], $this->users);
		$sessions = $this->db->getQueryBuilder();
		$sessions->select('id')->from('learning_sessions')
			->where($sessions->expr()->in('user_id', $sessions->createNamedParameter($users, IQueryBuilder::PARAM_STR_ARRAY)));
		$ids = array_map('intval', $sessions->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
		foreach (array_chunk($ids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('learning_user_answers')
				->where($qb->expr()->in('session_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
		}
		foreach (['learning_sessions', 'learning_tutor_miscon'] as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in('user_id', $qb->createNamedParameter($users, IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement();
		}

		$courses = $this->db->getQueryBuilder();
		$courses->select('id')->from('learning_courses')->where($courses->expr()->like('title', $courses->createNamedParameter(self::MARK . '%')));
		$courseIds = array_map('intval', $courses->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
		if ($courseIds !== []) {
			foreach (['learning_course_pools', 'learning_course_members'] as $table) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->in('course_id', $qb->createNamedParameter($courseIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
			}
			$qb = $this->db->getQueryBuilder();
			$qb->delete('learning_courses')->where($qb->expr()->in('id', $qb->createNamedParameter($courseIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
		}

		$pools = $this->db->getQueryBuilder();
		$pools->select('id')->from('learning_pools')->where($pools->expr()->eq('name', $pools->createNamedParameter(self::MARK . ' pool')));
		$poolIds = array_map('intval', $pools->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
		if ($poolIds !== []) {
			$questions = $this->db->getQueryBuilder();
			$questions->select('id')->from('learning_questions')
				->where($questions->expr()->in('pool_id', $questions->createNamedParameter($poolIds, IQueryBuilder::PARAM_INT_ARRAY)));
			$questionIds = array_map('intval', $questions->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
			if ($questionIds !== []) {
				foreach (['learning_answers', 'learning_question_tags'] as $table) {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)->where($qb->expr()->in('question_id', $qb->createNamedParameter($questionIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
				}
			}
			foreach (['learning_questions' => 'pool_id', 'learning_pools' => 'id'] as $table => $column) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter($poolIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
			}
		}
	}
}
