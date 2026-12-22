<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Service\XpService;
use OCA\Learning\Tests\Support\FakeCacheFactory;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Tester finding 216: two training rounds in which every question was skipped brought 10 XP each.
 * The recalculation from the database is covered by Integration/ConsistencyCheckXpTest.
 */
#[AllowMockObjectsWithoutExpectations]
final class XpSkippedRoundTest extends TestCase {
    private function service(?FakeDbConnection $db = null): XpService {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(static fn (string $app, string $key, $default = '') => $default);
        return new XpService($db ?? new FakeDbConnection(), $config, new FakeCacheFactory());
    }

    public function testASkippedTrainingRoundBringsNothingAndAllWrongKeepsTheBaseAmount(): void {
        $round = ['mode' => 'training', 'total_questions' => 4, 'correct_answers' => 0];

        $this->assertSame(0, $this->service()->calculateSessionXp($round + ['answered_questions' => 0], 7));
        $this->assertSame(10, $this->service()->calculateSessionXp($round + ['answered_questions' => 4]));
        $this->assertSame(10, $this->service()->calculateSessionXp($round), 'a caller that does not count (game show) is unchanged');
    }

    public function testExamsAreUnchanged(): void {
        $exam = ['mode' => 'exam', 'total_questions' => 4, 'correct_answers' => 0, 'answered_questions' => 0];
        $this->assertSame(20, $this->service()->calculateSessionXp($exam));
    }

    /**
     * Without a stats row the recalculation replaced the increment, and it does not know the XP
     * per training answer: the first correct answer of a new learner was announced, not booked.
     */
    public function testTheFirstTrainingAnswerOfANewLearnerIsBooked(): void {
        $increment = self::updateBuilder(1);
        $db = new FakeDbConnection([
            self::updateBuilder(0),                                                                   // no stats row yet
            new FakeQueryBuilder(FakeResult::fromFetch(['session_xp' => 0])),
            new FakeQueryBuilder(FakeResult::fromFetch(['total_correct' => 0, 'box5_count' => 0])),
            new FakeQueryBuilder(FakeResult::fromFetch(['cnt' => 0])),
            new FakeQueryBuilder(FakeResult::fromFetch(['cnt' => 0])),
            self::updateBuilder(0),                                                                   // the row is inserted
            $increment,
            new FakeQueryBuilder(FakeResult::fromFetch(['total_xp' => 5])),
        ]);

        $this->service($db)->incrementLeitnerXp('alice', 5, false, false);

        $this->assertCount(1, $db->ignoreConflictInserts);
        $this->assertSame('total_xp + :param', $increment->setCalls['total_xp'] ?? null);
    }

    /** These updates put their parameters into SQL text, so they must be strings. */
    private static function updateBuilder(int $affected): FakeQueryBuilder {
        return new class(null, $affected) extends FakeQueryBuilder {
            public function createNamedParameter(mixed $value, mixed $type = null): mixed {
                return ':param';
            }
        };
    }
}
