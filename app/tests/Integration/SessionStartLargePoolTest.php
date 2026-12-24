<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Db\QuestionMapper;
use OCA\Learning\Service\TrainingService;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * A session start reads only the columns the draw needs of the whole pool and the full rows of the
 * drawn questions, on the real tables: order, positions and content are those of the pool.
 */
final class SessionStartLargePoolTest extends TestCase {
	private const LEARNER = 'sslp-learner';
	private const QUESTIONS = 1100;   // more than fit into one IN list

	private IDBConnection $db;
	private int $poolId = 0;

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
		$this->cleanUp();
		$this->poolId = $this->insert('learning_pools', ['user_id' => self::LEARNER, 'name' => 'Large', 'created_at' => 1, 'updated_at' => 1]);
		$this->db->beginTransaction();
		for ($i = 1; $i <= self::QUESTIONS; $i++) {
			// chapter order runs against the ids, so pool order and id order differ
			$this->insert('learning_questions', [
				'pool_id' => $this->poolId, 'user_id' => self::LEARNER, 'text' => 'Text ' . $i, 'explanation' => 'Why ' . $i,
				'difficulty' => ['easy', 'medium', 'hard'][$i % 3], 'question_type' => 'single',
				'chapter_order' => self::QUESTIONS - $i, 'created_at' => 1, 'updated_at' => 1,
			]);
		}
		$this->db->commit();
	}

	protected function tearDown(): void {
		$this->cleanUp();
	}

	public function testTheDrawnQuestionsComeInFullWithTheirPlaceInThePool(): void {
		$full = Server::get(QuestionMapper::class)->findByPoolId($this->poolId);
		$position = $text = [];
		foreach ($full as $i => $q) {
			$position[$q->getId()] = $i + 1;
			$text[$q->getId()] = $q->getText();
		}

		$payload = Server::get(TrainingService::class)->startSession($this->poolId, self::LEARNER, 20, 'training');

		$this->assertCount(20, $payload['questions']);
		foreach ($payload['questions'] as $q) {
			$this->assertSame($position[$q['id']], $q['pool_position']);
			$this->assertSame($text[$q['id']], $q['text']);
			$this->assertStringStartsWith('Why ', $q['explanation']);
		}
	}

	public function testAStartWithoutALimitHandsOutTheWholePool(): void {
		$payload = Server::get(TrainingService::class)->startSession($this->poolId, self::LEARNER, null, 'training');

		$positions = array_column($payload['questions'], 'pool_position');
		sort($positions);
		$this->assertSame(range(1, self::QUESTIONS), $positions);
	}

	public function testDrawCandidatesHaveThePoolOrderAndOnlyTheColumnsOfTheDraw(): void {
		$mapper = Server::get(QuestionMapper::class);
		$ids = array_map(static fn ($q): int => (int)$q->getId(), $mapper->findByPoolId($this->poolId));

		$candidates = $mapper->findDrawCandidatesByPoolId($this->poolId);
		$this->assertSame($ids, array_map(static fn ($q): int => (int)$q->getId(), $candidates));
		$this->assertSame($this->poolId, $candidates[0]->getPoolId());
		$this->assertSame('single', $candidates[0]->getQuestionType());
		$this->assertContains($candidates[0]->getDifficulty(), ['easy', 'medium', 'hard']);
		$this->assertNull($candidates[0]->getText());

		$reversed = array_reverse($ids);
		$byIds = $mapper->findDrawCandidatesByIds($reversed);
		$this->assertSame($reversed, array_map(static fn ($q): int => (int)$q->getId(), $byIds));
		$this->assertNull($byIds[0]->getText());
	}

	/** @param array<string, mixed> $values */
	private function insert(string $table, array $values): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert($table)->values(array_map(static fn (mixed $v) => $qb->createNamedParameter($v), $values))->executeStatement();
		return $qb->getLastInsertId();
	}

	private function cleanUp(): void {
		foreach (['learning_sessions', 'learning_questions', 'learning_pools'] as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::LEARNER)))->executeStatement();
		}
	}
}
