<?php
declare(strict_types=1);
namespace OCA\Learning\Service;

use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Db\PoolShareMapper;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\LernprofilService;
use OCA\Learning\Service\QuestionService;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\XpService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IDBConnection;

class LeitnerService {
    private const DEFAULT_GOOD_RATING = 3;
    private const DEFAULT_AGAIN_RATING = 1;

    private IDBConnection $db;
    private PoolMapper $poolMapper;
    private PoolShareMapper $shareMapper;
    private BadgeService $badgeService;
    private StreakService $streakService;
    private XpService $xpService;
    private ICacheFactory $cacheFactory;
    private TranslationService $translationService;
    private IConfig $config;
    private CourseService $courseService;
    private LernprofilService $lernprofilService;
    private FsrsService $fsrsService;
    private RichFeedbackService $richFeedbackService;

    public function __construct(IDBConnection $db, PoolMapper $poolMapper, PoolShareMapper $shareMapper, BadgeService $badgeService, StreakService $streakService, XpService $xpService, ICacheFactory $cacheFactory, TranslationService $translationService, IConfig $config, CourseService $courseService, LernprofilService $lernprofilService, FsrsService $fsrsService, ?RichFeedbackService $richFeedbackService = null, private ?QuestionMediaService $questionMediaService = null, private ?QuestionService $questionService = null) {
        $this->richFeedbackService = $richFeedbackService ?? new RichFeedbackService($db, $translationService);
        $this->db = $db;
        $this->poolMapper = $poolMapper;
        $this->shareMapper = $shareMapper;
        $this->badgeService = $badgeService;
        $this->streakService = $streakService;
        $this->xpService = $xpService;
        $this->cacheFactory = $cacheFactory;
        $this->translationService = $translationService;
        $this->config = $config;
        $this->courseService = $courseService;
        $this->lernprofilService = $lernprofilService;
        $this->fsrsService = $fsrsService;
    }

    /**
     * Without a course id resolveCoursePoolContext() is skipped, and with it the lock of pools
     * behind outstanding required pools. A pool reachable only through courses keeps that lock.
     */
    private function assertNotLockedWithoutCourse(?int $courseId, int $poolId, string $userId): void {
        if ($courseId === null && $this->isLockedByRequiredPoolsWithoutCourse($poolId, $userId)) {
            throw new \Exception('Required pools must be completed first');
        }
    }

    private function resolveCourseQuestionIds(?int $courseId, int $poolId, string $userId): ?array {
        if ($courseId === null) {
            return null;
        }
        return $this->courseService->resolveCoursePoolContext($courseId, $poolId, $userId)['question_ids'];
    }

    private function hasPoolAccess(int $poolId, string $userId): bool {
        return $this->hasDirectPoolAccess($poolId, $userId) || $this->hasCoursePoolAccess($poolId, $userId);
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

    /**
     * GitHub #39 (B1): the course switch for Leitner (mode_config.leitner) hid only the tab; the
     * due queue, the answers and the Smart Queue still served the pool. Throws when the pool is
     * reachable for the user only through courses that switched Leitner off (or the given course
     * did). Owners, share recipients and the course's instructors keep it.
     *
     * @throws CourseModeClosedException
     */
    private function assertLeitnerOpen(int $poolId, string $userId, ?int $courseId = null): void {
        if ($this->hasDirectPoolAccess($poolId, $userId)) {
            return;
        }
        if ($this->courseService->isPoolModeClosedByCourses($poolId, $userId, 'leitner', $courseId)) {
            throw new CourseModeClosedException('leitner');
        }
    }

    /** @var array<string, int[]> per-request memo of getLeitnerClosedPoolIds */
    private array $leitnerClosedPoolIds = [];

    /**
     * Pools whose Leitner cards the cross-pool queues (Smart Queue, remediation) and their counts
     * leave out (GitHub #39): closed by the course switches and not owned or shared. The due-card
     * reminder (ReminderService) leaves out the same pools, so notification and queue agree.
     *
     * @return int[]
     */
    public function getLeitnerClosedPoolIds(string $userId): array {
        if (!isset($this->leitnerClosedPoolIds[$userId])) {
            $this->leitnerClosedPoolIds[$userId] = array_values(array_filter(
                $this->courseService->getPoolIdsClosedForMode($userId, 'leitner'),
                fn (int $poolId): bool => !$this->hasDirectPoolAccess($poolId, $userId)
            ));
        }
        return $this->leitnerClosedPoolIds[$userId];
    }

    /** @param \OCP\DB\QueryBuilder\IQueryBuilder $qb */
    private function excludeClosedPools($qb, string $column, string $userId): void {
        $closed = $this->getLeitnerClosedPoolIds($userId);
        if ($closed !== []) {
            $qb->andWhere($qb->expr()->notIn($column, $qb->createNamedParameter($closed, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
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
     * Used to suppress correct answers in Leitner responses to prevent exam oracle attacks.
     */
    private function hasActiveExamOnPool(int $poolId, string $userId): bool {
        // One deadline-aware check for every read path (audit #56): an expired timed exam no
        // longer locks the pool just because no TrainingService path has closed it yet.
        return ExamLock::isActiveOnPool($this->db, $poolId, $userId);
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

    private function translateQueueItems(array $items, ?string $lang): array {
        $items = $this->translationService->translateQuestions($items, $lang);
        // The translation writes translated answer texts back, the model answer of an open
        // question included; it has to stay hidden until the question is answered.
        $this->stripOpenAnswers($items);
        return $items;
    }

    private function hydrateQueueItems(array &$items): void {
        if ($items === []) {
            return;
        }

        $this->attachAnswersToItems($items);

        foreach ($items as &$item) {
            if (isset($item['pbq_config']) && is_string($item['pbq_config'])) {
                $item['pbq_config'] = json_decode($item['pbq_config'], true) ?: null;
            }
        }

        $this->stripOpenAnswers($items);
    }

    /**
     * Loads answers for every item, normalizes question_type when the data shows a
     * multi-correct question mislabeled as single/multiple, and strips is_correct
     * before the items leave the server. Client code must never see is_correct for
     * unanswered questions — otherwise the correct answer is trivially readable in
     * DevTools.
     */
    private function attachAnswersToItems(array &$items): void {
        if ($items === []) {
            return;
        }

        $questionIds = array_unique(array_column($items, 'question_id'));
        $aqb = $this->db->getQueryBuilder();
        $aqb->select('id', 'question_id', 'text', 'is_correct', 'position')
            ->from('learning_answers')
            ->where($aqb->expr()->in('question_id', $aqb->createNamedParameter($questionIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('position', 'ASC');
        $aResult = $aqb->executeQuery();
        $allAnswers = $aResult->fetchAll();
        $aResult->closeCursor();

        $answersByQuestion = [];
        $correctCountByQuestion = [];
        foreach ($allAnswers as $answer) {
            $qid = (int) $answer['question_id'];
            $isCorrect = (bool) $answer['is_correct'];
            unset($answer['is_correct']);
            $answersByQuestion[$qid][] = $answer;
            if ($isCorrect) {
                $correctCountByQuestion[$qid] = ($correctCountByQuestion[$qid] ?? 0) + 1;
            }
        }

        foreach ($items as &$item) {
            $qid = (int) $item['question_id'];
            $item['answers'] = $answersByQuestion[$qid] ?? [];

            $currentType = $item['question_type'] ?? 'single';
            if ($currentType === 'multiple') {
                $item['question_type'] = 'multi';
            } elseif (($correctCountByQuestion[$qid] ?? 0) > 1
                && !in_array($currentType, ['multi', 'pbq', 'open'], true)) {
                $item['question_type'] = 'multi';
            }
        }
    }

    private function attachRetrievability(array &$items): void {
        foreach ($items as &$item) {
            $item['retrievability'] = round($this->calculateItemRetrievability($item), 4);
        }
    }

    private function sortItemsByRetrievability(array &$items): void {
        usort($items, static function (array $left, array $right): int {
            $retrievabilityComparison = ($left['retrievability'] ?? 1.0) <=> ($right['retrievability'] ?? 1.0);
            if ($retrievabilityComparison !== 0) {
                return $retrievabilityComparison;
            }

            $nextReviewComparison = ((int) ($left['next_review'] ?? 0)) <=> ((int) ($right['next_review'] ?? 0));
            if ($nextReviewComparison !== 0) {
                return $nextReviewComparison;
            }

            return ((int) ($left['box'] ?? 1)) <=> ((int) ($right['box'] ?? 1));
        });
    }

    private function calculateElapsedDays(?int $lastReviewed): float {
        if ($lastReviewed === null || $lastReviewed <= 0) {
            return 0.0;
        }

        return max(0.0, (time() - $lastReviewed) / 86400);
    }

    private function calculateItemRetrievability(array $item): float {
        $stability = isset($item['stability']) ? (float) $item['stability'] : null;
        if ($stability === null || $stability <= 0.0) {
            return ((int) ($item['next_review'] ?? 0) <= time()) ? 0.0 : 1.0;
        }

        $lastReviewed = isset($item['last_reviewed']) ? (int) $item['last_reviewed'] : null;
        if ($lastReviewed === null || $lastReviewed <= 0) {
            return ((int) ($item['next_review'] ?? 0) <= time()) ? 0.0 : 1.0;
        }

        return $this->fsrsService->calculateRetrievability($stability, $this->calculateElapsedDays($lastReviewed));
    }

    private function resolveRating(bool $correct, ?int $rating): int {
        if (!$correct) {
            return self::DEFAULT_AGAIN_RATING;
        }

        return $rating ?? self::DEFAULT_GOOD_RATING;
    }

    private function resolveFsrsResult(array $item, int $rating): array {
        $stability = isset($item['stability']) ? (float) $item['stability'] : null;
        $difficulty = isset($item['difficulty']) ? (float) $item['difficulty'] : null;

        if ($stability === null || $stability <= 0.0 || $difficulty === null || $difficulty <= 0.0) {
            return $this->fsrsService->initializeFromRating($rating);
        }

        $lastReviewed = isset($item['last_reviewed']) ? (int) $item['last_reviewed'] : null;

        return $this->fsrsService->review(
            $stability,
            $difficulty,
            $rating,
            $this->calculateElapsedDays($lastReviewed)
        );
    }

    private function mapRatingToBox(int $currentBox, int $rating): int {
        if ($rating === self::DEFAULT_AGAIN_RATING) {
            return 1;
        }

        if ($rating === 2) {
            return $currentBox;
        }

        return min(5, $currentBox + 1);
    }

    private function resolveLeitnerBaseXp(int $rating): int {
        return match ($rating) {
            1 => 0,
            2 => 2,
            4 => 7,
            default => 5,
        };
    }

    public function getSmartQueue(string $userId, int $limit = 30, ?string $lang = null): array {
        $limit = max(1, min($limit, 100));
        $now = time();
        $contentLanguage = $this->resolveContentLanguage($lang, $userId);

        $qb = $this->db->getQueryBuilder();
        $qb->select('l.*', 'q.text', 'q.explanation', 'q.scenario', 'q.hint', 'q.difficulty', 'q.question_type',
                     'q.pbq_subtype', 'q.pbq_config', 'p.name AS pool_name')
           ->from('learning_leitner_items', 'l')
           ->innerJoin('l', 'learning_questions', 'q', 'l.question_id = q.id')
           ->innerJoin('l', 'learning_pools', 'p', 'l.pool_id = p.id')
           ->where($qb->expr()->eq('l.user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->lte('l.next_review', $qb->createNamedParameter($now)))
           ->orderBy('l.next_review', 'ASC');
        $this->excludeClosedPools($qb, 'l.pool_id', $userId);

        $result = $qb->executeQuery();
        $items = $result->fetchAll();
        $result->closeCursor();
        $items = $this->withoutPoolsOfRunningExams($this->withoutUnreachablePools($items, $userId), $userId);

        $this->attachRetrievability($items);
        $this->sortItemsByRetrievability($items);
        $items = array_slice($items, 0, $limit);
        $this->hydrateQueueItems($items);

        return $this->translateQueueItems($items, $contentLanguage);
    }

    /** @var array<string, bool> per-request memo of hasActiveExamOnPool, keyed "user\npool" */
    private array $poolExamRunning = [];

    /**
     * The Smart Queue and the remediation queue span all of the user's pools. answerQuestion()
     * refuses every card of a pool with a running counting exam, so the queues and their counts
     * leave those cards out (before the limit), as getDueQuestions() does for its pool. Serving
     * them with explanation, hint (#66) and PBQ solution keys stripped still left cards that
     * could only fail. One exam check per pool.
     *
     * @param list<array<string, mixed>> $rows rows with pool_id
     * @return list<array<string, mixed>>
     */
    private function withoutPoolsOfRunningExams(array $rows, string $userId): array {
        return array_values(array_filter($rows, function (array $row) use ($userId): bool {
            $poolId = (int)($row['pool_id'] ?? 0);
            return !($this->poolExamRunning[$userId . "\n" . $poolId] ??= $this->hasActiveExamOnPool($poolId, $userId));
        }));
    }

    public function getQueueCount(string $userId): int {
        $now = time();
        $qb = $this->db->getQueryBuilder();
        $qb->select('pool_id', $qb->createFunction('COUNT(*) as cnt'))
           ->from('learning_leitner_items')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->lte('next_review', $qb->createNamedParameter($now)))
           ->groupBy('pool_id');
        $this->excludeClosedPools($qb, 'pool_id', $userId);
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        // Counted per pool so the count leaves out the same pools as the queue.
        return array_sum(array_map(
            static fn(array $row): int => (int)$row['cnt'],
            $this->withoutPoolsOfRunningExams($this->withoutUnreachablePools($rows, $userId), $userId)
        ));
    }

    /** @var array<string, bool> per-request memo of hasPoolAccess, keyed "user\npool" */
    private array $poolReachable = [];

    /**
     * Leitner cards stay behind when a course membership or a share is withdrawn. The queues and
     * their counts serve only cards of pools the user can still reach (owner, share, course) and
     * that no outstanding required pool locks (isLockedByRequiredPoolsWithoutCourse()).
     *
     * @param list<array<string, mixed>> $rows rows with pool_id
     * @return list<array<string, mixed>>
     */
    private function withoutUnreachablePools(array $rows, string $userId): array {
        return array_values(array_filter($rows, function (array $row) use ($userId): bool {
            $poolId = (int)($row['pool_id'] ?? 0);
            return $this->poolReachable[$userId . "\n" . $poolId] ??= $this->hasPoolAccess($poolId, $userId)
                && !$this->isLockedByRequiredPoolsWithoutCourse($poolId, $userId);
        }));
    }

    /**
     * Cards made before a course's required pools became outstanding stay behind. Like the due
     * queue without a course id (assertNotLockedWithoutCourse()), the cross-pool queues, their
     * counts and the answers leave out a pool the user reaches only through courses that lock it
     * behind outstanding required pools. Owners, share recipients and the course's instructors
     * keep it.
     */
    private function isLockedByRequiredPoolsWithoutCourse(int $poolId, string $userId): bool {
        return !$this->hasDirectPoolAccess($poolId, $userId)
            && $this->courseService->isPoolLockedByRequiredPools($poolId, $userId);
    }

    public function getDueQuestions(int $poolId, string $userId, int $limit = 10, ?string $lang = null, ?int $courseId = null): array {
        if (!$this->hasPoolAccess($poolId, $userId)) {
            throw new \Exception('Pool not found or no access');
        }
        $this->assertLeitnerOpen($poolId, $userId, $courseId);
        $this->assertNotLockedWithoutCourse($courseId, $poolId, $userId);

        $limit = max(1, min($limit, 100));
        $contentLanguage = $this->resolveContentLanguage($lang, $userId);
        $courseQuestionIds = $this->resolveCourseQuestionIds($courseId, $poolId, $userId);
        if ($courseQuestionIds === []) {
            return [];
        }
        $now = time();

        $qb = $this->db->getQueryBuilder();
        $qb->select('l.*', 'q.text', 'q.explanation', 'q.scenario', 'q.hint', 'q.difficulty', 'q.question_type',
                     'q.pbq_subtype', 'q.pbq_config')
           ->from('learning_leitner_items', 'l')
           ->innerJoin('l', 'learning_questions', 'q', 'l.question_id = q.id')
           ->where($qb->expr()->eq('l.user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->eq('l.pool_id', $qb->createNamedParameter($poolId)))
           ->andWhere($qb->expr()->lte('l.next_review', $qb->createNamedParameter($now)))
           ->orderBy('l.next_review', 'ASC');
        if (is_array($courseQuestionIds)) {
            $qb->andWhere($qb->expr()->in('l.question_id', $qb->createNamedParameter($courseQuestionIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        }

        $result = $qb->executeQuery();
        $items = $result->fetchAll();
        $result->closeCursor();

        $this->attachRetrievability($items);
        $this->sortItemsByRetrievability($items);
        $items = array_slice($items, 0, $limit);
        $this->hydrateQueueItems($items);

        // AUDIT v5.2.1 (finding D) and review: while a counting exam runs on this pool the due
        // queue must not become an oracle, and answerQuestion() refuses its cards anyway. So it
        // serves none (it used to strip explanations and PBQ solution keys and serve them).
        if ($this->hasActiveExamOnPool($poolId, $userId)) {
            return [];
        }

        return $this->translateQueueItems($items, $contentLanguage);
    }

    public function answerQuestion(int $itemId, ?int $answerId, string $userId, ?array $answerIds = null, ?string $answerText = null, ?array $pbqAnswers = null, ?int $rating = null, bool $preview = false, ?string $lang = null): array {
        // === Read phase (outside transaction) ===
        // Read streak before transaction (read-only, safe outside)
        $streak = $this->streakService->getStreak($userId);
        $streakDays = $streak['current_streak'];
        $contentLanguage = $this->resolveContentLanguage($lang, $userId);

        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from('learning_leitner_items')
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
           ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $result = $qb->executeQuery();
        $item = $result->fetch();
        $result->closeCursor();

        if (!$item) {
            throw new \Exception('Item not found');
        }
        // A card of a pool the user can no longer reach (course membership or share withdrawn)
        // takes no answer: grading it would keep the pool's answers readable.
        if (!$this->hasPoolAccess((int)$item['pool_id'], $userId)) {
            throw new \Exception('Item not found');
        }
        // GitHub #39: the answer reveals the solution, so a closed Leitner mode takes none.
        $this->assertLeitnerOpen((int)$item['pool_id'], $userId);
        // Nor does a pool behind outstanding required pools (a preview included).
        $this->assertNotLockedWithoutCourse(null, (int)$item['pool_id'], $userId);
        // No grading at all while a counting exam runs on the pool: withholding only the correct
        // ids still left `correct` as a yes/no oracle, and a preview answer writes nothing.
        if ($this->hasActiveExamOnPool((int)$item['pool_id'], $userId)) {
            throw new ForbiddenException('Not available during active exam');
        }

        $questionId = (int)$item['question_id'];

        // Open-question path
        $qType = $this->getQuestionType($questionId);
        if ($qType === 'pbq') {
            $pbqAnswers = $pbqAnswers ?? [];
            $qb = $this->db->getQueryBuilder();
            $qb->select('pbq_subtype', 'pbq_config')
               ->from('learning_questions')
               ->where($qb->expr()->eq('id', $qb->createNamedParameter($questionId)));
            $pResult = $qb->executeQuery();
            $pRow = $pResult->fetch();
            $pResult->closeCursor();
            [$correct, $pbqPoints, $pbqMaxPoints] = $this->scorePbqAnswer(
                $pRow['pbq_subtype'] ?? '',
                json_decode($pRow['pbq_config'] ?? '{}', true) ?: [],
                $pbqAnswers
            );
        } elseif ($qType === 'open') {
            if ($answerText === null || trim($answerText) === '') {
                throw new \Exception('Answer text required for open questions');
            }
            $qb = $this->db->getQueryBuilder();
            $qb->select('id', 'text')
               ->from('learning_answers')
               ->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)))
               ->andWhere($qb->expr()->eq('is_correct', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)))
               ->orderBy('position', 'ASC');
            $cResult = $qb->executeQuery();
            $correctRows = $cResult->fetchAll();
            $cResult->closeCursor();
            $modelText = $correctRows[0]['text'] ?? '';
            $correct = QuestionService::isOpenAnswerCorrect($answerText, $modelText);
        }
        // Multi-select path — batch validation (Gemini #3: N+1 fix)
        elseif (is_array($answerIds) && count($answerIds) > 0) {
            $intIds = array_map('intval', $answerIds);
            $qb = $this->db->getQueryBuilder();
            $qb->select($qb->createFunction('COUNT(*) as cnt'))
               ->from('learning_answers')
               ->where($qb->expr()->in('id', $qb->createNamedParameter($intIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
               ->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)));
            $vResult = $qb->executeQuery();
            $validCount = (int)$vResult->fetch()['cnt'];
            $vResult->closeCursor();
            if ($validCount !== count($intIds)) {
                throw new \Exception('Answer not found for this question');
            }

            // Get correct answer IDs
            $qb = $this->db->getQueryBuilder();
            $qb->select('id', 'text')
               ->from('learning_answers')
               ->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)))
               ->andWhere($qb->expr()->eq('is_correct', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)))
               ->orderBy('position', 'ASC');
            $cResult = $qb->executeQuery();
            $correctRows = $cResult->fetchAll();
            $cResult->closeCursor();

            $correctIds = array_map(fn($r) => (int)$r['id'], $correctRows);
            sort($correctIds);
            sort($intIds);
            $correct = ($intIds === $correctIds);
        } else {
            // Single-select path
            $qb = $this->db->getQueryBuilder();
            $qb->select('is_correct')
               ->from('learning_answers')
               ->where($qb->expr()->eq('id', $qb->createNamedParameter($answerId)))
               ->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)));
            $ansResult = $qb->executeQuery();
            $ansRow = $ansResult->fetch();
            $ansResult->closeCursor();

            if (!$ansRow) {
                throw new \Exception('Answer not found for this question');
            }

            $correct = QuestionService::isSingleAnswerExactlyCorrect(
                $this->db,
                $questionId,
                (int)$answerId,
                filter_var($ansRow['is_correct'], FILTER_VALIDATE_BOOLEAN)
            );
        }

        if ($preview) {
            $levelBefore = $this->xpService->calculateXp($userId)['level'];
            $response = [
                'old_box' => (int)$item['box'],
                'new_box' => (int)$item['box'],
                'next_review' => (int)$item['next_review'],
                'correct' => $correct,
                'preview' => true,
                'awaiting_rating' => true,
                'first_fsrs_review' => !isset($item['last_rating']) || $item['last_rating'] === '',
                'rating' => null,
                'stability' => null,
                'difficulty' => null,
                'retrievability' => null,
                'interval_days' => null,
                'newly_earned_badges' => [],
                'level_before' => $levelBefore,
                'level_after' => $levelBefore,
            ];
        } else {
            $response = $this->applyReview($item, $userId, $correct, $this->resolveRating($correct, $rating), $streakDays);
        }
        $response['pbq_points'] = $pbqPoints ?? null;
        $response['pbq_max_points'] = $pbqMaxPoints ?? null;

        // SECURITY: Suppress correct answer details during active exam to prevent oracle attack
        $poolId = (int)$item['pool_id'];
        if ($this->hasActiveExamOnPool($poolId, $userId)) {
            return $response;
        }

        // Open-question: return model answer text
        if ($qType === 'open') {
            $qb = $this->db->getQueryBuilder();
            $qb->select('text')
               ->from('learning_answers')
               ->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)))
               ->andWhere($qb->expr()->eq('is_correct', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)));
            $oResult = $qb->executeQuery();
            $oRows = $oResult->fetchAll();
            $oResult->closeCursor();
            $oRows = $this->translationService->translateAnswerRows($oRows, $contentLanguage);
            $response['correct_answer_text'] = $oRows[0]['text'] ?? '';
            $response['user_answer_text'] = $answerText;
            return $response + $this->richFeedbackFor($questionId, $contentLanguage, $userId);
        }

        // Return all correct answers for frontend display (only when no active exam)
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'text')
           ->from('learning_answers')
           ->where($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)))
           ->andWhere($qb->expr()->eq('is_correct', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)))
           ->orderBy('position', 'ASC');
        $correctResult = $qb->executeQuery();
        $allCorrectRows = $correctResult->fetchAll();
        $correctResult->closeCursor();
        $translatedCorrectRows = $this->translationService->translateAnswerRows($allCorrectRows, $contentLanguage);

        $allCorrectIds = array_map(fn($r) => (int)$r['id'], $allCorrectRows);
        $allCorrectTexts = array_map(fn($r) => $r['text'], $translatedCorrectRows);

        $response['correct_answer_id'] = !empty($allCorrectIds) ? $allCorrectIds[0] : null;
        $response['correct_answer_text'] = !empty($allCorrectTexts) ? $allCorrectTexts[0] : '';
        $response['correct_answer_ids'] = $allCorrectIds;
        $response['correct_answer_texts'] = $allCorrectTexts;

        return $response + $this->richFeedbackFor($questionId, $contentLanguage, $userId);
    }

    /** Record the learner's explicit self-assessment without scoring their answer again. */
    public function recordSelfRatedReview(int $itemId, string $userId, int $rating, ?string $lang = null): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from('learning_leitner_items')
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
           ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $result = $qb->executeQuery();
        $item = $result->fetch();
        $result->closeCursor();
        if (!$item) {
            throw new \Exception('Item not found');
        }
        $poolId = (int)$item['pool_id'];
        // Same guards as answerQuestion(): a self-assessment schedules a review just the same,
        // so a card of an unreachable or locked pool takes none.
        if (!$this->hasPoolAccess($poolId, $userId)) {
            throw new \Exception('Item not found');
        }
        $this->assertLeitnerOpen($poolId, $userId);
        $this->assertNotLockedWithoutCourse(null, $poolId, $userId);
        if (ExamLock::isActiveOnPool($this->db, $poolId, $userId)) {
            throw new ForbiddenException('Self-assessment is unavailable during an active exam');
        }
        if (!in_array($rating, [1, 2, 3], true)) {
            throw new \InvalidArgumentException('Self-assessment rating must be between 1 and 3');
        }

        $streak = $this->streakService->getStreak($userId);
        // The review result has no solution texts to translate; lang is reserved for callers.
        return $this->applyReview($item, $userId, $rating >= 2, $rating, $streak['current_streak']);
    }

    /** Find or create the user's item; the unique key deliberately does not include pool_id. */
    public function ensureItem(string $userId, int $poolId, int $questionId): int {
        // Optional only for existing hand-built services; never bypass access without it.
        if ($this->questionService === null || !$this->questionService->hasPoolAccess($poolId, $userId)) {
            throw new ForbiddenException('Pool not found or no access');
        }
        // No course id here: a pool behind outstanding required pools gets no new card either.
        if ($this->isLockedByRequiredPoolsWithoutCourse($poolId, $userId)) {
            throw new ForbiddenException('Pool not found or no access');
        }
        // Do not let an accessible pool authorize an unrelated question, even for an existing item.
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('learning_questions')
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($questionId)))
           ->andWhere($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)));
        $result = $qb->executeQuery();
        $question = $result->fetch();
        $result->closeCursor();
        if (!$question) {
            throw new \InvalidArgumentException('Question not found in pool');
        }

        $existingId = $this->findItemId($userId, $questionId);
        if ($existingId !== null) {
            return $existingId;
        }

        $this->db->beginTransaction();
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->insert('learning_leitner_items')->values([
                'user_id' => $qb->createNamedParameter($userId),
                'pool_id' => $qb->createNamedParameter($poolId),
                'question_id' => $qb->createNamedParameter($questionId),
                'box' => $qb->createNamedParameter(1),
                'next_review' => $qb->createNamedParameter(time()),
                'correct_count' => $qb->createNamedParameter(0),
                'incorrect_count' => $qb->createNamedParameter(0),
            ]);
            $qb->executeStatement();
            $id = (int)$qb->getLastInsertId();
            $this->db->commit();
            return $id;
        } catch (\Throwable $e) {
            // Roll back before re-reading so a UNIQUE violation does not poison PostgreSQL.
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                $existingId = $this->findItemId($userId, $questionId);
                if ($existingId !== null) {
                    return $existingId;
                }
            }
            throw $e;
        }
    }

    private function findItemId(string $userId, int $questionId): ?int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('learning_leitner_items')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        return $row === false ? null : (int)$row['id'];
    }

    /** Apply one review atomically, then dispatch the existing post-commit effects. */
    private function applyReview(array $item, string $userId, bool $correct, int $rating, int $streakDays): array {
        $itemId = (int)$item['id'];
        $currentBox = (int)$item['box'];
        $firstFsrsReview = !isset($item['last_rating']) || $item['last_rating'] === '';
        $fsrsResult = $this->resolveFsrsResult($item, $rating);
        $newBox = $this->mapRatingToBox($currentBox, $rating);
        $nextReview = time() + ((int)$fsrsResult['interval_days'] * 86400);
        $correctCount = (int)$item['correct_count'] + ($correct ? 1 : 0);
        $incorrectCount = (int)$item['incorrect_count'] + ($correct ? 0 : 1);
        $levelBefore = $this->xpService->calculateXp($userId)['level'];

        $response = [
            'old_box' => $currentBox,
            'new_box' => $newBox,
            'next_review' => $nextReview,
            'correct' => $correct,
            'preview' => false,
            'awaiting_rating' => false,
            'first_fsrs_review' => $firstFsrsReview,
            'rating' => $rating,
            'stability' => $fsrsResult['stability'],
            'difficulty' => $fsrsResult['difficulty'],
            'retrievability' => $fsrsResult['retrievability'],
            'interval_days' => $fsrsResult['interval_days'],
            'newly_earned_badges' => [],
            'level_before' => $levelBefore,
            'level_after' => $levelBefore,
        ];
        $xpAwarded = false;
        $xpGained = 0;

        // === Write phase (all atomic) ===
        $this->db->beginTransaction();
        try {
            // Optimistic update on Leitner item — guards box AND correct_count for Box-5→5 safety (R2 #1+#2)
            $qb = $this->db->getQueryBuilder();
            $qb->update('learning_leitner_items')
               ->set('box', $qb->createNamedParameter($newBox))
               ->set('next_review', $qb->createNamedParameter($nextReview))
               ->set('last_reviewed', $qb->createNamedParameter(time()))
               ->set('stability', $qb->createNamedParameter($fsrsResult['stability']))
               ->set('difficulty', $qb->createNamedParameter($fsrsResult['difficulty']))
               ->set('last_rating', $qb->createNamedParameter($rating))
               ->set('correct_count', $qb->createNamedParameter($correctCount))
               ->set('incorrect_count', $qb->createNamedParameter($incorrectCount))
               ->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId)))
               ->andWhere($qb->expr()->eq('box', $qb->createNamedParameter($currentBox)))
               ->andWhere($qb->expr()->eq('correct_count', $qb->createNamedParameter((int)$item['correct_count'])))
               ->andWhere($qb->expr()->eq('incorrect_count', $qb->createNamedParameter((int)$item['incorrect_count'])));
            $affected = $qb->executeStatement();

            if ($affected === 0) {
                // R2 #3: single rollback point — let catch handle it
                throw new \Exception('Concurrent modification — please retry');
            }

            // Demotion handling AFTER item update (recalc sees correct box value)
            if ($currentBox === 5 && $newBox < 5) {
                $dqb = $this->db->getQueryBuilder();
                $dqb->update('learning_user_stats')
                    ->set('total_mastered', $dqb->createFunction('CASE WHEN total_mastered > 0 THEN total_mastered - 1 ELSE 0 END'))
                    ->set('updated_at', $dqb->createNamedParameter(time()))
                    ->where($dqb->expr()->eq('user_id', $dqb->createNamedParameter($userId)));
                $demoted = $dqb->executeStatement();

                if ($demoted === 0) {
                    $this->xpService->updateUserStats($userId);
                }
            }

            // Award Leitner XP: rating-based XP (Again=0, Hard=2, Good=5, Easy=7)
            if ($correct) {
                $leitnerXp = $this->xpService->applyMultiplier($this->resolveLeitnerBaseXp((int)$rating), $streakDays);

                // R2 #1: Only award mastery bonus on actual promotion (Box <5 → 5), not Box 5→5
                if ($currentBox < 5 && $newBox === 5) {
                    $leitnerXp += $this->xpService->applyMultiplier(25, $streakDays);
                    // DB-only badge insert, no notifications (post-commit pattern)
                    $response['newly_earned_badges'] = $this->badgeService->checkAndAward($userId, 'leitner_mastery', [], false);

                    // Increment denormalized mastered count
                    $mqb = $this->db->getQueryBuilder();
                    $mqb->update('learning_user_stats')
                        ->set('total_mastered', $mqb->createFunction('total_mastered + 1'))
                        ->set('updated_at', $mqb->createNamedParameter(time()))
                        ->where($mqb->expr()->eq('user_id', $mqb->createNamedParameter($userId)));
                    $mqb->executeStatement();
                }

                // Skip syncLevel inside transaction (defer to after commit)
                if ($leitnerXp > 0) {
                    $this->xpService->incrementLeitnerXp($userId, $leitnerXp, true);
                    $xpAwarded = true;
                    $xpGained = $leitnerXp;
                }
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        // === Post-commit side effects ===

        // Sync level after XP increment (Gemini #2: outside transaction)
        if ($correct) {
            if ($xpAwarded) {
                $this->xpService->syncLevel($userId);
                $response['level_after'] = $this->xpService->calculateXp($userId)['level'];
            }

            // trouble_fixer badge: correct answer promoting from box 1
            if ($currentBox === 1 && $newBox >= 2) {
                // notify=false: the dispatchNotifications() call below sends every badge of
                // this answer once; notifying here as well sent this one twice (audit #76).
                $troubleBadges = $this->badgeService->checkAndAward($userId, 'trouble_fix', [], false);
                $response['newly_earned_badges'] = array_merge($response['newly_earned_badges'], $troubleBadges);
            }
        }

        // Daily goal XP bonus: +10 XP when daily goal reached for the first time today
        $todayStart = strtotime('today midnight');
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*) as cnt'))
           ->from('learning_leitner_items')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->gte('last_reviewed', $qb->createNamedParameter($todayStart)));
        $result = $qb->executeQuery();
        $cardsToday = (int)$result->fetch()['cnt'];
        $result->closeCursor();

        // Check daily goal
        $qb = $this->db->getQueryBuilder();
        $qb->select('daily_goal')
           ->from('learning_user_stats')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $result = $qb->executeQuery();
        $goalRow = $result->fetch();
        $result->closeCursor();
        $dailyGoal = (int)($goalRow['daily_goal'] ?? 20);

        // Award bonus exactly when crossing the threshold (cardsToday == dailyGoal)
        if ($cardsToday === $dailyGoal) {
            $goalBonus = $this->xpService->applyMultiplier(10, $streakDays);
            $this->xpService->incrementLeitnerXp($userId, $goalBonus);
            $xpGained += $goalBonus;
        }
        // The XP this answer added (rating, mastery and daily-goal bonus), for callers that show it.
        $response['xp_gained'] = $xpGained;

        // Dispatch badge notifications after commit (Codex #2)
        if (!empty($response['newly_earned_badges'])) {
            $this->badgeService->dispatchNotifications($userId, $response['newly_earned_badges']);
        }

        // Invalidate cache AFTER commit
        $this->cacheFactory->createDistributed('learning')->remove('user_state_' . $userId);

        // PROF-04: Passively invalidate Lernprofil cache so next GET /api/profile is fresh
        $this->lernprofilService->invalidateCache($userId);

        return $response;
    }

    /**
     * GitHub #66: feedback per option, background fact and key takeaway of the answered question —
     * only on the paths that already reveal the solution (after the active-exam return above).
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

    public function getRemediationQueue(string $userId, int $limit = 20, ?string $lang = null): array {
        $limit = max(1, min($limit, 100));
        $contentLanguage = $this->resolveContentLanguage($lang, $userId);

        $qb = $this->db->getQueryBuilder();
        $qb->select('l.*', 'q.text', 'q.explanation', 'q.scenario', 'q.hint', 'q.difficulty', 'q.question_type',
                     'q.pbq_subtype', 'q.pbq_config', 'p.name AS pool_name')
           ->from('learning_leitner_items', 'l')
           ->innerJoin('l', 'learning_questions', 'q', 'l.question_id = q.id')
           ->innerJoin('l', 'learning_pools', 'p', 'l.pool_id = p.id')
           ->where($qb->expr()->eq('l.user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->gte('l.incorrect_count', $qb->createNamedParameter(3)))
           ->andWhere($qb->expr()->lte('l.box', $qb->createNamedParameter(2)))
           ->orderBy('l.incorrect_count', 'DESC')
           ->addOrderBy('l.last_reviewed', 'ASC');
        $this->excludeClosedPools($qb, 'l.pool_id', $userId);

        $result = $qb->executeQuery();
        $items = $result->fetchAll();
        $result->closeCursor();
        $items = $this->withoutPoolsOfRunningExams($this->withoutUnreachablePools($items, $userId), $userId);

        // Filter by <30% accuracy in PHP (avoids platform-specific float division in SQL), and
        // only then apply the limit: with the LIMIT in SQL, items with many errors but ≥30%
        // accuracy filled the window and the queue came back short of getRemediationCount
        // (audit #77). The candidate set is small (box ≤ 2 and ≥ 3 errors of one user).
        $items = array_values(array_filter($items, function ($item) {
            $total = (int)$item['correct_count'] + (int)$item['incorrect_count'];
            if ($total === 0) return false;
            return ((int)$item['correct_count'] / $total) < 0.3;
        }));
        $items = array_slice($items, 0, $limit);

        if (!empty($items)) {
            $this->attachAnswersToItems($items);
            foreach ($items as &$item) {
                if (isset($item['pbq_config']) && is_string($item['pbq_config'])) {
                    $item['pbq_config'] = json_decode($item['pbq_config'], true) ?: null;
                }
            }
            unset($item);
            $this->stripOpenAnswers($items);
        }

        return $this->translateQueueItems($items, $contentLanguage);
    }

    public function getRemediationCount(string $userId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('pool_id', 'correct_count', 'incorrect_count')
           ->from('learning_leitner_items')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->gte('incorrect_count', $qb->createNamedParameter(3)))
           ->andWhere($qb->expr()->lte('box', $qb->createNamedParameter(2)));
        $this->excludeClosedPools($qb, 'pool_id', $userId);
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        $count = 0;
        foreach ($this->withoutPoolsOfRunningExams($this->withoutUnreachablePools($rows, $userId), $userId) as $row) {
            $total = (int)$row['correct_count'] + (int)$row['incorrect_count'];
            if ($total > 0 && ((int)$row['correct_count'] / $total) < 0.3) {
                $count++;
            }
        }
        return $count;
    }

    public function initializePool(int $poolId, string $userId, ?int $courseId = null): int {
        if (!$this->hasPoolAccess($poolId, $userId)) {
            throw new \Exception('Pool not found or no access');
        }
        $this->assertLeitnerOpen($poolId, $userId, $courseId);
        $this->assertNotLockedWithoutCourse($courseId, $poolId, $userId);

        $courseQuestionIds = $this->resolveCourseQuestionIds($courseId, $poolId, $userId);
        if ($courseQuestionIds === []) {
            return 0;
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select('q.id')
           ->from('learning_questions', 'q')
           ->leftJoin('q', 'learning_leitner_items', 'l',
                      $qb->expr()->andX(
                          $qb->expr()->eq('l.question_id', 'q.id'),
                          $qb->expr()->eq('l.user_id', $qb->createNamedParameter($userId))
                      ))
           ->where($qb->expr()->eq('q.pool_id', $qb->createNamedParameter($poolId)))
           ->andWhere($qb->expr()->isNull('l.id'));
        if (is_array($courseQuestionIds)) {
            $qb->andWhere($qb->expr()->in('q.id', $qb->createNamedParameter($courseQuestionIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        }

        $result = $qb->executeQuery();
        $questions = $result->fetchAll();
        $result->closeCursor();

        $count = 0;
        foreach ($questions as $question) {
            $qb = $this->db->getQueryBuilder();
            $qb->insert('learning_leitner_items')
               ->values([
                   'user_id' => $qb->createNamedParameter($userId),
                   'pool_id' => $qb->createNamedParameter($poolId),
                   'question_id' => $qb->createNamedParameter($question['id']),
                   'box' => $qb->createNamedParameter(1),
                   'next_review' => $qb->createNamedParameter(time()),
                   'correct_count' => $qb->createNamedParameter(0),
                   'incorrect_count' => $qb->createNamedParameter(0)
               ]);
            $qb->executeStatement();
            $count++;
        }

        return $count;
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

    private function stripOpenAnswers(array &$items): void {
        foreach ($items as &$item) {
            if (($item['question_type'] ?? 'single') === 'open') {
                foreach ($item['answers'] ?? [] as $i => $a) {
                    $item['answers'][$i]['text'] = '';
                }
            }
        }
    }

    public function getStats(int $poolId, string $userId, ?int $courseId = null): array {
        if (!$this->hasPoolAccess($poolId, $userId)) {
            throw new \Exception('Pool not found or no access');
        }

        $courseQuestionIds = $this->resolveCourseQuestionIds($courseId, $poolId, $userId);
        if ($courseQuestionIds === []) {
            return [
                'box_1' => 0,
                'box_2' => 0,
                'box_3' => 0,
                'box_4' => 0,
                'box_5' => 0,
                'total' => 0,
                'mastered' => 0,
                'mastery_percentage' => 0,
                'due_count' => 0,
                'total_correct' => 0,
                'total_answered' => 0,
                'accuracy' => 0,
            ];
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select('box', $qb->createFunction('COUNT(*) as count'))
           ->from('learning_leitner_items')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
           ->groupBy('box');
        if (is_array($courseQuestionIds)) {
            $qb->andWhere($qb->expr()->in('question_id', $qb->createNamedParameter($courseQuestionIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        }

        $result = $qb->executeQuery();
        $boxes = $result->fetchAll();
        $result->closeCursor();

        $stats = ['box_1' => 0, 'box_2' => 0, 'box_3' => 0, 'box_4' => 0, 'box_5' => 0];
        foreach ($boxes as $box) {
            $stats['box_' . $box['box']] = (int)$box['count'];
        }

        $total = array_sum($stats);
        $stats['total'] = $total;
        $stats['mastered'] = $stats['box_5'];
        $stats['mastery_percentage'] = $total > 0 ? round($stats['box_5'] / $total * 100) : 0;

        $now = time();
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*) as due_count'))
           ->from('learning_leitner_items')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
           ->andWhere($qb->expr()->lte('next_review', $qb->createNamedParameter($now)));
        if (is_array($courseQuestionIds)) {
            $qb->andWhere($qb->expr()->in('question_id', $qb->createNamedParameter($courseQuestionIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        }
        $result = $qb->executeQuery();
        $stats['due_count'] = (int)$result->fetch()['due_count'];
        $result->closeCursor();
        // GitHub #39: a pool the course switches closed for Leitner announces no due reviews the
        // review would then refuse. The box figures stay: they are progress, not an offer.
        if ($stats['due_count'] > 0
            && !$this->hasDirectPoolAccess($poolId, $userId)
            && $this->courseService->isPoolModeClosedByCourses($poolId, $userId, 'leitner', $courseId)) {
            $stats['due_count'] = 0;
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select(
               $qb->createFunction('COALESCE(SUM(correct_count), 0) as total_correct'),
               $qb->createFunction('COALESCE(SUM(correct_count + incorrect_count), 0) as total_answered')
           )
           ->from('learning_leitner_items')
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)));
        if (is_array($courseQuestionIds)) {
            $qb->andWhere($qb->expr()->in('question_id', $qb->createNamedParameter($courseQuestionIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        }
        $result = $qb->executeQuery();
        $accRow = $result->fetch();
        $result->closeCursor();
        $stats['total_correct'] = (int)$accRow['total_correct'];
        $stats['total_answered'] = (int)$accRow['total_answered'];
        $stats['accuracy'] = $stats['total_answered'] > 0
            ? round($stats['total_correct'] / $stats['total_answered'] * 100)
            : 0;

        return $stats;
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
                            // Intentionally ignored: invalid regex pattern in PBQ config — skip award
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
                            // Intentionally ignored: invalid regex pattern in PBQ config — skip award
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
                // Same rule as TrainingService::scorePbqAnswer — keep both scorers in step.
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
}
