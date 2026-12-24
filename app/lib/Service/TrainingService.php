<?php
declare(strict_types=1);
namespace OCA\Learning\Service;

use OCA\Learning\Db\QuestionMapper;
use OCA\Learning\Db\AnswerMapper;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Db\PoolShareMapper;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\LernprofilService;
use OCA\Learning\Service\NoteGeneratorService;
use OCA\Learning\Service\TelosService;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\XpService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

class TrainingService {
    private $db;
    private $questionMapper;
    private $answerMapper;
    private $poolMapper;
    private $shareMapper;
    private $badgeService;
    private $streakService;
    private $xpService;
    private $cacheFactory;
    private TranslationService $translationService;
    private IConfig $config;
    private LoggerInterface $logger;
    private CourseService $courseService;
    private LernprofilService $lernprofilService;
    private NoteGeneratorService $noteGeneratorService;
    private VideoProgressService $videoProgressService;
    private TelosService $telosService;
    private RichFeedbackService $richFeedbackService;
    /** @var array<int, list<int>> practice session id => its pools, per request (sessionPoolIds()) */
    private array $practiceSessionPoolIds = [];

    /** GitHub #47: exam time per question when the course sets the count but no minutes (= ExamMode.vue). */
    public const EXAM_SECONDS_PER_QUESTION = 90;

    /**
     * exam_kind of a course practice exam (Codeberg #9). Every non-NULL exam_kind is a practice
     * attempt: certificate, attempt-limit and anti-oracle queries all filter exam_kind IS NULL.
     */
    public const EXAM_KIND_PRACTICE = 'practice';
    /**
     * exam_kind of a pool practice run (GitHub #35). Stored apart from the course practice exam so
     * neither entry point resumes the other's attempt (different question scope); clients only
     * ever see EXAM_KIND_PRACTICE.
     */
    public const EXAM_KIND_POOL_PRACTICE = 'pool_practice';
    /** @var list<string> */
    private const PRACTICE_EXAM_KINDS = [self::EXAM_KIND_PRACTICE, self::EXAM_KIND_POOL_PRACTICE];
    /** TRIG-01: Exam score threshold below which a weakness note is auto-generated. */
    /** Error for a practice exam limited to required pools in a course that marks none. */
    public const PRACTICE_NO_REQUIRED_POOLS = 'No required pools in this course';
    /**
     * Error for an exam start while a counting exam on the pool runs in another course context
     * (another course, or outside any course). The client explains it to the learner.
     */
    private const EXAM_START_LOCK_WAIT_MS = 5000;
    public const EXAM_ACTIVE_IN_OTHER_CONTEXT = 'An exam on this pool is already running in another course context';
    private const EXAM_LOW_SCORE_THRESHOLD = 70;
    /**
     * Seconds after an exam deadline during which the final answer batch is still accepted.
     * The client submits automatically shortly before the deadline; jitter, latency and clock
     * skew can still land that request after it (2026-11 audit H4). New starts stay refused.
     */
    public const EXAM_SUBMIT_GRACE_SECONDS = 30;
    /**
     * Fewest questions an exam started from a course may have (GitHub #35). Such an exam counts
     * towards the course certificate, and the client used to choose its length: limit=1 turned a
     * single correct answer into a 100 % pass. Half of the largest exam card in ExamMode (up to 90
     * questions); a pool with fewer eligible questions is used in full.
     */
    public const COURSE_EXAM_MIN_QUESTIONS = 45;

    public function __construct(
        IDBConnection $db,
        QuestionMapper $questionMapper,
        AnswerMapper $answerMapper,
        PoolMapper $poolMapper,
        PoolShareMapper $shareMapper,
        BadgeService $badgeService,
        StreakService $streakService,
        XpService $xpService,
        ICacheFactory $cacheFactory,
        TranslationService $translationService,
        IConfig $config,
        LoggerInterface $logger,
        CourseService $courseService,
        LernprofilService $lernprofilService,
        NoteGeneratorService $noteGeneratorService,
        VideoProgressService $videoProgressService,
        TelosService $telosService,
        ?RichFeedbackService $richFeedbackService = null,
        private ?QuestionMediaService $questionMediaService = null,
        private ?ExamAttemptLimitService $examAttemptLimit = null,
        private ?ILockingProvider $lockingProvider = null,
    ) {
        $this->richFeedbackService = $richFeedbackService ?? new RichFeedbackService($db, $translationService);
        $this->db = $db;
        $this->questionMapper = $questionMapper;
        $this->answerMapper = $answerMapper;
        $this->poolMapper = $poolMapper;
        $this->shareMapper = $shareMapper;
        $this->badgeService = $badgeService;
        $this->streakService = $streakService;
        $this->xpService = $xpService;
        $this->cacheFactory = $cacheFactory;
        $this->translationService = $translationService;
        $this->config = $config;
        $this->logger = $logger;
        $this->courseService = $courseService;
        $this->lernprofilService = $lernprofilService;
        $this->noteGeneratorService = $noteGeneratorService;
        $this->videoProgressService = $videoProgressService;
        $this->telosService = $telosService;
    }

    /**
     * The post-answer rich feedback of one question (GitHub #66) as the answer response carries it,
     * or [] when it has none. Only for responses that already reveal the solution: never called on
     * a suppressed path (counting exam on the pool).
     *
     * @return array<string, mixed>
     */
    private function richFeedbackFor(int $questionId, ?string $lang, string $userId): array {
        $rich = $this->richFeedbackService->forQuestion($questionId, $lang);
        // The dialog track and cues explain the answer like the rich feedback, so they come with
        // the same reveal, with a grant for the audio (QuestionMediaService).
        $media = $this->questionMediaService?->revealFor($questionId, $userId) ?? [];
        return ($rich === null ? [] : ['rich_feedback' => $rich]) + $media;
    }

    private function logSecurityEvent(string $event, array $context = []): void {
        $this->logger->info('learning.training.security.' . $event, array_merge(['app' => 'learning'], $context));
    }

    private function logAuditEvent(string $event, array $context = []): void {
        $this->logger->info('learning.training.audit.' . $event, array_merge(['app' => 'learning'], $context));
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->insert('learning_audit_events')
                ->values([
                    'event_key' => $qb->createNamedParameter($event),
                    'user_id' => $qb->createNamedParameter($context['user_id'] ?? null, isset($context['user_id']) ? \PDO::PARAM_STR : \PDO::PARAM_NULL),
                    'session_id' => $qb->createNamedParameter($context['session_id'] ?? null, isset($context['session_id']) ? \PDO::PARAM_INT : \PDO::PARAM_NULL),
                    'pool_id' => $qb->createNamedParameter($context['pool_id'] ?? null, isset($context['pool_id']) ? \PDO::PARAM_INT : \PDO::PARAM_NULL),
                    'context_json' => $qb->createNamedParameter(json_encode($context)),
                    'created_at' => $qb->createNamedParameter(time()),
                ]);
            $qb->executeStatement();
        } catch (\Throwable $e) {
            // Keep the main flow resilient if audit storage is unavailable, but never silently:
            // a gap in the exam audit must be traceable (audit #168). No context content here.
            $this->logger->error('learning.training.audit insert failed', [
                'app' => 'learning',
                'event_key' => $event,
                'session_id' => $context['session_id'] ?? null,
                // The class only: a driver message can quote the bound parameters (context_json).
                'exception_class' => get_class($e),
            ]);
        }
    }

    /**
     * GitHub #47: attempts, attempt number and cooldown belong to the context an exam runs in —
     * the course it counts for, or the pool window (course_id NULL, never counts). Pool-wide, a
     * try in the pool window or in another course sharing the pool used up the course's daily
     * attempts and started its cooldown.
     *
     * @param IQueryBuilder $qb
     */
    private function whereExamContext($qb, ?int $courseId): void {
        if ($courseId === null) {
            $qb->andWhere($qb->expr()->isNull('course_id'));
        } else {
            $qb->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
        }
    }

    private function getExamAttemptNo(int $poolId, string $userId, ?int $courseId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*)'))
            ->from('learning_sessions')
            ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('mode', $qb->createNamedParameter('exam')))
            ->andWhere($qb->expr()->isNull('exam_kind'));
        $this->whereExamContext($qb, $courseId);
        $result = $qb->executeQuery();
        $count = (int)$result->fetchOne();
        $result->closeCursor();
        return $count + 1;
    }

    private function getExamDeadlineAt(array $session): ?int {
        if (($session['mode'] ?? 'training') !== 'exam') {
            return null;
        }
        $timeLimit = isset($session['time_limit_seconds']) ? (int)$session['time_limit_seconds'] : 0;
        $startedAt = isset($session['started_at']) ? (int)$session['started_at'] : 0;
        if ($timeLimit <= 0 || $startedAt <= 0) {
            return null;
        }
        return $startedAt + $timeLimit;
    }

    /**
     * Auto-close expired exam sessions server-side.
     *
     * Returns the updated session plus two flags:
     * - timed_out: the session is closed because its time ran out (an open session is closed
     *   only once the grace period after the deadline is over, so the final batch can arrive);
     * - past_deadline: the deadline has passed (also inside the grace period).
     */
    private function closeExpiredExamSessionIfNeeded(array $session, string $userId, string $trigger): array {
        $deadlineAt = $this->getExamDeadlineAt($session);
        if ($deadlineAt === null) {
            return ['session' => $session, 'timed_out' => false, 'past_deadline' => false];
        }

        if (!empty($session['completed_at'])) {
            $completedLate = (int)$session['completed_at'] > $deadlineAt;
            return ['session' => $session, 'timed_out' => $completedLate, 'past_deadline' => $completedLate];
        }

        $now = time();
        if ($now <= $deadlineAt + self::EXAM_SUBMIT_GRACE_SECONDS) {
            return ['session' => $session, 'timed_out' => false, 'past_deadline' => $now > $deadlineAt];
        }

        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_sessions')
            ->set('completed_at', $qb->createNamedParameter($now))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$session['id'])))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->isNull('completed_at'));
        $qb->executeStatement();
        $session['completed_at'] = $now;

        $this->logAuditEvent('exam_timeout_auto_complete', [
            'user_id' => $userId,
            'session_id' => (int)$session['id'],
            'pool_id' => (int)$session['pool_id'],
            'trigger' => $trigger,
            'deadline_at' => $deadlineAt,
            'now' => $now,
        ]);

        return ['session' => $session, 'timed_out' => true, 'past_deadline' => true];
    }

    /**
     * Deterministic answer ordering per session/question to prevent shared answer position patterns.
     */
    private function shuffleAnswersForSession(array $answers, int $sessionId, int $questionId): array {
        usort($answers, function ($a, $b) use ($sessionId, $questionId): int {
            $sa = hash('sha256', $sessionId . ':' . $questionId . ':' . (string)$a->getId());
            $sb = hash('sha256', $sessionId . ':' . $questionId . ':' . (string)$b->getId());
            return strcmp($sa, $sb);
        });
        return $answers;
    }

    // ExamAttemptPolicy is the single source for these limits: the pass status shows learners
    // the same numbers that are enforced here (GitHub #35).
    private function getExamAttemptLimitPerDay(): int {
        return (new ExamAttemptPolicy($this->config))->limitPerDay();
    }

    private function getExamAttemptCooldownMinutes(): int {
        return (new ExamAttemptPolicy($this->config))->cooldownMinutes();
    }

    private function enforceExamStartPolicy(int $poolId, string $userId, ?int $courseId): void {
        // GitHub #87: the course's total limit per pool in the current certification cycle, before
        // the daily limit — once it is reached no wait helps, only the instructor's new cycle.
        if ($courseId !== null && $this->examAttemptLimit !== null) {
            $this->examAttemptLimit->assertCanStart($userId, $courseId, $poolId);
        }
        $now = time();
        $limitPerDay = $this->getExamAttemptLimitPerDay();
        $cooldownMinutes = $this->getExamAttemptCooldownMinutes();

        $sinceDay = $now - 86400;
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*)'))
            ->from('learning_sessions')
            ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('mode', $qb->createNamedParameter('exam')))
            ->andWhere($qb->expr()->isNull('exam_kind'))
            ->andWhere($qb->expr()->gte('started_at', $qb->createNamedParameter($sinceDay)));
        $this->whereExamContext($qb, $courseId);
        $result = $qb->executeQuery();
        $attemptsLast24h = (int)$result->fetchOne();
        $result->closeCursor();
        if ($attemptsLast24h >= $limitPerDay) {
            throw new \Exception('Exam attempt limit reached for the last 24 hours');
        }

        if ($cooldownMinutes > 0) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('started_at')
                ->from('learning_sessions')
                ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->andWhere($qb->expr()->eq('mode', $qb->createNamedParameter('exam')))
                ->andWhere($qb->expr()->isNull('exam_kind'))
                ->orderBy('started_at', 'DESC')
                ->setMaxResults(1);
            $this->whereExamContext($qb, $courseId);
            $result = $qb->executeQuery();
            $lastStartedAt = (int)($result->fetchOne() ?: 0);
            $result->closeCursor();

            if ($lastStartedAt > 0) {
                $cooldownUntil = $lastStartedAt + ($cooldownMinutes * 60);
                if ($now < $cooldownUntil) {
                    throw new \Exception('Exam cooldown active');
                }
            }
        }
    }

    private function getSessionQuestionIds(array $session): array {
        if (!empty($session['question_order_json'])) {
            $decoded = json_decode((string)$session['question_order_json'], true);
            if (is_array($decoded) && !empty($decoded)) {
                return array_values(array_map('intval', $decoded));
            }
        }
        return [];
    }

    /**
     * Codeberg #9 / GitHub #35 — a practice attempt (course practice exam or pool practice run):
     * mode 'exam', never counted towards a certificate.
     */
    private function isPracticeSession(array $session): bool {
        return ($session['mode'] ?? 'training') === 'exam'
            && in_array($session['exam_kind'] ?? null, self::PRACTICE_EXAM_KINDS, true);
    }

    /**
     * The pools a session touches. A practice exam is stored on one anchor pool (the lowest pool
     * id of its questions) but spans the pools of its drawn question list; every other session
     * has its one pool.
     *
     * @return list<int>
     */
    private function sessionPoolIds(array $session): array {
        if (!$this->isPracticeSession($session)) {
            return [(int)$session['pool_id']];
        }
        // One completion or status read asks several times; the question list of a session is
        // fixed once it is drawn.
        $sessionId = (int)($session['id'] ?? 0);
        if ($sessionId > 0 && isset($this->practiceSessionPoolIds[$sessionId])) {
            return $this->practiceSessionPoolIds[$sessionId];
        }
        $poolIds = [(int)$session['pool_id'] => true];
        foreach ($this->questionMapper->findByIds($this->getSessionQuestionIds($session)) as $q) {
            $poolIds[(int)$q->getPoolId()] = true;
        }
        $poolIds = array_keys($poolIds);
        if ($sessionId > 0) {
            $this->practiceSessionPoolIds[$sessionId] = $poolIds;
        }
        return $poolIds;
    }

    /** Whether a counting exam runs on any pool the session touches (see sessionPoolIds()). */
    private function hasActiveExamOnSessionPools(array $session, string $userId): bool {
        foreach ($this->sessionPoolIds($session) as $poolId) {
            if ($this->hasActiveExamOnPool($poolId, $userId)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a question may be answered in this session. Ordinary sessions: it must belong to the
     * session's pool. A practice exam spans several pools, so its own server-drawn question list is
     * the authority — and an empty list is refused rather than read as "anything goes".
     */
    private function questionBelongsToSession(array $session, int $questionId, array $sessionQuestionIds): bool {
        if ($this->isPracticeSession($session)) {
            return $sessionQuestionIds !== [] && in_array($questionId, $sessionQuestionIds, true);
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')
           ->from('learning_questions')
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($questionId)))
           ->andWhere($qb->expr()->eq('pool_id', $qb->createNamedParameter((int)$session['pool_id'])));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row !== false;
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

    private function sanitizeQuestionForAttempt(array $question): array {
        unset(
            $question['explanation'],
            // GitHub #66: no hint during an exam attempt, counting or practice.
            $question['hint'],
            $question['instructor_note'],
            $question['note_visible'],
            $question['reviewer_id'],
            $question['exam_key']
        );

        if (array_key_exists('pbq_config', $question)) {
            $question['pbq_config'] = PbqSolutionStripper::strip($question['pbq_config']);
        }

        return $question;
    }

    private function getSessionQuestionsWithAnswers(array $session, ?string $lang = null): array {
        $poolId = (int)$session['pool_id'];
        $sessionId = (int)$session['id'];
        $userId = (string)($session['user_id'] ?? '');
        $suppressAnswerMetadata = (($session['mode'] ?? 'training') === 'exam')
            || ($userId !== '' && $this->hasActiveExamOnPool($poolId, $userId));
        $questionIds = $this->getSessionQuestionIds($session);
        if ($questionIds === [] && !$this->isPracticeSession($session)) {
            // Sessions from before the stored question list: the whole pool by id
            $questionIds = $this->questionMapper->findIdsInPoolOrder($poolId);
            sort($questionIds);
        }
        // Full rows only for the session's questions; of the rest of the pool only the ids are
        // read, for the position (a pool may hold thousands of questions).
        $byId = [];
        $involvedPools = [];
        foreach ($this->questionMapper->findByIds($questionIds) as $q) {
            $questionPoolId = (int)$q->getPoolId();
            // A practice exam spans every pool of its course; pool_id only names one of them.
            // Any other session shows questions of its own pool only.
            if ($questionPoolId !== $poolId && !$this->isPracticeSession($session)) {
                continue;
            }
            $byId[(int)$q->getId()] = $q;
            $involvedPools[$questionPoolId] = true;
        }
        $poolPositions = []; // id => 0-based index within its own pool (chapter_order, created_at, id)
        foreach (array_keys($involvedPools) as $involvedPoolId) {
            $poolPositions += array_flip($this->questionMapper->findIdsInPoolOrder($involvedPoolId));
        }

        // One grouped query for every answer of the session (audit #210): a 90-question exam cost
        // 90 single queries on every start and resume.
        $loadedIds = array_values(array_filter(array_map('intval', $questionIds), static fn(int $id): bool => isset($byId[$id])));
        $answersByQuestion = [];
        foreach (array_chunk($loadedIds, 1000) as $chunk) {
            $answersByQuestion += $this->answerMapper->findByQuestions($chunk);
        }

        $questionsWithAnswers = [];
        foreach ($questionIds as $qid) {
            if (!isset($byId[$qid])) {
                continue;
            }
            $q = $byId[$qid];
            $qData = $q->jsonSerialize();
            $qData['pool_position'] = ($poolPositions[$qid] ?? 0) + 1;
            if ($suppressAnswerMetadata) {
                $qData = $this->sanitizeQuestionForAttempt($qData);
            } else {
                // GitHub #66: the hint is the one rich feedback field meant for before the answer.
                // The rest (feedback per option, background, takeaway) comes with the answer
                // response — per-option feedback names the right answer.
                $hint = trim((string)$q->getHint());
                if ($hint !== '') {
                    $qData['hint'] = $q->getHint();
                }
            }
            $answers = $answersByQuestion[(int)$q->getId()] ?? [];
            // The one answer row of an open question is its model answer, not an option: during a
            // graded exam (or while one runs on the pool) it must not travel with the question.
            // The exam view answers open questions with free text and never reads these rows.
            if ($suppressAnswerMetadata && $q->getQuestionType() === 'open') {
                $answers = [];
            }
            $answers = $this->shuffleAnswersForSession($answers, $sessionId, (int)$q->getId());
            $qData['answers'] = array_map(static function ($a) {
                $row = $a->jsonSerialize();
                unset($row['is_correct']);
                return $row;
            }, $answers);
            $questionsWithAnswers[] = $qData;
        }

        $translatedQuestions = $this->translationService->translateQuestions($questionsWithAnswers, $lang);
        if ($suppressAnswerMetadata) {
            return array_map(fn(array $question): array => $this->sanitizeQuestionForAttempt($question), $translatedQuestions);
        }
        // A hidden instructor note is for the pool's editors, who read it in the question editor;
        // the training view shows only visible notes, so a hidden one never leaves the server.
        return array_map(static fn(array $question): array => QuestionService::withholdHiddenNote($question), $translatedQuestions);
    }

    private function getSessionUserAnswersMap(int $sessionId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('question_id', 'answer_id', 'answer_ids')
            ->from('learning_user_answers')
            ->where($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId)))
            ->orderBy('id', 'ASC');
        $result = $qb->executeQuery();

        $map = [];
        while ($row = $result->fetch()) {
            $questionId = (int)$row['question_id'];
            $answerId = $row['answer_id'] !== null ? (int)$row['answer_id'] : null;
            $answerIds = [];
            if (!empty($row['answer_ids'])) {
                $parsed = json_decode((string)$row['answer_ids'], true);
                if (is_array($parsed)) {
                    $answerIds = $parsed;
                }
            }

            if (isset($answerIds['text']) && is_string($answerIds['text'])) {
                $map[$questionId] = ['answerText' => $answerIds['text']];
            } elseif (!empty($answerIds['pbq'])) {
                // A PBQ row stores {pbq, answers, points, max_points}; the client restores only the answers.
                $map[$questionId] = ['pbq' => true, 'answers' => is_array($answerIds['answers'] ?? null) ? $answerIds['answers'] : []];
            } elseif (!empty($answerIds)) {
                $map[$questionId] = array_values(array_map('intval', $answerIds));
            } elseif ($answerId !== null) {
                $map[$questionId] = $answerId;
            } else {
                $map[$questionId] = null;
            }
        }
        $result->closeCursor();

        return $map;
    }

    private function difficultyBucket($rawDifficulty): string {
        $val = is_string($rawDifficulty) ? trim(mb_strtolower($rawDifficulty)) : (string)$rawDifficulty;
        if ($val === '') {
            return 'medium';
        }
        if (is_numeric($val)) {
            $n = (int)$val;
            if ($n <= 2) return 'easy';
            if ($n >= 4) return 'hard';
            return 'medium';
        }
        if (strpos($val, 'easy') !== false || strpos($val, 'leicht') !== false) return 'easy';
        if (strpos($val, 'hard') !== false || strpos($val, 'schwer') !== false) return 'hard';
        return 'medium';
    }

    /**
     * @param bool $strictLimit the limit is the course's configured question count (GitHub #47):
     *                          never exceeded, also not by PBQs, which are otherwise always all in
     */
    private function pickExamQuestionsByBlueprint(array $questions, ?int $limit, bool $strictLimit = false): array {
        if (empty($questions)) {
            return $questions;
        }

        // PBQs are always included — separate them first
        $pbqs = array_values(array_filter($questions, fn($q) => $q->getQuestionType() === 'pbq'));
        $mcqs = array_values(array_filter($questions, fn($q) => $q->getQuestionType() !== 'pbq'));

        $pbqCount = count($pbqs);
        $mcqTotal = count($mcqs);

        if ($limit === null || $limit <= 0 || $limit >= count($questions)) {
            $limit = count($questions);
        }

        if ($strictLimit && $pbqCount > $limit) {
            shuffle($pbqs);
            return array_slice($pbqs, 0, $limit);
        }

        // After reserving slots for all PBQs, fill remaining with blueprint MCQs
        $mcqLimit = max(0, $limit - $pbqCount);

        if ($mcqLimit === 0 || $mcqTotal === 0) {
            return $pbqs;
        }

        if ($mcqLimit >= $mcqTotal) {
            shuffle($mcqs);
            return array_merge($pbqs, $mcqs);
        }

        $buckets = ['easy' => [], 'medium' => [], 'hard' => []];
        foreach ($mcqs as $q) {
            $bucket = $this->difficultyBucket($q->getDifficulty());
            $buckets[$bucket][] = $q;
        }

        shuffle($buckets['easy']);
        shuffle($buckets['medium']);
        shuffle($buckets['hard']);

        $targets = [
            'easy'   => (int)floor($mcqLimit * 0.3),
            'medium' => (int)floor($mcqLimit * 0.4),
            'hard'   => (int)floor($mcqLimit * 0.3),
        ];
        $selected = [];
        foreach (['easy', 'medium', 'hard'] as $k) {
            $take = min($targets[$k], count($buckets[$k]));
            if ($take > 0) {
                $selected = array_merge($selected, array_slice($buckets[$k], 0, $take));
                $buckets[$k] = array_slice($buckets[$k], $take);
            }
        }

        if (count($selected) < $mcqLimit) {
            $remaining = array_merge($buckets['easy'], $buckets['medium'], $buckets['hard']);
            shuffle($remaining);
            $need = $mcqLimit - count($selected);
            $selected = array_merge($selected, array_slice($remaining, 0, $need));
        }

        shuffle($selected);
        // PBQs prepended — ExamMode frontend also sorts them first, so ordering is consistent
        return array_merge($pbqs, $selected);
    }

    private function buildSessionStartPayload(array $session, bool $resumed = false, ?string $lang = null): array {
        $sessionId = (int)$session['id'];
        $startedAt = (int)$session['started_at'];
        $timeLimit = isset($session['time_limit_seconds']) ? (int)$session['time_limit_seconds'] : null;
        $deadlineAt = $this->getExamDeadlineAt($session);
        $questionsWithAnswers = $this->getSessionQuestionsWithAnswers($session, $lang);
        $answeredMap = $resumed ? $this->getSessionUserAnswersMap($sessionId) : [];

        return [
            'session_id' => $sessionId,
            'total_questions' => count($questionsWithAnswers),
            'questions' => $questionsWithAnswers,
            'mode' => $session['mode'] ?? 'training',
            'server_time' => time(),
            'started_at' => $startedAt,
            'time_limit_seconds' => $timeLimit,
            'exam_deadline_at' => $deadlineAt,
            'attempt_no' => isset($session['attempt_no']) ? (int)$session['attempt_no'] : null,
            'resumed' => $resumed,
            'answered' => $answeredMap,
            // Both practice kinds read as 'practice' to the client; the split is a server concern.
            'exam_kind' => $this->isPracticeSession($session) ? self::EXAM_KIND_PRACTICE : ($session['exam_kind'] ?? null),
            'pass_percent' => isset($session['pass_percent']) ? (int)$session['pass_percent'] : null,
            'course_id' => isset($session['course_id']) ? (int)$session['course_id'] : null,
        ];
    }

    /** Owner or share recipient: reaches the pool without any course (GitHub #39). */
    private function hasDirectPoolAccess(int $poolId, string $userId): bool {
        try {
            $this->poolMapper->find($poolId, $userId);
            return true;
        } catch (DoesNotExistException $e) {
            return $this->shareMapper->findByPoolAndUser($poolId, $userId) !== null;
        }
    }

    private function hasCoursePoolAccess(int $poolId, string $userId): bool {
        $qb = $this->db->getQueryBuilder();
        $expr = $qb->expr();
        $qb->select('cp.id')
           ->from('learning_course_pools', 'cp')
           ->innerJoin('cp', 'learning_courses', 'c', $expr->eq('cp.course_id', 'c.id'))
           ->leftJoin('c', 'learning_course_members', 'cm', $expr->andX(
               $expr->eq('cm.course_id', 'c.id'),
               $expr->eq('cm.user_id', $qb->createNamedParameter($userId))
           ))
           ->where($expr->eq('cp.pool_id', $qb->createNamedParameter($poolId)))
           ->andWhere($expr->orX(
               $expr->eq('c.instructor_id', $qb->createNamedParameter($userId)),
               $expr->isNotNull('cm.id')
           ))
           ->setMaxResults(1);

        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();

        return $row !== false;
    }

    /**
     * Check if user has an active (uncompleted) exam session on a given pool.
     * Used to suppress correct answers even from training sessions during active exam.
     *
     * Practice exams (exam_kind='practice') are left out: they never count, so there is nothing
     * to protect, and an untimed one left open would otherwise lock the pool indefinitely.
     */
    private function hasActiveExamOnPool(int $poolId, string $userId): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from('learning_sessions')
           ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
           ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->eq('mode', $qb->createNamedParameter('exam')))
           ->andWhere($qb->expr()->isNull('exam_kind'))
           ->andWhere($qb->expr()->isNull('completed_at'));
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        foreach ($rows as $row) {
            $timeoutInfo = $this->closeExpiredExamSessionIfNeeded($row, $userId, 'active_exam_check');
            if (!$timeoutInfo['timed_out']) {
                return true;
            }
        }
        return false;
    }

    private function verifySessionOwnership(int $sessionId, string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from('learning_sessions')
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($sessionId)))
           ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $result = $qb->executeQuery();
        $session = $result->fetch();
        $result->closeCursor();

        if (!$session) {
            throw new \Exception('Session not found');
        }
        return $session;
    }

    /**
     * Owning a session is not enough to answer it or to load its live questions: the pool access
     * it was started with can be withdrawn (course membership or share removed) while the session
     * is still open. Same rule as startSession(): owner, share recipient or course member — for
     * every pool the session touches, so a practice exam is not kept open by its anchor pool alone.
     */
    private function assertSessionPoolAccess(array $session, string $userId): void {
        if (!$this->hasAccessToSessionPools($session, $userId)) {
            throw new \Exception('Pool not found or no access');
        }
    }

    private function hasAccessToSessionPools(array $session, string $userId): bool {
        foreach ($this->sessionPoolIds($session) as $poolId) {
            if (!$this->hasSessionPoolAccess($poolId, $userId)) {
                return false;
            }
        }
        return true;
    }

    private function hasSessionPoolAccess(int $poolId, string $userId): bool {
        return $this->hasDirectPoolAccess($poolId, $userId) || $this->hasCoursePoolAccess($poolId, $userId);
    }

    public function startSession(
        int $poolId,
        string $userId,
        ?int $limit = null,
        string $mode = 'training',
        ?int $timeLimitSeconds = null,
        ?string $lang = null,
        ?int $courseId = null,
        ?string $questionType = null
    ): array {
        $contentLanguage = $this->resolveContentLanguage($lang, $userId);

        if (!in_array($mode, ['training', 'exam'], true)) {
            $mode = 'training';
        }

        $directAccess = $this->hasDirectPoolAccess($poolId, $userId);
        if (!$directAccess && !$this->hasCoursePoolAccess($poolId, $userId)) {
            throw new \Exception('Pool not found or no access');
        }
        // Without a course id resolveCoursePoolContext() is skipped, and with it the lock of pools
        // behind outstanding required pools. A pool reachable only through courses keeps that lock.
        if ($courseId === null && !$directAccess && $this->courseService->isPoolLockedByRequiredPools($poolId, $userId)) {
            throw new \Exception('Required pools must be completed first');
        }

        // VIDEO-03 gate: a course may require its videos/documents to be completed before the quiz
        // unlocks. Enforcement is server-side ONLY — a client flag can never bypass it. Placed here,
        // BEFORE the active-exam resume AND the session insert, so an incomplete user can neither start
        // NOR resume a gated quiz (Codex re-review PARTIAL: the resume path previously skipped the gate).
        //
        // Gate scope is derived purely from getGatedCourseIdsForPool($poolId, $userId): EVERY gated
        // course this pool belongs to that the user is ENROLLED in — regardless of whether the client
        // passed courseId (closes the omitted-courseId bypass) and without touching a foreign course's
        // state before access is checked (getGatedCourseIdsForPool asserts enrolment; closes the LOW
        // pre-access leak). Throws ForbiddenException (→ 403) when any required content is
        // incomplete/misconfigured.
        //
        // GitHub #35 (B4): the gate locks the counting EXAM only ("Exam only after all required
        // content is completed"). Training, Leitner and the practice runs never count towards a
        // certificate; they stay open, so learners can practise while they work through the
        // required content. It used to lock every session start on the pool, Training included.
        if ($mode === 'exam') {
            foreach ($this->courseService->getGatedCourseIdsForPool($poolId, $userId) as $gatedCid) {
                $this->videoProgressService->assertCourseVideosComplete($gatedCid, $userId);
            }
        }

        // GitHub #39 (B1): the course switches for Training and the exam are enforced here, not
        // only as hidden tabs. Closed when the pool is reachable only through courses that switched
        // the mode off (or the given course did); owners, share recipients and the course's
        // instructors keep it. Before the resume, so a closed mode hands out no questions at all.
        if (!$directAccess && $this->courseService->isPoolModeClosedByCourses($poolId, $userId, $mode, $courseId)) {
            throw new CourseModeClosedException($mode);
        }

        if ($mode !== 'exam' || $this->lockingProvider === null) {
            return $this->startSessionUnlocked($poolId, $userId, $limit, $mode, $timeLimitSeconds, $contentLanguage, $courseId, $questionType);
        }
        // Review 5.16.0: an exam start is check-then-insert (resume guard, total limit of the
        // cycle, daily limit, cooldown, then the INSERT). Parallel starts at limit-1 all passed
        // the checks before any insert landed. Serialised per learner and pool: a parallel start
        // waits, then finds the exam the first one started and resumes it.
        $lock = self::examStartLockKey($userId, $poolId);
        $this->acquireExamStartLock($lock);
        try {
            return $this->startSessionUnlocked($poolId, $userId, $limit, $mode, $timeLimitSeconds, $contentLanguage, $courseId, $questionType);
        } finally {
            $this->lockingProvider->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }

    /** At most 64 characters (oc_file_locks.key), whatever the length of the uid. */
    public static function examStartLockKey(string $userId, int $poolId): string {
        return 'learning/exam-start/' . sha1($userId . "\n" . $poolId);
    }

    /**
     * The lock is held only for the start itself (well under a second); a request that still
     * finds it taken after EXAM_START_LOCK_WAIT_MS gives up instead of queueing forever.
     */
    private function acquireExamStartLock(string $lock): void {
        $deadline = microtime(true) + self::EXAM_START_LOCK_WAIT_MS / 1000;
        while (true) {
            try {
                $this->lockingProvider?->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
                return;
            } catch (LockedException $e) {
                if (microtime(true) >= $deadline) {
                    throw new \Exception('Another exam start on this pool is in progress', 0, $e);
                }
                usleep(50_000);
            }
        }
    }

    private function startSessionUnlocked(
        int $poolId,
        string $userId,
        ?int $limit,
        string $mode,
        ?int $timeLimitSeconds,
        ?string $contentLanguage,
        ?int $courseId,
        ?string $questionType
    ): array {
        // Resume an active counting exam on this pool first — only in the course context it was
        // started in (checked below).
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from('learning_sessions')
            ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('mode', $qb->createNamedParameter('exam')))
            ->andWhere($qb->expr()->isNull('exam_kind'))
            ->andWhere($qb->expr()->isNull('completed_at'));
        $qb->orderBy('started_at', 'DESC')
            ->setMaxResults(1);
        $activeExamResult = $qb->executeQuery();
        $activeExam = $activeExamResult->fetch();
        $activeExamResult->closeCursor();

        if ($activeExam) {
            $timeoutInfo = $this->closeExpiredExamSessionIfNeeded($activeExam, $userId, 'start_session_guard');
            if (!$timeoutInfo['timed_out'] && $timeoutInfo['past_deadline']) {
                // Grace period: only the final batch may still arrive. Neither resume the expired
                // exam (its questions would be handed out again) nor close it under that batch.
                throw new \Exception('Exam timed out');
            }
            if (!$timeoutInfo['timed_out']) {
                if ($mode === 'exam') {
                    // GitHub #35: a session keeps the course_id it was started with, and that
                    // course is the one it counts for. Resumed from another context (another
                    // course sharing the pool, or no course at all) it would count for the wrong
                    // course or none. Refused, never closed: closing it here would let opening
                    // the pool elsewhere end a running exam and use up an attempt (audit HIGH-11).
                    // It stays resumable where it was started, or runs out on its own.
                    $activeCourseId = isset($activeExam['course_id']) ? (int)$activeExam['course_id'] : null;
                    if ($activeCourseId !== $courseId) {
                        throw new \Exception(self::EXAM_ACTIVE_IN_OTHER_CONTEXT);
                    }
                    $payload = $this->buildSessionStartPayload($timeoutInfo['session'], true, $contentLanguage);
                    $this->logAuditEvent('session_resumed', [
                        'user_id' => $userId,
                        'session_id' => (int)$timeoutInfo['session']['id'],
                        'pool_id' => $poolId,
                        'mode' => $mode,
                    ]);
                    return $payload;
                }
                throw new \Exception('Cannot start session while an exam is active for this pool');
            }
        }

        // GitHub #47: question count and time limit the course sets for its counting exam on this
        // pool (pool rule, else course default). null = not set, the exam keeps the old rules.
        $examScope = null;
        if ($courseId !== null) {
            $context = $this->courseService->resolveCoursePoolContext($courseId, $poolId, $userId);
            $questionIds = $context['question_ids'];
            $questions = $this->questionMapper->findDrawCandidatesByIds($questionIds);
            if ($mode === 'exam') {
                $examScope = $context['exam_scope'] ?? null;
            }
        } else {
            $questions = $this->questionMapper->findDrawCandidatesByPoolId($poolId);
        }
        $configuredQuestions = $examScope['questions'] ?? null;
        $configuredMinutes = $examScope['minutes'] ?? null;

        // GitHub #35: an exam started from a course is a counting exam — it can issue the course
        // certificate. Its composition is the server's decision, not the client's: no question-type
        // filter, and at least COURSE_EXAM_MIN_QUESTIONS questions (all eligible ones if the pool
        // has fewer). Without this, limit=1 or a narrow type filter made a certificate a guess.
        $isCourseExam = $mode === 'exam' && $courseId !== null;
        if ($isCourseExam) {
            $questionType = null;
            if ($configuredQuestions !== null) {
                // The course's own count replaces the client's limit and the minimum: it is the
                // instructor's decision, not the client's (GitHub #47).
                $limit = (int)$configuredQuestions;
            } elseif ($limit !== null && $limit > 0) {
                $limit = max($limit, min(self::COURSE_EXAM_MIN_QUESTIONS, count($questions)));
            }
        }

        // Filter by question type if requested (e.g. 'pbq' for simulator-only practice)
        if ($questionType !== null && in_array($questionType, ['single', 'multi', 'open', 'pbq'], true)) {
            $questions = array_values(array_filter($questions, static fn($q) => $q->getQuestionType() === $questionType));
        }

        if (empty($questions)) {
            throw new \Exception('No questions in this pool');
        }

        if ($mode === 'exam') {
            $questions = $this->pickExamQuestionsByBlueprint($questions, $limit, $configuredQuestions !== null);
        } else {
            shuffle($questions);
            if ($limit !== null && $limit > 0 && $limit < count($questions)) {
                $questions = array_slice($questions, 0, $limit);
            }
        }

        $startedAt = time();
        $examAttemptNo = null;
        $effectiveTimeLimit = null;
        if ($mode === 'exam') {
            // Limit, cooldown and attempt number per context (GitHub #47). The active-exam guard
            // above and the closing of open training sessions below stay pool-wide on purpose:
            // they keep a second session from serving as an answer oracle during the exam.
            $this->enforceExamStartPolicy($poolId, $userId, $courseId);
            $examAttemptNo = $this->getExamAttemptNo($poolId, $userId, $courseId);
            if ($configuredMinutes !== null) {
                // GitHub #47: the course's time limit; the client's value is ignored.
                $effectiveTimeLimit = (int)$configuredMinutes * 60;
            } elseif ($configuredQuestions !== null) {
                // GitHub #47: the course set the count but no minutes. The time follows from the
                // questions drawn, by the card's rule (ExamMode.examTimeLimitSeconds: 90 s per
                // question, whole minutes, at most ExamScope::MAX_MINUTES); the client's value is
                // ignored like its limit, so a 500-question exam is not squeezed into 120 minutes
                // and a learner cannot stretch a certificate exam by editing the request.
                $minutes = max(1, (int)round(count($questions) * self::EXAM_SECONDS_PER_QUESTION / 60));
                $effectiveTimeLimit = min($minutes, ExamScope::MAX_MINUTES) * 60;
            } else {
                $requestedLimit = $timeLimitSeconds ?? 600;
                $effectiveTimeLimit = max(60, min(7200, (int)$requestedLimit));
            }

            // SECURITY: auto-complete all open training sessions on the same pool, so they cannot
            // serve as answer oracles during the exam. Only once the exam is certain to start:
            // a start refused for an empty pool, the attempt limit or the cooldown must leave a
            // training session in another tab untouched (audit #85).
            $qb = $this->db->getQueryBuilder();
            $qb->update('learning_sessions')
               ->set('completed_at', $qb->createNamedParameter(time()))
               ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
               ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
               ->andWhere($qb->expr()->eq('mode', $qb->createNamedParameter('training')))
               ->andWhere($qb->expr()->isNull('completed_at'));
            $qb->executeStatement();
        }

        $questionOrder = array_map(static fn($q) => (int)$q->getId(), $questions);
        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_sessions')
           ->values([
               'pool_id' => $qb->createNamedParameter($poolId),
               'course_id' => $qb->createNamedParameter($courseId, $courseId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
               'user_id' => $qb->createNamedParameter($userId),
               'started_at' => $qb->createNamedParameter($startedAt),
               'total_questions' => $qb->createNamedParameter(count($questions)),
               'correct_answers' => $qb->createNamedParameter(0),
               'mode' => $qb->createNamedParameter($mode),
               'time_limit_seconds' => $qb->createNamedParameter($effectiveTimeLimit, $effectiveTimeLimit === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
               'attempt_no' => $qb->createNamedParameter($examAttemptNo, $examAttemptNo === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
               'question_order_json' => $qb->createNamedParameter(json_encode($questionOrder)),
           ]);
        $qb->executeStatement();

        $sessionId = (int)$qb->getLastInsertId();
        $deadlineAt = ($mode === 'exam' && $effectiveTimeLimit !== null) ? ($startedAt + $effectiveTimeLimit) : null;

        $sessionForPayload = [
            'id' => $sessionId,
            'pool_id' => $poolId,
            'course_id' => $courseId,
            'user_id' => $userId,
            'started_at' => $startedAt,
            'time_limit_seconds' => $effectiveTimeLimit,
            'attempt_no' => $examAttemptNo,
            'mode' => $mode,
            'question_order_json' => json_encode($questionOrder),
        ];
        $payload = $this->buildSessionStartPayload($sessionForPayload, false, $contentLanguage);

        $this->logAuditEvent('session_started', [
            'user_id' => $userId,
            'session_id' => $sessionId,
            'pool_id' => $poolId,
            'course_id' => $courseId,
            'mode' => $mode,
            'question_count' => count($questionOrder),
            'time_limit_seconds' => $effectiveTimeLimit,
            'exam_deadline_at' => $deadlineAt,
            'attempt_no' => $examAttemptNo,
        ]);

        return $payload;
    }

    /**
     * Start (or resume) the practice exam an instructor configured for a course (Codeberg #9).
     *
     * Draws the configured number of questions at random from every pool of the course, with a
     * fresh draw on each attempt. Runs through the ordinary exam machinery — no feedback until
     * the end, batch submit, resume — but is marked exam_kind='practice', so it never counts
     * towards a certificate and never locks a pool for the anti-oracle guards.
     *
     * @throws DoesNotExistException if the course does not exist or the user has no access
     * @throws \Exception            if practice exams are off, a certificate-relevant exam is running
     *                               on one of the pools, the attempt policy blocks, or no questions exist
     */
    public function startPracticeExam(int $courseId, string $userId, ?string $lang = null): array {
        $contentLanguage = $this->resolveContentLanguage($lang, $userId);
        $context = $this->courseService->resolveCoursePracticeContext($courseId, $userId);
        /** @var \OCA\Learning\Db\Course $course */
        $course = $context['course'];
        if (!($course->getPracticeEnabled() ?? false)) {
            throw new \Exception('Practice exams are not enabled for this course');
        }
        // Distinct from "no questions": the instructor limited the draw to required pools but
        // marked none, which only they can fix.
        if (($context['required_only'] ?? false) && $context['pool_ids'] === []) {
            throw new \Exception(self::PRACTICE_NO_REQUIRED_POOLS);
        }

        // GitHub #35 (B4): no required-content gate here. A practice exam never counts towards a
        // certificate; the gate locks the counting exam only (see startSession()).

        // A practice review reveals correct answers and explanations. While a certificate-relevant
        // exam runs on any of these pools, that would be an answer oracle for it — so no practice
        // questions are handed out at all, resumed ones included (GitHub #35).
        $checkedPools = [];
        foreach ($context['pool_ids'] as $poolId) {
            $checkedPools[(int)$poolId] = true;
            if ($this->hasActiveExamOnPool($poolId, $userId)) {
                throw new \Exception('Cannot start a practice exam while an exam is active in this course');
            }
        }

        // Resume an open practice exam of this course. Only a course practice exam: a pool
        // practice run (exam_kind 'pool_practice') holds questions of one pool only and may even
        // come from a pool the course draw leaves out (practice_required_only).
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from('learning_sessions')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('mode', $qb->createNamedParameter('exam')))
            ->andWhere($qb->expr()->eq('exam_kind', $qb->createNamedParameter(self::EXAM_KIND_PRACTICE)))
            ->andWhere($qb->expr()->isNull('completed_at'))
            ->orderBy('started_at', 'DESC')
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        $active = $result->fetch();
        $result->closeCursor();
        if ($active) {
            $timeoutInfo = $this->closeExpiredExamSessionIfNeeded($active, $userId, 'start_practice_guard');
            if (!$timeoutInfo['timed_out'] && $timeoutInfo['past_deadline']) {
                throw new \Exception('Exam timed out');
            }
            if (!$timeoutInfo['timed_out'] && !$this->hasAccessToSessionPools($timeoutInfo['session'], $userId)) {
                // A pool of the attempt is no longer reachable (taken out of the course, say): its
                // answers are refused, so the attempt could never be finished, and resuming it
                // would lock the learner out of practice for good. It is discarded like an abort
                // (it never counts) and a new one is drawn from the course as it is now.
                $this->abortSession((int)$active['id'], $userId);
            } elseif (!$timeoutInfo['timed_out']) {
                // The attempt was drawn earlier; a pool may have left the course since. Its own
                // pools are what the oracle guard has to look at.
                foreach ($this->questionMapper->findByIds($this->getSessionQuestionIds($timeoutInfo['session'])) as $q) {
                    $qPool = (int)$q->getPoolId();
                    if (isset($checkedPools[$qPool])) {
                        continue;
                    }
                    $checkedPools[$qPool] = true;
                    if ($this->hasActiveExamOnPool($qPool, $userId)) {
                        throw new \Exception('Cannot start a practice exam while an exam is active in this course');
                    }
                }
                return $this->buildSessionStartPayload($timeoutInfo['session'], true, $contentLanguage);
            }
        }

        $this->enforcePracticeStartPolicy($courseId, $userId);

        $questions = $context['question_ids'] === [] ? [] : $this->questionMapper->findDrawCandidatesByIds($context['question_ids']);
        if ($questions === []) {
            throw new \Exception('No questions in this course');
        }
        return $this->createPracticeSession($course, $courseId, $userId, $questions, $contentLanguage, self::EXAM_KIND_PRACTICE);
    }

    /**
     * Start (or resume) a practice run on one pool of a course — the "Practice run" card in a
     * pool's exam mode (GitHub #35).
     *
     * Same rules as the course practice exam (startPracticeExam): only when the course offers
     * practice exams, marked exam_kind='practice' so it never counts towards a certificate, with
     * the course's practice question count, time limit and pass mark frozen at start. The
     * questions come from this pool only, with the course's filters, curriculum scope and paused
     * questions applied. Never goes through startSession(): that resumes a running counting exam
     * on the pool and applies the counting-exam minimum length, attempt number and policy.
     *
     * @throws DoesNotExistException if the course does not exist, the user has no access, or the
     *                               pool is not part of the course
     * @throws \Exception            if practice exams are off, a counting exam runs on the pool,
     *                               the attempt policy blocks, or the pool has no eligible questions
     */
    public function startPoolPracticeExam(int $poolId, int $courseId, string $userId, ?string $lang = null): array {
        $contentLanguage = $this->resolveContentLanguage($lang, $userId);
        $context = $this->courseService->resolveCoursePoolContext($courseId, $poolId, $userId);
        /** @var \OCA\Learning\Db\Course $course */
        $course = $context['course'];
        if (!($course->getPracticeEnabled() ?? false)) {
            throw new \Exception('Practice exams are not enabled for this course');
        }

        // GitHub #35 (B4): no required-content gate for a practice run (see startPracticeExam()).

        // A practice review reveals correct answers and explanations — while a counting exam runs
        // on this pool, that is an answer oracle for it. Checked before the resume as well: no
        // practice questions are handed out at all while the counting exam runs.
        if ($this->hasActiveExamOnPool($poolId, $userId)) {
            throw new \Exception('Cannot start a practice exam while an exam is active in this course');
        }

        // Resume an open practice run of this course on this pool — never a course practice exam,
        // whose anchor pool_id may be this pool while its questions span the whole course.
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from('learning_sessions')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('mode', $qb->createNamedParameter('exam')))
            ->andWhere($qb->expr()->eq('exam_kind', $qb->createNamedParameter(self::EXAM_KIND_POOL_PRACTICE)))
            ->andWhere($qb->expr()->isNull('completed_at'))
            ->orderBy('started_at', 'DESC')
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        $active = $result->fetch();
        $result->closeCursor();
        if ($active) {
            $timeoutInfo = $this->closeExpiredExamSessionIfNeeded($active, $userId, 'start_practice_guard');
            if (!$timeoutInfo['timed_out'] && $timeoutInfo['past_deadline']) {
                throw new \Exception('Exam timed out');
            }
            if (!$timeoutInfo['timed_out']) {
                return $this->buildSessionStartPayload($timeoutInfo['session'], true, $contentLanguage);
            }
        }

        $this->enforcePracticeStartPolicy($courseId, $userId);

        $questionIds = array_values(array_map('intval', $context['question_ids'] ?? []));
        $questions = $questionIds === [] ? [] : $this->questionMapper->findDrawCandidatesByIds($questionIds);
        if ($questions === []) {
            throw new \Exception('No questions in this pool');
        }
        return $this->createPracticeSession($course, $courseId, $userId, $questions, $contentLanguage, self::EXAM_KIND_POOL_PRACTICE);
    }

    /**
     * Draws and stores a practice attempt with the course's practice question count, time limit
     * and pass mark — shared by the course practice exam and the pool practice run, so the two
     * can never drift apart. $examKind tells them apart for the resume.
     *
     * @param \OCA\Learning\Db\Course $course
     * @param list<\OCA\Learning\Db\Question> $questions the eligible questions (draw candidates), not empty
     * @param self::EXAM_KIND_PRACTICE|self::EXAM_KIND_POOL_PRACTICE $examKind
     */
    private function createPracticeSession(\OCA\Learning\Db\Course $course, int $courseId, string $userId, array $questions, ?string $contentLanguage, string $examKind): array {
        $count = max(1, min(500, (int)($course->getPracticeQuestions() ?? 20)));
        $questions = $this->pickByDifficultyBlend($questions, $count);

        $minutes = max(0, min(600, (int)($course->getPracticeMinutes() ?? 0)));
        $timeLimit = $minutes > 0 ? $minutes * 60 : null;
        $passPercent = max(1, min(100, (int)($course->getPracticePassPercent() ?? 75)));

        $questionOrder = array_map(static fn($q) => (int)$q->getId(), $questions);
        // pool_id is NOT NULL with a cascading FK; it names one of the involved pools. The
        // question list in question_order_json is what actually defines the attempt.
        $anchorPoolId = min(array_map(static fn($q) => (int)$q->getPoolId(), $questions));
        $attemptNo = $this->getPracticeAttemptNo($courseId, $userId);
        $startedAt = time();

        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_sessions')
           ->values([
               'pool_id' => $qb->createNamedParameter($anchorPoolId, IQueryBuilder::PARAM_INT),
               'course_id' => $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT),
               'user_id' => $qb->createNamedParameter($userId),
               'started_at' => $qb->createNamedParameter($startedAt),
               'total_questions' => $qb->createNamedParameter(count($questions)),
               'correct_answers' => $qb->createNamedParameter(0),
               'mode' => $qb->createNamedParameter('exam'),
               'exam_kind' => $qb->createNamedParameter($examKind),
               'pass_percent' => $qb->createNamedParameter($passPercent, IQueryBuilder::PARAM_INT),
               'time_limit_seconds' => $qb->createNamedParameter($timeLimit, $timeLimit === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
               'attempt_no' => $qb->createNamedParameter($attemptNo, IQueryBuilder::PARAM_INT),
               'question_order_json' => $qb->createNamedParameter(json_encode($questionOrder)),
           ]);
        $qb->executeStatement();
        $sessionId = (int)$qb->getLastInsertId();

        $session = [
            'id' => $sessionId,
            'pool_id' => $anchorPoolId,
            'course_id' => $courseId,
            'user_id' => $userId,
            'started_at' => $startedAt,
            'time_limit_seconds' => $timeLimit,
            'attempt_no' => $attemptNo,
            'mode' => 'exam',
            'exam_kind' => $examKind,
            'pass_percent' => $passPercent,
            'question_order_json' => json_encode($questionOrder),
        ];

        $this->logAuditEvent('session_started', [
            'user_id' => $userId,
            'session_id' => $sessionId,
            'pool_id' => $anchorPoolId,
            'course_id' => $courseId,
            'mode' => 'exam',
            'exam_kind' => $examKind,
            'question_count' => count($questionOrder),
            'time_limit_seconds' => $timeLimit,
            'attempt_no' => $attemptNo,
        ]);

        return $this->buildSessionStartPayload($session, false, $contentLanguage);
    }

    private function getPracticeAttemptNo(int $courseId, string $userId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*)'))
            ->from('learning_sessions')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->in('exam_kind', $qb->createNamedParameter(self::PRACTICE_EXAM_KINDS, IQueryBuilder::PARAM_STR_ARRAY)));
        $result = $qb->executeQuery();
        $count = (int)$result->fetchOne();
        $result->closeCursor();
        return $count + 1;
    }

    /** The admin's exam attempt limit and cooldown, counted over a course's practice exams. */
    private function enforcePracticeStartPolicy(int $courseId, string $userId): void {
        $now = time();
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*)'))
            ->from('learning_sessions')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->in('exam_kind', $qb->createNamedParameter(self::PRACTICE_EXAM_KINDS, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->gte('started_at', $qb->createNamedParameter($now - 86400)));
        $result = $qb->executeQuery();
        $attemptsLast24h = (int)$result->fetchOne();
        $result->closeCursor();
        if ($attemptsLast24h >= $this->getExamAttemptLimitPerDay()) {
            throw new \Exception('Exam attempt limit reached for the last 24 hours');
        }

        $cooldownMinutes = $this->getExamAttemptCooldownMinutes();
        if ($cooldownMinutes > 0) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('started_at')
                ->from('learning_sessions')
                ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->andWhere($qb->expr()->in('exam_kind', $qb->createNamedParameter(self::PRACTICE_EXAM_KINDS, IQueryBuilder::PARAM_STR_ARRAY)))
                ->orderBy('started_at', 'DESC')
                ->setMaxResults(1);
            $result = $qb->executeQuery();
            $lastStartedAt = (int)($result->fetchOne() ?: 0);
            $result->closeCursor();
            if ($lastStartedAt > 0 && $now < $lastStartedAt + ($cooldownMinutes * 60)) {
                throw new \Exception('Exam cooldown active');
            }
        }
    }

    /**
     * Random draw of exactly $count questions (all of them if fewer exist), aiming for the same
     * 30/40/30 easy/medium/hard mix as the exam blueprint. Unlike pickExamQuestionsByBlueprint,
     * PBQs get no guaranteed slots: the instructor's question count is a promise to the learner.
     */
    private function pickByDifficultyBlend(array $questions, int $count): array {
        shuffle($questions);
        if ($count >= count($questions)) {
            return $questions;
        }
        $buckets = ['easy' => [], 'medium' => [], 'hard' => []];
        foreach ($questions as $q) {
            $buckets[$this->difficultyBucket($q->getDifficulty())][] = $q;
        }
        $targets = [
            'easy'   => (int)floor($count * 0.3),
            'medium' => (int)floor($count * 0.4),
            'hard'   => (int)floor($count * 0.3),
        ];
        $selected = [];
        foreach ($targets as $bucket => $target) {
            $take = min($target, count($buckets[$bucket]));
            $selected = array_merge($selected, array_slice($buckets[$bucket], 0, $take));
            $buckets[$bucket] = array_slice($buckets[$bucket], $take);
        }
        if (count($selected) < $count) {
            $remaining = array_merge($buckets['easy'], $buckets['medium'], $buckets['hard']);
            shuffle($remaining);
            $selected = array_merge($selected, array_slice($remaining, 0, $count - count($selected)));
        }
        shuffle($selected);
        return $selected;
    }

    private function getAllCorrectAnswers(int $questionId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'text')
           ->from('learning_answers')
           ->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)))
           ->andWhere($qb->expr()->eq('is_correct', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)))
           ->orderBy('position', 'ASC');
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        return $rows;
    }

    private function getQuestionType(int $questionId): string {
        $qb = $this->db->getQueryBuilder();
        $qb->select('question_type')->from('learning_questions')
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($questionId)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row ? ($row['question_type'] ?? 'single') : 'single';
    }

    public function submitAnswer(int $sessionId, int $questionId, ?int $answerId, string $userId, ?array $answerIds = null, ?string $answerText = null, ?array $pbqAnswers = null, ?string $lang = null): array {
        $session = $this->verifySessionOwnership($sessionId, $userId);
        $this->assertSessionPoolAccess($session, $userId);
        $timeoutInfo = $this->closeExpiredExamSessionIfNeeded($session, $userId, 'submit_answer');
        $session = $timeoutInfo['session'];
        if ($timeoutInfo['timed_out']) {
            throw new \Exception('Exam timed out');
        }
        $contentLanguage = $this->resolveContentLanguage($lang, $userId);
        $mode = $session['mode'] ?? 'training';

        // Block submissions to completed sessions
        if (!empty($session['completed_at'])) {
            throw new \Exception('Session already completed');
        }

        // SECURITY: Block individual answer submission during exams (prevents answer oracle)
        if (($session['mode'] ?? 'training') === 'exam') {
            throw new \Exception('Individual answers not allowed during exam');
        }

        $sessionQuestionIds = $this->getSessionQuestionIds($session);
        if (!empty($sessionQuestionIds) && !in_array((int)$questionId, $sessionQuestionIds, true)) {
            return ['error' => 'Question not part of this session'];
        }

        // SECURITY: Defense-in-depth — suppress correct answers if user has active exam on same pool
        $poolId = (int)$session['pool_id'];
        $suppressAnswers = $this->hasActiveExamOnPool($poolId, $userId);
        if ($suppressAnswers) {
            $this->logSecurityEvent('suppressed_single_submit', [
                'user_id' => $userId,
                'session_id' => $sessionId,
                'pool_id' => $poolId,
                'question_id' => $questionId,
                'mode' => $mode,
            ]);
        }

        if (!$this->questionBelongsToSession($session, (int)$questionId, $sessionQuestionIds)) {
            throw new \Exception('Question not in this session pool');
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select('id')
           ->from('learning_user_answers')
           ->where($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId)))
           ->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)))
           ->setMaxResults(1);
        $dupResult = $qb->executeQuery();
        $dupRow = $dupResult->fetch();
        $dupResult->closeCursor();
        if ($dupRow) {
            throw new \Exception('Question already answered in this session');
        }

        // Open-question path
        $qType = $this->getQuestionType($questionId);
        if ($qType === 'open') {
            if ($answerText === null || trim($answerText) === '') {
                throw new \Exception('Answer text required for open questions');
            }
            if ($answerIds !== null || $answerId !== null) {
                throw new \Exception('Answer IDs not allowed for open questions');
            }
            $correctAnswers = $this->getAllCorrectAnswers($questionId);
            $correctAnswers = $this->translationService->translateAnswerRows($correctAnswers, $contentLanguage);
            $modelText = $correctAnswers[0]['text'] ?? '';
            $isCorrect = QuestionService::isOpenAnswerCorrect($answerText, $modelText);

            $qb = $this->db->getQueryBuilder();
            $qb->insert('learning_user_answers')->values([
                'session_id' => $qb->createNamedParameter($sessionId),
                'question_id' => $qb->createNamedParameter($questionId),
                'answer_id' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
                'answer_ids' => $qb->createNamedParameter(json_encode(['text' => $answerText])),
                'is_correct' => $qb->createNamedParameter($isCorrect, \PDO::PARAM_BOOL),
                'answered_at' => $qb->createNamedParameter(time())
            ]);
            $this->storeAnswer($qb, $sessionId, $isCorrect);

            $xpEarned = ($isCorrect && !$suppressAnswers) ? $this->awardPerQuestionXp($userId, $mode) : 0;

            if ($suppressAnswers) {
                return [
                    'recorded' => true,
                    'suppressed' => true,
                ];
            }

            // Get explanation
            $qb = $this->db->getQueryBuilder();
            $qb->select('explanation')
               ->from('learning_questions')
               ->where($qb->expr()->eq('id', $qb->createNamedParameter($questionId)));
            $result = $qb->executeQuery();
            $qRow = $result->fetch();
            $result->closeCursor();

            $openResult = [
                'is_correct' => $isCorrect,
                'correct_answer_text' => $modelText,
                'user_answer_text' => $answerText,
                'explanation' => $qRow ? $qRow['explanation'] : null,
                'xp_earned' => $xpEarned,
            ] + $this->richFeedbackFor($questionId, $contentLanguage, $userId);
            if (!$isCorrect) {
                $openResult['wrong_answers_on_pool'] = $this->countRecentWrongAnswersOnPool($userId, $poolId);
            }
            return $openResult;
        }

        // PBQ path
        if ($qType === 'pbq') {
            $pbqAnswers = $pbqAnswers ?? [];
            $qb2 = $this->db->getQueryBuilder();
            $qb2->select('pbq_subtype', 'pbq_config', 'explanation')
                ->from('learning_questions')
                ->where($qb2->expr()->eq('id', $qb2->createNamedParameter($questionId, \PDO::PARAM_INT)));
            $qRes2 = $qb2->executeQuery();
            $qRow2 = $qRes2->fetch();
            $qRes2->closeCursor();

            [$isCorrect, $points, $maxPoints] = $this->scorePbqAnswer(
                $qRow2['pbq_subtype'] ?? '',
                json_decode($qRow2['pbq_config'] ?? '{}', true) ?: [],
                $pbqAnswers
            );
            $pbqIsCorrect = $maxPoints > 0 && ($points / $maxPoints) >= 0.5;

            $pbqMeta = json_encode([
                'pbq' => true,
                'answers' => $pbqAnswers,
                'points' => $points,
                'max_points' => $maxPoints,
            ]);

            $qb = $this->db->getQueryBuilder();
            $qb->insert('learning_user_answers')->values([
                'session_id' => $qb->createNamedParameter($sessionId),
                'question_id' => $qb->createNamedParameter($questionId),
                'answer_id' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
                'answer_ids' => $qb->createNamedParameter($pbqMeta),
                'is_correct' => $qb->createNamedParameter($pbqIsCorrect, \PDO::PARAM_BOOL),
                'answered_at' => $qb->createNamedParameter(time()),
            ]);
            $this->storeAnswer($qb, $sessionId, $pbqIsCorrect);

            if ($suppressAnswers) {
                return [
                    'recorded' => true,
                    'suppressed' => true,
                    'pbq_points' => null,
                    'pbq_max_points' => null,
                ];
            }

            $xpEarned = $pbqIsCorrect ? $this->awardPerQuestionXp($userId, $mode) : 0;

            return [
                'is_correct' => $pbqIsCorrect,
                'pbq_points' => $points,
                'pbq_max_points' => $maxPoints,
                'explanation' => $qRow2['explanation'] ?? null,
                'xp_earned' => $xpEarned,
            ] + $this->richFeedbackFor($questionId, $contentLanguage, $userId);
        }

        // Multi-select path
        if ($answerIds !== null && count($answerIds) > 0) {
            // Validate all answer IDs belong to this question
            foreach ($answerIds as $aid) {
                $qb = $this->db->getQueryBuilder();
                $qb->select('id')
                   ->from('learning_answers')
                   ->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$aid)))
                   ->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)));
                $vResult = $qb->executeQuery();
                $vRow = $vResult->fetch();
                $vResult->closeCursor();
                if (!$vRow) {
                    throw new \Exception('Answer not found for this question');
                }
            }

            // Get correct answer IDs
            $correctRows = $this->getAllCorrectAnswers($questionId);
            $translatedCorrectRows = $this->translationService->translateAnswerRows($correctRows, $contentLanguage);
            $correctIds = array_map(fn($r) => (int)$r['id'], $correctRows);
            $userIds = array_map('intval', $answerIds);
            sort($correctIds);
            sort($userIds);
            $isCorrect = ($userIds === $correctIds);

            // Insert user answer row with answer_ids JSON
            $qb = $this->db->getQueryBuilder();
            $qb->insert('learning_user_answers')
               ->values([
                   'session_id' => $qb->createNamedParameter($sessionId),
                   'question_id' => $qb->createNamedParameter($questionId),
                   'answer_id' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
                   'answer_ids' => $qb->createNamedParameter(json_encode($userIds)),
                   'is_correct' => $qb->createNamedParameter($isCorrect, \PDO::PARAM_BOOL),
                   'answered_at' => $qb->createNamedParameter(time())
               ]);
            $this->storeAnswer($qb, $sessionId, $isCorrect);

            $xpEarned = ($isCorrect && !$suppressAnswers) ? $this->awardPerQuestionXp($userId, $mode) : 0;

            // SECURITY: Suppress correct answers if active exam on same pool
            if ($suppressAnswers) {
                return [
                    'recorded' => true,
                    'suppressed' => true,
                ];
            }

            $correctTexts = array_map(fn($r) => $r['text'], $translatedCorrectRows);
            $multiResult = [
                'is_correct' => $isCorrect,
                'correct_answer_id' => !empty($correctIds) ? $correctIds[0] : null,
                'correct_answer_text' => !empty($correctTexts) ? $correctTexts[0] : '',
                'correct_answer_ids' => $correctIds,
                'correct_answer_texts' => $correctTexts,
                'xp_earned' => $xpEarned,
            ] + $this->richFeedbackFor($questionId, $contentLanguage, $userId);
            if (!$isCorrect) {
                $multiResult['wrong_answers_on_pool'] = $this->countRecentWrongAnswersOnPool($userId, $poolId);
            }
            return $multiResult;
        }

        // Single-select path (original logic)
        $qb = $this->db->getQueryBuilder();
        $qb->select('is_correct')
           ->from('learning_answers')
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($answerId)))
           ->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();

        if (!$row) {
            throw new \Exception('Answer not found for this question');
        }

        $isCorrect = filter_var($row['is_correct'], FILTER_VALIDATE_BOOLEAN);
        $correctRows = null;
        if ($isCorrect) {
            // Exact set, as in the multi-select path: one correct option of a question with several
            // correct options is not the full answer.
            $correctRows = $this->getAllCorrectAnswers($questionId);
            $isCorrect = QuestionService::isExactSingleAnswer(array_map(static fn(array $r): int => (int)$r['id'], $correctRows), (int)$answerId);
        }

        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_user_answers')
           ->values([
               'session_id' => $qb->createNamedParameter($sessionId),
               'question_id' => $qb->createNamedParameter($questionId),
               'answer_id' => $qb->createNamedParameter($answerId),
               'is_correct' => $qb->createNamedParameter($isCorrect, \PDO::PARAM_BOOL),
               'answered_at' => $qb->createNamedParameter(time())
           ]);
        $this->storeAnswer($qb, $sessionId, $isCorrect);

        $xpEarned = ($isCorrect && !$suppressAnswers) ? $this->awardPerQuestionXp($userId, $mode) : 0;

        // SECURITY: Suppress correct answers if active exam on same pool
        if ($suppressAnswers) {
            return [
                'recorded' => true,
                'suppressed' => true,
            ];
        }

        // Return all correct answers info
        $correctRows ??= $this->getAllCorrectAnswers($questionId);
        $translatedCorrectRows = $this->translationService->translateAnswerRows($correctRows, $contentLanguage);
        $correctIds = array_map(fn($r) => (int)$r['id'], $correctRows);
        $correctTexts = array_map(fn($r) => $r['text'], $translatedCorrectRows);

        $result = [
            'is_correct' => $isCorrect,
            'correct_answer_id' => !empty($correctIds) ? $correctIds[0] : null,
            'correct_answer_text' => !empty($correctTexts) ? $correctTexts[0] : '',
            'correct_answer_ids' => $correctIds,
            'correct_answer_texts' => $correctTexts,
            'xp_earned' => $xpEarned,
        ] + $this->richFeedbackFor($questionId, $contentLanguage, $userId);

        // TRIG-02: After a wrong answer, check if user has ≥5 wrong answers on this pool
        // in recent sessions (last 30 days). Frontend uses this to show the "generate summary" button.
        if (!$isCorrect) {
            $result['wrong_answers_on_pool'] = $this->countRecentWrongAnswersOnPool($userId, $poolId);
        }

        return $result;
    }

    /**
     * TRIG-02: Count wrong answers for this user on this pool in the last 30 days.
     *
     * Used to detect the "5 wrong answers on same topic" threshold. Counted by the question's own
     * pool: a practice attempt is stored on one anchor pool but answers questions of several.
     * Never throws — returns 0 on error.
     */
    private function countRecentWrongAnswersOnPool(string $userId, int $poolId): int {
        try {
            $cutoff = time() - (30 * 86400);
            $qb = $this->db->getQueryBuilder();
            $expr = $qb->expr();
            $qb->select($qb->createFunction('COUNT(ua.id) AS cnt'))
               ->from('learning_user_answers', 'ua')
               ->innerJoin('ua', 'learning_sessions', 's', $expr->eq('ua.session_id', 's.id'))
               ->innerJoin('ua', 'learning_questions', 'q', $expr->eq('ua.question_id', 'q.id'))
               ->where($expr->eq('s.user_id', $qb->createNamedParameter($userId)))
               ->andWhere($expr->eq('q.pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)))
               ->andWhere($expr->eq('ua.is_correct', $qb->createNamedParameter(false, \PDO::PARAM_BOOL)))
               ->andWhere($expr->gte('ua.answered_at', $qb->createNamedParameter($cutoff)));
            $result = $qb->executeQuery();
            $cnt = (int)$result->fetchOne();
            $result->closeCursor();
            return $cnt;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function submitBatch(int $sessionId, array $answers, string $userId, ?string $lang = null): array {
        $session = $this->verifySessionOwnership($sessionId, $userId);
        $this->assertSessionPoolAccess($session, $userId);
        $timeoutInfo = $this->closeExpiredExamSessionIfNeeded($session, $userId, 'submit_batch');
        $session = $timeoutInfo['session'];
        if ($timeoutInfo['timed_out']) {
            throw new \Exception('Exam timed out');
        }
        $contentLanguage = $this->resolveContentLanguage($lang, $userId);

        // Block submissions to completed sessions
        if (!empty($session['completed_at'])) {
            throw new \Exception('Session already completed');
        }

        $poolId = (int)$session['pool_id'];
        $isExam = (($session['mode'] ?? 'training') === 'exam');
        $sessionQuestionIds = $this->getSessionQuestionIds($session);

        // SECURITY: Also suppress answers for training sessions if user has active exam on same pool
        $suppressAnswers = $isExam || $this->hasActiveExamOnPool($poolId, $userId);
        if ($suppressAnswers) {
            $this->logSecurityEvent('suppressed_batch_submit', [
                'user_id' => $userId,
                'session_id' => $sessionId,
                'pool_id' => $poolId,
                'answers_count' => count($answers),
                'mode' => $session['mode'] ?? 'training',
                'exam_mode' => $isExam,
            ]);
        }

        // S3: Validate batch size against session's question count
        $maxAnswers = (int)$session['total_questions'];
        if (count($answers) > $maxAnswers) {
            throw new \Exception('Batch size exceeds session question count');
        }

        $results = [];
        $awardImmediateXp = !$suppressAnswers && !$isExam;
        $xpPerCorrect = 0;
        if ($awardImmediateXp) {
            $streak = $this->streakService->getStreak($userId, true);
            $xpPerCorrect = $this->xpService->applyMultiplier(5, (int)$streak['current_streak']);
        }
        $batchXpEarned = 0;
        foreach ($answers as $entry) {
            $questionId = (int)$entry['questionId'];
            $entryAnswerIds = $entry['answerIds'] ?? null;
            $entryAnswerText = $entry['answerText'] ?? null;
            $answerId = isset($entry['answerId']) ? (int)$entry['answerId'] : null;

            if (!empty($sessionQuestionIds) && !in_array($questionId, $sessionQuestionIds, true)) {
                $results[] = ['questionId' => $questionId, 'error' => 'Question not part of this session'];
                continue;
            }

            // Validate question belongs to this session (its pool, or a practice exam's drawn list)
            if (!$this->questionBelongsToSession($session, $questionId, $sessionQuestionIds)) {
                $results[] = ['questionId' => $questionId, 'error' => 'Question not in session pool'];
                continue;
            }

            // Skip if already answered
            $qb = $this->db->getQueryBuilder();
            $qb->select('id')
               ->from('learning_user_answers')
               ->where($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId)))
               ->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)))
               ->setMaxResults(1);
            $dupResult = $qb->executeQuery();
            $dupRow = $dupResult->fetch();
            $dupResult->closeCursor();
            if ($dupRow) {
                $results[] = ['questionId' => $questionId, 'error' => 'Already answered'];
                continue;
            }

            // Open-question path in batch
            $batchQType = $this->getQuestionType($questionId);
            if ($batchQType === 'open') {
                if ($entryAnswerText === null || !is_string($entryAnswerText) || trim($entryAnswerText) === '') {
                    $results[] = ['questionId' => $questionId, 'error' => 'Answer text required'];
                    continue;
                }
                if ($entryAnswerIds !== null) {
                    $results[] = ['questionId' => $questionId, 'error' => 'Answer IDs not allowed for open questions'];
                    continue;
                }
                if (mb_strlen($entryAnswerText) > 2000) {
                    $results[] = ['questionId' => $questionId, 'error' => 'Answer text too long (max 2000 chars)'];
                    continue;
                }
                $correctRows = $this->getAllCorrectAnswers($questionId);
                $translatedCorrectRows = $this->translationService->translateAnswerRows($correctRows, $contentLanguage);
                $modelText = $translatedCorrectRows[0]['text'] ?? '';
                $isCorrect = QuestionService::isOpenAnswerCorrect($entryAnswerText, $modelText);

                $qb = $this->db->getQueryBuilder();
                $qb->insert('learning_user_answers')->values([
                    'session_id' => $qb->createNamedParameter($sessionId),
                    'question_id' => $qb->createNamedParameter($questionId),
                    'answer_id' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
                    'answer_ids' => $qb->createNamedParameter(json_encode(['text' => $entryAnswerText])),
                    'is_correct' => $qb->createNamedParameter($isCorrect, \PDO::PARAM_BOOL),
                    'answered_at' => $qb->createNamedParameter(time())
                ]);
                $this->storeAnswer($qb, $sessionId, $isCorrect);

                if ($isCorrect) {
                    $batchXpEarned += $xpPerCorrect;
                }

                if ($suppressAnswers) {
                    $results[] = [
                        'questionId' => $questionId,
                        'recorded' => true,
                        'suppressed' => true,
                    ];
                } else {
                    $results[] = [
                        'questionId' => $questionId,
                        'is_correct' => $isCorrect,
                        'correct_answer_text' => $modelText,
                        'user_answer_text' => $entryAnswerText,
                        'xp_earned' => ($awardImmediateXp && $isCorrect) ? $xpPerCorrect : 0,
                    ];
                }
                continue;
            }

            // PBQ path
            if ($batchQType === 'pbq') {
                $pbqUserAnswers = $entry['pbqAnswers'] ?? [];
                if (is_string($pbqUserAnswers)) {
                    $pbqUserAnswers = json_decode($pbqUserAnswers, true) ?? [];
                }

                // Fetch pbq_subtype and pbq_config for scoring
                $qb2 = $this->db->getQueryBuilder();
                $qb2->select('pbq_subtype', 'pbq_config')
                    ->from('learning_questions')
                    ->where($qb2->expr()->eq('id', $qb2->createNamedParameter($questionId, \PDO::PARAM_INT)));
                $qRes2 = $qb2->executeQuery();
                $qRow = $qRes2->fetch();
                $qRes2->closeCursor();

                [$isCorrect, $points, $maxPoints] = $this->scorePbqAnswer(
                    $qRow['pbq_subtype'] ?? '',
                    json_decode($qRow['pbq_config'] ?? '{}', true) ?: [],
                    is_array($pbqUserAnswers) ? $pbqUserAnswers : []
                );

                $pbqMeta = json_encode([
                    'pbq' => true,
                    'answers' => $pbqUserAnswers,
                    'points' => $points,
                    'max_points' => $maxPoints,
                ]);
                $pbqIsCorrect = $maxPoints > 0 && ($points / $maxPoints) >= 0.5;

                $qb = $this->db->getQueryBuilder();
                $qb->insert('learning_user_answers')->values([
                    'session_id' => $qb->createNamedParameter($sessionId),
                    'question_id' => $qb->createNamedParameter($questionId),
                    'answer_id' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
                    'answer_ids' => $qb->createNamedParameter($pbqMeta),
                    'is_correct' => $qb->createNamedParameter($pbqIsCorrect, \PDO::PARAM_BOOL),
                    'answered_at' => $qb->createNamedParameter(time()),
                ]);
                $this->storeAnswer($qb, $sessionId, $pbqIsCorrect);

                if ($pbqIsCorrect) {
                    if ($awardImmediateXp) {
                        $batchXpEarned += $xpPerCorrect;
                    }
                }

                if ($suppressAnswers) {
                    $results[] = [
                        'questionId' => $questionId,
                        'recorded' => true,
                        'suppressed' => true,
                    ];
                } else {
                    $results[] = [
                        'questionId' => $questionId,
                        'is_correct' => $pbqIsCorrect,
                        'pbq_points' => $points,
                        'pbq_max_points' => $maxPoints,
                    ];
                }
                continue;
            }

            // Multi-select path
            if (is_array($entryAnswerIds) && count($entryAnswerIds) > 0) {
                // Validate all answer IDs
                $allValid = true;
                foreach ($entryAnswerIds as $aid) {
                    $qb = $this->db->getQueryBuilder();
                    $qb->select('id')
                       ->from('learning_answers')
                       ->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$aid)))
                       ->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)));
                    $vResult = $qb->executeQuery();
                    $vRow = $vResult->fetch();
                    $vResult->closeCursor();
                    if (!$vRow) {
                        $allValid = false;
                        break;
                    }
                }
                if (!$allValid) {
                    $results[] = ['questionId' => $questionId, 'error' => 'Answer not found'];
                    continue;
                }

                $correctRows = $this->getAllCorrectAnswers($questionId);
                $translatedCorrectRows = $this->translationService->translateAnswerRows($correctRows, $contentLanguage);
                $correctIds = array_map(fn($r) => (int)$r['id'], $correctRows);
                $userIds = array_map('intval', $entryAnswerIds);
                sort($correctIds);
                sort($userIds);
                $isCorrect = ($userIds === $correctIds);

                $qb = $this->db->getQueryBuilder();
                $qb->insert('learning_user_answers')
                   ->values([
                       'session_id' => $qb->createNamedParameter($sessionId),
                       'question_id' => $qb->createNamedParameter($questionId),
                       'answer_id' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
                       'answer_ids' => $qb->createNamedParameter(json_encode($userIds)),
                       'is_correct' => $qb->createNamedParameter($isCorrect, \PDO::PARAM_BOOL),
                       'answered_at' => $qb->createNamedParameter(time())
                   ]);
                $this->storeAnswer($qb, $sessionId, $isCorrect);

                if ($isCorrect) {
                    $batchXpEarned += $xpPerCorrect;
                }

                // SECURITY: Suppress correct answers during active exam
                if ($suppressAnswers) {
                    $results[] = [
                        'questionId' => $questionId,
                        'recorded' => true,
                        'suppressed' => true,
                    ];
                } else {
                    $correctTexts = array_map(fn($r) => $r['text'], $translatedCorrectRows);
                    $results[] = [
                        'questionId' => $questionId,
                        'is_correct' => $isCorrect,
                        'correct_answer_id' => !empty($correctIds) ? $correctIds[0] : null,
                        'correct_answer_text' => !empty($correctTexts) ? $correctTexts[0] : '',
                        'correct_answer_ids' => $correctIds,
                        'correct_answer_texts' => $correctTexts,
                        'xp_earned' => ($awardImmediateXp && $isCorrect) ? $xpPerCorrect : 0,
                    ];
                }
                continue;
            }

            // Single-select path
            if ($answerId === null) {
                $results[] = ['questionId' => $questionId, 'error' => 'No answer provided'];
                continue;
            }

            $qb = $this->db->getQueryBuilder();
            $qb->select('is_correct')
               ->from('learning_answers')
               ->where($qb->expr()->eq('id', $qb->createNamedParameter($answerId)))
               ->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)));
            $result = $qb->executeQuery();
            $row = $result->fetch();
            $result->closeCursor();

            if (!$row) {
                $results[] = ['questionId' => $questionId, 'error' => 'Answer not found'];
                continue;
            }

            $isCorrect = filter_var($row['is_correct'], FILTER_VALIDATE_BOOLEAN);
            $correctRows = null;
            if ($isCorrect) {
                // Exact set, as in the multi-select path: one correct option of a question with
                // several correct options is not the full answer.
                $correctRows = $this->getAllCorrectAnswers($questionId);
                $isCorrect = QuestionService::isExactSingleAnswer(array_map(static fn(array $r): int => (int)$r['id'], $correctRows), (int)$answerId);
            }

            $qb = $this->db->getQueryBuilder();
            $qb->insert('learning_user_answers')
               ->values([
                   'session_id' => $qb->createNamedParameter($sessionId),
                   'question_id' => $qb->createNamedParameter($questionId),
                   'answer_id' => $qb->createNamedParameter($answerId),
                   'is_correct' => $qb->createNamedParameter($isCorrect, \PDO::PARAM_BOOL),
                   'answered_at' => $qb->createNamedParameter(time())
               ]);
            $this->storeAnswer($qb, $sessionId, $isCorrect);

            if ($isCorrect) {
                $batchXpEarned += $xpPerCorrect;
            }

            // SECURITY: Suppress correct answers during active exam
            if ($suppressAnswers) {
                $results[] = [
                    'questionId' => $questionId,
                    'recorded' => true,
                    'suppressed' => true,
                ];
            } else {
                $correctRows ??= $this->getAllCorrectAnswers($questionId);
                $translatedCorrectRows = $this->translationService->translateAnswerRows($correctRows, $contentLanguage);
                $correctIds = array_map(fn($r) => (int)$r['id'], $correctRows);
                $correctTexts = array_map(fn($r) => $r['text'], $translatedCorrectRows);

                $results[] = [
                    'questionId' => $questionId,
                    'is_correct' => $isCorrect,
                    'correct_answer_id' => !empty($correctIds) ? $correctIds[0] : null,
                    'correct_answer_text' => !empty($correctTexts) ? $correctTexts[0] : '',
                    'correct_answer_ids' => $correctIds,
                    'correct_answer_texts' => $correctTexts,
                    'xp_earned' => ($awardImmediateXp && $isCorrect) ? $xpPerCorrect : 0,
                ];
            }
        }

        if ($batchXpEarned > 0) {
            $this->xpService->incrementLeitnerXp($userId, $batchXpEarned, false, false);
            $this->cacheFactory->createDistributed('learning')->remove('user_state_' . $userId);
        }

        $this->logAuditEvent('batch_submitted', [
            'user_id' => $userId,
            'session_id' => $sessionId,
            'pool_id' => $poolId,
            'mode' => $session['mode'] ?? 'training',
            'submitted_count' => count($answers),
            'processed_count' => count($results),
            'batch_xp_earned' => $batchXpEarned,
        ]);

        return $results;
    }

    private function scorePbqAnswer(string $subtype, array $config, array $userAnswers): array {
        $points = 0;
        $maxPoints = 0;
        switch ($subtype) {
            case 'dropdown':
                foreach (($config['questions'] ?? []) as $q) {
                    if (($q['scorable'] ?? true) !== true) {
                        continue;
                    }
                    $maxPoints++;
                    // A preset initial_value is shown as selected and only a change is submitted, so
                    // an untouched row answers with it — as switch/routing fall back to 'initial'
                    // (audit #186). Keep both scorers (Training/Leitner) in step.
                    $actual = $userAnswers[$q['id']] ?? ($q['initial_value'] ?? null);
                    if ($actual !== null && $actual === ($q['correct'] ?? null)) {
                        $points++;
                    }
                }
                break;
            case 'placement':
                foreach (($config['positions'] ?? []) as $pos) {
                    $maxPoints++;
                    $expected = $pos['correct'] ?? null;
                    $actual = $userAnswers[$pos['id']] ?? null;
                    $isMatch = is_array($expected) ? in_array($actual, $expected, true) : $actual === $expected;
                    if ($actual !== null && $isMatch) {
                        $points++;
                    }
                }
                break;
            case 'cli':
                foreach (($config['evaluation'] ?? []) as $ev) {
                    $maxPoints += ($ev['points'] ?? 1);
                    $history = $userAnswers[$ev['terminal']] ?? [];
                    $allCmds = is_array($history) ? implode("\n", $history) : (string)$history;
                    $pattern = $ev['required_pattern'] ?? '';
                    if (strlen($pattern) > 0 && strlen($pattern) <= 200) {
                        try {
                            if (@preg_match('/' . addcslashes($pattern, '/') . '/i', $allCmds) === 1) {
                                $points += ($ev['points'] ?? 1);
                            }
                        } catch (\Throwable $e) {
                            // invalid pattern, skip
                        }
                    }
                }
                break;
            case 'cable':
                foreach (($config['questions'] ?? []) as $q) {
                    $maxPoints += 2;
                    if (isset($userAnswers[$q['cable_id'] . '_problem']) && $userAnswers[$q['cable_id'] . '_problem'] === $q['correct_problem']) {
                        $points++;
                    }
                    if (isset($userAnswers[$q['cable_id'] . '_solution']) && $userAnswers[$q['cable_id'] . '_solution'] === $q['correct_solution']) {
                        $points++;
                    }
                }
                break;
            case 'multi_panel':
                foreach ((($config['cli'] ?? [])['evaluation'] ?? []) as $ev) {
                    $maxPoints += ($ev['points'] ?? 1);
                    $history = ($userAnswers['cli'] ?? [])[$ev['terminal']] ?? [];
                    $allCmds = is_array($history) ? implode("\n", $history) : (string)$history;
                    $pattern = $ev['required_pattern'] ?? '';
                    if (strlen($pattern) > 0 && strlen($pattern) <= 200) {
                        try {
                            if (@preg_match('/' . addcslashes($pattern, '/') . '/i', $allCmds) === 1) {
                                $points += ($ev['points'] ?? 1);
                            }
                        } catch (\Throwable $e) {
                            // invalid pattern, skip
                        }
                    }
                }
                foreach ((($config['dropdown'] ?? [])['questions'] ?? []) as $q) {
                    if (($q['scorable'] ?? true) !== true) {
                        continue;
                    }
                    $maxPoints++;
                    $actual = ($userAnswers['dropdown'] ?? [])[$q['id']] ?? ($q['initial_value'] ?? null);
                    if ($actual !== null && $actual === ($q['correct'] ?? null)) {
                        $points++;
                    }
                }
                foreach ((($config['placement'] ?? [])['positions'] ?? []) as $pos) {
                    $maxPoints++;
                    $expected = $pos['correct'] ?? null;
                    $actual = (($userAnswers['placement'] ?? [])[$pos['id']] ?? null);
                    $isMatch = is_array($expected) ? in_array($actual, $expected, true) : $actual === $expected;
                    if ($actual !== null && $isMatch) {
                        $points++;
                    }
                }
                break;
            case 'switch_config':
                foreach (($config['switches'] ?? []) as $device) {
                    foreach (($device['ports'] ?? []) as $port) {
                        $expected = $port['correct'] ?? null;
                        if (!is_array($expected)) {
                            continue;
                        }
                        $answer = $userAnswers[$port['id']] ?? [];
                        $initial = $port['initial'] ?? [];

                        $maxPoints++;
                        $effectiveStatus = $answer['status'] ?? $initial['status'] ?? 'Enabled';
                        if ($effectiveStatus === ($expected['status'] ?? 'Enabled')) {
                            $points++;
                        }

                        $maxPoints++;
                        $effectiveLacp = $answer['lacp'] ?? $initial['lacp'] ?? 'Disabled';
                        if ($effectiveLacp === ($expected['lacp'] ?? 'Disabled')) {
                            $points++;
                        }

                        foreach (($expected['vlans'] ?? []) as $vlanId => $expectedMode) {
                            $maxPoints++;
                            $effectiveMode = $answer['vlans'][$vlanId] ?? $initial['vlans'][$vlanId] ?? 'none';
                            if ($effectiveMode === $expectedMode) {
                                $points++;
                            }
                        }
                    }
                }
                break;
            case 'routing_config':
                foreach (($config['routers'] ?? []) as $router) {
                    $expected = $router['correct'] ?? null;
                    if (!is_array($expected)) {
                        continue;
                    }
                    $answer = $userAnswers[$router['id']] ?? [];
                    $initial = $router['initial'] ?? [];
                    foreach (['problem_found', 'destination_prefix', 'destination_prefix_mask', 'interface'] as $field) {
                        $maxPoints++;
                        $effectiveValue = $answer[$field] ?? $initial[$field] ?? '';
                        if ((string)$effectiveValue === (string)($expected[$field] ?? '')) {
                            $points++;
                        }
                    }
                }
                break;
            case 'diagnostic':
                foreach (($config['findings'] ?? []) as $finding) {
                    $expected = $finding['correct'] ?? null;
                    if (!is_array($expected)) {
                        continue;
                    }
                    $answer = $userAnswers[$finding['id']] ?? [];
                    foreach (['component', 'problem', 'solution'] as $field) {
                        $maxPoints++;
                        if ((string)($answer[$field] ?? '') === (string)($expected[$field] ?? '')) {
                            $points++;
                        }
                    }
                }
                break;
            case 'ranking':
                foreach (($config['items'] ?? []) as $item) {
                    if (!isset($item['id']) || !isset($item['correct_position'])) {
                        continue;
                    }
                    $maxPoints++;
                    $userPos = $userAnswers[$item['id']] ?? null;
                    if ($userPos !== null && (int)$userPos === (int)$item['correct_position']) {
                        $points++;
                    }
                }
                break;
        }
        $isCorrect = $maxPoints > 0 && ($points / $maxPoints) >= 0.5;
        return [$isCorrect, $points, $maxPoints];
    }

    /**
     * Award immediate XP for a correctly answered question in training/exam sessions.
     */
    private function awardPerQuestionXp(string $userId, string $mode): int {
        $streak = $this->streakService->getStreak($userId, true);
        $baseXp = $mode === 'exam' ? 10 : 5;
        $xpEarned = $this->xpService->applyMultiplier($baseXp, (int)$streak['current_streak']);
        if ($xpEarned > 0) {
            $this->xpService->incrementLeitnerXp($userId, $xpEarned, false, false);
            $this->cacheFactory->createDistributed('learning')->remove('user_state_' . $userId);
        }
        return $xpEarned;
    }

    private function countAnsweredQuestions(int $sessionId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*) as cnt'))
           ->from('learning_user_answers')
           ->where($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return (int)($row['cnt'] ?? 0);
    }

    public function completeSession(int $sessionId, string $userId, ?string $lang = null): array {
        $session = $this->verifySessionOwnership($sessionId, $userId);
        $timeoutInfo = $this->closeExpiredExamSessionIfNeeded($session, $userId, 'complete');
        $session = $timeoutInfo['session'];
        // A completion inside the grace period ran out of time too; later reads of the completed
        // session report it the same way (completed_at > deadline).
        $timedOut = $timeoutInfo['timed_out'] || $timeoutInfo['past_deadline'];
        $deadlineAt = $this->getExamDeadlineAt($session);
        $contentLanguage = $this->resolveContentLanguage($lang, $userId);

        // Idempotent: already completed sessions return existing data
        if (!empty($session['completed_at'])) {
            $response = [
                'session_id' => (int)$session['id'],
                'total_questions' => (int)$session['total_questions'],
                'correct_answers' => (int)$session['correct_answers'],
                'completed_at' => (int)$session['completed_at'],
            ];
            $response = $this->withExamReview($response, $session, $userId, $contentLanguage);
            $response['score_percentage'] = self::scorePercentage($session);
            $response['timed_out'] = $timedOut;
            $response['exam_deadline_at'] = $deadlineAt;
            $response['attempt_no'] = isset($session['attempt_no']) ? (int)$session['attempt_no'] : null;
            return $this->withScoreWithheldDuringExam($response, $session, $userId);
        }

        $now = time();
        $qb = $this->db->getQueryBuilder();
        $affected = $qb->update('learning_sessions')
            ->set('completed_at', $qb->createNamedParameter($now))
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->isNull('completed_at'))
            ->executeStatement();

        if ($affected === 0) {
            return $this->getExistingCompletionResult($sessionId, $userId, $contentLanguage);
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from('learning_sessions')
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($sessionId)))
           ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $result = $qb->executeQuery();
        $session = $result->fetch();
        $result->closeCursor();

        $response = [
            'session_id' => (int)$session['id'],
            'total_questions' => (int)$session['total_questions'],
            'correct_answers' => (int)$session['correct_answers'],
            'completed_at' => (int)$session['completed_at'],
            'score_percentage' => self::scorePercentage($session)
        ];
        $response['timed_out'] = $timedOut;
        $response['exam_deadline_at'] = $deadlineAt;
        $response['attempt_no'] = isset($session['attempt_no']) ? (int)$session['attempt_no'] : null;

        // For exam sessions, include full review data (only available after completion)
        $response = $this->withExamReview($response, $session, $userId, $contentLanguage);

        // Read level before XP increment for level-up detection
        $levelBefore = $this->xpService->calculateXp($userId)['level'];

        // Badge check
        $sessionData = [
            'mode' => $session['mode'] ?? 'training',
            'total_questions' => (int)$session['total_questions'],
            'correct_answers' => (int)$session['correct_answers'],
            'completed_at' => (int)$session['completed_at'],
            'started_at' => (int)$session['started_at'],
            'time_limit_seconds' => isset($session['time_limit_seconds']) ? (int)$session['time_limit_seconds'] : 0,
        ];
        // exam_kind goes to the badge check only: a practice attempt earns no exam badges.
        $newBadges = $this->badgeService->checkAndAward(
            $userId,
            'session_complete',
            $sessionData + ['exam_kind' => $session['exam_kind'] ?? null]
        );
        $response['newly_earned_badges'] = $newBadges;

        // XP for this session
        $streak = $this->streakService->getStreak($userId, true);
        $xpData = $sessionData;
        if ($sessionData['mode'] !== 'exam' && $sessionData['correct_answers'] === 0) {
            // All wrong or all skipped: only the answer rows tell the two apart.
            $xpData['answered_questions'] = $this->countAnsweredQuestions($sessionId);
        }
        $sessionXp = $this->xpService->calculateSessionXp($xpData, $streak['current_streak']);
        $response['xp_earned'] = $sessionXp;

        // Update denormalized stats
        $this->xpService->incrementSessionXp($userId, $sessionXp, $streak['current_streak']);

        // Streak badge check
        $streakBadges = $this->badgeService->checkAndAward($userId, 'streak_update', $streak);
        $response['newly_earned_badges'] = array_merge($newBadges, $streakBadges);

        // Level-up detection
        $levelAfter = $this->xpService->calculateXp($userId)['level'];
        $response['level_before'] = $levelBefore;
        $response['level_after'] = $levelAfter;

        // Invalidate cache AFTER all state-changing writes (XP, badges, streak)
        $this->cacheFactory->createDistributed('learning')->remove('user_state_' . $userId);

        // PROF-04: Passively invalidate Lernprofil cache so next GET /api/profile is fresh
        $this->lernprofilService->invalidateCache($userId);

        // Personal best: compare score to user's average for this pool in this mode
        $poolId = (int)$session['pool_id'];
        $mode = $session['mode'] ?? 'training';
        $avgAccuracy = $this->getAverageAccuracy($poolId, $userId, $mode, $sessionId);
        $response['average_accuracy'] = $avgAccuracy;
        $response['is_personal_best'] = $response['score_percentage'] > $avgAccuracy && $avgAccuracy > 0;
        $improvement = $avgAccuracy > 0 ? round($response['score_percentage'] - $avgAccuracy) : 0;
        $response['improvement'] = $improvement;

        $this->logAuditEvent('session_completed', [
            'user_id' => $userId,
            'session_id' => $sessionId,
            'pool_id' => $poolId,
            'mode' => $mode,
            'timed_out' => $timedOut,
            'score_percentage' => $response['score_percentage'],
            'correct_answers' => (int)$session['correct_answers'],
            'total_questions' => (int)$session['total_questions'],
            'xp_earned' => $sessionXp,
            'attempt_no' => isset($session['attempt_no']) ? (int)$session['attempt_no'] : null,
        ]);

        // TRIG-01: After exam with <70% → auto-generate weakness note.
        // Runs asynchronously best-effort: failures are logged but do not affect response.
        // The note is built from the wrong answers and their solutions, so a course that withholds
        // the correct answers after a graded exam (ExamReviewLevel) gets none: it would hand them
        // out through the learner's files instead of the review.
        // Nor does a practice attempt whose score is withheld while a counting exam runs on one of
        // its pools: the note would tell the score was low and write out the solutions.
        $scoreWithheld = $this->isScoreWithheldDuringExam($session, $userId);
        if ($mode === 'exam' && !$scoreWithheld && $response['score_percentage'] < self::EXAM_LOW_SCORE_THRESHOLD
            && $this->examReviewLevel($session) === ExamReviewLevel::FULL) {
            $response['auto_note'] = $this->tryAutoGenerateExamNote($userId, $poolId);
        }

        return $scoreWithheld ? $this->withoutScore($response) : $response;
    }

    /**
     * The completion result of a session other than a counting exam — a training or a practice
     * attempt — while a counting exam runs on a pool it touches: its score holds the answers taken
     * during the exam, so the score and everything derived from it (the practice verdict
     * included) stay on the server (see getSessionStatus()). Only the response changes; the
     * session, XP, badges and the audit log keep the real values.
     *
     * @param array<string, mixed> $response
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    private function withScoreWithheldDuringExam(array $response, array $session, string $userId): array {
        return $this->isScoreWithheldDuringExam($session, $userId) ? $this->withoutScore($response) : $response;
    }

    /** See withScoreWithheldDuringExam(); a counting exam itself never qualifies. */
    private function isScoreWithheldDuringExam(array $session, string $userId): bool {
        if (($session['mode'] ?? 'training') === 'exam' && !$this->isPracticeSession($session)) {
            return false;
        }
        return $this->hasActiveExamOnSessionPools($session, $userId);
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private function withoutScore(array $response): array {
        $response['correct_answers'] = null;
        $response['score_percentage'] = null;
        if (array_key_exists('passed', $response)) {
            $response['passed'] = null;
        }
        // Session XP is counted from the correct answers (XpService::calculateSessionXp()).
        if (array_key_exists('xp_earned', $response)) {
            $response['xp_earned'] = null;
        }
        // So does the level change: near a level boundary it shows how much XP the session brought.
        if (array_key_exists('level_before', $response)) {
            $response['level_before'] = null;
            $response['level_after'] = null;
        }
        if (array_key_exists('average_accuracy', $response)) {
            $response['average_accuracy'] = null;
            $response['is_personal_best'] = false;
            $response['improvement'] = 0;
        }
        return $response;
    }

    /**
     * TRIG-01: Try to auto-generate a Schwachstellen note after a low-score exam.
     *
     * Returns a summary for the frontend so VirtuProf can show a hint.
     * Never throws — errors are swallowed to keep exam completion fast.
     *
     * @return array{generated: bool, path: string|null}
     */
    private function tryAutoGenerateExamNote(string $userId, int $poolId): array {
        // AUDIT v5.2.1 (HIGH-03 consistency, pre-live review R3): this best-effort auto-note sends
        // the user's wrong answers to Gemini. Skip it entirely when the user has not granted AI
        // consent — a background trigger must not send data to the LLM without consent.
        if (!$this->telosService->hasAiConsent($userId)) {
            return ['generated' => false, 'path' => null];
        }
        try {
            $result = $this->noteGeneratorService->generateSummary($userId, $poolId, null);
            $this->logger->info('TRIG-01: auto-generated exam weakness note for user {user} pool {pool}', [
                'user' => $userId,
                'pool' => $poolId,
                'path' => $result['path'],
                'app' => 'learning',
            ]);
            return ['generated' => true, 'path' => $result['path']];
        } catch (\Throwable $e) {
            $this->logger->debug('TRIG-01: auto note skipped for user {user} pool {pool}: {err}', [
                'user' => $userId,
                'pool' => $poolId,
                'err' => $e->getMessage(),
                'app' => 'learning',
            ]);
            return ['generated' => false, 'path' => null];
        }
    }

    /**
     * The percentage shown on the result screen. An exam's is rounded down like the one its
     * verdict uses (ExamScore); training has no pass mark and is rounded to the nearest.
     *
     * @param array<string, mixed> $session
     */
    private static function scorePercentage(array $session): float {
        $total = (int)$session['total_questions'];
        $correct = (int)$session['correct_answers'];
        if ($total <= 0) {
            return 0.0;
        }
        return ($session['mode'] ?? 'training') === 'exam'
            ? (float)ExamScore::percent($correct, $total)
            : round($correct / $total * 100);
    }

    private function getExistingCompletionResult(int $sessionId, string $userId, ?string $lang = null): array {
        $session = $this->verifySessionOwnership($sessionId, $userId);
        $timeoutInfo = $this->closeExpiredExamSessionIfNeeded($session, $userId, 'complete_existing');
        $session = $timeoutInfo['session'];
        $deadlineAt = $this->getExamDeadlineAt($session);
        $contentLanguage = $this->resolveContentLanguage($lang, $userId);

        $response = [
            'session_id' => (int)$session['id'],
            'total_questions' => (int)$session['total_questions'],
            'correct_answers' => (int)$session['correct_answers'],
            'completed_at' => $session['completed_at'] !== null ? (int)$session['completed_at'] : null,
            'score_percentage' => self::scorePercentage($session),
            'timed_out' => $timeoutInfo['timed_out'],
            'exam_deadline_at' => $deadlineAt,
            'attempt_no' => isset($session['attempt_no']) ? (int)$session['attempt_no'] : null,
        ];

        return $this->withScoreWithheldDuringExam(
            $this->withExamReview($response, $session, $userId, $contentLanguage),
            $session,
            $userId
        );
    }

    /**
     * Adds the post-exam review to a completion response — the one place all three completion
     * paths (fresh, already completed, lost race) go through, so none of them can hand out more
     * than the others.
     *
     * Practice exams (Codeberg #9) additionally get a server-side pass verdict against the
     * threshold stored at start, and explanations in the review. Their review is withheld while
     * a certificate-relevant exam runs on any pool the attempt drew from: it would reveal answers
     * to exactly those questions. Calling complete on an old practice session is enough to ask
     * for it, so this check must not sit on one path only.
     */
    private function withExamReview(array $response, array $session, string $userId, ?string $lang): array {
        if (($session['mode'] ?? 'training') !== 'exam') {
            return $response;
        }
        $sessionId = (int)$session['id'];
        if (!$this->isPracticeSession($session)) {
            // The course decides how much a graded exam reveals (ExamReviewLevel). Read at every
            // call, not frozen at the start: a course switched to a stricter level also stops
            // handing out the answers of older attempts when complete is called on them again.
            $level = $this->examReviewLevel($session);
            $response['review_level'] = $level;
            if ($level === ExamReviewLevel::SCORE) {
                $response['review'] = [];
                $response['review_withheld'] = true;
                return $response;
            }
            // Calling complete on an earlier graded exam must not hand out the answer key while
            // another exam runs on its pool, nor once the pool is out of reach. The learner's own
            // result of that exam stays readable.
            if ($this->hasActiveExamOnSessionPools($session, $userId) || !$this->hasAccessToSessionPools($session, $userId)) {
                $response['review'] = [];
                $response['review_withheld'] = true;
                return $response;
            }
            $review = $this->getSessionReview($sessionId, $lang);
            if ($level === ExamReviewLevel::WRONG) {
                $review = array_map(static fn(array $e): array => ExamReviewLevel::reduceEntry($e, $level), $review);
            }
            $response['review'] = $review;
            return $response;
        }

        $total = (int)$session['total_questions'];
        $correct = (int)$session['correct_answers'];
        $passPercent = isset($session['pass_percent']) ? (int)$session['pass_percent'] : 75;
        $response['exam_kind'] = self::EXAM_KIND_PRACTICE;
        $response['pass_percent'] = $passPercent;
        // Integer comparison: the rounded score_percentage would pass 74.6 % against 75 %.
        $response['passed'] = $total > 0 && $correct * 100 >= $passPercent * $total;

        // Nor is it handed out for a pool the user can no longer reach (membership or share
        // withdrawn): the review holds that pool's correct answers and explanations.
        if ($this->hasActiveExamOnSessionPools($session, $userId) || !$this->hasAccessToSessionPools($session, $userId)) {
            $response['review'] = [];
            $response['review_withheld'] = true;
            return $response;
        }
        $response['review'] = $this->getSessionReview($sessionId, $lang, true);
        $response['review_withheld'] = false;
        return $response;
    }

    /**
     * The review level of a graded exam session: the course's setting; FULL for practice and
     * training sessions and when the course is gone.
     *
     * A graded exam can also be started on a course pool without naming the course (course_id
     * NULL). It then takes the strictest level of every course that contains the pool: otherwise
     * leaving out the course id would be enough to get the full review the course withholds.
     */
    private function examReviewLevel(array $session): string {
        if (($session['mode'] ?? 'training') !== 'exam' || $this->isPracticeSession($session)) {
            return ExamReviewLevel::FULL;
        }
        $courseId = isset($session['course_id']) ? (int)$session['course_id'] : 0;
        return ExamReviewLevel::ofGradedExam($this->db, $courseId, (int)($session['pool_id'] ?? 0));
    }

    public function getSessionStatus(int $sessionId, string $userId, ?string $lang = null, bool $includeQuestions = false): array {
        $session = $this->verifySessionOwnership($sessionId, $userId);
        if ($includeQuestions) {
            // The live questions come from the pool as it is now; the status itself stays readable.
            $this->assertSessionPoolAccess($session, $userId);
        }
        $timeoutInfo = $this->closeExpiredExamSessionIfNeeded($session, $userId, 'status');
        $session = $timeoutInfo['session'];
        $contentLanguage = $this->resolveContentLanguage($lang, $userId);

        // The score of an open exam, or of any other session while a counting exam runs on its pool
        // (finished or not: a session completed during the exam holds the answers taken then),
        // stays on the server: one answer per batch and the change of correct_answers would tell
        // whether it was right. The result of an exam comes with completeSession().
        $isExam = ($session['mode'] ?? 'training') === 'exam';
        $withholdScore = ($isExam && empty($session['completed_at']))
            || $this->isScoreWithheldDuringExam($session, $userId);

        $deadlineAt = $this->getExamDeadlineAt($session);
        $now = time();
        $remaining = $deadlineAt !== null ? max(0, $deadlineAt - $now) : null;

        $response = [
            'session_id' => (int)$session['id'],
            'pool_id' => (int)$session['pool_id'],
            'mode' => $session['mode'] ?? 'training',
            'server_time' => $now,
            'started_at' => (int)$session['started_at'],
            'completed_at' => $session['completed_at'] !== null ? (int)$session['completed_at'] : null,
            'completed' => !empty($session['completed_at']),
            'timed_out' => $timeoutInfo['timed_out'],
            'time_limit_seconds' => isset($session['time_limit_seconds']) ? (int)$session['time_limit_seconds'] : null,
            'exam_deadline_at' => $deadlineAt,
            'remaining_seconds' => $remaining,
            'attempt_no' => isset($session['attempt_no']) ? (int)$session['attempt_no'] : null,
            'total_questions' => (int)$session['total_questions'],
            'correct_answers' => $withholdScore ? null : (int)$session['correct_answers'],
            'answered' => $this->getSessionUserAnswersMap((int)$session['id']),
        ];

        if ($includeQuestions) {
            $response['questions'] = $this->getSessionQuestionsWithAnswers($session, $contentLanguage);
        }

        return $response;
    }

    private function getAverageAccuracy(int $poolId, string $userId, string $mode, int $excludeSessionId): float {
        $qb = $this->db->getQueryBuilder();
        $qb->select(
            $qb->createFunction('AVG(CASE WHEN total_questions > 0 THEN (correct_answers * 100.0) / total_questions ELSE 0 END) as avg_pct')
        )
           ->from('learning_sessions')
           ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
           ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->eq('mode', $qb->createNamedParameter($mode)))
           ->andWhere($qb->expr()->isNotNull('completed_at'))
           ->andWhere($qb->expr()->neq('id', $qb->createNamedParameter($excludeSessionId)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return round((float)($row['avg_pct'] ?? 0));
    }

    private function getSessionReview(int $sessionId, ?string $lang = null, bool $withExplanations = false): array {
        // Fetch all user answers for this session
        $qb = $this->db->getQueryBuilder();
        $qb->select('ua.*', 'q.text AS question_text', 'q.question_type', 'q.explanation AS question_explanation', 'q.scenario AS question_scenario', 'q.instructor_note AS question_instructor_note', 'q.note_visible AS question_note_visible')
           ->from('learning_user_answers', 'ua')
           ->innerJoin('ua', 'learning_questions', 'q', $qb->expr()->eq('ua.question_id', 'q.id'))
           ->where($qb->expr()->eq('ua.session_id', $qb->createNamedParameter($sessionId)))
           ->orderBy('ua.id', 'ASC');
        $result = $qb->executeQuery();
        $userAnswers = $result->fetchAll();
        $result->closeCursor();

        // Every answer of the answered questions in one query per 1000 ids (audit #210: it was two
        // queries per question). The correct ones are derived from is_correct — the same rows,
        // order (position) and columns getAllCorrectAnswers() reads.
        $answersByQuestion = [];
        $answeredIds = array_values(array_unique(array_map(static fn(array $ua): int => (int)$ua['question_id'], $userAnswers)));
        foreach (array_chunk($answeredIds, 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('id', 'question_id', 'text', 'is_correct')
               ->from('learning_answers')
               ->where($qb->expr()->in('question_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
               ->orderBy('question_id', 'ASC')
               ->addOrderBy('position', 'ASC');
            $aResult = $qb->executeQuery();
            foreach ($aResult->fetchAll() as $row) {
                $answersByQuestion[(int)$row['question_id']][] = $row;
            }
            $aResult->closeCursor();
        }

        // GitHub #66: rich feedback follows the explanations — the review of a practice exam gets
        // it, the review of a counting exam does not (today's review policy).
        $richByQuestion = $withExplanations ? $this->richFeedbackService->forQuestions($answeredIds, $lang) : [];

        $review = [];
        foreach ($userAnswers as $ua) {
            $questionId = (int)$ua['question_id'];
            $isCorrect = filter_var($ua['is_correct'], FILTER_VALIDATE_BOOLEAN);

            // All answers for this question (for multi-select review), and the correct ones
            $allAnswers = $answersByQuestion[$questionId] ?? [];
            $correctRows = array_values(array_filter(
                $allAnswers,
                static fn(array $a): bool => filter_var($a['is_correct'], FILTER_VALIDATE_BOOLEAN)
            ));
            $correctIds = array_map(fn($r) => (int)$r['id'], $correctRows);
            $correctTexts = array_map(fn($r) => $r['text'], $correctRows);

            // Determine user's selected answer IDs
            $userAnswerIds = [];
            if (!empty($ua['answer_ids'])) {
                $userAnswerIds = json_decode($ua['answer_ids'], true) ?: [];
            } elseif (!empty($ua['answer_id'])) {
                $userAnswerIds = [(int)$ua['answer_id']];
            }

            $entry = [
                'questionId' => $questionId,
                'questionText' => $ua['question_text'],
                'scenario' => $ua['question_scenario'] ?? null,
                'questionType' => $ua['question_type'] ?? 'single',
                'is_correct' => $isCorrect,
                'correct_answer_ids' => $correctIds,
                'correct_answer_texts' => $correctTexts,
                'user_answer_ids' => $userAnswerIds,
                'answers' => array_map(function ($a) use ($userAnswerIds) {
                    return [
                        'id' => (int)$a['id'],
                        'text' => $a['text'],
                        'is_correct' => filter_var($a['is_correct'], FILTER_VALIDATE_BOOLEAN),
                        'was_selected' => in_array((int)$a['id'], $userAnswerIds, true),
                    ];
                }, $allAnswers),
            ];

            if ($withExplanations) {
                $explanation = trim((string)($ua['question_explanation'] ?? ''));
                $entry['explanation'] = $explanation !== '' ? $explanation : null;
                if (isset($richByQuestion[$questionId])) {
                    $entry['rich_feedback'] = $richByQuestion[$questionId];
                }
            }

            // An instructor note marked visible belongs to the review (audit #239): the attempt
            // payload strips it during the exam, so the review is the only place it can appear.
            // A review exists only for a completed session. A hidden note never leaves the server.
            $note = trim((string)($ua['question_instructor_note'] ?? ''));
            $entry['instructor_note'] = ($note !== '' && filter_var($ua['question_note_visible'] ?? false, FILTER_VALIDATE_BOOLEAN))
                ? $note
                : null;

            if (($ua['question_type'] ?? '') === 'pbq') {
                $pbqData = json_decode($ua['answer_ids'] ?? '{}', true) ?: [];
                $entry['is_pbq'] = true;
                $entry['pbq_points'] = $pbqData['points'] ?? 0;
                $entry['pbq_max_points'] = $pbqData['max_points'] ?? 1;
                $entry['pbq_user_answers'] = $pbqData['answers'] ?? [];
            }

            $review[] = $entry;
        }

        return $this->translationService->translateReviewEntries($review, $lang);
    }

    /**
     * Stores one answer row and counts it when it is correct, both or neither. A counter update that
     * failed after the row was stored left a correct answer without its point for good: the retry
     * skips a question that already has an answer.
     *
     * @param IQueryBuilder $insert the prepared INSERT into learning_user_answers
     */
    private function storeAnswer($insert, int $sessionId, bool $isCorrect): void {
        $this->db->beginTransaction();
        try {
            $insert->executeStatement();
            if ($isCorrect) {
                $this->incrementSessionCorrectAnswers($sessionId);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Atomically increment correct_answers for a session.
     * Uses raw executeStatement to avoid PostgreSQL quoting bug with QB createFunction().
     */
    private function incrementSessionCorrectAnswers(int $sessionId): void {
        $inner = method_exists($this->db, 'getInner') ? $this->db->getInner() : $this->db;
        $prefix = method_exists($inner, 'getPrefix') ? $inner->getPrefix() : 'oc_';
        $this->db->executeStatement(
            'UPDATE ' . $prefix . 'learning_sessions SET correct_answers = correct_answers + 1 WHERE id = :id',
            ['id' => $sessionId]
        );
    }

    /**
     * Abort an incomplete session.
     *
     * Training sessions and practice attempts (exam_kind set) are deleted: they never count.
     * A counting exam (mode 'exam', exam_kind NULL) is never deleted (audit #31): that let a
     * learner read every question, abort, study and restart with neither the attempt limit nor
     * the cooldown applying. It is completed instead as it stands — answers held only by the
     * client are lost, so it usually scores 0 — and stays a counted attempt. An exam already past
     * its grace period is closed as a timeout, exactly as any other read of it would.
     */
    public function abortSession(int $sessionId, string $userId): void {
        $session = $this->verifySessionOwnership($sessionId, $userId);

        // Only incomplete sessions can be aborted
        if (!empty($session['completed_at'])) {
            return;
        }

        if (($session['mode'] ?? 'training') === 'exam' && ($session['exam_kind'] ?? null) === null) {
            $timeoutInfo = $this->closeExpiredExamSessionIfNeeded($session, $userId, 'abort');
            if ($timeoutInfo['timed_out']) {
                return;
            }
            $now = time();
            $qb = $this->db->getQueryBuilder();
            $affected = $qb->update('learning_sessions')
                ->set('completed_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->andWhere($qb->expr()->isNull('completed_at'))
                ->executeStatement();
            if ($affected > 0) {
                $this->logAuditEvent('exam_aborted', [
                    'user_id' => $userId,
                    'session_id' => $sessionId,
                    'pool_id' => (int)$session['pool_id'],
                    'attempt_no' => isset($session['attempt_no']) ? (int)$session['attempt_no'] : null,
                    'past_deadline' => $timeoutInfo['past_deadline'],
                    'now' => $now,
                ]);
            }
            return;
        }

        $qb = $this->db->getQueryBuilder();
        $qb->delete('learning_user_answers')
           ->where($qb->expr()->eq('session_id', $qb->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)))
           ->executeStatement();

        $qb2 = $this->db->getQueryBuilder();
        $qb2->delete('learning_sessions')
            ->where($qb2->expr()->eq('id', $qb2->createNamedParameter($sessionId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb2->expr()->eq('user_id', $qb2->createNamedParameter($userId)))
            ->executeStatement();
    }
}
