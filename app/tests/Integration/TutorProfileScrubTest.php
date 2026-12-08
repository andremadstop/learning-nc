<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Service\Tutor\LearnerProfileService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * "Delete" in the tutor profile must remove the concept key from every copy (S20), against the real
 * database (pgsql and mysql): misconception events, the session goal and stored get_learner_state results.
 */
final class TutorProfileScrubTest extends TestCase {
	private const USER = 'tps-learner';
	private const OTHER = 'tps-other';
	private const CONCEPT = 'secret-concept';
	private const KEPT = 'kept-concept';

	private IDBConnection $db;
	private int $sessionId = 0;
	private int $otherSessionId = 0;
	private int $miscId = 0;

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
		$this->cleanUp();
		$goal = json_encode(['target_cards' => 5, 'open_misconceptions' => [
			['concept' => self::CONCEPT, 'objective' => 'obj'], ['concept' => self::KEPT, 'objective' => 'obj']], 'misconceptions_before' => [1]]);
		$this->sessionId = $this->session(self::USER, $goal);
		$this->otherSessionId = $this->session(self::OTHER, $goal);
		foreach ([[$this->sessionId, self::USER], [$this->otherSessionId, self::OTHER]] as [$session, $user]) {
			$this->event($session, $user, 1, 'misconception', json_encode(['concept' => self::CONCEPT, 'source' => 'model', 'count' => 1]), null);
			$this->event($session, $user, 2, 'turn', '[]', json_encode(['due' => 1, 'open_misconceptions' => [
				['concept' => self::CONCEPT, 'objective' => 'obj'], ['concept' => self::KEPT, 'objective' => 'obj']],
				'goal' => ['open_misconceptions' => [['concept' => self::CONCEPT, 'objective' => 'obj']]]]));
		}
		$this->miscId = $this->misconception(self::USER, self::CONCEPT);
		$this->misconception(self::USER, self::KEPT);
		$this->misconception(self::OTHER, self::CONCEPT);
	}

	protected function tearDown(): void {
		$this->cleanUp();
	}

	public function testDeleteAllRemovesTheConceptFromEveryCopyOfThisUserOnly(): void {
		Server::get(LearnerProfileService::class)->deleteAll(self::USER);
		$this->assertSame(0, $this->rows('learning_tutor_miscon', self::USER));
		$this->assertStringNotContainsString(self::CONCEPT, $this->dump(self::USER));
		$this->assertStringNotContainsString(self::KEPT, $this->dump(self::USER));
		$this->assertSame(2, $this->rows('learning_tutor_events', self::USER), 'events and the session stay');
		$this->assertSame(1, $this->rows('learning_tutor_sessions', self::USER));
		$this->assertStringContainsString('"target_cards":5', $this->dump(self::USER));
		$this->assertStringContainsString(self::CONCEPT, $this->dump(self::OTHER), 'another user is untouched');
		$this->assertSame(1, $this->rows('learning_tutor_miscon', self::OTHER));
	}

	public function testDeleteOneRemovesThatConceptAndKeepsTheOthers(): void {
		Server::get(LearnerProfileService::class)->deleteMisconception(self::USER, $this->miscId);
		$this->assertStringNotContainsString(self::CONCEPT, $this->dump(self::USER));
		$this->assertStringContainsString(self::KEPT, $this->dump(self::USER));
		$this->assertSame(1, $this->rows('learning_tutor_miscon', self::USER));
		$this->assertStringContainsString(self::CONCEPT, $this->dump(self::OTHER));
	}

	private function dump(string $user): string {
		$out = '';
		$qb = $this->db->getQueryBuilder();
		$qb->select('goal_json')->from('learning_tutor_sessions')->where($qb->expr()->eq('user_id', $qb->createNamedParameter($user)));
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$out .= (string)$row['goal_json'];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('payload_json', 'result_json')->from('learning_tutor_events')->where($qb->expr()->eq('user_id', $qb->createNamedParameter($user)));
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$out .= (string)$row['payload_json'] . (string)$row['result_json'];
		}
		return $out;
	}

	private function rows(string $table, string $user): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from($table)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($user)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	private function session(string $user, string $goal): int {
		$now = time();
		return $this->insert('learning_tutor_sessions', ['user_id' => $user, 'mode' => 'walk', 'channel' => 'text', 'status' => 'open', 'phase' => 'idle',
			'goal_json' => $goal, 'started_at' => $now, 'last_activity_at' => $now]);
	}

	private function event(int $session, string $user, int $seq, string $type, string $payload, ?string $result): void {
		$values = ['session_id' => $session, 'user_id' => $user, 'seq' => $seq, 'type' => $type, 'payload_json' => $payload, 'created_at' => time()];
		if ($result !== null) {
			$values['result_json'] = $result;
		}
		$this->insert('learning_tutor_events', $values);
	}

	private function misconception(string $user, string $concept): int {
		$now = time();
		return $this->insert('learning_tutor_miscon', ['user_id' => $user, 'concept_key' => $concept, 'concept_hash' => sha1($concept), 'question_id' => 1,
			'source' => 'model', 'seen_count' => 1, 'first_seen' => $now, 'last_seen' => $now, 'correct_streak' => 0]);
	}

	/** @param array<string, int|string> $values */
	private function insert(string $table, array $values): int {
		$qb = $this->db->getQueryBuilder();
		$params = [];
		foreach ($values as $column => $value) {
			$params[$column] = $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
		}
		$qb->insert($table)->values($params)->executeStatement();
		return $qb->getLastInsertId();
	}

	private function cleanUp(): void {
		foreach (['learning_tutor_events', 'learning_tutor_sessions', 'learning_tutor_miscon'] as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in('user_id', $qb->createNamedParameter([self::USER, self::OTHER], IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement();
		}
	}
}
