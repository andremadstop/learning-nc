<?php
declare(strict_types=1);
namespace OCA\Learning\Service;

use OCA\Learning\Db\GameshowAnswer;
use OCA\Learning\Db\GameshowAnswerMapper;
use OCA\Learning\Db\GameshowPlayer;
use OCA\Learning\Db\GameshowPlayerMapper;
use OCA\Learning\Db\GameshowSession;
use OCA\Learning\Db\GameshowSessionMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCA\Learning\Service\QuestionService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class GameshowService {
    private GameshowSessionMapper $sessionMapper;
    private GameshowPlayerMapper $playerMapper;
    private GameshowAnswerMapper $answerMapper;
    private IDBConnection $db;
    private LoggerInterface $logger;
    private TranslationService $translationService;
    private IConfig $config;
    private CourseService $courseService;
    private IUserManager $userManager;
    private XpService $xpService;
    private StreakService $streakService;
    private QuestionService $questionService;

    /** Inactivity timeout in seconds */
    private const TIMEOUT_SECONDS = 30;

    /** Session with all players inactive for this long is considered abandoned */
    private const STALE_SESSION_TIMEOUT = 300; // 5 minutes

    /** Answer time per sprint/elimination question; the client timer and the sprint bonus use the same 15 s */
    private const ANSWER_TIME_MS = 15000;

    /** After the answer time, answers in flight still count for this long; then the question is resolved */
    private const ANSWER_GRACE_MS = 3000;

    /**
     * After a question is resolved, every client plays the reveal before it shows the next one:
     * GameshowMode.showFeedbackThenNext waits 2500 + 50 + 3000 ms. The next question's clock
     * starts after that pause; started at the moment of resolution, the reveal ate a third of
     * the 15 s answer time (audit #160). Keep in sync with the frontend.
     */
    public const REVEAL_MS = 5550;

    /**
     * How early (by the server clock) the next question may be read and answered. Covers the
     * client's clock-offset estimate and the SSE tick (1 s), so a client that shows the question
     * at its start already has it. Earlier the question is hidden and an answer is refused; an
     * answer inside the window counts as given at the start (audit #160).
     */
    public const EARLY_START_TOLERANCE_MS = 1000;

    public function __construct(
        GameshowSessionMapper $sessionMapper,
        GameshowPlayerMapper $playerMapper,
        GameshowAnswerMapper $answerMapper,
        IDBConnection $db,
        LoggerInterface $logger,
        TranslationService $translationService,
        IConfig $config,
        CourseService $courseService,
        IUserManager $userManager,
        XpService $xpService,
        StreakService $streakService,
        QuestionService $questionService
    ) {
        $this->sessionMapper = $sessionMapper;
        $this->playerMapper = $playerMapper;
        $this->answerMapper = $answerMapper;
        $this->db = $db;
        $this->logger = $logger;
        $this->translationService = $translationService;
        $this->config = $config;
        $this->courseService = $courseService;
        $this->userManager = $userManager;
        $this->xpService = $xpService;
        $this->streakService = $streakService;
        $this->questionService = $questionService;
    }

    /**
     * Valid game modes. The board-game modes Lernwürfel/Wissensturm lost their frontend long ago
     * and were unwinnable through the API; their backend was removed too (audit #227). The
     * board_state column stays for old rows.
     */
    private const VALID_MODES = ['sprint', 'elimination'];

    // ---------- Public API ----------

    /**
     * SESS-01: Create a new gameshow session.
     */
    public function createSession(int $poolId, string $userId, string $mode, int $maxPlayers = 5, ?int $courseId = null): array {
        if (!in_array($mode, self::VALID_MODES, true)) {
            throw new \RuntimeException('Invalid mode: must be sprint or elimination');
        }
        $maxPlayers = max(2, min(5, $maxPlayers));

        // Same gap as DuelService::createDuel had: the pool check only ran when a courseId was
        // given, and this endpoint accepts none. Without it any pool id could be turned into a
        // gameshow and read out question by question.
        $this->assertMayPlayPool($poolId, $userId, $courseId);

        $questionIds = $this->selectQuestions($poolId, 15, $userId, $courseId);
        $code = $this->generateCode();
        $now = time();

        $session = new GameshowSession();
        $session->setCode($code);
        $session->setPoolId($poolId);
        $session->setCourseId($courseId);
        $session->setMode($mode);
        $session->setStatus('waiting');
        $session->setMaxPlayers($maxPlayers);
        $session->setMinPlayers(2);
        $session->setQuestionIds(json_encode($questionIds));
        $session->setCurrentQuestionIndex(0);
        $session->setNumQuestions(count($questionIds));
        $session->setCreatedAt($now);
        $session->setStartedAt(null);
        $session->setCreatorUid($userId);
        $session->setBoardState(null);

        $session = $this->sessionMapper->insert($session);

        // Create player row for the creator (slot 0)
        $player = new GameshowPlayer();
        $player->setSessionId($session->getId());
        $player->setUserId($userId);
        $player->setSlot(0);
        $player->setDisplayName($this->resolveDisplayName($userId));
        $player->setScore(0);
        $player->setLives(3);
        $player->setIsReady(false);
        $player->setIsRemoved(false);
        $player->setLastPoll($now);
        $player->setJoinedAt($now);
        $this->playerMapper->insert($player);

        return $this->buildState($session, $userId);
    }

    /**
     * SESS-02: Join an existing session via code.
     */
    public function joinSession(string $code, string $userId): array {
        $session = $this->sessionMapper->findByCode($code);
        $players = $this->playerMapper->findBySession($session->getId());

        foreach ($players as $p) {
            if ($p->getUserId() === $userId) {
                return $this->returnToSession($session, $p);
            }
        }

        if ($session->getStatus() !== 'waiting') {
            throw new \RuntimeException('Session is no longer open for joining');
        }
        // Joining by code checked nothing about the pool: anyone who got the code played it.
        $this->assertMayPlayPool($session->getPoolId(), $userId, $session->getCourseId());

        // Check not full (count active, non-removed players)
        $activeCount = 0;
        foreach ($players as $p) {
            if (!$p->getIsRemoved()) {
                $activeCount++;
            }
        }
        if ($activeCount >= $session->getMaxPlayers()) {
            throw new \RuntimeException('Session is full');
        }

        $now = time();
        $slot = count($players); // Next slot

        $player = new GameshowPlayer();
        $player->setSessionId($session->getId());
        $player->setUserId($userId);
        $player->setSlot($slot);
        $player->setDisplayName($this->resolveDisplayName($userId));
        $player->setScore(0);
        $player->setLives(3);
        $player->setIsReady(false);
        $player->setIsRemoved(false);
        $player->setLastPoll($now);
        $player->setJoinedAt($now);

        try {
            $this->playerMapper->insert($player);
        } catch (DbException $e) {
            // Race condition: unique constraint violation means they already joined
            throw new \RuntimeException('You have already joined this session');
        }

        return $this->buildState($session, $userId);
    }

    /**
     * The current state for a participant who joins again (reload, new login).
     *
     * A player the others already timed out comes back in sprint, where the missed questions
     * cost only points; in elimination they would have sat out the questions that cost everyone
     * else a life.
     */
    private function returnToSession(GameshowSession $session, GameshowPlayer $me): array {
        $userId = $me->getUserId();
        if (in_array($session->getStatus(), ['waiting', 'active'], true)) {
            $this->assertMayPlayPool($session->getPoolId(), $userId, $session->getCourseId(), false);
        }

        if ($session->getStatus() === 'active' && $me->getIsRemoved()) {
            if ($session->getMode() === 'elimination') {
                throw new \RuntimeException('You have been removed from this session');
            }
            $me->setIsRemoved(false);
            $me->setLastPoll(time());
            $this->playerMapper->update($me);
        }

        return $this->getState($session->getCode(), $userId);
    }

    /**
     * SESS-04: Set player ready; auto-start when all ready.
     */
    public function setReady(string $code, string $userId, ?string $lang = null): array {
        $session = $this->sessionMapper->findByCode($code);

        if ($session->getStatus() !== 'waiting') {
            throw new \RuntimeException('Session is not in waiting state');
        }
        $this->assertMayPlayPool($session->getPoolId(), $userId, $session->getCourseId(), false);

        $player = $this->playerMapper->findBySessionAndUser($session->getId(), $userId);
        $player->setIsReady(true);
        $this->playerMapper->update($player);

        // Check if all non-removed players are ready AND count >= minPlayers
        $players = $this->playerMapper->findBySession($session->getId());
        $activePlayers = [];
        $allReady = true;
        foreach ($players as $p) {
            if (!$p->getIsRemoved()) {
                $activePlayers[] = $p;
                if (!$p->getIsReady()) {
                    $allReady = false;
                }
            }
        }

        if ($allReady && count($activePlayers) >= $session->getMinPlayers()) {
            if ($session->getMode() === 'elimination') {
                $this->applySuddenDeathIfNeeded($activePlayers);
            }
            $session->setStatus('active');
            $session->setStartedAt(time());
            $session->setQuestionStartedAt(intval(microtime(true) * 1000));

            $session = $this->sessionMapper->update($session);
        }

        return $this->buildState($session, $userId, $lang);
    }

    /**
     * SESS-03: List open sessions for a course.
     */
    public function getCourseLobby(int $courseId, string $userId): array {
        // Verify user is member of course (throws if not)
        $this->courseService->findById($courseId, $userId);

        $sessions = $this->sessionMapper->findOpenByCourse($courseId);
        $result = [];
        foreach ($sessions as $session) {
            $players = $this->playerMapper->findBySession($session->getId());
            $activeCount = 0;
            $creatorName = '';
            foreach ($players as $p) {
                if (!$p->getIsRemoved()) {
                    $activeCount++;
                }
                if ($p->getSlot() === 0) {
                    $creatorName = $p->getDisplayName();
                }
            }
            $result[] = [
                'code' => $session->getCode(),
                'mode' => $session->getMode(),
                'max_players' => $session->getMaxPlayers(),
                'player_count' => $activeCount,
                'creator_display_name' => $creatorName,
            ];
        }

        return $result;
    }

    /**
     * SESS-05, SESS-06: Get full session state, update poll timestamp.
     */
    public function getState(string $code, string $userId, ?string $lang = null): array {
        $session = $this->sessionMapper->findByCode($code);
        $players = $this->playerMapper->findBySession($session->getId());

        // AUDIT MED-05: verify participation BEFORE any stale/expired handling. Previously the
        // expired-session early return ran first and leaked buildState() (player ids, display
        // names, scores) to non-participants — and let an outsider force-expire a stale session.
        // Mirror DuelService::getState, which asserts participation first.
        $me = null;
        foreach ($players as $p) {
            if ($p->getUserId() === $userId) {
                $me = $p;
                break;
            }
        }
        if ($me === null) {
            throw new \RuntimeException('You are not a participant in this session');
        }
        // An active game serves the current question. Refused before the poll is recorded, so a
        // player who may not play on (exam, lost access) times out and is removed by the others'
        // polls. A finished game stays readable.
        if ($session->getStatus() === 'active') {
            $this->assertMayPlayPool($session->getPoolId(), $userId, $session->getCourseId(), false);
        }
        // Still in the game although away longer than the timeout: nobody polled in between, so
        // everyone was away (two accounts in one browser, a lost connection). The others get a
        // fresh timeout instead of being removed by the first one back.
        $now = time();
        $away = $me->getLastPoll() === null ? 0 : $now - (int)$me->getLastPoll();
        if ($session->getStatus() === 'active' && !$me->getIsRemoved()
            && $away > self::TIMEOUT_SECONDS && $away <= self::STALE_SESSION_TIMEOUT) {
            foreach ($players as $p) {
                if ($p !== $me && !$p->getIsRemoved()) {
                    $p->setLastPoll($now);
                    $this->playerMapper->update($p);
                }
            }
        }
        // Update lastPoll for the current user (also keeps the session alive).
        $me->setLastPoll($now);
        $this->playerMapper->update($me);

        // Check for completely abandoned session (all players inactive for 5+ minutes)
        $session = $this->checkStaleSession($session, $players);
        if ($session->getStatus() === 'expired') {
            // Re-fetch players for accurate state (participation already confirmed above).
            $players = $this->playerMapper->findBySession($session->getId());
            return $this->buildState($session, $userId, $lang);
        }

        // Check for timed-out players
        $this->checkTimeouts($session, $players, $userId);

        // A question nobody can answer any more (time is up, or the last missing player was
        // removed) moves on here, so the SSE stream and the GET poll both unblock the game.
        $session = $this->resolveQuestionIfDone($session, $session->getCurrentQuestionIndex());

        return $this->buildState($session, $userId, $lang);
    }

    /**
     * Submit an answer for the current question.
     *
     * $answeredAt (the client's Date.now()) is not used for scoring: questionStartedAt is server
     * time, and a client clock that runs behind (or a forged value) turned the sprint time bonus
     * and the fastest-first order into whatever the client sent. The server receipt time is stored.
     */
    public function submitAnswer(string $code, string $userId, int $answerId, int $answeredAt, ?string $lang = null): array {
        $session = $this->sessionMapper->findByCode($code);

        if ($session->getStatus() !== 'active') {
            throw new \RuntimeException('Session is not active');
        }

        // Verify player is participant and not removed
        $player = $this->playerMapper->findBySessionAndUser($session->getId(), $userId);
        if ($player->getIsRemoved()) {
            throw new \RuntimeException('You have been removed from this session');
        }
        if ($session->getMode() === 'elimination' && $player->getLives() <= 0) {
            throw new \RuntimeException('You have been eliminated from this session');
        }
        // The reply carries the correct answer id and the score (also past the deadline); checked
        // on every answer, as the exam or the loss of access can come after the game started.
        $this->assertMayPlayPool($session->getPoolId(), $userId, $session->getCourseId(), false);

        // Sessions left over from the removed board-game modes cannot be played any more.
        if (!$this->isTimedQuestionMode($session)) {
            throw new \RuntimeException('This game mode is no longer supported');
        }

        $questionIndex = $session->getCurrentQuestionIndex();
        $questionIds = json_decode($session->getQuestionIds(), true) ?? [];

        if ($questionIndex >= count($questionIds)) {
            throw new \RuntimeException('No more questions');
        }

        $questionId = (int)$questionIds[$questionIndex];

        // During the reveal the session already points at the next question. An answer sent
        // then (a modified client, a raw POST) would be stored at the start: elapsed 0, rank 1
        // and the full time bonus after seconds of extra reading time (audit #160).
        if (!$this->hasQuestionStarted($session)) {
            throw new \RuntimeException('Question has not started yet');
        }

        // Check if player already answered this question
        $existingAnswers = $this->answerMapper->findBySessionAndQuestion($session->getId(), $questionIndex);
        foreach ($existingAnswers as $existing) {
            if ($existing->getPlayerUid() === $userId) {
                throw new \RuntimeException('You already answered this question');
            }
        }

        // Sprint/elimination: past the deadline the answer is not recorded; the question is
        // resolved with this player counted as wrong (storing it would also file it under
        // whatever question the session moves to next). The reply looks like a wrong answer.
        if ($this->isTimedQuestionMode($session) && $this->isQuestionDeadlinePassed($session)) {
            $session = $this->resolveQuestionIfDone($session, $questionIndex);
            $state = $this->buildState($session, $userId, $lang);
            $state['correct_answer_id'] = $this->questionService->getCorrectAnswerIdForGame($questionId);
            $state['my_answer_correct'] = false;
            return $state;
        }

        // Validate answer server-side — it must belong to the question being played
        $qb = $this->db->getQueryBuilder();
        $qb->select('is_correct')
           ->from('learning_answers')
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($answerId, IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)));
        $res = $qb->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();
        if ($row === false) {
            throw new \RuntimeException('Invalid answer');
        }
        $isCorrect = QuestionService::isSingleAnswerExactlyCorrect($this->db, $questionId, $answerId, (bool)$row['is_correct']);

        // Insert answer record
        $answer = new GameshowAnswer();
        $answer->setSessionId($session->getId());
        $answer->setQuestionIndex($questionIndex);
        $answer->setPlayerUid($userId);
        $answer->setAnswerId($answerId);
        $answer->setIsCorrect($isCorrect);
        // The next question starts only after the reveal (REVEAL_MS); an answer inside the
        // tolerance before that (clock-offset jitter) counts as given at the start.
        $answer->setAnsweredAt(max(intval(microtime(true) * 1000), (int)($session->getQuestionStartedAt() ?? 0)));
        $answer->setPointsEarned(0); // Scoring handled by mode-specific logic in Phase 9/10
        $this->answerMapper->insert($answer);

        // Determine correct answer ID for feedback
        $correctAnswerId = $this->questionService->getCorrectAnswerIdForGame($questionId);

        // Moves on once every active player has answered
        $session = $this->resolveQuestionIfDone($session, $questionIndex);

        $state = $this->buildState($session, $userId, $lang);
        $state['correct_answer_id'] = $correctAnswerId;
        $state['my_answer_correct'] = $isCorrect;
        return $state;
    }

    private function isTimedQuestionMode(GameshowSession $session): bool {
        return in_array($session->getMode(), ['sprint', 'elimination'], true);
    }

    /** True once the current question may be read and answered (see EARLY_START_TOLERANCE_MS). */
    private function hasQuestionStarted(GameshowSession $session): bool {
        $startedAt = $session->getQuestionStartedAt();
        if ($startedAt === null) {
            return true;
        }
        return intval(microtime(true) * 1000) >= (int)$startedAt - self::EARLY_START_TOLERANCE_MS;
    }

    private function isQuestionDeadlinePassed(GameshowSession $session): bool {
        $startedAt = $session->getQuestionStartedAt();
        if ($startedAt === null) {
            return false;
        }
        return intval(microtime(true) * 1000) > (int)$startedAt + self::ANSWER_TIME_MS + self::ANSWER_GRACE_MS;
    }

    /**
     * Sprint/elimination: score question $questionIndex and move on once every active player has
     * answered it, or once the answer time plus grace is over. Players who have not answered by
     * then are recorded with a wrong answer (no answer id, 0 points; in elimination it costs a
     * life like any wrong answer).
     *
     * Every poll and every answer may get here at the same time; only the request that wins
     * claimAdvance (a compare-and-swap on the question index) records, scores and finishes, the
     * others get the session as the winner left it. Claim, missed answers, scoring and the final
     * session update share one transaction, so no other poll sees the new index before the
     * scores, lives and finish that belong to it; a competing claim waits on the row lock and
     * then matches nothing. Any failure rolls the whole resolution back (on PostgreSQL a caught
     * statement error would turn the COMMIT into a silent rollback), and the next poll retries.
     */
    private function resolveQuestionIfDone(GameshowSession $session, int $questionIndex): GameshowSession {
        if ($session->getStatus() !== 'active' || !$this->isTimedQuestionMode($session)
            || $session->getCurrentQuestionIndex() !== $questionIndex) {
            return $session;
        }

        $players = $this->playerMapper->findBySession($session->getId());
        $activePlayers = $this->getActiveGameplayPlayers($session, $players);
        if ($activePlayers === []) {
            return $session;
        }

        $answeredUserIds = [];
        foreach ($this->answerMapper->findBySessionAndQuestion($session->getId(), $questionIndex) as $a) {
            $answeredUserIds[$a->getPlayerUid()] = true;
        }
        $missing = array_values(array_filter(
            $activePlayers,
            fn (GameshowPlayer $p): bool => !isset($answeredUserIds[$p->getUserId()])
        ));

        if ($missing !== [] && !$this->isQuestionDeadlinePassed($session)) {
            return $session;
        }

        $previousStartedAt = $session->getQuestionStartedAt();
        $nowMs = intval(microtime(true) * 1000);
        $nextStartedAt = $nowMs + self::REVEAL_MS;
        $sessionId = $session->getId();
        $finished = false;

        $this->db->beginTransaction();
        try {
            if (!$this->sessionMapper->claimAdvance($sessionId, $questionIndex, $nextStartedAt)) {
                $this->db->commit();
                return $this->sessionMapper->findById($sessionId);
            }

            foreach ($missing as $player) {
                $miss = new GameshowAnswer();
                $miss->setSessionId($sessionId);
                $miss->setQuestionIndex($questionIndex);
                $miss->setPlayerUid($player->getUserId());
                $miss->setAnswerId(null);
                $miss->setIsCorrect(false);
                $miss->setAnsweredAt($nowMs);
                $miss->setPointsEarned(0);
                $this->answerMapper->insert($miss);
            }

            // Scoring reads the start time of the question being scored, still on $session.
            if ($session->getMode() === 'sprint') {
                $this->sprintScoring($session, $questionIndex);
            } else {
                $activePlayers = $this->eliminationScoring($session, $questionIndex);
            }

            $nextIndex = $questionIndex + 1;
            $finished = ($session->getMode() === 'elimination' && count($activePlayers) <= 1)
                || $nextIndex >= $session->getNumQuestions();
            if ($finished) {
                // The claim already moved the index on; a finished game keeps its last question.
                $session = $this->sessionMapper->findById($sessionId);
                $session->setCurrentQuestionIndex($questionIndex);
                $session->setQuestionStartedAt($previousStartedAt);
                $session->setStatus('finished');
            } else {
                $session->setCurrentQuestionIndex($nextIndex);
                $session->setQuestionStartedAt($nextStartedAt);
            }
            $this->sessionMapper->update($session);
            $this->db->commit();
        } catch (\OCP\DB\Exception $e) {
            $this->db->rollBack();
            if ($e->getReason() !== \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            // A real answer landed in the same moment; the next poll resolves with it.
            return $this->sessionMapper->findById($sessionId);
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        if ($finished) {
            // After the commit: XP swallows its own errors, which must not happen inside the transaction.
            $this->awardGameshowXp($session);
        }

        return $session;
    }

    /**
     * Check for timed-out players and expire session if needed.
     */
    private function checkTimeouts(GameshowSession $session, array &$players, string $currentUserId): void {
        // Only check timeouts during active games, not while waiting in lobby
        if ($session->getStatus() !== 'active') {
            return;
        }

        $cutoff = time() - self::TIMEOUT_SECONDS;
        $activeCount = 0;

        foreach ($players as $player) {
            if ($player->getIsRemoved()) {
                continue;
            }

            // Don't timeout the current user (they're actively polling)
            if ($player->getUserId() === $currentUserId) {
                $activeCount++;
                continue;
            }

            $lastPoll = $player->getLastPoll();
            // Only timeout if they polled at least once and then stopped
            if ($lastPoll !== null && $lastPoll < $cutoff) {
                $player->setIsRemoved(true);
                $this->playerMapper->update($player);
                $this->logger->info('GameshowService: Player ' . $player->getUserId() . ' timed out from session ' . $session->getCode());
            } else {
                $activeCount++;
            }
        }

        // Only expire if we drop below minimum during active game
        if ($activeCount < $session->getMinPlayers()) {
            $session->setStatus('expired');
            $this->sessionMapper->update($session);
        }
    }

    /**
     * Check if all active players have been inactive for STALE_SESSION_TIMEOUT and expire if so.
     *
     * @param GameshowPlayer[] $players
     */
    private function checkStaleSession(GameshowSession $session, array $players): GameshowSession {
        // Only check active sessions
        if ($session->getStatus() !== 'active') {
            return $session;
        }

        $cutoff = time() - self::STALE_SESSION_TIMEOUT;
        $hasRecentActivity = false;

        foreach ($players as $player) {
            if ($player->getIsRemoved()) {
                continue;
            }
            $lastPoll = $player->getLastPoll();
            // If any active player polled recently, session is not stale
            if ($lastPoll !== null && $lastPoll >= $cutoff) {
                $hasRecentActivity = true;
                break;
            }
        }

        if (!$hasRecentActivity) {
            // Check that at least one player has polled ever (avoid expiring brand-new sessions)
            $anyPolled = false;
            foreach ($players as $player) {
                if (!$player->getIsRemoved() && $player->getLastPoll() !== null) {
                    $anyPolled = true;
                    break;
                }
            }

            if ($anyPolled) {
                $session->setStatus('expired');
                $session = $this->sessionMapper->update($session);
                $this->logger->info('GameshowService: Session ' . $session->getCode() . ' expired due to all-player inactivity');
            }
        }

        return $session;
    }

    /**
     * Build full state response for a session.
     */
    private function buildState(GameshowSession $session, string $userId, ?string $lang = null): array {
        $players = $this->playerMapper->findBySession($session->getId());
        $questionIds = json_decode($session->getQuestionIds(), true) ?? [];
        $currentIndex = $session->getCurrentQuestionIndex();
        $status = $session->getStatus();
        $contentLanguage = $this->resolveContentLanguage($userId, $lang);
        $activeGameplayPlayers = $this->getActiveGameplayPlayers($session, $players);
        $activePlayerCount = count($activeGameplayPlayers);
        $winner = $session->getMode() === 'elimination' && $activePlayerCount === 1 ? reset($activeGameplayPlayers) : null;

        // Build players array
        $mySlot = null;
        $playerData = [];

        // Check which players have answered current question
        $answeredPlayers = [];
        if ($status === 'active' && $currentIndex < count($questionIds)) {
            $answersForQuestion = $this->answerMapper->findBySessionAndQuestion($session->getId(), $currentIndex);
            foreach ($answersForQuestion as $a) {
                $answeredPlayers[$a->getPlayerUid()] = true;
            }
        }

        foreach ($players as $p) {
            if ($p->getUserId() === $userId) {
                $mySlot = $p->getSlot();
            }
            $isEliminated = $session->getMode() === 'elimination' && !$p->getIsRemoved() && $p->getLives() <= 0;
            $playerData[] = [
                'user_id' => $p->getUserId(),
                'display_name' => $p->getDisplayName(),
                'slot' => $p->getSlot(),
                'score' => $p->getScore(),
                'lives' => $p->getLives(),
                'is_eliminated' => $isEliminated,
                'is_ready' => (bool)$p->getIsReady(),
                'is_removed' => (bool)$p->getIsRemoved(),
                'answered' => isset($answeredPlayers[$p->getUserId()]),
            ];
        }

        // Load current question (only when active, and not before it starts: during the reveal
        // the index already points at the next question, which nobody may read yet — audit #160).
        // The client waits for question_started_at by server_now_ms and gets the question with
        // the state that is pushed shortly before the start.
        $currentQuestion = null;
        if ($status === 'active' && $currentIndex < count($questionIds) && $this->hasQuestionStarted($session)) {
            $questionId = (int)$questionIds[$currentIndex];
            $currentQuestion = $this->questionService->loadQuestionForGame($questionId, $contentLanguage);
        }

        return [
            'id' => $session->getId(),
            'code' => $session->getCode(),
            'status' => $status,
            'mode' => $session->getMode(),
            'max_players' => $session->getMaxPlayers(),
            'min_players' => $session->getMinPlayers(),
            'players' => $playerData,
            'active_player_count' => $activePlayerCount,
            'sudden_death' => $session->getMode() === 'elimination' && $activePlayerCount === 2,
            'current_question_index' => $currentIndex,
            'total_questions' => $session->getNumQuestions(),
            'current_question' => $currentQuestion,
            'my_slot' => $mySlot,
            'question_started_at' => $session->getQuestionStartedAt(),
            // Lets the client measure its clock offset; question_started_at is server time (audit #160).
            'server_now_ms' => intval(microtime(true) * 1000),
            'winner_user_id' => $winner instanceof GameshowPlayer ? $winner->getUserId() : null,
        ];
    }

    // ---------- Scoring ----------

    /**
     * Sprint scoring: 500 + time bonus for fastest correct, tiered 300/200/100 for subsequent.
     * Wrong answers earn 0 points.
     */
    private function sprintScoring(GameshowSession $session, int $questionIndex): void {
        $answers = $this->answerMapper->findBySessionAndQuestion($session->getId(), $questionIndex);
        $questionStartedAt = $session->getQuestionStartedAt();

        // Separate correct answers, sort by answeredAt ASC (fastest first)
        $correctAnswers = [];
        foreach ($answers as $answer) {
            if ($answer->getIsCorrect()) {
                $correctAnswers[] = $answer;
            }
        }
        usort($correctAnswers, function ($a, $b) {
            return ($a->getAnsweredAt() ?? 0) - ($b->getAnsweredAt() ?? 0);
        });

        // Tiered base points: 1st=500, 2nd=300, 3rd=200, 4th+=100
        $tierPoints = [500, 300, 200, 100];

        foreach ($correctAnswers as $rank => $answer) {
            $base = $tierPoints[min($rank, count($tierPoints) - 1)];

            // Time bonus for first place: max 500 bonus points, linear decay over 15s
            $bonus = 0;
            if ($rank === 0 && $questionStartedAt !== null) {
                $elapsed = ($answer->getAnsweredAt() ?? 0) - $questionStartedAt;
                $bonus = (int)min(500, max(0, (15000 - $elapsed) / 15000 * 500));
            }

            $points = $base + $bonus;
            $answer->setPointsEarned($points);
            $this->answerMapper->update($answer);
        }

        // Update player scores (sum of all their points across all questions)
        $allAnswers = $this->answerMapper->findBySession($session->getId());
        $playerPoints = [];
        foreach ($allAnswers as $a) {
            $uid = $a->getPlayerUid();
            $playerPoints[$uid] = ($playerPoints[$uid] ?? 0) + $a->getPointsEarned();
        }

        $players = $this->playerMapper->findBySession($session->getId());
        foreach ($players as $player) {
            if (isset($playerPoints[$player->getUserId()])) {
                $player->setScore($playerPoints[$player->getUserId()]);
                $this->playerMapper->update($player);
            }
        }
    }

    /**
     * Elimination scoring: wrong answers cost one life. When only one active player remains, the session ends.
     *
     * @return GameshowPlayer[] Remaining active players after scoring
     */
    private function eliminationScoring(GameshowSession $session, int $questionIndex): array {
        $answers = $this->answerMapper->findBySessionAndQuestion($session->getId(), $questionIndex);
        $players = $this->playerMapper->findBySession($session->getId());

        $this->applySuddenDeathIfNeeded($players);
        $players = $this->playerMapper->findBySession($session->getId());

        $answersByUser = [];
        foreach ($answers as $answer) {
            $answersByUser[$answer->getPlayerUid()] = $answer;
        }

        foreach ($this->getActiveGameplayPlayers($session, $players) as $player) {
            $answer = $answersByUser[$player->getUserId()] ?? null;
            if ($answer !== null && !$answer->getIsCorrect()) {
                $nextLives = max(0, $player->getLives() - 1);
                $player->setLives($nextLives);
                $this->playerMapper->update($player);
            }
        }

        $updatedPlayers = $this->playerMapper->findBySession($session->getId());
        $remainingPlayers = $this->getActiveGameplayPlayers($session, $updatedPlayers);

        if (count($remainingPlayers) === 2) {
            $this->applySuddenDeathIfNeeded($updatedPlayers);
            $updatedPlayers = $this->playerMapper->findBySession($session->getId());
            $remainingPlayers = $this->getActiveGameplayPlayers($session, $updatedPlayers);
        }

        return $remainingPlayers;
    }

    /**
     * INTG-04: Get finished gameshow sessions for a user.
     *
     * @return array[] List of past sessions with scores and winner info
     */
    public function getHistory(string $userId, int $limit = 20): array {
        $sessions = $this->sessionMapper->findFinishedByUser($userId, $limit);
        $result = [];

        foreach ($sessions as $session) {
            $players = $this->playerMapper->findBySession($session->getId());

            $myScore = 0;
            $highestScore = 0;
            $winner = null;
            $playerData = [];
            $isElimination = $session->getMode() === 'elimination';

            foreach ($players as $p) {
                $pData = [
                    'user_id' => $p->getUserId(),
                    'display_name' => $p->getDisplayName(),
                    'score' => $p->getScore(),
                    'is_removed' => (bool)$p->getIsRemoved(),
                ];
                $playerData[] = $pData;

                if ($p->getUserId() === $userId) {
                    $myScore = $p->getScore();
                }

                if (!$isElimination && !$p->getIsRemoved() && $p->getScore() > $highestScore) {
                    $highestScore = $p->getScore();
                    $winner = $p->getDisplayName();
                }
            }

            // Elimination only takes lives and never scores (every score is 0), so the winner is
            // the last player standing, as in buildState (audit #159).
            if ($isElimination) {
                $survivors = $this->getActiveGameplayPlayers($session, $players);
                $winner = count($survivors) === 1 ? $survivors[0]->getDisplayName() : null;
            }

            $result[] = [
                'id' => $session->getId(),
                'code' => $session->getCode(),
                'mode' => $session->getMode(),
                'created_at' => $session->getCreatedAt(),
                'total_questions' => $session->getNumQuestions(),
                'players' => $playerData,
                'my_score' => $myScore,
                'winner' => $winner,
            ];
        }

        return $result;
    }

    // ---------- XP Integration ----------

    /**
     * Award XP to all active players when a gameshow session finishes.
     * Each player receives XP proportional to their correct answers.
     */
    private function awardGameshowXp(GameshowSession $session): void {
        $players = $this->playerMapper->findBySession($session->getId());
        $allAnswers = $this->answerMapper->findBySession($session->getId());

        // Count correct answers per player
        $correctCounts = [];
        foreach ($allAnswers as $answer) {
            if ($answer->getIsCorrect()) {
                $uid = $answer->getPlayerUid();
                $correctCounts[$uid] = ($correctCounts[$uid] ?? 0) + 1;
            }
        }

        foreach ($players as $player) {
            if ($player->getIsRemoved()) {
                continue;
            }

            try {
                $correctCount = $correctCounts[$player->getUserId()] ?? 0;
                $sessionData = [
                    'total_questions' => $session->getNumQuestions(),
                    'mode' => 'training',
                    'correct_answers' => $correctCount,
                ];

                $streak = $this->streakService->getStreak($player->getUserId(), true);
                $xp = $this->xpService->calculateSessionXp($sessionData, $streak['current_streak']);
                $this->xpService->incrementSessionXp($player->getUserId(), $xp, $streak['current_streak']);

                $this->logger->info('GameshowService: Awarded ' . $xp . ' XP to ' . $player->getUserId() . ' for session ' . $session->getCode());
            } catch (\Exception $e) {
                $this->logger->warning('GameshowService: Failed to award XP to ' . $player->getUserId() . ': ' . $e->getMessage());
            }
        }
    }

    // ---------- Private helpers ----------

    /**
     * @param GameshowPlayer[] $players
     * @return GameshowPlayer[]
     */
    private function getActiveGameplayPlayers(GameshowSession $session, array $players): array {
        return array_values(array_filter($players, function (GameshowPlayer $player) use ($session): bool {
            if ($player->getIsRemoved()) {
                return false;
            }

            if ($session->getMode() === 'elimination') {
                return $player->getLives() > 0;
            }

            return true;
        }));
    }

    /**
     * @param GameshowPlayer[] $players
     */
    private function applySuddenDeathIfNeeded(array $players): void {
        $activePlayers = array_values(array_filter($players, function (GameshowPlayer $player): bool {
            return !$player->getIsRemoved() && $player->getLives() > 0;
        }));

        if (count($activePlayers) !== 2) {
            return;
        }

        foreach ($activePlayers as $player) {
            if ($player->getLives() !== 1) {
                $player->setLives(1);
                $this->playerMapper->update($player);
            }
        }
    }

    /**
     * Whether $userId may play on $poolId now: access to the pool, the lock of pools behind
     * outstanding required pools (as on a start without course id; a course game was checked by
     * resolveCoursePoolContext() when it was drawn), and no running graded exam on the pool.
     *
     * A live game is an answer key: every answer comes back with the correct answer id, and the
     * score moves with each correct answer. Hiding only the answer id would leave the score, so a
     * player with a running exam on the pool does not play there until the exam is over; the bot
     * modes' checkAnswer() refuses the same way.
     *
     * The required-pool lock is checked where a player enters a game (start, join, invite,
     * rematch). $withRequiredPools is false once the game runs (ready, state poll, answer): a
     * league duel is started for the players, and the poll runs every second or two.
     */
    private function assertMayPlayPool(?int $poolId, string $userId, ?int $courseId, bool $withRequiredPools = true): void {
        if ($poolId === null) {
            return;
        }
        if (!$this->questionService->hasPoolAccess($poolId, $userId)) {
            throw new \RuntimeException('Pool not found or no access');
        }
        // Without a course id resolveCoursePoolContext() is skipped, and with it the lock of pools
        // behind outstanding required pools. A pool reachable only through courses keeps that lock.
        if ($withRequiredPools && $courseId === null && !$this->questionService->hasDirectPoolAccess($poolId, $userId)
            && $this->courseService->isPoolLockedByRequiredPools($poolId, $userId)) {
            throw new \RuntimeException('Required pools must be completed first');
        }
        if ($this->questionService->isExamActiveOnPool($poolId, $userId)) {
            throw new \RuntimeException('Not available during active exam');
        }
    }

    private function resolveDisplayName(string $userId): string {
        $user = $this->userManager->get($userId);
        return $user !== null ? $user->getDisplayName() : $userId;
    }

    private function resolveContentLanguage(string $userId, ?string $lang): ?string {
        $requestedLang = $this->translationService->normalizeLang($lang);
        if ($requestedLang !== null) {
            return $requestedLang;
        }

        return $this->translationService->normalizeLang(
            $this->config->getUserValue($userId, 'learning', 'content_language', '')
        );
    }

    private function generateCode(): string {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = bin2hex(random_bytes(3));
            try {
                $this->sessionMapper->findByCode($code);
                // Code already exists, retry
            } catch (DoesNotExistException $e) {
                return $code;
            }
        }
        throw new \RuntimeException('Could not generate unique gameshow code after 10 attempts');
    }

    private function selectQuestions(int $poolId, int $numQuestions, string $userId, ?int $courseId = null): array {
        $allowedQuestionIds = null;
        if ($courseId !== null) {
            $allowedQuestionIds = $this->courseService->resolveCoursePoolContext($courseId, $poolId, $userId)['question_ids'];
            if ($allowedQuestionIds === []) {
                throw new \RuntimeException('No questions available for this course pool filter');
            }
        }

        // Only single-choice questions with exactly one correct answer option: a game takes one
        // click per question and grades it exactly (multi-select, PBQ, CLI and open questions stay
        // out). The type condition is needed as well: an open question has exactly one correct
        // answer row too, its model answer, which would be shown as the only answer button.
        $qb = $this->db->getQueryBuilder();
        $qb->select('q.id')
           ->from('learning_questions', 'q')
           ->innerJoin('q', 'learning_answers', 'a', $qb->expr()->andX(
               $qb->expr()->eq('a.question_id', 'q.id'),
               $qb->expr()->eq('a.is_correct', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)),
           ))
           ->where($qb->expr()->eq('q.pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));

        if (is_array($allowedQuestionIds)) {
            $qb->andWhere($qb->expr()->in('q.id', $qb->createNamedParameter($allowedQuestionIds, IQueryBuilder::PARAM_INT_ARRAY)));
        }
        // 'true_false' is the old name of 'single' (QuestionService::TYPE_ALIASES); NULL counts as single.
        $qb->andWhere($qb->expr()->orX(
            $qb->expr()->in('q.question_type', $qb->createNamedParameter(['single', 'true_false'], IQueryBuilder::PARAM_STR_ARRAY)),
            $qb->expr()->isNull('q.question_type'),
        ));

        $qb->groupBy('q.id')
           ->having($qb->expr()->eq($qb->func()->count('a.id'), $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $allIds = [];
        while ($row = $result->fetch()) {
            $allIds[] = (int)$row['id'];
        }
        $result->closeCursor();

        if (empty($allIds)) {
            throw new \RuntimeException('No questions available in this pool');
        }

        shuffle($allIds);
        return array_slice($allIds, 0, $numQuestions);
    }
}
