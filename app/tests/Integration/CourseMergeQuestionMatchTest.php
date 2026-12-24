<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Command\MergeCourseCommand;
use OCA\Learning\Service\CourseMergeService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * occ learning:merge-course copies learning progress only onto a question that is really the same:
 * type, text, scenario, answers and solution. The question text alone matched other tasks (audit
 * 2, finding 19). What matches more than once is listed in the dry run and left out.
 */
final class CourseMergeQuestionMatchTest extends TestCase {
	private const TEACHER = 'cmerge-teacher';
	private const LEARNER = 'cmerge-learner';
	private const TEXT = 'Which measure is right?';
	private const ANSWERS = [['Lock the door', true], ['Leave it open', false]];

	private IDBConnection $db;
	private int $source = 0;
	private int $target = 0;
	private int $sourcePool = 0;
	private int $targetPool = 0;

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
		$this->cleanUp();
		$this->sourcePool = $this->pool();
		$this->targetPool = $this->pool();
		$this->source = $this->course($this->sourcePool);
		$this->target = $this->course($this->targetPool);
		$this->insert('learning_course_members', ['course_id' => $this->source, 'user_id' => self::LEARNER, 'role' => 'student', 'enrolled_at' => 1]);
	}

	protected function tearDown(): void {
		$this->cleanUp();
	}

	public function testTheSameQuestionKeepsItsProgress(): void {
		$this->learned($this->question($this->sourcePool, self::ANSWERS, ['scenario' => 'A shop.']));
		// the same task: answers in another order, type written out
		$copy = $this->question($this->targetPool, array_reverse(self::ANSWERS), ['scenario' => 'A shop.', 'question_type' => 'single']);
		$config = '{"items":[{"id":"a","correct_position":1}],"intro_note":"x"}';
		$this->learned($this->question($this->sourcePool, [], ['question_type' => 'pbq', 'pbq_subtype' => 'ranking', 'pbq_config' => $config]));
		$pbq = $this->question($this->targetPool, [], ['question_type' => 'pbq', 'pbq_subtype' => 'ranking', 'pbq_config' => '{"intro_note": "x", "items": [{"correct_position": 1, "id": "a"}]}']);

		$report = $this->merge();

		$this->assertSame([2, 0], [$report['items_copied'], $report['items_skipped']]);
		$this->assertEqualsCanonicalizing([$copy, $pbq], $this->learnedInTarget());
	}

	/** @return array<string, array{0: list<array{0: string, 1: bool}>, 1: array<string, mixed>}> */
	public static function otherTasks(): array {
		return [
			'other scenario' => [self::ANSWERS, ['scenario' => 'A bank.']],
			'other solution' => [[['Lock the door', false], ['Leave it open', true]], ['scenario' => 'A shop.']],
			'other answers' => [[['Lock the door', true], ['Call for help', false]], ['scenario' => 'A shop.']],
			'one answer more' => [[...self::ANSWERS, ['Call for help', false]], ['scenario' => 'A shop.']],
			'other type' => [self::ANSWERS, ['scenario' => 'A shop.', 'question_type' => 'multi']],
			'other simulation' => [self::ANSWERS, ['scenario' => 'A shop.', 'pbq_config' => '{"items":[]}']],
		];
	}

	/**
	 * @dataProvider otherTasks
	 * @param list<array{0: string, 1: bool}> $answers
	 * @param array<string, mixed> $fields
	 */
	public function testAnotherTaskWithTheSameTextGetsNoProgress(array $answers, array $fields): void {
		$this->learned($this->question($this->sourcePool, self::ANSWERS, ['scenario' => 'A shop.']));
		$this->question($this->targetPool, $answers, $fields);

		$this->assertSame([0, 1], array_values(array_intersect_key($this->merge(true), ['items_copied' => 1, 'items_skipped' => 1])));
		$report = $this->merge();

		$this->assertSame([0, 1], [$report['items_copied'], $report['items_skipped']]);
		$this->assertSame([], $this->learnedInTarget());
	}

	public function testAnAmbiguousMatchIsListedInTheDryRunAndLeftOut(): void {
		$twiceInTarget = $this->question($this->sourcePool, self::ANSWERS);
		$this->learned($twiceInTarget);
		$copies = [$this->question($this->targetPool, self::ANSWERS), $this->question($this->targetPool, self::ANSWERS)];
		$twiceInSource = [];
		foreach ([1, 2] as $_) {
			$twiceInSource[] = $id = $this->question($this->sourcePool, self::ANSWERS, ['scenario' => 'Twice.']);
			$this->learned($id);
		}
		$single = $this->question($this->targetPool, self::ANSWERS, ['scenario' => 'Twice.']);
		// a picture may be part of the task and cannot be compared
		$withImage = $this->question($this->sourcePool, self::ANSWERS, ['scenario' => 'Picture.', 'image_path' => 'a.png']);
		$this->learned($withImage);
		$otherImage = $this->question($this->targetPool, self::ANSWERS, ['scenario' => 'Picture.', 'image_path' => 'b.png']);

		$output = new BufferedOutput();
		$exit = Server::get(MergeCourseCommand::class)->run(new ArrayInput(['sourceCourseId' => (string)$this->source, 'targetCourseId' => (string)$this->target, '--dry-run' => true]), $output);
		$text = $output->fetch();
		$this->assertSame(0, $exit, $text);
		$this->assertStringContainsString('Items copied:    0', $text);
		$this->assertStringContainsString('Items skipped:   4', $text);
		$this->assertStringContainsString('Ambiguous questions: 4', $text);
		$this->assertStringContainsString('question ' . $twiceInTarget . ' -> ' . implode(', ', $copies), $text);
		foreach ($twiceInSource as $id) {
			$this->assertStringContainsString('question ' . $id . ' -> ' . $single, $text);
		}
		$this->assertStringContainsString('question ' . $withImage . ' -> ' . $otherImage, $text);
		$this->assertStringContainsString(self::TEXT, $text);

		$report = $this->merge();
		$this->assertSame([0, 4], [$report['items_copied'], $report['items_skipped']]);
		$this->assertSame([], $this->learnedInTarget());
	}

	/** Both courses use the same pool: nothing to copy, and a doubled question there is no finding. */
	public function testASharedPoolHasNoAmbiguousQuestions(): void {
		foreach ([1, 2] as $_) {
			$this->learned($this->question($this->sourcePool, self::ANSWERS));
		}
		$shared = $this->course($this->sourcePool);

		$report = Server::get(CourseMergeService::class)->mergeCourseAsSystem($this->source, $shared, true);

		$this->assertSame([], $report['ambiguous_questions'] ?? []);
		$this->assertSame(2, $report['question_mappings_count']);
	}

	/** @return array<string, mixed> */
	private function merge(bool $dryRun = false): array {
		return Server::get(CourseMergeService::class)->mergeCourseAsSystem($this->source, $this->target, $dryRun);
	}

	private function pool(): int {
		return $this->insert('learning_pools', ['user_id' => self::TEACHER, 'name' => 'cmerge', 'chapter_key' => 'cmerge-1', 'created_at' => 1, 'updated_at' => 1]);
	}

	private function course(int $pool): int {
		$id = $this->insert('learning_courses', ['title' => 'cmerge', 'instructor_id' => self::TEACHER, 'status' => 'active', 'created_at' => 1, 'updated_at' => 1]);
		$this->insert('learning_course_pools', ['course_id' => $id, 'pool_id' => $pool, 'required' => 0]);
		return $id;
	}

	/**
	 * @param list<array{0: string, 1: bool}> $answers
	 * @param array<string, mixed> $fields
	 */
	private function question(int $pool, array $answers, array $fields = []): int {
		$id = $this->insert('learning_questions', $fields + ['pool_id' => $pool, 'user_id' => self::TEACHER, 'text' => self::TEXT, 'created_at' => 1, 'updated_at' => 1]);
		foreach ($answers as $position => [$text, $correct]) {
			$this->insert('learning_answers', ['question_id' => $id, 'text' => $text, 'is_correct' => $correct, 'position' => $position]);
		}
		return $id;
	}

	private function learned(int $question): void {
		$this->insert('learning_leitner_items', ['user_id' => self::LEARNER, 'pool_id' => $this->sourcePool, 'question_id' => $question, 'box' => 5, 'next_review' => time() + 90 * 86400]);
	}

	/** @return list<int> */
	private function learnedInTarget(): array {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('question_id')->from('learning_leitner_items')
			->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($this->targetPool, IQueryBuilder::PARAM_INT)))->executeQuery();
		$ids = array_map('intval', array_column($result->fetchAll(), 'question_id'));
		$result->closeCursor();
		return $ids;
	}

	/** @param array<string, mixed> $values */
	private function insert(string $table, array $values): int {
		$qb = $this->db->getQueryBuilder();
		$row = [];
		foreach ($values as $column => $value) {
			$row[$column] = $qb->createNamedParameter($value, is_bool($value) ? IQueryBuilder::PARAM_BOOL : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
		}
		$qb->insert($table)->values($row)->executeStatement();
		return $qb->getLastInsertId();
	}

	private function cleanUp(): void {
		foreach ([$this->source, $this->target] as $course) {
			foreach (['learning_course_pools', 'learning_course_snapshots'] as $table) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('course_id', $qb->createNamedParameter($course, IQueryBuilder::PARAM_INT)))->executeStatement();
			}
		}
		foreach (['learning_leitner_items' => 'user_id', 'learning_course_members' => 'user_id', 'learning_questions' => 'user_id',
			'learning_courses' => 'instructor_id', 'learning_pools' => 'user_id'] as $table => $column) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->like($column, $qb->createNamedParameter('cmerge-%')))->executeStatement();
		}
	}
}
