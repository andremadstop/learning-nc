<?php
declare(strict_types=1);
namespace OCA\Learning\Service;

use OCA\Learning\Db\DuelAnswer;
use OCA\Learning\Db\DuelAnswerMapper;
use OCA\Learning\Db\DuelInvite;
use OCA\Learning\Db\DuelInviteMapper;
use OCA\Learning\Db\DuelSession;
use OCA\Learning\Db\DuelSessionMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

class DuelService {
    private DuelSessionMapper $sessionMapper;
    private DuelAnswerMapper $answerMapper;
    private DuelInviteMapper $inviteMapper;
    private IDBConnection $db;
    private LoggerInterface $logger;
    private LeagueService $leagueService;
    private TranslationService $translationService;
    private IConfig $config;
    private CourseService $courseService;
    private QuestionService $questionService;

    /** Tie-break threshold in milliseconds */
    private const TIE_THRESHOLD_MS = 50;

    /** Inactivity timeout in seconds */
    private const TIMEOUT_SECONDS = 30;

    /** Session with all players inactive for this long is considered abandoned */
    private const STALE_SESSION_TIMEOUT = 300; // 5 minutes

    public function __construct(
        DuelSessionMapper $sessionMapper,
        DuelAnswerMapper $answerMapper,
        DuelInviteMapper $inviteMapper,
        IDBConnection $db,
        LoggerInterface $logger,
        LeagueService $leagueService,
        TranslationService $translationService,
        IConfig $config,
        CourseService $courseService,
        QuestionService $questionService
    ) {
        $this->sessionMapper = $sessionMapper;
        $this->answerMapper = $answerMapper;
        $this->inviteMapper = $inviteMapper;
        $this->db = $db;
        $this->logger = $logger;
        $this->leagueService = $leagueService;
        $this->translationService = $translationService;
        $this->config = $config;
        $this->courseService = $courseService;
        $this->questionService = $questionService;
    }

    // ---------- Public API ----------

    public function createDuel(int $poolId, string $userId, int $numQuestions = 10, ?int $courseId = null): array {
        // Pool access was only ever checked when a courseId was passed, and this endpoint accepts
        // courseId = null. Two cooperating users could therefore start a duel on any pool id and
        // read its questions, answer options and — after answering — the correct answer id.
        // TrainingService has always gated its equivalent path this way.
        $this->assertMayPlayPool($poolId, $userId, $courseId);

        $questionIds = $this->selectQuestions($poolId, $numQuestions, $userId, $courseId);
        if (empty($questionIds)) {
            throw new \RuntimeException('No questions available in this pool');
        }
        $code = $this->generateCode();

        $session = new DuelSession();
        $session->setCode($code);
        $session->setCreatorUid($userId);
        $session->setOpponentUid(null);
        $session->setPoolId($poolId);
        $session->setCourseId($courseId);
        $session->setQuestionIds(json_encode($questionIds));
        $session->setStatus('waiting');
        $session->setCurrentQuestionIndex(0);
        $session->setCreatorScore(0);
        $session->setOpponentScore(0);
        $session->setCreatorReady(false);
        $session->setOpponentReady(false);
        $session->setCreatorLastPoll(null);
        $session->setOpponentLastPoll(null);
        $session->setCreatedAt(time());

        $session = $this->sessionMapper->insert($session);
        return $this->buildState($session, $userId);
    }

    /** @param string $inviteeRef the participant_ref of getInviteCandidates(); a login id is not accepted */
    public function createInvite(?int $poolId, string $userId, string $inviteeRef, int $numQuestions, int $courseId): array {
        $this->courseService->findById($courseId, $userId);
        $inviteeUid = $this->resolveInvitee($courseId, $inviteeRef);
        if ($inviteeUid === $userId) {
            throw new \RuntimeException('You cannot invite yourself');
        }

        $this->assertNoActiveInvite($courseId, $userId, $inviteeUid);

        // Resolve pool: if not specified, pick first available pool in course
        if ($poolId === null) {
            $cpQb = $this->db->getQueryBuilder();
            $cpQb->select('pool_id')->from('learning_course_pools')
                 ->where($cpQb->expr()->eq('course_id', $cpQb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
                 ->setMaxResults(1);
            $cpRes = $cpQb->executeQuery();
            $row = $cpRes->fetch();
            $cpRes->closeCursor();
            if (!$row) {
                throw new \RuntimeException('No pools available in this course');
            }
            $poolId = (int)$row['pool_id'];
        }
        $this->assertNoRunningExam($poolId, $userId);

        $questionIds = $this->selectQuestions($poolId, $numQuestions, $userId, $courseId);
        $code = $this->generateCode();
        $now = time();

        $session = new DuelSession();
        $session->setCode($code);
        $session->setCreatorUid($userId);
        $session->setOpponentUid($inviteeUid);
        $session->setPoolId($poolId);
        $session->setCourseId($courseId);
        $session->setQuestionIds(json_encode($questionIds));
        $session->setStatus('invited');
        $session->setCurrentQuestionIndex(0);
        $session->setCreatorScore(0);
        $session->setOpponentScore(0);
        $session->setCreatorReady(false);
        $session->setOpponentReady(false);
        $session->setCreatorLastPoll(null);
        $session->setOpponentLastPoll(null);
        $session->setCreatedAt($now);
        $session = $this->sessionMapper->insert($session);

        $invite = new DuelInvite();
        $invite->setDuelSessionId((int)$session->getId());
        $invite->setCourseId($courseId);
        $invite->setPoolId($poolId);
        $invite->setInviterUid($userId);
        $invite->setInviteeUid($inviteeUid);
        $invite->setStatus('open');
        $invite->setCreatedAt($now);
        $invite->setUpdatedAt($now);
        $invite->setAcceptedAt(null);
        $invite->setRespondedAt(null);
        $invite = $this->inviteMapper->insert($invite);

        return [
            'invite' => $this->buildInviteCard($invite, $session, $userId),
            'code' => $code,
            'state' => $this->buildState($session, $userId),
        ];
    }

    public function joinDuel(string $code, string $userId): array {
        $session = $this->sessionMapper->findByCode($code);

        if ($this->mayReturn($session, $userId)) {
            // getState() refuses an active duel during an exam or after losing the pool
            return $this->getState($session->getCode(), $userId);
        }
        if ($session->getStatus() === 'invited' && $session->getOpponentUid() === $userId) {
            throw new \RuntimeException('Please accept the duel invitation first');
        }
        if ($session->getStatus() !== 'waiting') {
            throw new \RuntimeException('Duel is no longer open for joining');
        }
        if ($session->getOpponentUid() !== null) {
            throw new \RuntimeException('Duel already has an opponent');
        }
        // Joining by code checked nothing about the pool: anyone who got the code played it.
        $this->assertMayPlayPool($session->getPoolId(), $userId, $session->getCourseId());

        $session->setOpponentUid($userId);
        $session->setCreatorReady(true);
        $session->setOpponentReady(true);
        $session->setStatus('active');
        // Reset poll timestamps so the 30s timeout starts fresh for both players
        $session->setCreatorLastPoll(null);
        $session->setOpponentLastPoll(null);
        $session = $this->sessionMapper->update($session);

        return $this->buildState($session, $userId);
    }

    public function setReady(string $code, string $userId, ?string $lang = null): array {
        $session = $this->sessionMapper->findByCode($code);
        $this->assertParticipant($session, $userId);
        if (!in_array($session->getStatus(), ['ready', 'active'], true)) {
            throw new \RuntimeException('Duel is not ready yet');
        }
        $this->assertMayPlayPool($session->getPoolId(), $userId, $session->getCourseId(), false);

        if ($session->getCreatorUid() === $userId) {
            $session->setCreatorReady(true);
        } else {
            $session->setOpponentReady(true);
        }

        // Both ready → activate
        if ($session->getCreatorReady() && $session->getOpponentReady()) {
            $session->setStatus('active');
        }

        $session = $this->sessionMapper->update($session);
        return $this->buildState($session, $userId, $this->resolveContentLanguage($lang, $userId));
    }

    public function getState(string $code, string $userId, ?string $lang = null): array {
        $session = $this->sessionMapper->findByCode($code);
        $this->assertParticipant($session, $userId);
        // An active duel serves the current question. Refused before the poll is recorded, so a
        // player who may not play on (exam, lost access) forfeits after the timeout instead of
        // leaving the opponent waiting. A finished duel stays readable.
        if ($session->getStatus() === 'active') {
            $this->assertMayPlayPool($session->getPoolId(), $userId, $session->getCourseId(), false);
        }
        $contentLanguage = $this->resolveContentLanguage($lang, $userId);

        // Check for completely abandoned session (both players inactive for 5+ minutes)
        $session = $this->checkStaleSession($session);
        if ($session->getStatus() === 'expired') {
            return $this->buildState($session, $userId, $contentLanguage);
        }

        // Update last poll timestamp
        $now = time();
        $isCreator = $session->getCreatorUid() === $userId;
        $myLastPoll = $isCreator ? $session->getCreatorLastPoll() : $session->getOpponentLastPoll();
        if ($isCreator) {
            $session->setCreatorLastPoll($now);
        } else {
            $session->setOpponentLastPoll($now);
        }

        // Check for abandoned opponent
        if (in_array($session->getStatus(), ['ready', 'active'], true)) {
            $cutoff = $now - self::TIMEOUT_SECONDS;
            $otherLastPoll = $isCreator
                ? $session->getOpponentLastPoll()
                : $session->getCreatorLastPoll();

            if ($otherLastPoll !== null && $otherLastPoll < $cutoff
                && $myLastPoll !== null && $myLastPoll < $cutoff) {
                // Both were away (two accounts in one browser, a lost connection): the first one
                // back does not win by forfeit, the other gets a fresh timeout.
                if ($isCreator) {
                    $session->setOpponentLastPoll($now);
                } else {
                    $session->setCreatorLastPoll($now);
                }
            } elseif ($otherLastPoll !== null && $otherLastPoll < $cutoff) {
                // Other player timed out — current player wins by forfeit
                $session->setStatus('expired');
                if ($session->getCreatorUid() === $userId) {
                    // Creator wins — give creator a big score advantage
                    $session->setCreatorScore($session->getCreatorScore() + 100);
                } else {
                    $session->setOpponentScore($session->getOpponentScore() + 100);
                }
                if ($session->getLeagueChallengeId() !== null) {
                    $this->leagueService->recordExpiredDuel($session, $userId);
                }
            }
        }

        $session = $this->sessionMapper->update($session);
        return $this->buildState($session, $userId, $contentLanguage);
    }

    /**
     * Submit an answer for the current question.
     *
     * $answeredAt (the client's Date.now()) is not used: applyScoring compares the two players'
     * times for the speed bonus, and two client clocks are not comparable — a device running
     * behind always counted as faster, and a forged value won every both-correct question
     * (audit #22, #73). The server receipt time is stored instead, as in GameshowService.
     */
    public function submitAnswer(string $code, string $userId, int $answerId, int $answeredAt, ?string $lang = null): array {
        $session = $this->sessionMapper->findByCode($code);
        $this->assertParticipant($session, $userId);
        $contentLanguage = $this->resolveContentLanguage($lang, $userId);

        if ($session->getStatus() !== 'active') {
            throw new \RuntimeException('Duel is not active');
        }
        // The reply carries the correct answer id and the score; checked on every answer, as the
        // exam or the loss of access can come after the duel started.
        $this->assertMayPlayPool($session->getPoolId(), $userId, $session->getCourseId(), false);

        $questionIndex = $session->getCurrentQuestionIndex();
        $questionIds = json_decode($session->getQuestionIds(), true) ?? [];
        $questionId = (int)($questionIds[$questionIndex] ?? 0);

        // Check player hasn't already answered this question
        $existingAnswers = $this->answerMapper->findByDuelAndQuestion($session->getId(), $questionIndex);
        foreach ($existingAnswers as $existing) {
            if ($existing->getPlayerUid() === $userId) {
                throw new \RuntimeException('You already answered this question');
            }
        }

        // Validate answer server-side — it must belong to the question being played
        $qb = $this->db->getQueryBuilder();
        $qb->select('is_correct')->from('learning_answers')
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($answerId, IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)));
        $res = $qb->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();
        if ($row === false) {
            throw new \RuntimeException('Invalid answer');
        }
        $answerCorrect = QuestionService::isSingleAnswerExactlyCorrect($this->db, $questionId, $answerId, (bool)$row['is_correct']);

        // Insert answer
        $answer = new DuelAnswer();
        $answer->setDuelId($session->getId());
        $answer->setQuestionIndex($questionIndex);
        $answer->setPlayerUid($userId);
        $answer->setAnswerCorrect($answerCorrect);
        $answer->setAnsweredAt(intval(microtime(true) * 1000));
        $answer->setPointsEarned(0);
        $this->answerMapper->insert($answer);

        // Determine correct answer ID for this question (for feedback display)
        $correctAnswerId = $this->questionService->getCorrectAnswerIdForGame($questionId);

        // Check if both have answered
        $answers = $this->answerMapper->findByDuelAndQuestion($session->getId(), $questionIndex);
        if (count($answers) === 2) {
            $session = $this->applyScoring($session, $answers);
        }

        $state = $this->buildState($session, $userId, $contentLanguage);
        $state['correct_answer_id'] = $correctAnswerId;
        $state['my_answer_correct'] = $answerCorrect;
        return $state;
    }

    public function rematch(string $code, string $userId): array {
        $session = $this->sessionMapper->findByCode($code);
        $this->assertParticipant($session, $userId);

        if (!in_array($session->getStatus(), ['finished', 'expired'], true)) {
            throw new \RuntimeException('Duel must be finished or expired to request a rematch');
        }
        // A rematch draws new questions from the pool and starts at once: the same checks as a
        // new duel, for the player asking now (the pool may be closed to them since the last one).
        $this->assertMayPlayPool($session->getPoolId(), $userId, $session->getCourseId());
        // Before the existing-rematch shortcut: joining one would wait forever as well.
        $this->assertOtherPlayerAvailable(
            $session->getPoolId(),
            $session->getCreatorUid() === $userId ? $session->getOpponentUid() : $session->getCreatorUid()
        );

        // If a rematch already exists (other player requested first), return it
        $existingCode = $this->findPendingRematch($session);
        if ($existingCode !== null) {
            $existingSession = $this->sessionMapper->findByCode($existingCode);
            return ['new_code' => $existingCode] + $this->buildState($existingSession, $userId);
        }

        $oldCount = count(json_decode($session->getQuestionIds(), true) ?: []) ?: 10;
        $newQuestionIds = $this->selectQuestions($session->getPoolId(), $oldCount, $userId, $session->getCourseId());
        $newCode = $this->generateCode();

        $newSession = new DuelSession();
        $newSession->setCode($newCode);
        $newSession->setCreatorUid($session->getCreatorUid());
        $newSession->setOpponentUid($session->getOpponentUid());
        $newSession->setPoolId($session->getPoolId());
        $newSession->setCourseId($session->getCourseId());
        $newSession->setQuestionIds(json_encode($newQuestionIds));
        $newSession->setStatus('active');   // Both already agreed — skip lobby
        $newSession->setCurrentQuestionIndex(0);
        $newSession->setCreatorScore(0);
        $newSession->setOpponentScore(0);
        $newSession->setCreatorReady(true);
        $newSession->setOpponentReady(true);
        $newSession->setCreatorLastPoll(null);
        $newSession->setOpponentLastPoll(null);
        $newSession->setCreatedAt(time());

        $newSession = $this->sessionMapper->insert($newSession);
        return ['new_code' => $newCode] + $this->buildState($newSession, $userId);
    }

    public function listInvites(string $userId): array {
        $invites = $this->inviteMapper->findActiveForUser($userId);
        $incoming = [];
        $outgoing = [];

        foreach ($invites as $invite) {
            $session = $this->sessionMapper->findById((int)$invite->getDuelSessionId());
            if (!$this->shouldExposeInvite($invite, $session)) {
                continue;
            }

            $card = $this->buildInviteCard($invite, $session, $userId);
            if ($card['direction'] === 'incoming') {
                $incoming[] = $card;
            } else {
                $outgoing[] = $card;
            }
        }

        return [
            'incoming' => $incoming,
            'outgoing' => $outgoing,
        ];
    }

    public function acceptInvite(int $inviteId, string $userId): array {
        $invite = $this->inviteMapper->findById($inviteId);
        if ($invite->getInviteeUid() !== $userId) {
            throw new \RuntimeException('Only the invited learner can accept this duel');
        }
        if ($invite->getStatus() !== 'open') {
            throw new \RuntimeException('This duel invite is no longer open');
        }

        $session = $this->sessionMapper->findById((int)$invite->getDuelSessionId());
        $this->assertMayPlayPool($session->getPoolId(), $userId, $session->getCourseId());
        $this->assertOtherPlayerAvailable($session->getPoolId(), $invite->getInviterUid());
        if ($session->getStatus() === 'invited') {
            $session->setCreatorReady(true);
            $session->setOpponentReady(true);
            $session->setStatus('active');
            // Reset poll timestamps so the 30s timeout starts fresh for both players
            $session->setCreatorLastPoll(null);
            $session->setOpponentLastPoll(null);
            $session = $this->sessionMapper->update($session);
        }

        $now = time();
        $invite->setStatus('accepted');
        $invite->setAcceptedAt($now);
        $invite->setRespondedAt($now);
        $invite->setUpdatedAt($now);
        $invite = $this->inviteMapper->update($invite);

        return [
            'invite' => $this->buildInviteCard($invite, $session, $userId),
            'state' => $this->buildState($session, $userId),
        ];
    }

    public function declineInvite(int $inviteId, string $userId): array {
        $invite = $this->inviteMapper->findById($inviteId);
        if ($invite->getInviteeUid() !== $userId) {
            throw new \RuntimeException('Only the invited learner can decline this duel');
        }
        if ($invite->getStatus() !== 'open') {
            throw new \RuntimeException('This duel invite is no longer open');
        }

        $session = $this->sessionMapper->findById((int)$invite->getDuelSessionId());
        $session->setStatus('declined');
        $this->sessionMapper->update($session);

        $now = time();
        $invite->setStatus('declined');
        $invite->setRespondedAt($now);
        $invite->setUpdatedAt($now);
        $invite = $this->inviteMapper->update($invite);

        return ['ok' => true, 'invite_id' => $invite->getId()];
    }

    public function cancelInvite(int $inviteId, string $userId): array {
        $invite = $this->inviteMapper->findById($inviteId);
        if ($invite->getInviterUid() !== $userId) {
            throw new \RuntimeException('Only the inviter can cancel this duel');
        }
        if ($invite->getStatus() !== 'open') {
            throw new \RuntimeException('This duel invite can no longer be cancelled');
        }

        $session = $this->sessionMapper->findById((int)$invite->getDuelSessionId());
        $session->setStatus('canceled');
        $this->sessionMapper->update($session);

        $now = time();
        $invite->setStatus('canceled');
        $invite->setRespondedAt($now);
        $invite->setUpdatedAt($now);
        $this->inviteMapper->update($invite);

        return ['ok' => true, 'invite_id' => $invite->getId()];
    }

    public function getInviteCandidates(int $courseId, string $userId): array {
        $this->courseService->findById($courseId, $userId);

        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'user_id')
            ->from('learning_course_members')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('role', $qb->createNamedParameter('student')))
            ->andWhere($qb->expr()->neq('user_id', $qb->createNamedParameter($userId)))
            ->orderBy('user_id', 'ASC');

        $result = $qb->executeQuery();
        $users = [];
        while ($row = $result->fetch()) {
            $users[(int)$row['id']] = (string)$row['user_id'];
        }
        $result->closeCursor();

        // The membership row stands for the account, the name follows the rule of the leaderboard.
        $names = $this->leagueService->playerNames($courseId, null, array_values($users), $userId);
        $candidates = [];
        foreach ($users as $memberId => $uid) {
            $candidates[] = ['participant_ref' => (string)$memberId, 'display_name' => $names[$uid] ?? '?'];
        }
        usort($candidates, static fn (array $a, array $b): int => strcasecmp($a['display_name'], $b['display_name']));

        return $candidates;
    }

    // ---------- Private helpers ----------

    /**
     * Whether $userId may play on $poolId now: access to the pool, the lock of pools behind
     * outstanding required pools (as on a start without course id; a course duel was checked by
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
        $this->assertNoRunningExam($poolId, $userId);
    }

    private function assertNoRunningExam(int $poolId, string $userId): void {
        if ($this->questionService->isExamActiveOnPool($poolId, $userId)) {
            throw new \RuntimeException('Not available during active exam');
        }
    }

    /**
     * Rematch and accepted invite start the duel at once. A partner with a running exam on the
     * pool is refused on every poll and so never polls; the forfeit needs one poll of theirs, so
     * the other player would wait without end. The message does not say why: the partner's exam
     * is not the other player's business.
     */
    private function assertOtherPlayerAvailable(?int $poolId, ?string $otherUid): void {
        if ($poolId === null || $otherUid === null || $otherUid === '') {
            return;
        }
        if ($this->questionService->isExamActiveOnPool($poolId, $otherUid)) {
            throw new \RuntimeException('Opponent not available');
        }
    }

    private function assertParticipant(DuelSession $session, string $userId): void {
        if ($session->getCreatorUid() !== $userId && $session->getOpponentUid() !== $userId) {
            throw new \RuntimeException('You are not a participant in this duel');
        }
    }

    /**
     * Whether joining by code brings $userId back into a duel they already play. An invited
     * opponent still has to accept first, and a declined or canceled duel stays closed.
     */
    private function mayReturn(DuelSession $session, string $userId): bool {
        $status = $session->getStatus();
        if ($session->getCreatorUid() === $userId) {
            return !in_array($status, ['declined', 'canceled'], true);
        }
        return $session->getOpponentUid() === $userId
            && in_array($status, ['ready', 'active', 'finished', 'expired'], true);
    }

    private function checkStaleSession(DuelSession $session): DuelSession {
        // Only check active sessions where both players have polled at least once
        if (!in_array($session->getStatus(), ['ready', 'active'], true)) {
            return $session;
        }

        $creatorPoll = $session->getCreatorLastPoll();
        $opponentPoll = $session->getOpponentLastPoll();

        // If neither has polled yet, nothing to check
        if ($creatorPoll === null && $opponentPoll === null) {
            return $session;
        }

        $cutoff = time() - self::STALE_SESSION_TIMEOUT;

        $creatorStale = $creatorPoll === null || $creatorPoll < $cutoff;
        $opponentStale = $opponentPoll === null || $opponentPoll < $cutoff;

        if ($creatorStale && $opponentStale) {
            $session->setStatus('expired');
            $session = $this->sessionMapper->update($session);
            $this->logger->info('DuelService: Session ' . $session->getCode() . ' expired due to all-player inactivity');
        }

        return $session;
    }

    private function resolveContentLanguage(?string $lang, string $userId): ?string {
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
        throw new \RuntimeException('Could not generate unique duel code after 10 attempts');
    }

    private function selectQuestions(?int $poolId, int $numQuestions = 10, string $userId = '', ?int $courseId = null): array {
        $allowedQuestionIds = null;
        if ($courseId !== null && $poolId !== null) {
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
           ));
        if ($poolId !== null) {
            $qb->where($qb->expr()->eq('q.pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
        } elseif ($courseId !== null) {
            // No pool specified: draw from all pools in the course
            $cpQb = $this->db->getQueryBuilder();
            $cpQb->select('pool_id')->from('learning_course_pools')
                 ->where($cpQb->expr()->eq('course_id', $cpQb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
            $cpRes = $cpQb->executeQuery();
            $coursePools = [];
            while ($cpRow = $cpRes->fetch()) {
                $coursePools[] = (int)$cpRow['pool_id'];
            }
            $cpRes->closeCursor();
            if (empty($coursePools)) {
                throw new \RuntimeException('No pools available in this course');
            }
            $qb->where($qb->expr()->in('q.pool_id', $qb->createNamedParameter($coursePools, IQueryBuilder::PARAM_INT_ARRAY)));
        } else {
            throw new \RuntimeException('Either poolId or courseId is required');
        }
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

        // Every caller (createDuel, createInvite, rematch) needs at least one playable question:
        // an empty list made an 'active' duel without a current question that never finished
        // (audit #74, e.g. a PBQ-only pool).
        if ($allIds === []) {
            throw new \RuntimeException('No questions available in this pool');
        }

        shuffle($allIds);
        return array_slice($allIds, 0, $numQuestions);
    }

    private function applyScoring(DuelSession $session, array $answers): DuelSession {
        // Sort answers: identify creator and opponent
        $creatorAnswer = null;
        $opponentAnswer = null;
        foreach ($answers as $answer) {
            if ($answer->getPlayerUid() === $session->getCreatorUid()) {
                $creatorAnswer = $answer;
            } else {
                $opponentAnswer = $answer;
            }
        }

        if ($creatorAnswer === null || $opponentAnswer === null) {
            return $session;
        }

        $creatorCorrect = $creatorAnswer->getAnswerCorrect();
        $opponentCorrect = $opponentAnswer->getAnswerCorrect();
        $creatorAt = $creatorAnswer->getAnsweredAt();
        $opponentAt = $opponentAnswer->getAnsweredAt();

        $creatorPoints = 0;
        $opponentPoints = 0;

        if ($creatorCorrect && $opponentCorrect) {
            $diff = abs($creatorAt - $opponentAt);
            if ($diff <= self::TIE_THRESHOLD_MS) {
                // Both correct, tied
                $creatorPoints = 3;
                $opponentPoints = 3;
            } elseif ($creatorAt < $opponentAt) {
                // Creator was faster
                $creatorPoints = 3;
                $opponentPoints = 2;
            } else {
                // Opponent was faster
                $creatorPoints = 2;
                $opponentPoints = 3;
            }
        } elseif ($creatorCorrect && !$opponentCorrect) {
            // Creator correct + steal bonus, opponent gets nothing
            $creatorPoints = 4;
            $opponentPoints = 0;
        } elseif ($opponentCorrect) {
            // (creator is necessarily not correct here: both-correct and creator-only are handled above)
            // Opponent correct + steal bonus, creator gets nothing
            $creatorPoints = 0;
            $opponentPoints = 4;
        } else {
            // Both wrong
            $creatorPoints = -1;
            $opponentPoints = -1;
        }

        // Update answer records
        $creatorAnswer->setPointsEarned($creatorPoints);
        $this->answerMapper->update($creatorAnswer);
        $opponentAnswer->setPointsEarned($opponentPoints);
        $this->answerMapper->update($opponentAnswer);

        // Update session scores
        $session->setCreatorScore($session->getCreatorScore() + $creatorPoints);
        $session->setOpponentScore($session->getOpponentScore() + $opponentPoints);

        // Advance question index
        $questionIds = json_decode($session->getQuestionIds(), true) ?? [];
        $nextIndex = $session->getCurrentQuestionIndex() + 1;
        if ($nextIndex >= count($questionIds)) {
            $session->setStatus('finished');
        } else {
            $session->setCurrentQuestionIndex($nextIndex);
        }

        $session = $this->sessionMapper->update($session);
        if ($session->getStatus() === 'finished' && $session->getLeagueChallengeId() !== null) {
            $this->leagueService->recordFinishedDuel($session);
        }

        return $session;
    }

    private function buildState(DuelSession $session, string $userId, ?string $lang = null): array {
        $questionIds = json_decode($session->getQuestionIds(), true) ?? [];
        $currentIndex = $session->getCurrentQuestionIndex();
        $status = $session->getStatus();

        $currentQuestion = null;
        // Lets a returning player's client show "waiting" instead of offering the question again.
        $myAnswered = false;
        if ($status === 'active' && $currentIndex < count($questionIds)) {
            $questionId = $questionIds[$currentIndex];
            $currentQuestion = $this->questionService->loadQuestionForGame((int)$questionId, $lang);
            foreach ($this->answerMapper->findByDuelAndQuestion((int)$session->getId(), $currentIndex) as $answer) {
                $myAnswered = $myAnswered || $answer->getPlayerUid() === $userId;
            }
        }

        $myRole = $session->getCreatorUid() === $userId ? 'creator' : 'opponent';

        $creatorUid = (string)$session->getCreatorUid();
        $opponentUid = (string)($session->getOpponentUid() ?? '');
        $names = $this->playerNames($session, $userId);

        $state = [
            'code' => $session->getCode(),
            'status' => $status,
            // No login ids: they would name the person the standings only show by initials.
            'creator_name' => $names[$creatorUid] ?? '?',
            'opponent_name' => $opponentUid !== '' ? ($names[$opponentUid] ?? '?') : null,
            'creator_score' => $session->getCreatorScore(),
            'opponent_score' => $session->getOpponentScore(),
            'creator_ready' => (bool)$session->getCreatorReady(),
            'opponent_ready' => (bool)$session->getOpponentReady(),
            'current_question_index' => $currentIndex,
            'total_questions' => count($questionIds),
            'current_question' => $currentQuestion,
            'my_answered' => $myAnswered,
            'my_role' => $myRole,
        ];

        if ($status === 'finished' || $status === 'expired') {
            $rematchCode = $this->findPendingRematch($session);
            if ($rematchCode !== null) {
                $state['rematch_code'] = $rematchCode;
            }
        }

        return $state;
    }

    /** @return array<array-key, string> user id => name as $viewerUid may see it */
    private function playerNames(DuelSession $session, string $viewerUid): array {
        $courseId = $session->getCourseId();
        $seasonId = $session->getLeagueSeasonId();
        return $this->leagueService->playerNames(
            $courseId !== null ? (int)$courseId : null,
            $seasonId !== null ? (int)$seasonId : null,
            array_values(array_filter([(string)$session->getCreatorUid(), (string)$session->getOpponentUid()], static fn (string $uid): bool => $uid !== '')),
            $viewerUid
        );
    }

    private function findPendingRematch(DuelSession $session): ?string {
        $qb = $this->db->getQueryBuilder();
        $qb->select('code')
           ->from('learning_duel_sessions')
           ->where($qb->expr()->eq('creator_uid', $qb->createNamedParameter($session->getCreatorUid())))
           ->andWhere($qb->expr()->eq('opponent_uid', $qb->createNamedParameter($session->getOpponentUid())))
           ->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($session->getId(), IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('active')))
           ->orderBy('id', 'DESC')
           ->setMaxResults(1);
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row ? (string)$row['code'] : null;
    }

    private function shouldExposeInvite(DuelInvite $invite, DuelSession $session): bool {
        if (!in_array($invite->getStatus(), ['open', 'accepted'], true)) {
            return false;
        }

        return !in_array($session->getStatus(), ['finished', 'expired', 'declined', 'canceled'], true);
    }

    private function buildInviteCard(DuelInvite $invite, DuelSession $session, string $viewerUid): array {
        $direction = $invite->getInviteeUid() === $viewerUid ? 'incoming' : 'outgoing';
        $sessionStatus = (string)$session->getStatus();
        $poolName = $this->loadPoolName((int)$invite->getPoolId());
        $partnerUid = (string)($direction === 'incoming' ? $invite->getInviterUid() : $invite->getInviteeUid());
        $names = $this->leagueService->playerNames((int)$invite->getCourseId(), null, [$partnerUid], $viewerUid);

        return [
            'id' => (int)$invite->getId(),
            'duel_session_id' => (int)$invite->getDuelSessionId(),
            'duel_code' => (string)$session->getCode(),
            'course_id' => (int)$invite->getCourseId(),
            'pool_id' => (int)$invite->getPoolId(),
            'pool_name' => $poolName,
            'partner_name' => $names[$partnerUid] ?? '?',
            'status' => (string)$invite->getStatus(),
            'session_status' => $sessionStatus,
            'direction' => $direction,
            'created_at' => (int)$invite->getCreatedAt(),
            'updated_at' => (int)$invite->getUpdatedAt(),
            'accepted_at' => $invite->getAcceptedAt(),
            'can_accept' => $direction === 'incoming' && $invite->getStatus() === 'open',
            'can_decline' => $direction === 'incoming' && $invite->getStatus() === 'open',
            'can_cancel' => $direction === 'outgoing' && $invite->getStatus() === 'open',
            'can_open_duel' => $invite->getStatus() === 'accepted' && in_array($sessionStatus, ['ready', 'active'], true),
        ];
    }

    /** The login id behind a participant_ref, only for learners of this course. */
    private function resolveInvitee(int $courseId, string $inviteeRef): string {
        if (!ctype_digit($inviteeRef) || strlen($inviteeRef) > 18) {
            throw new \RuntimeException('Selected opponent is not available for course duels');
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id')
            ->from('learning_course_members')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('id', $qb->createNamedParameter((int)$inviteeRef, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('role', $qb->createNamedParameter('student')))
            ->setMaxResults(1);

        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();

        if ($row === false) {
            throw new \RuntimeException('Selected opponent is not available for course duels');
        }
        return (string)$row['user_id'];
    }

    private function assertNoActiveInvite(int $courseId, string $userId, string $inviteeUid): void {
        foreach ($this->inviteMapper->findActiveBetweenUsers($courseId, $userId, $inviteeUid) as $invite) {
            $session = $this->sessionMapper->findById((int)$invite->getDuelSessionId());
            if ($this->shouldExposeInvite($invite, $session)) {
                throw new \RuntimeException('There is already an active duel invitation between these learners');
            }
        }
    }

    private function loadPoolName(int $poolId): string {
        $qb = $this->db->getQueryBuilder();
        $qb->select('name')
            ->from('learning_pools')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row ? (string)$row['name'] : ('Pool #' . $poolId);
    }
}
