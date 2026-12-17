<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\AnswerMapper;
use OCA\Learning\Db\DuelAnswerMapper;
use OCA\Learning\Db\DuelInviteMapper;
use OCA\Learning\Db\DuelSessionMapper;
use OCA\Learning\Db\GameshowAnswerMapper;
use OCA\Learning\Db\GameshowPlayerMapper;
use OCA\Learning\Db\GameshowSessionMapper;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Db\PoolShareMapper;
use OCA\Learning\Db\Question;
use OCA\Learning\Db\QuestionMapper;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DuelService;
use OCA\Learning\Service\GameshowService;
use OCA\Learning\Service\LeagueService;
use OCA\Learning\Service\NotFoundException;
use OCA\Learning\Service\QuestionService;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\TranslationService;
use OCA\Learning\Service\XpService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The lock of pools behind outstanding required pools, on the game paths without a course id:
 * a duel or gameshow started without a course and the bot modes' checkAnswer(). A pool reachable
 * only through courses keeps the lock; owned or shared pools are not locked by a course.
 */
#[AllowMockObjectsWithoutExpectations]
final class GameRequiredPoolLockTest extends TestCase {
    private const LOCKED = 'Required pools must be completed first';

    private function courseService(bool $locked): CourseService {
        $courses = $this->createMock(CourseService::class);
        $courses->method('isPoolLockedByRequiredPools')->willReturn($locked);
        return $courses;
    }

    private function questionService(bool $direct): QuestionService {
        $questions = $this->createMock(QuestionService::class);
        $questions->method('hasPoolAccess')->willReturn(true);
        $questions->method('hasDirectPoolAccess')->willReturn($direct);
        return $questions;
    }

    private function duel(bool $locked, bool $direct): DuelService {
        return new DuelService(
            $this->createMock(DuelSessionMapper::class),
            $this->createMock(DuelAnswerMapper::class),
            $this->createMock(DuelInviteMapper::class),
            new FakeDbConnection(),
            $this->createMock(LoggerInterface::class),
            $this->createMock(LeagueService::class),
            $this->createMock(TranslationService::class),
            $this->createMock(IConfig::class),
            $this->courseService($locked),
            $this->questionService($direct)
        );
    }

    private function gameshow(bool $locked, bool $direct): GameshowService {
        return new GameshowService(
            $this->createMock(GameshowSessionMapper::class),
            $this->createMock(GameshowPlayerMapper::class),
            $this->createMock(GameshowAnswerMapper::class),
            new FakeDbConnection(),
            $this->createMock(LoggerInterface::class),
            $this->createMock(TranslationService::class),
            $this->createMock(IConfig::class),
            $this->courseService($locked),
            $this->createMock(IUserManager::class),
            $this->createMock(XpService::class),
            $this->createMock(StreakService::class),
            $this->questionService($direct)
        );
    }

    public function testADuelWithoutCourseOnALockedPoolIsRefused(): void {
        $this->expectExceptionMessage(self::LOCKED);
        $this->duel(true, false)->createDuel(42, 'learner');
    }

    /** Control: the own (or shared) pool is not locked; the empty fake pool ends the start later. */
    public function testADuelOnAnOwnPoolIsNotLockedByACourse(): void {
        $this->expectExceptionMessage('No questions available in this pool');
        $this->duel(true, true)->createDuel(42, 'learner');
    }

    public function testAGameshowWithoutCourseOnALockedPoolIsRefused(): void {
        $this->expectExceptionMessage(self::LOCKED);
        $this->gameshow(true, false)->createSession(42, 'learner', 'sprint');
    }

    public function testAGameshowOnAnOwnPoolIsNotLockedByACourse(): void {
        try {
            $this->gameshow(true, true)->createSession(42, 'learner', 'sprint');
        } catch (\Throwable $e) {
            $this->assertStringNotContainsString(self::LOCKED, $e->getMessage());
            return;
        }
        $this->addToAssertionCount(1);
    }

    private function checkService(bool $locked): QuestionService {
        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('find')->willThrowException(new DoesNotExistException('not the owner'));
        $shares = $this->createMock(PoolShareMapper::class);
        $shares->method('findByPoolAndUser')->willReturn(null);
        $question = new Question();
        $question->setId(10);
        $question->setPoolId(42);
        $questions = $this->createMock(QuestionMapper::class);
        $questions->method('findById')->willReturn($question);
        return new QuestionService($questions, $this->createMock(AnswerMapper::class), $shares, $poolMapper,
            new FakeDbConnection([
                new FakeQueryBuilder(FakeResult::fromFetch(['id' => 1])),          // reachable through a course
                new FakeQueryBuilder(FakeResult::fromFetch(false)),                // no exam on the pool
                new FakeQueryBuilder(FakeResult::fromFetch(['is_correct' => false])),
                new FakeQueryBuilder(FakeResult::fromFetch(['id' => 101])),
            ]),
            $this->createMock(TranslationService::class), $this->createMock(LoggerInterface::class),
            null, $this->courseService($locked));
    }

    /** The bot modes grade through checkAnswer(): a locked pool is not found, like no access. */
    public function testCheckAnswerOnALockedPoolIsNotFound(): void {
        $this->expectException(NotFoundException::class);
        $this->checkService(true)->checkAnswer(10, 100, 'learner');
    }

    public function testCheckAnswerOnAnOpenPoolGrades(): void {
        $this->assertSame(['correct' => false, 'correct_answer_id' => 101], $this->checkService(false)->checkAnswer(10, 100, 'learner'));
    }
}
