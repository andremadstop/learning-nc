<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\BackgroundJob\WeeklyLernplanJob;
use OCA\Learning\Service\GeminiService;
use OCA\Learning\Service\LernbotFileService;
use OCA\Learning\Service\LernplanService;
use OCA\Learning\Service\LernprofilService;
use OCA\Learning\Service\Llm\ConnectionStore;
use OCA\Learning\Service\Llm\LlmGateway;
use OCA\Learning\Service\Llm\LlmPurpose;
use OCA\Learning\Service\Llm\LlmSession;
use OCA\Learning\Service\NoteGeneratorService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The weekly note with the real tables and settings: everyone once per week also with 500 active
 * learners. And Lernplan.md with real files: a new plan keeps the one the learner changed.
 * Only the model is replaced.
 */
final class WeeklyNoteTest extends TestCase {
	private const PREFIX = 'wn-learner-';
	private const PLANNER = 'wn-planner';
	private const LEARNERS = 500;

	private IDBConnection $db;
	private int $now = 0;
	/** @var array<string, int> uid => notes written */
	private array $notes = [];

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
		$this->cleanUp();
	}

	protected function tearDown(): void {
		$this->cleanUp();
	}

	public function testEveryLearnerGetsOneNoteAWeek(): void {
		$this->now = (int)strtotime('monday next week 00:05 UTC');
		$pool = $this->insert('learning_pools', ['user_id' => self::PREFIX . 'owner', 'name' => 'WeeklyNote', 'created_at' => 1, 'updated_at' => 1]);
		$this->db->beginTransaction();
		for ($i = 1; $i <= self::LEARNERS; $i++) {
			$this->insert('learning_sessions', [
				'pool_id' => $pool, 'user_id' => sprintf('%s%03d', self::PREFIX, $i), 'mode' => 'training',
				'started_at' => $this->now - 7200, 'completed_at' => $this->now - 3600, 'total_questions' => 1, 'correct_answers' => 0,
			]);
		}
		$this->db->commit();

		// 7 days of hourly runs, then the first runs of the next week
		$this->runHourly(7 * 24);
		$this->assertCount(self::LEARNERS, $this->notes);
		$this->assertSame([1], array_values(array_unique($this->notes)), 'exactly one each');

		$this->runHourly(24);
		$this->assertSame([2], array_values(array_unique($this->notes)), 'and one more in the next week');
	}

	public function testANewLernplanKeepsTheChangedOneAndPilesUpNoCopies(): void {
		$users = Server::get(IUserManager::class);
		$users->createUser(self::PLANNER, 'wn-Pass-' . bin2hex(random_bytes(8)));
		$gemini = $this->createMock(GeminiService::class);
		$gemini->method('begin')->willReturn(new LlmSession(ConnectionStore::legacyGemini(true), self::PLANNER, LlmPurpose::Lernplan, 0));
		$gemini->method('generateNote')->willReturn("## Tagesplan\n- [ ] Montag: üben\n");
		$plans = new LernplanService($gemini, Server::get(LernbotFileService::class), Server::get(LernprofilService::class),
			Server::get(IConfig::class), Server::get(LoggerInterface::class));

		$plans->generateWeeklyPlan(self::PLANNER);
		$plans->generateWeeklyPlan(self::PLANNER);
		$this->assertSame(['Lernplan.md'], array_keys($this->planFiles()), 'an untouched plan is replaced');

		$file = $this->learningFolder()->get('Lernplan.md');
		$this->assertInstanceOf(\OCP\Files\File::class, $file);
		$edited = str_replace('- [ ] Montag', '- [x] Montag', $file->getContent()) . "\nEigene Notiz\n";
		$file->putContent($edited);
		$plans->generateWeeklyPlan(self::PLANNER);
		$plans->generateWeeklyPlan(self::PLANNER);

		$files = $this->planFiles();
		$this->assertCount(2, $files);
		$kept = array_diff_key($files, ['Lernplan.md' => '']);
		$this->assertMatchesRegularExpression('/^Lernplan-bearbeitet-\d{4}-\d{2}-\d{2}\.md$/', (string)array_key_first($kept));
		$this->assertSame($edited, reset($kept));
		$this->assertStringContainsString('- [ ] Montag', $files['Lernplan.md']);
	}

	private function runHourly(int $times): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$gateway = $this->createMock(LlmGateway::class);
		$gateway->method('begin')->willReturnCallback(static fn (?string $uid): LlmSession =>
			new LlmSession(ConnectionStore::legacyGemini(true), (string)$uid, LlmPurpose::WeeklyNote, 0));
		$profile = $this->createMock(LernprofilService::class);
		$profile->method('getWeakestTopics')->willReturn([['pool_id' => 1, 'error_rate' => 55.0]]);
		$notes = $this->createMock(NoteGeneratorService::class);
		$notes->method('generateSummary')->willReturnCallback(function (string $uid): array {
			if (str_starts_with($uid, self::PREFIX)) {
				$this->notes[$uid] = ($this->notes[$uid] ?? 0) + 1;
			}
			return [];
		});
		// the learners of this test have no Nextcloud account
		$account = $this->createMock(\OCP\IUser::class);
		$account->method('isEnabled')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($account);
		for ($i = 0; $i < $times; $i++, $this->now += 3600) {
			$job = new WeeklyLernplanJob($time, $this->db, $notes, $profile, $this->createMock(LoggerInterface::class),
				$gateway, Server::get(IAppConfig::class), Server::get(IConfig::class), $users);
			(new \ReflectionMethod(WeeklyLernplanJob::class, 'run'))->invoke($job, null);
		}
	}

	private function learningFolder(): Folder {
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::PLANNER)->get('Learning');
		$this->assertInstanceOf(Folder::class, $folder);
		return $folder;
	}

	/** @return array<string, string> name => content of the files directly in /Learning/ */
	private function planFiles(): array {
		$files = [];
		foreach ($this->learningFolder()->getDirectoryListing() as $node) {
			if ($node instanceof \OCP\Files\File) {
				$files[$node->getName()] = $node->getContent();
			}
		}
		return $files;
	}

	/** @param array<string, mixed> $values */
	private function insert(string $table, array $values): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert($table)->values(array_map(static fn (mixed $v) => $qb->createNamedParameter($v), $values))->executeStatement();
		return $qb->getLastInsertId();
	}

	private function cleanUp(): void {
		foreach (['learning_sessions', 'learning_pools'] as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->like('user_id', $qb->createNamedParameter(self::PREFIX . '%')))->executeStatement();
		}
		$config = Server::get(IConfig::class);
		for ($i = 1; $i <= self::LEARNERS; $i++) {
			$config->deleteUserValue(sprintf('%s%03d', self::PREFIX, $i), 'learning', 'weekly_note_week');
		}
		Server::get(IAppConfig::class)->deleteKey('learning', 'weekly_lernplan_cursor');
		Server::get(IAppConfig::class)->deleteKey('learning', 'weekly_lernplan_pass_started');
		Server::get(IUserManager::class)->get(self::PLANNER)?->delete();
	}
}
