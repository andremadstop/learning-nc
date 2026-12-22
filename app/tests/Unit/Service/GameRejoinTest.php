<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\DuelAnswer;
use OCA\Learning\Db\DuelAnswerMapper;
use OCA\Learning\Db\DuelInviteMapper;
use OCA\Learning\Db\DuelSession;
use OCA\Learning\Db\DuelSessionMapper;
use OCA\Learning\Db\GameshowAnswerMapper;
use OCA\Learning\Db\GameshowPlayer;
use OCA\Learning\Db\GameshowPlayerMapper;
use OCA\Learning\Db\GameshowSession;
use OCA\Learning\Db\GameshowSessionMapper;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DuelService;
use OCA\Learning\Service\GameshowService;
use OCA\Learning\Service\LeagueService;
use OCA\Learning\Service\QuestionService;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\TranslationService;
use OCA\Learning\Service\XpService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCP\IConfig;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tester finding 211: "Beitreten" with the code of a running duel or gameshow brings a
 * participant back (reload, new login) and still refuses everyone else.
 */
#[AllowMockObjectsWithoutExpectations]
final class GameRejoinTest extends TestCase {
    private const EXAM = 'Not available during active exam';

    // ---------- Duel ----------

    public function testBothPlayersReturnToARunningDuel(): void {
        $duel = $this->duelSession('active', time(), time());
        $service = $this->duel($duel);
        foreach ([['alice', 'creator'], ['bob', 'opponent'], ['alice', 'creator']] as [$uid, $role]) {
            $state = $service->joinDuel('abc123', $uid);
            $this->assertSame('active', $state['status']);
            $this->assertSame($role, $state['my_role']);
            $this->assertSame(4, $state['creator_score']);
        }
        $this->assertSame('bob', $duel->getOpponentUid());
    }

    /** Finding 212: the state names the players by the shared rule and carries no login id. */
    public function testTheStateCarriesNoLoginId(): void {
        $league = $this->createMock(LeagueService::class);
        $league->method('playerNames')->willReturn(['alice' => 'Alice A.', 'bob' => 'B. B.']);
        $state = $this->duel($this->duelSession('active', time(), time()), league: $league)->getState('abc123', 'alice');
        $this->assertSame(['Alice A.', 'B. B.'], [$state['creator_name'], $state['opponent_name']]);
        $this->assertStringNotContainsString('bob', (string)json_encode($state));
    }

    /** Both were away (one browser, two accounts): the first one back does not win by forfeit. */
    public function testReturningFirstIsNoWinByForfeit(): void {
        $duel = $this->duelSession('active', time() - 90, time() - 60);
        $state = $this->duel($duel)->joinDuel('abc123', 'alice');
        $this->assertSame('active', $state['status']);
        $this->assertSame(4, $state['creator_score']);

        // The stored code of a reload goes straight to the state
        $duel = $this->duelSession('active', time() - 90, time() - 60);
        $state = $this->duel($duel)->getState('abc123', 'bob');
        $this->assertSame('active', $state['status']);
        $this->assertSame(0, $state['opponent_score']);
    }

    /** A player who kept polling still wins by forfeit; joining again gives nobody extra time. */
    public function testAPlayerWhoStayedDoesNotRenewTheOthersTimeout(): void {
        $duel = $this->duelSession('active', time() - 2, time() - 60);
        $this->assertSame('expired', $this->duel($duel)->joinDuel('abc123', 'alice')['status']);
    }

    public function testAnAbandonedDuelStaysOver(): void {
        $duel = $this->duelSession('active', time() - 900, time() - 800);
        $this->assertSame('expired', $this->duel($duel)->joinDuel('abc123', 'alice')['status']);
    }

    public function testTheCreatorReturnsToTheWaitingLobbyAndDoesNotBecomeTheOpponent(): void {
        $duel = $this->duelSession('waiting', null, null);
        $duel->setOpponentUid(null);
        $this->assertSame('waiting', $this->duel($duel)->joinDuel('abc123', 'alice')['status']);
        $this->assertNull($duel->getOpponentUid());
    }

    public function testAStrangerCannotJoinARunningDuel(): void {
        $this->expectExceptionMessage('Duel is no longer open for joining');
        $this->duel($this->duelSession('active', time(), time()))->joinDuel('abc123', 'mallory');
    }

    public function testAnInvitedOpponentStillHasToAccept(): void {
        $this->expectExceptionMessage('Please accept the duel invitation first');
        $this->duel($this->duelSession('invited', null, null))->joinDuel('abc123', 'bob');
    }

    public function testReturningToADuelIsRefusedDuringAnExam(): void {
        $this->expectExceptionMessage(self::EXAM);
        $this->duel($this->duelSession('active', time(), time()), exam: true)->joinDuel('abc123', 'alice');
    }

    public function testTheStateTellsWhetherThePlayerAlreadyAnswered(): void {
        $answer = new DuelAnswer();
        $answer->setPlayerUid('bob');
        $service = $this->duel($this->duelSession('active', time(), time()), answers: [$answer]);
        $this->assertTrue($service->joinDuel('abc123', 'bob')['my_answered']);
        $this->assertFalse($service->joinDuel('abc123', 'alice')['my_answered']);
    }

    // ---------- Gameshow ----------

    public function testAParticipantReturnsToARunningGameshow(): void {
        $players = [$this->player('alice', 0), $this->player('bob', 1)];
        $service = $this->gameshow('active', 'sprint', $players);
        for ($i = 0; $i < 2; $i++) {
            $state = $service->joinSession('abc123', 'bob');
            $this->assertSame('active', $state['status']);
            $this->assertSame(1, $state['my_slot']);
            $this->assertCount(2, $state['players']);
            $this->assertSame(300, $state['players'][1]['score']);
        }
    }

    public function testReturningFirstDoesNotRemoveTheOthers(): void {
        $players = [$this->player('alice', 0, time() - 90), $this->player('bob', 1, time() - 60)];
        $state = $this->gameshow('active', 'sprint', $players)->joinSession('abc123', 'alice');
        $this->assertSame('active', $state['status']);
        $this->assertFalse($state['players'][1]['is_removed']);

        // The stored code of a reload goes straight to the state
        $players = [$this->player('alice', 0, time() - 90), $this->player('bob', 1, time() - 60)];
        $state = $this->gameshow('active', 'sprint', $players)->getState('abc123', 'alice');
        $this->assertSame('active', $state['status']);
        $this->assertFalse($state['players'][1]['is_removed']);
    }

    public function testAPlayerWhoStayedStillTimesTheOthersOut(): void {
        $players = [$this->player('alice', 0, time() - 2), $this->player('bob', 1, time() - 60)];
        $state = $this->gameshow('active', 'sprint', $players)->getState('abc123', 'alice');
        $this->assertSame('expired', $state['status']);
        $this->assertTrue($state['players'][1]['is_removed']);
    }

    public function testATimedOutPlayerComesBackInSprintOnly(): void {
        $make = function (): array {
            $gone = $this->player('carl', 2, time() - 100);
            $gone->setIsRemoved(true);
            return [$this->player('alice', 0), $this->player('bob', 1), $gone];
        };
        $state = $this->gameshow('active', 'sprint', $make())->joinSession('abc123', 'carl');
        $this->assertFalse($state['players'][2]['is_removed']);

        $this->expectExceptionMessage('You have been removed from this session');
        $this->gameshow('active', 'elimination', $make())->joinSession('abc123', 'carl');
    }

    public function testAStrangerCannotJoinARunningGameshow(): void {
        $this->expectExceptionMessage('Session is no longer open for joining');
        $this->gameshow('active', 'sprint', [$this->player('alice', 0), $this->player('bob', 1)])
            ->joinSession('abc123', 'mallory');
    }

    public function testReturningToAGameshowIsRefusedDuringAnExam(): void {
        $this->expectExceptionMessage(self::EXAM);
        $this->gameshow('active', 'sprint', [$this->player('alice', 0), $this->player('bob', 1)], exam: true)
            ->joinSession('abc123', 'alice');
    }

    // ---------- Helpers ----------

    private function questions(bool $exam): QuestionService {
        $questions = $this->createMock(QuestionService::class);
        $questions->method('hasPoolAccess')->willReturn(true);
        $questions->method('hasDirectPoolAccess')->willReturn(true);
        $questions->method('isExamActiveOnPool')->willReturn($exam);
        return $questions;
    }

    private function translation(): TranslationService {
        $translation = $this->createMock(TranslationService::class);
        $translation->method('normalizeLang')->willReturn(null);
        return $translation;
    }

    private function duelSession(string $status, ?int $creatorPoll, ?int $opponentPoll): DuelSession {
        $session = new DuelSession();
        $session->setId(7);
        $session->setCode('abc123');
        $session->setCreatorUid('alice');
        $session->setOpponentUid('bob');
        $session->setPoolId(42);
        $session->setCourseId(null);
        $session->setStatus($status);
        $session->setCurrentQuestionIndex(1);
        $session->setQuestionIds(json_encode([10, 11, 12]));
        $session->setCreatorScore(4);
        $session->setOpponentScore(0);
        $session->setCreatorReady(true);
        $session->setOpponentReady(true);
        $session->setCreatorLastPoll($creatorPoll);
        $session->setOpponentLastPoll($opponentPoll);
        return $session;
    }

    /** @param DuelAnswer[] $answers */
    private function duel(DuelSession $session, bool $exam = false, array $answers = [], ?LeagueService $league = null): DuelService {
        $sessions = $this->createMock(DuelSessionMapper::class);
        $sessions->method('findByCode')->willReturn($session);
        $sessions->method('update')->willReturnArgument(0);
        $answerMapper = $this->createMock(DuelAnswerMapper::class);
        $answerMapper->method('findByDuelAndQuestion')->willReturn($answers);
        return new DuelService(
            $sessions,
            $answerMapper,
            $this->createMock(DuelInviteMapper::class),
            new FakeDbConnection(),
            $this->createMock(LoggerInterface::class),
            $league ?? $this->createMock(LeagueService::class),
            $this->translation(),
            $this->createMock(IConfig::class),
            $this->createMock(CourseService::class),
            $this->questions($exam)
        );
    }

    private function player(string $uid, int $slot, ?int $lastPoll = null): GameshowPlayer {
        $player = new GameshowPlayer();
        $player->setId($slot + 1);
        $player->setSessionId(8);
        $player->setUserId($uid);
        $player->setDisplayName($uid);
        $player->setSlot($slot);
        $player->setScore(300);
        $player->setLives(3);
        $player->setIsReady(true);
        $player->setIsRemoved(false);
        $player->setLastPoll($lastPoll ?? time());
        return $player;
    }

    /** @param GameshowPlayer[] $players */
    private function gameshow(string $status, string $mode, array $players, bool $exam = false): GameshowService {
        $session = new GameshowSession();
        $session->setId(8);
        $session->setCode('abc123');
        $session->setPoolId(42);
        $session->setCourseId(null);
        $session->setMode($mode);
        $session->setStatus($status);
        $session->setMaxPlayers(5);
        $session->setMinPlayers(2);
        $session->setCurrentQuestionIndex(0);
        $session->setNumQuestions(3);
        $session->setQuestionIds(json_encode([10, 11, 12]));
        $session->setQuestionStartedAt(intval(microtime(true) * 1000) - 1000);
        $sessions = $this->createMock(GameshowSessionMapper::class);
        $sessions->method('findByCode')->willReturn($session);
        $sessions->method('update')->willReturnArgument(0);

        $playerMapper = $this->createMock(GameshowPlayerMapper::class);
        $playerMapper->method('findBySession')->willReturn($players);
        $playerMapper->expects($this->never())->method('insert');
        $answers = $this->createMock(GameshowAnswerMapper::class);
        $answers->method('findBySessionAndQuestion')->willReturn([]);

        return new GameshowService(
            $sessions,
            $playerMapper,
            $answers,
            new FakeDbConnection(),
            $this->createMock(LoggerInterface::class),
            $this->translation(),
            $this->createMock(IConfig::class),
            $this->createMock(CourseService::class),
            $this->createMock(IUserManager::class),
            $this->createMock(XpService::class),
            $this->createMock(StreakService::class),
            $this->questions($exam)
        );
    }
}
