<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Db\Answer;
use OCA\Learning\Db\AnswerMapper;
use OCA\Learning\Db\Pool;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Db\Question;
use OCA\Learning\Db\QuestionMapper;
use OCA\Learning\Service\DuelService;
use OCA\Learning\Service\GameshowService;
use OCA\Learning\Service\LeagueService;
use OCA\Learning\Service\PoolService;
use OCP\AppFramework\App;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Duel and gameshow take one click per question and grade it exactly: a question with several
 * correct options could never be answered right there. Their question draw must therefore keep
 * only single-choice questions with exactly one correct option. An open question also has exactly
 * one correct answer row (its model answer); drawn into a game, that row became the only answer
 * button and showed the model answer before anyone answered. It runs against the real database because the
 * draw is one grouped query (GROUP BY / HAVING on a boolean join), which a fake cannot check.
 */
final class GameQuestionSelectionTest extends TestCase {
	private const USER = 'zgamesel-owner';

	private int $poolId = 0;
	/** @var array<string, int> */
	private array $ids = [];

	protected function setUp(): void {
		$now = time();
		$pool = new Pool();
		$pool->setUserId(self::USER);
		$pool->setName('Game selection pool');
		$pool->setDescription('Integration pool');
		$pool->setCreatedAt($now);
		$pool->setUpdatedAt($now);
		$this->poolId = (int)Server::get(PoolMapper::class)->insert($pool)->getId();

		$this->ids['single'] = $this->question('single', [true, false, false]);
		$this->ids['multi'] = $this->question('multi', [true, true, false]);
		$this->ids['none'] = $this->question('single', []);
		$this->ids['open'] = $this->question('open', [true]);
	}

	protected function tearDown(): void {
		try {
			Server::get(PoolService::class)->delete($this->poolId, self::USER);
		} catch (\Throwable $e) {
			// best effort: a failed cleanup must not hide the assertion that failed
		}
	}

	public function testTheDuelDrawsOnlyQuestionsWithExactlyOneCorrectOption(): void {
		$this->assertSame([$this->ids['single']], $this->draw(DuelService::class, [$this->poolId, 10, self::USER, null]));
	}

	public function testTheGameshowDrawsOnlyQuestionsWithExactlyOneCorrectOption(): void {
		$this->assertSame([$this->ids['single']], $this->draw(GameshowService::class, [$this->poolId, 10, self::USER, null]));
	}

	/** League duels are played through DuelService as well; their draw had no filter at all. */
	public function testTheLeagueDrawsOnlyQuestionsWithExactlyOneCorrectOption(): void {
		$this->assertSame([$this->ids['single']], $this->draw(LeagueService::class, [$this->poolId, 10]));
	}

	/**
	 * @param class-string $class
	 * @param list<mixed> $args
	 * @return list<int>
	 */
	private function draw(string $class, array $args): array {
		$service = (new App('learning'))->getContainer()->get($class);
		$method = new \ReflectionMethod($service, 'selectQuestions');
		$ids = $method->invokeArgs($service, $args);
		sort($ids);
		return $ids;
	}

	/** @param list<bool> $correct one answer option per entry */
	private function question(string $type, array $correct): int {
		$now = time();
		$question = new Question();
		$question->setPoolId($this->poolId);
		$question->setUserId(self::USER);
		$question->setText('Question ' . $type . ' ' . count($correct));
		$question->setExplanation('');
		$question->setQuestionType($type);
		$question->setCreatedAt($now);
		$question->setUpdatedAt($now);
		$id = (int)Server::get(QuestionMapper::class)->insert($question)->getId();
		foreach ($correct as $position => $isCorrect) {
			$answer = new Answer();
			$answer->setQuestionId($id);
			$answer->setText('Option ' . $position);
			$answer->setIsCorrect($isCorrect);
			$answer->setPosition($position);
			Server::get(AnswerMapper::class)->insert($answer);
		}
		return $id;
	}
}
