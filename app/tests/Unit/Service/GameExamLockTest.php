<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\DuelAnswerMapper;
use OCA\Learning\Db\DuelInvite;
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
 * A live game answers every question with its correct answer id, the player's correctness and a
 * score that moves with it. While the player has a running graded exam on the game's pool that is
 * an answer key for the exam, so the player cannot play on that pool until the exam is over: no
 * start, join, rematch, question or grading. The same goes for a player who lost access to the
 * pool after joining. Withholding only the correct answer id would not help, the score shows it.
 */
#[AllowMockObjectsWithoutExpectations]
final class GameExamLockTest extends TestCase {
    private const POOL = 42;
    private const EXAM = 'Not available during active exam';
    private const NO_ACCESS = 'Pool not found or no access';
    private const LOCKED = 'Required pools must be completed first';
    private const OTHER_AWAY = 'Opponent not available';

    // ---------- Duel ----------

    public function testDuelAnswerIsRefusedDuringAnExamOnThePool(): void {
        $answers = $this->createMock(DuelAnswerMapper::class);
        $answers->expects($this->never())->method('insert');
        $questions = $this->questions(exam: true);
        $questions->expects($this->never())->method('getCorrectAnswerIdForGame');

        $this->expectExceptionMessage(self::EXAM);
        $this->duel($questions, $this->duelSession('active'), $answers)->submitAnswer('abc123', 'alice', 501, 0);
    }

    public function testDuelAnswerIsRefusedAfterPoolAccessWasRevoked(): void {
        $answers = $this->createMock(DuelAnswerMapper::class);
        $answers->expects($this->never())->method('insert');

        $this->expectExceptionMessage(self::NO_ACCESS);
        $this->duel($this->questions(access: false), $this->duelSession('active'), $answers)->submitAnswer('abc123', 'alice', 501, 0);
    }

    /** No question, and no poll either: the opponent wins by forfeit instead of waiting forever. */
    public function testDuelStateServesNoQuestionDuringAnExam(): void {
        $questions = $this->questions(exam: true);
        $questions->expects($this->never())->method('loadQuestionForGame');
        $sessions = $this->duelSessions($this->duelSession('active'));
        $sessions->expects($this->never())->method('update');

        $this->expectExceptionMessage(self::EXAM);
        $this->duel($questions, null, null, $sessions)->getState('abc123', 'alice');
    }

    public function testDuelResultStaysVisibleDuringAnExam(): void {
        $state = $this->duel($this->questions(exam: true), $this->duelSession('finished'))->getState('abc123', 'alice');
        $this->assertSame('finished', $state['status']);
    }

    public function testDuelReadyIsRefusedDuringAnExam(): void {
        $this->expectExceptionMessage(self::EXAM);
        $this->duel($this->questions(exam: true), $this->duelSession('ready'))->setReady('abc123', 'alice');
    }

    public function testDuelJoinIsRefusedDuringAnExam(): void {
        $session = $this->duelSession('waiting');
        $session->setOpponentUid(null);
        $sessions = $this->duelSessions($session);
        $sessions->expects($this->never())->method('update');

        $this->expectExceptionMessage(self::EXAM);
        $this->duel($this->questions(exam: true), null, null, $sessions)->joinDuel('abc123', 'bob');
    }

    public function testDuelJoinIsRefusedWithoutPoolAccess(): void {
        $session = $this->duelSession('waiting');
        $session->setOpponentUid(null);
        $sessions = $this->duelSessions($session);
        $sessions->expects($this->never())->method('update');

        $this->expectExceptionMessage(self::NO_ACCESS);
        $this->duel($this->questions(access: false), null, null, $sessions)->joinDuel('abc123', 'bob');
    }

    public function testDuelInviteCannotBeAcceptedDuringAnExam(): void {
        $invite = new DuelInvite();
        $invite->setId(3);
        $invite->setDuelSessionId(7);
        $invite->setInviteeUid('bob');
        $invite->setStatus('open');
        $inviteMapper = $this->createMock(DuelInviteMapper::class);
        $inviteMapper->method('findById')->willReturn($invite);
        $inviteMapper->expects($this->never())->method('update');
        $sessions = $this->duelSessions($this->duelSession('invited'));
        $sessions->expects($this->never())->method('update');

        $this->expectExceptionMessage(self::EXAM);
        $this->duel($this->questions(exam: true), null, null, $sessions, $inviteMapper)->acceptInvite(3, 'bob');
    }

    public function testDuelStartIsRefusedDuringAnExam(): void {
        $this->expectExceptionMessage(self::EXAM);
        $this->duel($this->questions(exam: true))->createDuel(self::POOL, 'alice');
    }

    public function testRematchIsRefusedWithoutPoolAccess(): void {
        $sessions = $this->duelSessions($this->duelSession('finished'));
        $sessions->expects($this->never())->method('insert');

        $this->expectExceptionMessage(self::NO_ACCESS);
        $this->duel($this->questions(access: false), null, null, $sessions)->rematch('abc123', 'alice');
    }

    public function testRematchIsRefusedOnALockedPool(): void {
        $sessions = $this->duelSessions($this->duelSession('finished'));
        $sessions->expects($this->never())->method('insert');
        $courses = $this->createMock(CourseService::class);
        $courses->method('isPoolLockedByRequiredPools')->willReturn(true);

        $this->expectExceptionMessage(self::LOCKED);
        $this->duel($this->questions(direct: false), null, null, $sessions, null, $courses)->rematch('abc123', 'alice');
    }

    public function testRematchIsRefusedDuringAnExam(): void {
        $sessions = $this->duelSessions($this->duelSession('finished'));
        $sessions->expects($this->never())->method('insert');

        $this->expectExceptionMessage(self::EXAM);
        $this->duel($this->questions(exam: true), null, null, $sessions)->rematch('abc123', 'alice');
    }

    /**
     * A rematch starts at once. A partner with a running exam on the pool is refused on every
     * poll and never polls, so the forfeit never comes and the player asking would wait forever.
     */
    public function testRematchIsRefusedWhileTheOtherPlayerHasAnExamOnThePool(): void {
        $sessions = $this->duelSessions($this->duelSession('finished'));
        $sessions->expects($this->never())->method('insert');

        $this->expectExceptionMessage(self::OTHER_AWAY);
        $this->duel($this->questions(examFor: 'bob'), null, null, $sessions)->rematch('abc123', 'alice');
    }

    /** An exam of the other player on another pool does not hold the rematch back. */
    public function testRematchIsNotRefusedForTheOtherPlayersExamOnAnotherPool(): void {
        $questions = $this->questions();
        $questions->method('isExamActiveOnPool')->willReturnCallback(
            fn (int $poolId, string $userId): bool => $userId === 'bob' && $poolId === self::POOL + 1
        );

        // The fake database holds no questions: the rematch gets past both players' checks and
        // only the draw of new questions fails.
        $this->expectExceptionMessage('No questions available in this pool');
        $this->duel($questions, $this->duelSession('finished'))->rematch('abc123', 'alice');
    }

    public function testDuelInviteCannotBeAcceptedWhileTheInviterHasAnExamOnThePool(): void {
        $invite = new DuelInvite();
        $invite->setId(3);
        $invite->setDuelSessionId(7);
        $invite->setInviterUid('alice');
        $invite->setInviteeUid('bob');
        $invite->setStatus('open');
        $inviteMapper = $this->createMock(DuelInviteMapper::class);
        $inviteMapper->method('findById')->willReturn($invite);
        $inviteMapper->expects($this->never())->method('update');
        $sessions = $this->duelSessions($this->duelSession('invited'));
        $sessions->expects($this->never())->method('update');

        $this->expectExceptionMessage(self::OTHER_AWAY);
        $this->duel($this->questions(examFor: 'alice'), null, null, $sessions, $inviteMapper)->acceptInvite(3, 'bob');
    }

    // ---------- Gameshow ----------

    public function testGameshowAnswerIsRefusedDuringAnExamOnThePool(): void {
        $answers = $this->createMock(GameshowAnswerMapper::class);
        $answers->expects($this->never())->method('insert');
        $questions = $this->questions(exam: true);
        $questions->expects($this->never())->method('getCorrectAnswerIdForGame');

        $this->expectExceptionMessage(self::EXAM);
        $this->gameshow($questions, 'active', $answers)->submitAnswer('abc123', 'alice', 501, 0);
    }

    public function testGameshowAnswerIsRefusedAfterPoolAccessWasRevoked(): void {
        $answers = $this->createMock(GameshowAnswerMapper::class);
        $answers->expects($this->never())->method('insert');

        $this->expectExceptionMessage(self::NO_ACCESS);
        $this->gameshow($this->questions(access: false), 'active', $answers)->submitAnswer('abc123', 'alice', 501, 0);
    }

    /** No question, and no poll either: the other players' timeout check removes the player. */
    public function testGameshowStateServesNoQuestionDuringAnExam(): void {
        $questions = $this->questions(exam: true);
        $questions->expects($this->never())->method('loadQuestionForGame');
        $players = $this->createMock(GameshowPlayerMapper::class);
        $players->method('findBySession')->willReturn([$this->player()]);
        $players->method('findBySessionAndUser')->willReturn($this->player());
        $players->expects($this->never())->method('update');

        $this->expectExceptionMessage(self::EXAM);
        $this->gameshow($questions, 'active', null, $players)->getState('abc123', 'alice');
    }

    public function testGameshowReadyIsRefusedDuringAnExam(): void {
        $this->expectExceptionMessage(self::EXAM);
        $this->gameshow($this->questions(exam: true), 'waiting')->setReady('abc123', 'alice');
    }

    public function testGameshowJoinIsRefusedDuringAnExam(): void {
        $players = $this->createMock(GameshowPlayerMapper::class);
        $players->expects($this->never())->method('insert');

        $this->expectExceptionMessage(self::EXAM);
        $this->gameshow($this->questions(exam: true), 'waiting', null, $players)->joinSession('abc123', 'bob');
    }

    public function testGameshowJoinIsRefusedWithoutPoolAccess(): void {
        $players = $this->createMock(GameshowPlayerMapper::class);
        $players->expects($this->never())->method('insert');

        $this->expectExceptionMessage(self::NO_ACCESS);
        $this->gameshow($this->questions(access: false), 'waiting', null, $players)->joinSession('abc123', 'bob');
    }

    public function testGameshowStartIsRefusedDuringAnExam(): void {
        $this->expectExceptionMessage(self::EXAM);
        $this->gameshow($this->questions(exam: true), 'waiting')->createSession(self::POOL, 'alice', 'sprint');
    }

    // ---------- Helpers ----------

    /** $examFor: the one user with a running exam on the pool; $exam: every user has one. */
    private function questions(bool $access = true, bool $exam = false, bool $direct = true, ?string $examFor = null): QuestionService&\PHPUnit\Framework\MockObject\MockObject {
        $questions = $this->createMock(QuestionService::class);
        $questions->method('hasPoolAccess')->willReturn($access);
        $questions->method('hasDirectPoolAccess')->willReturn($direct);
        if ($exam || $examFor !== null) {
            $questions->method('isExamActiveOnPool')->willReturnCallback(
                fn (int $poolId, string $userId): bool => $poolId === self::POOL && ($exam || $userId === $examFor)
            );
        }
        return $questions;
    }

    private function duelSession(string $status): DuelSession {
        $session = new DuelSession();
        $session->setId(7);
        $session->setCode('abc123');
        $session->setCreatorUid('alice');
        $session->setOpponentUid('bob');
        $session->setPoolId(self::POOL);
        $session->setCourseId(null);
        $session->setStatus($status);
        $session->setCurrentQuestionIndex(0);
        $session->setQuestionIds(json_encode([10, 11, 12]));
        $session->setCreatorScore(0);
        $session->setOpponentScore(0);
        $session->setCreatorReady(false);
        $session->setOpponentReady(false);
        return $session;
    }

    private function duelSessions(DuelSession $session): DuelSessionMapper&\PHPUnit\Framework\MockObject\MockObject {
        $sessions = $this->createMock(DuelSessionMapper::class);
        $sessions->method('findByCode')->willReturn($session);
        $sessions->method('findById')->willReturn($session);
        $sessions->method('update')->willReturnArgument(0);
        return $sessions;
    }

    private function duel(
        QuestionService $questions,
        ?DuelSession $session = null,
        ?DuelAnswerMapper $answers = null,
        ?DuelSessionMapper $sessions = null,
        ?DuelInviteMapper $invites = null,
        ?CourseService $courses = null,
    ): DuelService {
        $answers ??= $this->createMock(DuelAnswerMapper::class);
        $answers->method('findByDuelAndQuestion')->willReturn([]);
        $translation = $this->createMock(TranslationService::class);
        $translation->method('normalizeLang')->willReturn(null);
        return new DuelService(
            $sessions ?? $this->duelSessions($session ?? $this->duelSession('active')),
            $answers,
            $invites ?? $this->createMock(DuelInviteMapper::class),
            new FakeDbConnection(),
            $this->createMock(LoggerInterface::class),
            $this->createMock(LeagueService::class),
            $translation,
            $this->createMock(IConfig::class),
            $courses ?? $this->createMock(CourseService::class),
            $questions
        );
    }

    private function player(): GameshowPlayer {
        $player = new GameshowPlayer();
        $player->setId(1);
        $player->setSessionId(8);
        $player->setUserId('alice');
        $player->setSlot(0);
        $player->setScore(0);
        $player->setLives(3);
        $player->setIsReady(false);
        $player->setIsRemoved(false);
        $player->setLastPoll(time());
        return $player;
    }

    private function gameshow(
        QuestionService $questions,
        string $status,
        ?GameshowAnswerMapper $answers = null,
        ?GameshowPlayerMapper $players = null,
    ): GameshowService {
        $session = new GameshowSession();
        $session->setId(8);
        $session->setCode('abc123');
        $session->setPoolId(self::POOL);
        $session->setCourseId(null);
        $session->setMode('sprint');
        $session->setStatus($status);
        $session->setMaxPlayers(5);
        $session->setMinPlayers(2);
        $session->setCurrentQuestionIndex(0);
        $session->setNumQuestions(3);
        $session->setQuestionIds(json_encode([10, 11, 12]));
        $session->setQuestionStartedAt(intval(microtime(true) * 1000) - 1000);
        $sessions = $this->createMock(GameshowSessionMapper::class);
        $sessions->method('findByCode')->willReturn($session);

        if ($players === null) {
            $players = $this->createMock(GameshowPlayerMapper::class);
            $players->method('findBySessionAndUser')->willReturn($this->player());
            $players->method('findBySession')->willReturn([$this->player()]);
        }
        $answers ??= $this->createMock(GameshowAnswerMapper::class);
        $answers->method('findBySessionAndQuestion')->willReturn([]);
        $translation = $this->createMock(TranslationService::class);
        $translation->method('normalizeLang')->willReturn(null);

        return new GameshowService(
            $sessions,
            $players,
            $answers,
            new FakeDbConnection(),
            $this->createMock(LoggerInterface::class),
            $translation,
            $this->createMock(IConfig::class),
            $this->createMock(CourseService::class),
            $this->createMock(IUserManager::class),
            $this->createMock(XpService::class),
            $this->createMock(StreakService::class),
            $questions
        );
    }
}
