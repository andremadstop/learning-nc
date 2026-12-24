<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Controller\SummaryController;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\CourseSummaryService;
use OCA\Learning\Service\TelosService;
use OCA\Learning\Service\XpService;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * The course summary and its class CSV on a real database, both engines:
 *  - an attempt taken in another course that shares a pool does not count here, practice without a
 *    course does (audit 2, finding 18);
 *  - the CSV reads the class in a fixed number of queries and shows the figures the per-person
 *    summary shows (audit 2, finding 20).
 */
final class ClassSummaryFiguresTest extends TestCase {
	private const TEACHER = 'csum-teacher';
	private const DISABLED = 'csum-disabled';
	private const DAY = 86400;

	private IDBConnection $db;
	private int $course = 0;
	private int $otherCourse = 0;
	private int $sharedPool = 0;
	private int $otherPool = 0;
	private int $noon = 0;
	private string $gamification = 'yes';

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
		$this->gamification = Server::get(IConfig::class)->getAppValue('learning', 'gamification_enabled', 'yes');
		$this->cleanUp();
		$this->noon = (int)gmmktime(12, 0, 0);
		$this->sharedPool = $this->pool('shared');
		$this->otherPool = $this->pool('other');
		$this->otherCourse = $this->course('A', [$this->sharedPool, $this->otherPool]);
		$this->course = $this->course('B', [$this->sharedPool]);
	}

	protected function tearDown(): void {
		$this->cleanUp();
		Server::get(IConfig::class)->setAppValue('learning', 'gamification_enabled', $this->gamification);
	}

	public function testAnAttemptOfAnotherCourseDoesNotCountPracticeWithoutACourseDoes(): void {
		foreach ([$this->course, $this->otherCourse] as $course) {
			$this->member($course, 'csum-both');
		}
		$question = $this->insert('learning_questions', ['pool_id' => $this->sharedPool, 'user_id' => self::TEACHER, 'text' => 'csum', 'created_at' => 1, 'updated_at' => 1]);
		// the mixed practice of course A: both pools, stored on the lower pool id
		foreach ([1, 2, 3] as $_) {
			$this->wrongAnswer($this->session('csum-both', $this->sharedPool, $this->otherCourse, 20, 2), $question);
		}

		$summary = Server::get(CourseSummaryService::class)->getStudentSummary($this->course, 'csum-both');
		$this->assertSame([0, 0], [$summary['sessions']['total_sessions'], $summary['sessions']['overall_accuracy']], 'nothing was done in this course');
		$this->assertSame([], $summary['trouble_spots']);

		foreach ([1, 2] as $_) {
			$this->wrongAnswer($this->session('csum-both', $this->sharedPool, null, 5, 3), $question);
		}
		$this->wrongAnswer($this->session('csum-both', $this->sharedPool, $this->course, 10, 8), $question);

		$summary = Server::get(CourseSummaryService::class)->getStudentSummary($this->course, 'csum-both');
		$this->assertSame(['total_sessions' => 3, 'total_questions' => 20, 'correct_answers' => 14, 'overall_accuracy' => 70.0], $summary['sessions']);
		$this->assertSame([['question_id' => $question, 'attempts' => 3, 'accuracy' => 0.0]], $summary['trouble_spots']);
		$row = $this->csv()['csum-both'];
		$this->assertSame(['70', '3'], [$row[3], $row[5]]);

		$inA = Server::get(CourseSummaryService::class)->getStudentSummary($this->otherCourse, 'csum-both');
		$this->assertSame([5, 70], [$inA['sessions']['total_sessions'], $inA['sessions']['total_questions']], 'the attempts count in their own course');
	}

	public function testTheCsvShowsTheFiguresOfThePerPersonSummary(): void {
		$this->fillClass();

		// the CSV first: the per-person summary resets a stale freeze week, the export only reads
		$csv = $this->csv();
		$this->assertSame($this->expectedRows(), $csv);
		$this->assertSame(self::DISABLED, (string)array_key_last($csv), 'disabled accounts come last');
		// spot values, so that two equal mistakes cannot agree
		$this->assertSame(['csum-busy', '730', '4', '66.7', '50', '2', '3', '2', '2', '1', ''], $csv['csum-busy']);
		$this->assertSame(['csum-nothing', '0', '1', '0', '0', '0', '0', '0', '0', '0', ''], $csv['csum-nothing']);
		$this->assertSame('365', $csv['csum-year'][6]);
		$this->assertSame(['1', '0'], [$csv['csum-stale'][6], $csv['csum-spent'][6]], 'a freeze token bridges yesterday, a spent one does not');
		$this->assertSame('5', $csv['4713'][1], 'an account name of digits only');

		Server::get(IConfig::class)->setAppValue('learning', 'gamification_enabled', 'no');
		$csv = $this->csv();
		$this->assertSame($this->expectedRows(), $csv);
		$this->assertSame(['csum-busy', '66.7', '50', '2', ''], $csv['csum-busy']);
	}

	public function testTheNumberOfQueriesDoesNotGrowWithTheClass(): void {
		for ($i = 0; $i < 5; $i++) {
			$this->member($this->course, 'csum-n' . $i);
		}
		$small = $this->queriesOfTheCsv(5);
		$this->db->beginTransaction();
		for ($i = 5; $i < 500; $i++) {
			$this->member($this->course, 'csum-n' . $i);
		}
		$this->db->commit();
		$this->assertSame($small, $this->queriesOfTheCsv(500));

		// more people than one IN list may hold (1000)
		$this->db->beginTransaction();
		for ($i = 500; $i < 1005; $i++) {
			$this->member($this->course, 'csum-n' . $i);
		}
		$this->db->commit();
		foreach (['csum-n0', 'csum-n1004'] as $uid) {
			$this->session($uid, $this->sharedPool, $this->course, 4, 1);
		}
		$csv = $this->csv();
		$this->assertCount(1005, $csv);
		foreach (['csum-n0', 'csum-n1004'] as $uid) {
			$this->assertSame(['25', '1', '1'], [$csv[$uid][3], $csv[$uid][5], $csv[$uid][6]], $uid);
		}
	}

	public function testOnlyTheInstructorGetsTheCsv(): void {
		$this->member($this->course, 'csum-n1');
		$this->member($this->course, 'csum-coach', 'instructor');
		$this->assertInstanceOf(DataDownloadResponse::class, $this->controller('csum-coach')->exportCsv($this->course));
		foreach (['csum-n1', 'csum-stranger'] as $uid) {
			$response = $this->controller($uid)->exportCsv($this->course);
			$this->assertSame(403, $response->getStatus(), $uid);
			$this->assertNotInstanceOf(DataDownloadResponse::class, $response);
		}
		$this->assertSame(403, $this->controller(self::TEACHER)->exportCsv(999999999)->getStatus());
	}

	// ─── helpers ─────────────────────────────────────────────────────────────

	private function fillClass(): void {
		foreach (['csum-busy', 'csum-nothing', self::DISABLED, '4713', 'csum-year', 'csum-stale', 'csum-spent'] as $uid) {
			$this->member($this->course, $uid);
		}
		$this->member($this->course, 'csum-coach', 'instructor');
		$user = Server::get(IUserManager::class)->createUser(self::DISABLED, bin2hex(random_bytes(12)) . 'Aa1!');
		$this->assertNotFalse($user);
		$user->setEnabled(false);

		$week = gmdate('o-\WW');
		$this->stats('csum-busy', 730, 4, 1, $week);
		$this->stats('4713', 5, 1, 1, $week);
		$this->stats(self::DISABLED, 40, 2, 1, $week);
		// token used up last week: the new week brings one back, so yesterday is bridged
		$this->stats('csum-stale', 1, 1, 0, '2020-W01');
		$this->session('csum-stale', $this->sharedPool, $this->course, 3, 1, $this->noon - 2 * self::DAY);

		// no token left this week: the same gap ends the streak
		$this->stats('csum-spent', 1, 1, 0, $week);
		$this->session('csum-spent', $this->sharedPool, $this->course, 3, 1, $this->noon - 2 * self::DAY);

		// today, yesterday, a bridged day, the day before it; a session of the other course counts
		// for the streak, not for the course figures
		$this->session('csum-busy', $this->sharedPool, $this->course, 2, 1, $this->noon);
		$this->session('csum-busy', $this->sharedPool, null, 1, 1, $this->noon);
		$this->session('csum-busy', $this->sharedPool, $this->otherCourse, 9, 0, $this->noon - self::DAY);
		$this->session('csum-busy', $this->otherPool, null, 9, 0, $this->noon - 3 * self::DAY);
		$this->insert('learning_sessions', ['pool_id' => $this->sharedPool, 'course_id' => $this->course, 'user_id' => 'csum-busy', 'mode' => 'training', 'started_at' => 1, 'total_questions' => 8, 'correct_answers' => 0]);
		$this->session(self::DISABLED, $this->sharedPool, $this->course, 3, 2);
		$this->db->beginTransaction();
		for ($i = 0; $i < 370; $i++) {
			$this->session('csum-year', $this->sharedPool, $this->course, 3, 1, $this->noon - $i * self::DAY);
		}
		$this->db->commit();

		foreach ([[$this->sharedPool, 5], [$this->sharedPool, 2], [$this->otherPool, 5]] as [$pool, $box]) {
			$question = $this->insert('learning_questions', ['pool_id' => $pool, 'user_id' => self::TEACHER, 'text' => 'csum', 'created_at' => 1, 'updated_at' => 1]);
			$this->insert('learning_leitner_items', ['user_id' => 'csum-busy', 'pool_id' => $pool, 'question_id' => $question, 'box' => $box, 'next_review' => 1]);
		}
		// a badge id the app no longer knows does not count
		foreach (['first_session', 'ten_sessions', 'csum_unknown'] as $badge) {
			$this->insert('learning_user_badges', ['user_id' => 'csum-busy', 'badge_id' => $badge, 'earned_at' => 1, 'pool_id' => $this->sharedPool]);
		}
		$this->duel('csum-busy', '4713', 3, 1, 'finished');
		$this->duel('4713', 'csum-busy', 1, 2, 'finished');
		$this->duel('csum-busy', '4713', 2, 2, 'finished');
		$this->duel('csum-busy', '4713', 5, 0, 'active');
		$this->chunk($this->course, 'approved');
		$this->chunk($this->course, 'pending');
		$this->chunk($this->otherCourse, 'approved');
	}

	/** The rows as the per-person summary gives them. @return array<array-key, list<string>> */
	private function expectedRows(): array {
		$service = Server::get(CourseSummaryService::class);
		$on = Server::get(XpService::class)->isGamificationEnabled();
		$rows = [];
		foreach ($service->getClassSummary($this->course)['students'] as $uid => $s) {
			$row = [(string)$uid];
			if ($on) {
				array_push($row, (string)$s['xp']['total_xp'], (string)$s['xp']['current_level']);
			}
			array_push($row, (string)$s['sessions']['overall_accuracy'], (string)$s['mastery']['mastery_rate'], (string)$s['sessions']['total_sessions']);
			if ($on) {
				array_push($row,
					(string)$s['streak']['current_streak'],
					(string)count(array_filter($s['badges'], static fn (array $b): bool => $b['earned'])),
					(string)$s['duels']['wins'],
					(string)$s['swarm']['approved_contributions']);
			}
			$row[] = $s['account_disabled'] ? 'Konto deaktiviert' : '';
			$rows[$uid] = $row;
		}
		return $rows;
	}

	private function controller(string $userId): SummaryController {
		return new SummaryController('learning', Server::get(IRequest::class), Server::get(CourseSummaryService::class),
			Server::get(CourseService::class), Server::get(TelosService::class), Server::get(XpService::class), $userId);
	}

	/** @return array<array-key, list<string>> the exported rows by user id, without the header */
	private function csv(): array {
		$response = $this->controller(self::TEACHER)->exportCsv($this->course);
		$this->assertInstanceOf(DataDownloadResponse::class, $response, json_encode($response instanceof \OCP\AppFramework\Http\DataResponse ? $response->getData() : null) ?: '');
		$rows = [];
		foreach (array_slice(explode("\n", trim($response->render())), 1) as $line) {
			$cells = array_map('strval', str_getcsv($line, ',', '"', ''));
			$rows[$cells[0]] = $cells;
		}
		return $rows;
	}

	private function queriesOfTheCsv(int $expectedRows): int {
		$this->assertInstanceOf(\OC\DB\ConnectionAdapter::class, $this->db);
		$before = $this->db->getInner()->getStats()['executed'];
		$rows = $this->csv();
		$after = $this->db->getInner()->getStats()['executed'];
		$this->assertCount($expectedRows, $rows);
		$this->assertGreaterThan(5, $after - $before, 'the counter counts');
		return $after - $before;
	}

	private function pool(string $name): int {
		return $this->insert('learning_pools', ['user_id' => self::TEACHER, 'name' => 'csum ' . $name, 'created_at' => 1, 'updated_at' => 1]);
	}

	/** @param list<int> $pools */
	private function course(string $title, array $pools): int {
		$id = $this->insert('learning_courses', ['title' => 'csum ' . $title, 'instructor_id' => self::TEACHER, 'status' => 'active', 'created_at' => 1, 'updated_at' => 1]);
		foreach ($pools as $pool) {
			$this->insert('learning_course_pools', ['course_id' => $id, 'pool_id' => $pool, 'required' => 0]);
		}
		return $id;
	}

	private function member(int $course, string $uid, string $role = 'student'): void {
		$this->insert('learning_course_members', ['course_id' => $course, 'user_id' => $uid, 'role' => $role, 'enrolled_at' => 1]);
	}

	private function session(string $uid, int $pool, ?int $course, int $questions, int $correct, ?int $completedAt = null): int {
		$at = $completedAt ?? $this->noon;
		return $this->insert('learning_sessions', ['pool_id' => $pool, 'user_id' => $uid, 'mode' => 'training', 'started_at' => $at - 60, 'completed_at' => $at,
			'total_questions' => $questions, 'correct_answers' => $correct] + ($course === null ? [] : ['course_id' => $course]));
	}

	private function wrongAnswer(int $session, int $question): void {
		$this->insert('learning_user_answers', ['session_id' => $session, 'question_id' => $question, 'is_correct' => false, 'answered_at' => 1]);
	}

	private function stats(string $uid, int $xp, int $level, int $tokens, string $week): void {
		$this->insert('learning_user_stats', ['user_id' => $uid, 'total_xp' => $xp, 'current_level' => $level, 'streak_freeze_tokens' => $tokens, 'last_freeze_reset_week' => $week]);
	}

	private function duel(string $creator, string $opponent, int $creatorScore, int $opponentScore, string $status): void {
		$this->insert('learning_duel_sessions', ['code' => substr(bin2hex(random_bytes(3)), 0, 6), 'creator_uid' => $creator, 'opponent_uid' => $opponent, 'pool_id' => $this->sharedPool,
			'question_ids' => '[]', 'status' => $status, 'creator_score' => $creatorScore, 'opponent_score' => $opponentScore, 'created_at' => 1]);
	}

	private function chunk(int $course, string $status): void {
		$this->insert('learning_rag_chunks', ['document_id' => 0, 'course_id' => $course, 'text' => 'csum', 'source_file' => 'csum.md', 'chunk_index' => 0,
			'token_count' => 1, 'created_at' => 1, 'user_id' => 'csum-busy', 'status' => $status, 'source_type' => 'swarm']);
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
		if ($this->db->inTransaction()) {
			$this->db->rollBack();
		}
		Server::get(IUserManager::class)->get(self::DISABLED)?->delete();
		$sessions = $this->db->getQueryBuilder();
		$sessions->select('id')->from('learning_sessions')->where($this->own($sessions, 'user_id'));
		$result = $sessions->executeQuery();
		$ids = array_map('intval', array_column($result->fetchAll(), 'id'));
		$result->closeCursor();
		foreach (array_chunk($ids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('learning_user_answers')->where($qb->expr()->in('session_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
		}
		foreach (['learning_sessions' => 'user_id', 'learning_leitner_items' => 'user_id', 'learning_user_badges' => 'user_id', 'learning_user_stats' => 'user_id',
			'learning_duel_sessions' => 'creator_uid', 'learning_rag_chunks' => 'user_id', 'learning_course_members' => 'user_id', 'learning_questions' => 'user_id',
			'learning_courses' => 'instructor_id', 'learning_pools' => 'user_id'] as $table => $column) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($this->own($qb, $column))->executeStatement();
		}
		foreach ([$this->course, $this->otherCourse] as $course) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('learning_course_pools')->where($qb->expr()->eq('course_id', $qb->createNamedParameter($course, IQueryBuilder::PARAM_INT)))->executeStatement();
		}
	}

	private function own(IQueryBuilder $qb, string $column): \OCP\DB\QueryBuilder\ICompositeExpression {
		return $qb->expr()->orX($qb->expr()->like($column, $qb->createNamedParameter('csum-%')), $qb->expr()->eq($column, $qb->createNamedParameter('4713')));
	}
}
