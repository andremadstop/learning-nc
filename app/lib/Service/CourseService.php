<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CoursePool;
use OCA\Learning\Db\CoursePoolMapper;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\CurriculumScope;
use OCA\Learning\Db\CurriculumScopeMapper;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\StreakService;
use OCA\Learning\Service\XpService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCA\Learning\Service\FeedService;
use OCA\Learning\Service\NotFoundException;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\Notice\CourseTypeException;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticePolicy;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCA\Learning\Service\Notice\NoticeService;

class CourseService {
    /**
     * GitHub #44: answers a question needs before the heatmap's worst questions and the weak
     * questions list it. Was 5 in both, which a group of a few learners rarely reaches, so
     * "Show worst questions" opened nothing. Shared, so the two tabs never disagree; the frontend
     * names the same number (utils/courseFigures.js, pinned by a test).
     */
    public const MIN_ANSWERS_PER_QUESTION = 2;

    /**
     * Mode config of a course created while gamification is off (GitHub #36): the defaults the
     * course view uses (CourseDetail normalizeModeConfig), with duel, gameshow and league off.
     */
    private const MODE_CONFIG_WITHOUT_GAMIFICATION = [
        'training' => true,
        'leitner' => true,
        'exam' => true,
        'duel' => false,
        'gameshow' => false,
        'league' => false,
        'abenteuer' => false,
        'course_summary' => false,
        'tools' => true,
        'classbook' => true,
        'buddies' => true,
        'linkedin' => true,
        'credential_download' => true,
    ];

    /**
     * The adventure campaigns preselected in a new course. Only campaigns with a "graph" can be
     * played; a listed one without it would never reach the learners.
     */
    public const DEFAULT_CAMPAIGNS = ['der_grosse_ausfall', 'phishing_friday', 'zero_day_rechenzentrum', 'ghostline_quest'];

    /** GitHub #67: the course profiles offered when a course is created. */
    public const PROFILE_IT = 'it';
    public const PROFILE_MANDATORY = 'mandatory';
    /** A notice course: documents to read and confirm by a deadline, nothing else. */
    public const PROFILE_NOTICE = 'notice';
    public const COURSE_PROFILES = [self::PROFILE_IT, self::PROFILE_MANDATORY, self::PROFILE_NOTICE];

    /** learning_courses.course_type, set once on create (NoticePolicy holds the same values). */
    public const COURSE_TYPE_COURSE = NoticePolicy::COURSE_TYPE_COURSE;
    public const COURSE_TYPE_NOTICE = NoticePolicy::COURSE_TYPE_NOTICE;

    /**
     * Mode config of a notice course: every learning and game mode off. A notice course has no
     * pools, so nothing could use them; the mode settings themselves are refused (NoticePolicy).
     */
    private const MODE_CONFIG_NOTICE = [
        'training' => false,
        'leitner' => false,
        'exam' => false,
        'duel' => false,
        'gameshow' => false,
        'league' => false,
        'abenteuer' => false,
        'course_summary' => false,
        'tools' => false,
        'classbook' => false,
        'buddies' => false,
        'linkedin' => false,
        'credential_download' => false,
    ];

    /**
     * GitHub #67: mode config of a course created with the profile "mandatory training with
     * certificate". Training and exam stay on (only exams started in the course certify); Leitner,
     * the simulator tools, the class register (and with it the kudos), the learning partners, the
     * game modes and the LinkedIn button are off. The credential file (#95) stays on. Each switch
     * can be changed afterwards.
     */
    private const MODE_CONFIG_MANDATORY = [
        'training' => true,
        'leitner' => false,
        'exam' => true,
        'duel' => false,
        'gameshow' => false,
        'league' => false,
        'abenteuer' => false,
        'course_summary' => false,
        'tools' => false,
        'classbook' => false,
        'buddies' => false,
        'linkedin' => false,
        // GitHub #95: on here too, so a new mandatory training keeps the learners' own credential
        // file on their certificate; the instructor can switch it off.
        'credential_download' => true,
    ];

    private const AVAILABLE_TOOL_IDS = [
        'subnet',
        'dns',
        'firewall',
        'portscan',
        'routing',
        'nat',
        'wireshark',
        'authflow',
    ];

    private CourseMapper $courseMapper;
    private CoursePoolMapper $coursePoolMapper;
    private CourseMemberMapper $courseMemberMapper;
    private RoleService $roleService;
    private IDBConnection $db;
    private IGroupManager $groupManager;
    private IUserManager $userManager;
    private XpService $xpService;
    private BadgeService $badgeService;
    private StreakService $streakService;
    private CurriculumScopeMapper $curriculumScopeMapper;
    private FeedService $feedService;
    /** GitHub #68: exam standings for courses without Leitner; optional so older tests keep building the service. */
    private ?PassCriteriaService $passCriteria;
    private ?AssignmentService $assignmentService;
    /*
     * The notice services are resolved when first needed, not injected: they need this service
     * themselves (assertInstructorOfCourse), and a constructor dependency would close a cycle.
     * useNoticeServices() hands them in directly (tests).
     */
    private ?NoticeService $noticeService = null;
    private ?NoticeDocumentService $noticeDocuments = null;
    private ?NoticeAssignmentService $noticeAssignments = null;
    private ?NoticeReportService $noticeReports = null;

    public function __construct(
        CourseMapper $courseMapper,
        CoursePoolMapper $coursePoolMapper,
        CourseMemberMapper $courseMemberMapper,
        RoleService $roleService,
        IDBConnection $db,
        IGroupManager $groupManager,
        IUserManager $userManager,
        XpService $xpService,
        BadgeService $badgeService,
        StreakService $streakService,
        CurriculumScopeMapper $curriculumScopeMapper,
        FeedService $feedService,
        ?PassCriteriaService $passCriteria = null,
        ?AssignmentService $assignmentService = null,
        private readonly ?\OCA\Learning\Db\CertificateMapper $certificateMapper = null
    ) {
        $this->courseMapper = $courseMapper;
        $this->coursePoolMapper = $coursePoolMapper;
        $this->courseMemberMapper = $courseMemberMapper;
        $this->roleService = $roleService;
        $this->db = $db;
        $this->groupManager = $groupManager;
        $this->userManager = $userManager;
        $this->xpService = $xpService;
        $this->badgeService = $badgeService;
        $this->streakService = $streakService;
        $this->curriculumScopeMapper = $curriculumScopeMapper;
        $this->feedService = $feedService;
        $this->passCriteria = $passCriteria;
        $this->assignmentService = $assignmentService;
    }

    /**
     * Get pool name by ID via direct query (avoids PoolMapper userId dependency)
     */
    private function getPoolName(int $poolId): string {
        $qb = $this->db->getQueryBuilder();
        $qb->select('name')
            ->from('learning_pools')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($poolId)));
        $result = $qb->executeQuery();
        $name = $result->fetchOne();
        $result->closeCursor();
        return $name ?: '(deleted)';
    }

    private function getPoolSnapshot(int $poolId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select(
            'name',
            'handbook_key',
            'handbook_title',
            'chapter_key',
            'chapter_title',
            'chapter_order'
        )
            ->from('learning_pools')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($poolId)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();

        if ($row === false) {
            throw new DoesNotExistException('Pool not found');
        }

        return [
            'pool_name' => $row['name'] ?: '(deleted)',
            'handbook_key' => $row['handbook_key'] ?? null,
            'handbook_title' => $row['handbook_title'] ?? null,
            'chapter_key' => $row['chapter_key'] ?? null,
            'chapter_title' => $row['chapter_title'] ?? null,
            'chapter_order' => isset($row['chapter_order']) ? (int)$row['chapter_order'] : null,
        ];
    }

    private function getAvailableContentLanguagesByPoolIds(array $poolIds): array {
        $poolIds = array_values(array_unique(array_map('intval', $poolIds)));
        if ($poolIds === []) {
            return [];
        }

        $languageOrder = TranslationService::ALLOWED_LANGS;
        $available = [];
        foreach ($poolIds as $poolId) {
            try {
                $totalQuestions = $this->countQuestionsInPool($poolId);
                $langs = ['de'];
                foreach (array_diff(TranslationService::ALLOWED_LANGS, ['de']) as $lang) {
                    if ($this->hasPoolQuestionTranslations($poolId, $lang, $totalQuestions)) {
                        $langs[] = $lang;
                    }
                }
                usort($langs, static fn(string $a, string $b): int => array_search($a, $languageOrder, true) <=> array_search($b, $languageOrder, true));
                $available[$poolId] = $langs;
            } catch (\Throwable $e) {
                \OCP\Server::get(\Psr\Log\LoggerInterface::class)->warning(
                    'getAvailableContentLanguagesByPoolIds failed for pool ' . $poolId . ': ' . $e->getMessage(),
                    ['app' => 'learning']
                );
                $available[$poolId] = ['de'];
            }
        }

        return $available;
    }

    private function hasPoolQuestionTranslations(int $poolId, string $lang, int $totalQuestions): bool {
        if ($totalQuestions <= 0) {
            return false;
        }

        try {
            $qb = $this->db->getQueryBuilder();
            $qb->selectAlias($qb->createFunction('COUNT(DISTINCT qt.question_id)'), 'translated_questions')
                ->from('learning_qst_translations', 'qt')
                ->innerJoin('qt', 'learning_questions', 'q', $qb->expr()->eq('qt.question_id', 'q.id'))
                ->where($qb->expr()->eq('q.pool_id', $qb->createNamedParameter($poolId)))
                ->andWhere($qb->expr()->eq('qt.lang', $qb->createNamedParameter($lang)));
            $result = $qb->executeQuery();
            $translatedQuestions = (int)$result->fetchOne();
            $result->closeCursor();
        } catch (\Throwable $e) {
            // Issue #9: missing/renamed translations table on some installs must not
            // break course detail loading. Degrade gracefully — only DE is guaranteed.
            \OCP\Server::get(\Psr\Log\LoggerInterface::class)->warning(
                'hasPoolQuestionTranslations failed, treating as untranslated: ' . $e->getMessage(),
                ['app' => 'learning']
            );
            return false;
        }

        $requiredForVisibility = max(1, (int)ceil($totalQuestions * 0.95));
        return $translatedQuestions >= $requiredForVisibility;
    }

    private function normalizeCoursePoolFilterValue(?string $value, int $maxLength): ?string {
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $maxLength) {
            throw new \InvalidArgumentException('Course pool filter exceeds maximum length');
        }
        return $value;
    }

    private function normalizeCoursePoolQuestionIds(?array $questionIds, int $poolId): ?string {
        if ($questionIds === null) {
            return null;
        }

        $normalized = [];
        foreach ($questionIds as $questionId) {
            $questionId = (int)$questionId;
            if ($questionId > 0) {
                $normalized[] = $questionId;
            }
        }
        $normalized = array_values(array_unique($normalized));

        if ($normalized === []) {
            return null;
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select('id')
            ->from('learning_questions')
            ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
            ->andWhere($qb->expr()->in('id', $qb->createNamedParameter($normalized, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        $result = $qb->executeQuery();
        $validIds = array_map('intval', array_column($result->fetchAll(), 'id'));
        $result->closeCursor();
        sort($validIds);

        if (count($validIds) !== count($normalized)) {
            throw new \InvalidArgumentException('Question filter contains IDs outside this pool');
        }

        return json_encode($validIds);
    }

    private function decodeCoursePoolQuestionIds(?string $json): array {
        if (!$json) {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        return array_values(array_filter(array_map('intval', $decoded), static fn(int $id): bool => $id > 0));
    }

    private function decodeEnabledTools(?string $json): ?array {
        if ($json === null || trim($json) === '') {
            return null;
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return null;
        }

        return $this->sanitizeEnabledTools($decoded);
    }

    private function sanitizeEnabledTools(?array $enabledTools): ?array {
        if ($enabledTools === null) {
            return null;
        }

        $allowedLookup = array_flip(self::AVAILABLE_TOOL_IDS);
        $normalized = [];
        foreach ($enabledTools as $toolId) {
            $toolId = (string)$toolId;
            if ($toolId !== '' && isset($allowedLookup[$toolId])) {
                $normalized[$toolId] = $toolId;
            }
        }

        return array_values($normalized);
    }

    private function getFilteredQuestionIdsForCoursePoolEntity(CoursePool $coursePool): array {
        $qb = $this->db->getQueryBuilder();
        $expr = $qb->expr();
        $qb->select('id')
            ->from('learning_questions')
            ->where($expr->eq('pool_id', $qb->createNamedParameter($coursePool->getPoolId())));

        $filterExamKey = $coursePool->getFilterExamKey();
        if ($filterExamKey !== null && $filterExamKey !== '') {
            $qb->andWhere($expr->eq('exam_key', $qb->createNamedParameter($filterExamKey)));
        }

        $filterChapterKey = $coursePool->getFilterChapterKey();
        if ($filterChapterKey !== null && $filterChapterKey !== '') {
            $qb->andWhere($expr->eq('chapter_key', $qb->createNamedParameter($filterChapterKey)));
        }

        $questionIds = $this->decodeCoursePoolQuestionIds($coursePool->getFilterQuestionIds());
        if ($questionIds !== []) {
            $qb->andWhere($expr->in('id', $qb->createNamedParameter($questionIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        }

        $qb->orderBy('created_at', 'DESC');
        $result = $qb->executeQuery();
        $ids = array_map('intval', array_column($result->fetchAll(), 'id'));
        $result->closeCursor();
        return $ids;
    }

    private function getFilterOptionsForPool(int $poolId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->selectDistinct('exam_key')
            ->from('learning_questions')
            ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
            ->andWhere($qb->expr()->isNotNull('exam_key'))
            ->orderBy('exam_key', 'ASC');
        $result = $qb->executeQuery();
        $examKeys = array_values(array_filter(array_column($result->fetchAll(), 'exam_key')));
        $result->closeCursor();

        $qb = $this->db->getQueryBuilder();
        $qb->select('chapter_key', 'chapter_title', 'chapter_order')
            ->from('learning_questions')
            ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
            ->andWhere($qb->expr()->isNotNull('chapter_key'))
            ->groupBy('chapter_key')
            ->addGroupBy('chapter_title')
            ->addGroupBy('chapter_order')
            ->orderBy('chapter_order', 'ASC')
            ->addOrderBy('chapter_title', 'ASC');
        $result = $qb->executeQuery();
        $chapters = [];
        while ($row = $result->fetch()) {
            $chapterKey = trim((string)($row['chapter_key'] ?? ''));
            if ($chapterKey === '') {
                continue;
            }
            $chapters[] = [
                'key' => $chapterKey,
                'title' => $row['chapter_title'] ?: $chapterKey,
                'order' => isset($row['chapter_order']) ? (int)$row['chapter_order'] : null,
            ];
        }
        $result->closeCursor();

        return [
            'exam_keys' => $examKeys,
            'chapters' => $chapters,
        ];
    }

    private function getTouchedQuestionIdsForUser(array $questionIds, string $userId): array {
        if ($questionIds === []) {
            return [];
        }

        $touched = [];

        $qb = $this->db->getQueryBuilder();
        $qb->selectDistinct('question_id')
            ->from('learning_user_answers', 'ua')
            ->innerJoin('ua', 'learning_sessions', 's', $qb->expr()->eq('ua.session_id', 's.id'))
            ->where($qb->expr()->in('question_id', $qb->createNamedParameter($questionIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        $qb->andWhere($qb->expr()->eq('s.user_id', $qb->createNamedParameter($userId)));
        $result = $qb->executeQuery();
        foreach ($result->fetchAll() as $row) {
            $touched[(int)$row['question_id']] = true;
        }
        $result->closeCursor();

        $qb = $this->db->getQueryBuilder();
        $qb->selectDistinct('question_id')
            ->from('learning_leitner_items')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->in('question_id', $qb->createNamedParameter($questionIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->gt('correct_count', $qb->createNamedParameter(0)),
                $qb->expr()->gt('incorrect_count', $qb->createNamedParameter(0))
            ));
        $result = $qb->executeQuery();
        foreach ($result->fetchAll() as $row) {
            $touched[(int)$row['question_id']] = true;
        }
        $result->closeCursor();

        return array_keys($touched);
    }

    private function buildRequiredProgressMap(array $coursePools, string $userId): array {
        $progressMap = [];
        foreach ($coursePools as $coursePool) {
            $questionIds = $this->getFilteredQuestionIdsForCoursePoolEntity($coursePool);
            $touchedCount = count($this->getTouchedQuestionIdsForUser($questionIds, $userId));
            $totalCount = count($questionIds);
            $completed = $totalCount === 0 ? true : $touchedCount >= $totalCount;
            $progressMap[$coursePool->getPoolId()] = [
                'filtered_question_count' => $totalCount,
                'required_progress_count' => $touchedCount,
                'required_progress_percent' => $totalCount === 0 ? 100 : (int)floor(($touchedCount / max(1, $totalCount)) * 100),
                'required_completed' => $completed,
            ];
        }
        return $progressMap;
    }

    private function getOutstandingRequiredPools(array $coursePools, string $userId): array {
        $progressMap = $this->buildRequiredProgressMap($coursePools, $userId);
        $outstanding = [];
        foreach ($coursePools as $coursePool) {
            if (!$coursePool->getRequired() || !$coursePool->getRequiredEnforced()) {
                continue;
            }
            $poolProgress = $progressMap[$coursePool->getPoolId()] ?? null;
            if ($poolProgress !== null && !$poolProgress['required_completed']) {
                $outstanding[$coursePool->getPoolId()] = $poolProgress;
            }
        }
        return [$progressMap, $outstanding];
    }

    public function resolveCoursePoolContext(int $courseId, int $poolId, string $userId): array {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->hasAccess($course, $userId)) {
            throw new \OCP\AppFramework\Db\DoesNotExistException('Course not found');
        }

        $coursePool = $this->coursePoolMapper->findByCourseAndPool($courseId, $poolId);
        $isInstructor = $this->isInstructorOfCourse($course, $userId);

        if (!$isInstructor) {
            [$progressMap, $outstanding] = $this->getOutstandingRequiredPools([$coursePool, ...array_filter(
                $this->coursePoolMapper->findByCourse($courseId),
                static fn(CoursePool $cp): bool => $cp->getPoolId() !== $poolId
            )], $userId);
            $blockers = array_keys($outstanding);
            if ($blockers !== [] && !in_array($poolId, $blockers, true)) {
                $blockerNames = [];
                foreach ($outstanding as $blockerPoolId => $_meta) {
                    $blockerNames[] = $this->getPoolName($blockerPoolId);
                }
                throw new \Exception('Required pools must be completed first: ' . implode(', ', $blockerNames));
            }
            unset($progressMap);
        }

        $questionIds = $this->getFilteredQuestionIdsForCoursePoolEntity($coursePool);

        // Apply curriculum scope filter (chapter-level, instructor-configured)
        $questionIds = $this->applyCurriculumScope($courseId, $questionIds);

        // Filter out questions paused in this course context
        if (!empty($questionIds)) {
            $paused = $this->getPausedQuestionIds($courseId);
            if (!empty($paused)) {
                $questionIds = array_values(array_diff($questionIds, $paused));
            }
        }

        return [
            'course' => $course,
            'course_pool' => $coursePool,
            'is_instructor' => $isInstructor,
            'question_ids' => $questionIds,
            // GitHub #47: question count and time limit of a counting exam, or null (legacy).
            'exam_scope' => ExamScope::resolve($coursePool, $course),
        ];
    }

    /**
     * Question set for a course's practice exam (Codeberg #9): every pool assigned to the course,
     * each with the same filters, curriculum scope and paused questions as resolveCoursePoolContext().
     *
     * Required pools follow the per-pool rule: while a learner still has outstanding required
     * pools, only those are open to them, so the practice exam draws from those alone. The
     * blockers are computed once up front rather than by catching resolveCoursePoolContext()'s
     * generic exception per pool — catching would also swallow a database error and quietly
     * produce a practice exam over a fraction of the course.
     *
     * With practice_required_only, pools not marked "Required" are left out before anything else,
     * for instructors too — the preview should match what learners get.
     *
     * @return array{course: Course, is_instructor: bool, question_ids: int[], pool_ids: int[], required_only: bool}
     * @throws DoesNotExistException if the course does not exist or the user has no access
     */
    public function resolveCoursePracticeContext(int $courseId, string $userId): array {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->hasAccess($course, $userId)) {
            throw new DoesNotExistException('Course not found');
        }
        $isInstructor = $this->isInstructorOfCourse($course, $userId);

        $coursePools = $this->coursePoolMapper->findByCourse($courseId);
        // Codeberg #9 follow-up: supplementary pools stay out of the exam simulation. Filtered
        // on the entities, not in SQL — boolean binds differ between MariaDB and PostgreSQL.
        $requiredOnly = (bool)($course->getPracticeRequiredOnly() ?? false);
        if ($requiredOnly) {
            $coursePools = array_values(array_filter(
                $coursePools,
                static fn(CoursePool $cp): bool => (bool)$cp->getRequired()
            ));
        }
        if (!$isInstructor && $coursePools !== []) {
            [, $outstanding] = $this->getOutstandingRequiredPools($coursePools, $userId);
            if ($outstanding !== []) {
                $coursePools = array_values(array_filter(
                    $coursePools,
                    static fn(CoursePool $cp): bool => isset($outstanding[$cp->getPoolId()])
                ));
            }
        }

        $questionIds = [];
        $poolIds = [];
        foreach ($coursePools as $coursePool) {
            $poolIds[] = (int)$coursePool->getPoolId();
            foreach ($this->getFilteredQuestionIdsForCoursePoolEntity($coursePool) as $id) {
                $questionIds[(int)$id] = (int)$id;
            }
        }
        $questionIds = array_values($questionIds);

        $questionIds = $this->applyCurriculumScope($courseId, $questionIds);
        if ($questionIds !== []) {
            $paused = $this->getPausedQuestionIds($courseId);
            if ($paused !== []) {
                $questionIds = array_values(array_diff($questionIds, $paused));
            }
        }

        return [
            'course' => $course,
            'is_instructor' => $isInstructor,
            'question_ids' => array_values(array_map('intval', $questionIds)),
            'pool_ids' => array_values(array_unique($poolIds)),
            'required_only' => $requiredOnly,
        ];
    }

    public function updatePoolRules(
        int $courseId,
        int $poolId,
        bool $required,
        bool $requiredEnforced,
        ?string $filterExamKey,
        ?string $filterChapterKey,
        ?array $filterQuestionIds,
        string $userId,
        ?bool $examRelevant = null,
        ?int $examQuestions = null,
        ?int $examMinutes = null
    ): CoursePool {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new \Exception('No permission');
        }

        $coursePool = $this->coursePoolMapper->findByCourseAndPool($courseId, $poolId);
        $coursePool->setRequired($required);
        $coursePool->setRequiredEnforced($required && $requiredEnforced);
        $coursePool->setFilterExamKey($this->normalizeCoursePoolFilterValue($filterExamKey, 64));
        $coursePool->setFilterChapterKey($this->normalizeCoursePoolFilterValue($filterChapterKey, 64));
        $coursePool->setFilterQuestionIds($this->normalizeCoursePoolQuestionIds($filterQuestionIds, $poolId));
        if ($examRelevant !== null) {
            $coursePool->setExamRelevant($examRelevant);
        }
        // GitHub #47: the dialog always sends both values; null = use the course default.
        $coursePool->setExamQuestions($this->validateExamQuestions($examQuestions, $poolId));
        $coursePool->setExamMinutes($this->validateExamMinutes($examMinutes));

        return $this->coursePoolMapper->update($coursePool);
    }

    /**
     * GitHub #47: a pool's exam question count is 1 up to the pool's size. Filters or deleted
     * questions can shrink the pool later; the exam start then uses every eligible question.
     */
    private function validateExamQuestions(?int $examQuestions, int $poolId): ?int {
        if ($examQuestions === null) {
            return null;
        }
        $max = max(ExamScope::MIN_QUESTIONS, $this->countQuestionsInPool($poolId));
        if ($examQuestions < ExamScope::MIN_QUESTIONS || $examQuestions > $max) {
            throw new \InvalidArgumentException(sprintf('exam_questions must be %d–%d', ExamScope::MIN_QUESTIONS, $max));
        }
        return $examQuestions;
    }

    private function validateExamMinutes(?int $examMinutes): ?int {
        if ($examMinutes === null) {
            return null;
        }
        if ($examMinutes < ExamScope::MIN_MINUTES || $examMinutes > ExamScope::MAX_MINUTES) {
            throw new \InvalidArgumentException(sprintf('exam_minutes must be %d–%d', ExamScope::MIN_MINUTES, ExamScope::MAX_MINUTES));
        }
        return $examMinutes;
    }

    /**
     * GitHub #46: how many of these questions are interactive simulations (question_type 'pbq'),
     * so Training offers its "Simulators only" filter only where there are any.
     *
     * @param int[] $questionIds
     */
    private function countPbqQuestions(array $questionIds): int {
        $count = 0;
        foreach (array_chunk(array_values(array_map('intval', $questionIds)), 1000) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select($qb->createFunction('COUNT(*)'))
                ->from('learning_questions')
                ->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->eq('question_type', $qb->createNamedParameter('pbq')));
            $result = $qb->executeQuery();
            $count += (int)$result->fetchOne();
            $result->closeCursor();
        }
        return $count;
    }

    private function countQuestionsInPool(int $poolId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*)'))
            ->from('learning_questions')
            ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)));
        $result = $qb->executeQuery();
        $count = (int)$result->fetchOne();
        $result->closeCursor();
        return $count;
    }

    /**
     * Check if user owns the pool or has edit-level share access. Named canEditPool (audit #157):
     * it was hasPoolAccess, a read name for an edit check.
     */
    private function canEditPool(int $poolId, string $userId): bool {
        // Check ownership
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*)'))
            ->from('learning_pools')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($poolId)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $result = $qb->executeQuery();
        $count = (int)$result->fetchOne();
        $result->closeCursor();
        if ($count > 0) {
            return true;
        }

        // Check share with edit permission
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*)'))
            ->from('learning_pool_shares')
            ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
            ->andWhere($qb->expr()->eq('shared_with', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('permission', $qb->createNamedParameter('edit')));
        $result = $qb->executeQuery();
        $count = (int)$result->fetchOne();
        $result->closeCursor();
        return $count > 0;
    }

    /**
     * GitHub #97: the user holds a share of the pool that is not an edit share ("View only").
     */
    private function hasReadShare(int $poolId, string $userId): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*)'))
            ->from('learning_pool_shares')
            ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId)))
            ->andWhere($qb->expr()->eq('shared_with', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('share_type', $qb->createNamedParameter('user')))
            ->andWhere($qb->expr()->neq('permission', $qb->createNamedParameter('edit')));
        $result = $qb->executeQuery();
        $count = (int)$result->fetchOne();
        $result->closeCursor();
        return $count > 0;
    }

    /**
     * Check if user is instructor of this course (creator or co-instructor member)
     */
    private function isInstructorOfCourse(Course $course, string $userId): bool {
        if ($course->getInstructorId() === $userId) {
            return true;
        }
        try {
            $member = $this->courseMemberMapper->findByCourseAndUser($course->getId(), $userId);
            return $member->getRole() === 'instructor';
        } catch (DoesNotExistException $e) {
            return false;
        }
    }

    /**
     * Reusable, IDOR-safe per-course owner gate (156-01): load the course, assert the caller is its
     * instructor (creator OR co-instructor member), and return it. Use this instead of a bare
     * RoleService::isInstructor() check so authorization is scoped to THIS course, not the role in
     * general — an instructor of course A must not read course B.
     *
     * @throws DoesNotExistException if the course does not exist (controller → 404)
     * @throws ForbiddenException    if $userId is not an instructor of this course (controller → 403)
     */
    public function assertInstructorOfCourse(int $courseId, string $userId): Course {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new ForbiddenException('No permission');
        }
        return $course;
    }

    /**
     * PUBLIC student-membership assertion (Phase 162, B2). Load the course and assert the caller is
     * an instructor OR an enrolled member of THIS course, returning it. This is the IDOR gate the
     * Wave-2 VideoStreamController (162-02) calls before serving video bytes — all CourseService
     * changes for Phase 162 live here so Wave 2 never edits this file. Do NOT reuse the quiz-specific
     * resolveCoursePoolContext() for byte-serving authorization.
     *
     * @throws DoesNotExistException if the course does not exist (controller → 404)
     * @throws ForbiddenException    if $userId is neither instructor nor member (controller → 403)
     */
    public function assertEnrolledInCourse(int $courseId, string $userId): Course {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->hasAccess($course, $userId)) {
            throw new ForbiddenException('Not enrolled in this course');
        }
        return $course;
    }

    /**
     * All course IDs that (a) include $poolId, (b) have the video/material gate enabled, and (c) the
     * user is enrolled in. Consumed by TrainingService to close the gate-bypass (Codex BLOCKER):
     * starting a gated course's pool directly with courseId omitted must STILL require its videos.
     *
     * @return int[]
     */
    public function getGatedCourseIdsForPool(int $poolId, string $userId): array {
        $ids = [];
        foreach ($this->coursePoolMapper->findByPool($poolId) as $cp) {
            $courseId = (int)$cp->getCourseId();
            try {
                $course = $this->courseMapper->findById($courseId);
            } catch (\Throwable $e) {
                continue; // dangling course_pool row — skip
            }
            // Access FIRST (short-circuit): never evaluate a course's gate config for a user who is not
            // enrolled — access is the precondition, the gate flag is only consulted for members.
            if ($this->hasAccess($course, $userId) && ($course->getVideoGateEnabled() ?? false)) {
                $ids[] = $courseId;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * The required-pool lock of resolveCoursePoolContext() for a request without a course id.
     * True when every course the user reaches $poolId through locks it: the user is a learner
     * there and other required pools of that course are still outstanding. An instructor of any
     * of those courses, or one course that leaves the pool open, keeps it open. Without this,
     * leaving out the course id skipped the lock in Training and Leitner.
     */
    public function isPoolLockedByRequiredPools(int $poolId, string $userId): bool {
        $locked = false;
        foreach ($this->coursePoolMapper->findByPool($poolId) as $cp) {
            try {
                $course = $this->courseMapper->findById((int)$cp->getCourseId());
            } catch (\Throwable $e) {
                continue; // dangling course_pool row — skip
            }
            if (!$this->hasAccess($course, $userId)) {
                continue;
            }
            if ($this->isInstructorOfCourse($course, $userId)) {
                return false;
            }
            [, $outstanding] = $this->getOutstandingRequiredPools($this->coursePoolMapper->findByCourse((int)$cp->getCourseId()), $userId);
            $blockers = array_keys($outstanding);
            if ($blockers === [] || in_array($poolId, $blockers, true)) {
                return false;
            }
            $locked = true;
        }
        return $locked;
    }

    /**
     * GitHub #75 (was setVideoGateEnabled, Phase 162 B3): the switches of the required
     * content — the exam gate, "confirm again in every certification cycle" and, GitHub #86,
     * "confirm only after opening". null leaves a switch unchanged. Owner/co-instructor gated.
     *
     * @throws DoesNotExistException if the course does not exist
     * @throws ForbiddenException    if $userId is not an instructor of this course
     */
    public function setRequiredContentOptions(int $courseId, string $userId, ?bool $gateEnabled, ?bool $reconfirmPerCycle, ?bool $openBeforeConfirm = null): Course {
        $course = $this->assertInstructorOfCourse($courseId, $userId);
        // Fixed on a notice course (no exam to gate, open before confirm always on); switching
        // open_before_confirm off would also delete the opens below.
        NoticePolicy::assertNotNotice($course);
        if ($gateEnabled !== null) {
            $course->setVideoGateEnabled($gateEnabled);
        }
        if ($reconfirmPerCycle !== null) {
            $course->setReconfirmPerCycle($reconfirmPerCycle);
        }
        if ($openBeforeConfirm !== null) {
            $course->setOpenBeforeConfirm($openBeforeConfirm);
        }
        if ($gateEnabled !== null || $reconfirmPerCycle !== null || $openBeforeConfirm !== null) {
            $course->setUpdatedAt(time());
            // GitHub #86 (review): without the option the stored opens of this course have no use
            // and no evidence value, and the privacy notice says again that only the completion is
            // stored. They go with the switch, in one transaction, so the notice is never wrong.
            // Switching it on again means learners open the documents once more for a NEW
            // confirmation; existing confirmations are untouched.
            $this->db->beginTransaction();
            try {
                $this->courseMapper->update($course);
                if ($openBeforeConfirm === false) {
                    $qb = $this->db->getQueryBuilder();
                    $qb->delete('learning_doc_opens')
                        ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
                    $qb->executeStatement();
                }
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        }
        return $course;
    }

    /**
     * Check if user has any access to course (instructor, co-instructor, or enrolled student)
     */
    private function hasAccess(Course $course, string $userId): bool {
        if ($this->isInstructorOfCourse($course, $userId)) {
            return true;
        }
        try {
            $this->courseMemberMapper->findByCourseAndUser($course->getId(), $userId);
            return true;
        } catch (DoesNotExistException $e) {
            return false;
        }
    }

    /**
     * GitHub #90 (U2): the course as a learner receives it. The material folder is a path in the
     * course owner's home and the course group an internal Nextcloud group id; a learner needs
     * neither (has_material_folder says whether there is material). Instructors of the course
     * and admins get the full course.
     *
     * @param array<string, mixed> $course Course::jsonSerialize()
     * @return array<string, mixed>
     */
    public static function projectForLearner(array $course): array {
        unset($course['material_folder'], $course['nc_group_id']);
        return $course;
    }

    /**
     * List courses: own (as instructor) + enrolled (as student/co-instructor)
     */
    public function findAll(string $userId): array {
        $own = $this->courseMapper->findByInstructor($userId);
        $memberEntries = $this->courseMemberMapper->findByUser($userId);

        $enrolled = [];
        $ownIds = array_map(fn($c) => $c->getId(), $own);

        $enrolledCourses = [];
        $isAdmin = null;
        foreach ($memberEntries as $member) {
            if (!in_array($member->getCourseId(), $ownIds)) {
                try {
                    $course = $this->courseMapper->findById($member->getCourseId());
                    $courseData = $course->jsonSerialize();
                    // GitHub #90 (U2): co-instructors keep the full course, as admins do
                    if ($member->getRole() !== 'instructor') {
                        $isAdmin ??= $this->roleService->isAdmin($userId);
                        if (!$isAdmin) {
                            $courseData = self::projectForLearner($courseData);
                        }
                    }
                    $courseData['member_role'] = $member->getRole();
                    // the course card names the instructor, not the user id
                    $courseData['instructor_display_name'] = $this->getDisplayName((string)$course->getInstructorId());
                    $enrolledCourses[] = $courseData;
                } catch (DoesNotExistException $e) {
                    // orphaned membership, skip
                }
            }
        }

        // Batch-load pool counts for enrolled courses
        if (!empty($enrolledCourses)) {
            $enrolledIds = array_column($enrolledCourses, 'id');
            $qb = $this->db->getQueryBuilder();
            $qb->select('course_id', $qb->createFunction('COUNT(*) as cnt'))
                ->from('learning_course_pools')
                ->where($qb->expr()->in('course_id', $qb->createNamedParameter($enrolledIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
                ->groupBy('course_id');
            $result = $qb->executeQuery();
            $enrolledPoolCounts = [];
            while ($row = $result->fetch()) {
                $enrolledPoolCounts[(int)$row['course_id']] = (int)$row['cnt'];
            }
            $result->closeCursor();

            foreach ($enrolledCourses as &$courseData) {
                $courseData['pool_count'] = $enrolledPoolCounts[$courseData['id']] ?? 0;
            }
            unset($courseData);
        }

        // Course type "notice": a learner's card shows the state (open, overdue, confirmed) and the
        // next due date, in the notice's timezone. Best effort: without it the card shows the
        // notice badge only. No file is read here (see learnerSummaries()).
        $noticeIds = [];
        foreach ($enrolledCourses as $courseData) {
            if (($courseData['course_type'] ?? null) === NoticePolicy::COURSE_TYPE_NOTICE && ($courseData['member_role'] ?? null) !== 'instructor') {
                $noticeIds[] = (int)$courseData['id'];
            }
        }
        if ($noticeIds !== []) {
            try {
                $summaries = $this->noticeReports()->learnerSummaries($userId, $noticeIds);
                foreach ($enrolledCourses as &$courseData) {
                    $summary = $summaries[(int)$courseData['id']] ?? null;
                    if ($summary !== null) {
                        $courseData['notice_state'] = $summary['notice_state'];
                        $courseData['next_due_at'] = $summary['next_due_at'];
                        $courseData['notice_timezone'] = $summary['timezone'];
                    }
                }
                unset($courseData);
            } catch (\Throwable $e) {
                \OCP\Server::get(\Psr\Log\LoggerInterface::class)->warning('Notice states for the course list failed: ' . $e->getMessage(), ['app' => 'learning']);
            }
        }

        $enrolled = $enrolledCourses;

        // FIX-LO-3: Batch-load pool counts and member counts instead of N+1
        $ownData = [];
        if (!empty($own)) {
            $courseIds = array_map(fn($c) => $c->getId(), $own);

            // Batch pool counts
            $qb = $this->db->getQueryBuilder();
            $qb->select('course_id', $qb->createFunction('COUNT(*) as cnt'))
                ->from('learning_course_pools')
                ->where($qb->expr()->in('course_id', $qb->createNamedParameter($courseIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
                ->groupBy('course_id');
            $result = $qb->executeQuery();
            $poolCounts = [];
            while ($row = $result->fetch()) {
                $poolCounts[(int)$row['course_id']] = (int)$row['cnt'];
            }
            $result->closeCursor();

            // Batch member counts
            $qb = $this->db->getQueryBuilder();
            $qb->select('course_id', $qb->createFunction('COUNT(*) as cnt'))
                ->from('learning_course_members')
                ->where($qb->expr()->in('course_id', $qb->createNamedParameter($courseIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
                ->groupBy('course_id');
            $result = $qb->executeQuery();
            $memberCounts = [];
            while ($row = $result->fetch()) {
                $memberCounts[(int)$row['course_id']] = (int)$row['cnt'];
            }
            $result->closeCursor();
            $disabledCounts = $this->disabledMemberCounts($courseIds);

            foreach ($own as $course) {
                $data = $course->jsonSerialize();
                $data['pool_count'] = $poolCounts[$course->getId()] ?? 0;
                $data['disabled_count'] = $disabledCounts[$course->getId()] ?? 0;
                $data['member_count'] = ($memberCounts[$course->getId()] ?? 0) - $data['disabled_count'];
                $ownData[] = $data;
            }
        }

        $this->addCertificateCounts($ownData);
        $this->addCertificateCounts($enrolled, true);

        return ['own' => $ownData, 'enrolled' => $enrolled];
    }

    /**
     * Members with a disabled account per course: member_count leaves them out.
     *
     * @param list<int> $courseIds
     * @return array<int, int>
     */
    private function disabledMemberCounts(array $courseIds): array {
        $counts = [];
        $disabled = array_map('strval', array_keys(DisabledAccounts::all($this->userManager)));
        foreach (array_chunk($disabled, 999) as $userIds) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('course_id', $qb->createFunction('COUNT(*) as cnt'))
                ->from('learning_course_members')
                ->where($qb->expr()->in('course_id', $qb->createNamedParameter($courseIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->in('user_id', $qb->createNamedParameter($userIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
                ->groupBy('course_id');
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                $counts[(int)$row['course_id']] = ($counts[(int)$row['course_id']] ?? 0) + (int)$row['cnt'];
            }
            $result->closeCursor();
        }
        return $counts;
    }

    /**
     * For the instructor's course card: how many learners of a certifying course hold a valid
     * certificate. Counted like the coverage report (CertificateReportService::getCoverageReport():
     * role student, never the owner; the newest certificate that is not revoked counts while it has
     * not expired; nobody with a disabled account), but in two queries for the whole list and without reading any certificate's
     * content. Best effort: without the figures the card shows none.
     *
     * @param list<array<string, mixed>> $courses
     * @param bool $coInstructorOnly only courses the reader teaches (a learner never sees the figures)
     */
    private function addCertificateCounts(array &$courses, bool $coInstructorOnly = false): void {
        $owners = [];
        foreach ($courses as $course) {
            if (!empty($course['cert_enabled']) && (!$coInstructorOnly || ($course['member_role'] ?? null) === 'instructor')) {
                $owners[(int)$course['id']] = (string)$course['instructor_id'];
            }
        }
        if ($owners === []) {
            return;
        }
        try {
            $learners = [];
            $valid = [];
            $now = time();
            $userIds = [];
            $disabled = DisabledAccounts::all($this->userManager);
            foreach (array_chunk(array_keys($owners), 999) as $ids) {
                $qb = $this->db->getQueryBuilder();
                $qb->select('course_id', 'user_id')
                    ->from('learning_course_members')
                    ->where($qb->expr()->in('course_id', $qb->createNamedParameter($ids, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
                    ->andWhere($qb->expr()->eq('role', $qb->createNamedParameter('student')));
                $result = $qb->executeQuery();
                while ($row = $result->fetch()) {
                    if ((string)$row['user_id'] !== $owners[(int)$row['course_id']] && !isset($disabled[$row['user_id']])) {
                        $learners[(int)$row['course_id']][(string)$row['user_id']] = true;
                        $userIds[(string)$row['user_id']] = true;
                    }
                }
                $result->closeCursor();
            }
            // by learner as well: the table's index is (user_id, course_id)
            foreach (array_chunk(array_map('strval', array_keys($userIds)), 999) as $ids) {
                $qb = $this->db->getQueryBuilder();
                $qb->select('course_id', 'user_id', 'expires_at')
                    ->from('learning_certificates')
                    ->where($qb->expr()->in('user_id', $qb->createNamedParameter($ids, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
                    ->andWhere($qb->expr()->eq('revoked', $qb->createNamedParameter(false, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL)))
                    ->orderBy('issued_at', 'ASC')
                    ->addOrderBy('id', 'ASC');
                $result = $qb->executeQuery();
                while ($row = $result->fetch()) {
                    if (!isset($owners[(int)$row['course_id']])) {
                        continue;
                    }
                    // the newest comes last and decides
                    $valid[(int)$row['course_id']][(string)$row['user_id']] = $row['expires_at'] === null || (int)$row['expires_at'] >= $now;
                }
                $result->closeCursor();
            }
            foreach ($courses as &$course) {
                $id = (int)$course['id'];
                if (isset($owners[$id])) {
                    $course['learner_count'] = count($learners[$id] ?? []);
                    $course['certified_count'] = count(array_intersect_key(array_filter($valid[$id] ?? []), $learners[$id] ?? []));
                }
            }
            unset($course);
        } catch (\Throwable $e) {
            \OCP\Server::get(\Psr\Log\LoggerInterface::class)->warning('Certificate counts for the course list failed: ' . $e->getMessage(), ['app' => 'learning']);
        }
    }

    /**
     * Get course detail with pools and members
     */
    public function findById(int $courseId, string $userId): array {
        $course = $this->courseMapper->findById($courseId);

        // SEC-HIGH-2: Only allow access if user is member/instructor OF THIS course (no global instructor fallback)
        if (!$this->hasAccess($course, $userId)) {
            throw new \OCP\AppFramework\Db\DoesNotExistException('Course not found');
        }

        $isInstructor = $this->isInstructorOfCourse($course, $userId);
        $coursePools = $this->coursePoolMapper->findByCourse($courseId);
        try {
            $availableContentLanguages = $this->getAvailableContentLanguagesByPoolIds(array_map(static fn(CoursePool $cp): int => $cp->getPoolId(), $coursePools));
        } catch (\Throwable $e) {
            \OCP\Server::get(\Psr\Log\LoggerInterface::class)->warning(
                'getAvailableContentLanguagesByPoolIds failed entirely: ' . $e->getMessage(),
                ['app' => 'learning']
            );
            $availableContentLanguages = [];
        }
        try {
            $requiredProgressMap = $isInstructor ? [] : $this->buildRequiredProgressMap($coursePools, $userId);
        } catch (\Throwable $e) {
            \OCP\Server::get(\Psr\Log\LoggerInterface::class)->warning(
                'buildRequiredProgressMap failed: ' . $e->getMessage(),
                ['app' => 'learning']
            );
            $requiredProgressMap = [];
        }
        $outstandingRequiredPoolIds = [];
        if (!$isInstructor) {
            foreach ($coursePools as $coursePool) {
                if (!$coursePool->getRequired() || !$coursePool->getRequiredEnforced()) {
                    continue;
                }
                $poolProgress = $requiredProgressMap[$coursePool->getPoolId()] ?? null;
                if ($poolProgress !== null && !$poolProgress['required_completed']) {
                    $outstandingRequiredPoolIds[] = $coursePool->getPoolId();
                }
            }
        }

        // Enrich pools with pool name and question count
        $poolsData = [];
        $pausedQuestionIds = null;
        foreach ($coursePools as $cp) {
            $cpData = $cp->jsonSerialize();
            try {
                $cpData = array_merge($cpData, $this->getPoolSnapshot($cp->getPoolId()));
                $filteredQuestionIds = $this->getFilteredQuestionIdsForCoursePoolEntity($cp);
                $cpData['question_count'] = count($filteredQuestionIds);
                // GitHub #46: counted over the set Training draws from (resolveCoursePoolContext:
                // curriculum scope, minus the questions paused in the course), so "Simulators
                // only" never shows where it would start nothing.
                $pausedQuestionIds ??= $this->getPausedQuestionIds($courseId);
                $eligibleQuestionIds = array_values(array_diff(
                    $this->applyCurriculumScope($courseId, $filteredQuestionIds),
                    $pausedQuestionIds
                ));
                $cpData['pbq_count'] = $this->countPbqQuestions($eligibleQuestionIds);
                // GitHub #47: the course exam draws from this same set, so the exam card names a
                // count it can keep (question_count still counts paused and out-of-scope ones).
                $cpData['exam_question_count'] = count($eligibleQuestionIds);
                $cpData['total_question_count'] = $this->countQuestionsInPool($cp->getPoolId());
                $cpData['available_filters'] = $this->getFilterOptionsForPool($cp->getPoolId());
                $cpData['available_content_languages'] = $availableContentLanguages[$cp->getPoolId()] ?? ['de'];
            } catch (DoesNotExistException $e) {
                $cpData['pool_name'] = '(deleted)';
                $cpData['question_count'] = 0;
                $cpData['pbq_count'] = 0;
                $cpData['exam_question_count'] = 0;
                $cpData['total_question_count'] = 0;
                $cpData['handbook_key'] = null;
                $cpData['handbook_title'] = null;
                $cpData['chapter_key'] = null;
                $cpData['chapter_title'] = null;
                $cpData['chapter_order'] = null;
                $cpData['available_filters'] = ['exam_keys' => [], 'chapters' => []];
                $cpData['available_content_languages'] = ['de'];
            } catch (\Throwable $e) {
                // Issue #9: any unexpected DB/schema error in pool enrichment must not 500 the whole course.
                \OCP\Server::get(\Psr\Log\LoggerInterface::class)->warning(
                    'Pool enrichment failed for pool ' . $cp->getPoolId() . ': ' . $e->getMessage(),
                    ['app' => 'learning']
                );
                $cpData['pool_name'] = $cpData['pool_name'] ?? '(unavailable)';
                $cpData['question_count'] = $cpData['question_count'] ?? 0;
                $cpData['pbq_count'] = $cpData['pbq_count'] ?? 0;
                $cpData['exam_question_count'] = $cpData['exam_question_count'] ?? 0;
                $cpData['total_question_count'] = $cpData['total_question_count'] ?? 0;
                $cpData['handbook_key'] = $cpData['handbook_key'] ?? null;
                $cpData['handbook_title'] = $cpData['handbook_title'] ?? null;
                $cpData['chapter_key'] = $cpData['chapter_key'] ?? null;
                $cpData['chapter_title'] = $cpData['chapter_title'] ?? null;
                $cpData['chapter_order'] = $cpData['chapter_order'] ?? null;
                $cpData['available_filters'] = $cpData['available_filters'] ?? ['exam_keys' => [], 'chapters' => []];
                $cpData['available_content_languages'] = $cpData['available_content_languages'] ?? ['de'];
            }

            // GitHub #47: the exam scope the server enforces at the start, for the exam card.
            $cpData['exam_scope'] = ExamScope::resolve($cp, $course);

            if (!$isInstructor) {
                $poolProgress = $requiredProgressMap[$cp->getPoolId()] ?? [
                    'filtered_question_count' => $cpData['question_count'],
                    'required_progress_count' => 0,
                    'required_progress_percent' => 0,
                    'required_completed' => false,
                ];
                $cpData = array_merge($cpData, $poolProgress);
                $cpData['locked_for_student'] = $outstandingRequiredPoolIds !== [] && !in_array($cp->getPoolId(), $outstandingRequiredPoolIds, true);
                $cpData['locked_by_required_pools'] = $cpData['locked_for_student'] ? $outstandingRequiredPoolIds : [];
            }
            $poolsData[] = $cpData;
        }

        $result = $course->jsonSerialize();
        if (!$isInstructor && !$this->roleService->isAdmin($userId)) {
            $result = self::projectForLearner($result);
        }
        $result['pools'] = $poolsData;
        $result['is_instructor'] = $isInstructor;

        // Only instructors see member list
        if ($isInstructor) {
            $result['members'] = $this->memberRows($courseId);
            $result['disabled_count'] = count(array_filter($result['members'], static fn (array $m): bool => $m['account_disabled']));
            $result['member_count'] = count($result['members']) - $result['disabled_count'];
        }

        return $result;
    }

    /**
     * Create a new course (instructor only)
     */
    /**
     * @param ?string $profile GitHub #67: 'it' (or null) = the defaults as before, 'mandatory' =
     *                         mandatory training with certificate (MODE_CONFIG_MANDATORY, certification
     *                         switched on). Only a preselection: the profile itself is not stored.
     *                         'notice' = a notice course; this one IS stored, as course_type, and
     *                         never changes afterwards.
     * @param ?int $deadlineDays notice courses only: days until a confirmation is due (null = 10)
     * @throws \InvalidArgumentException for an unknown profile, or 'invalid_deadline'
     */
    public function create(string $title, ?string $description, ?string $ncGroupId, string $userId, ?string $profile = null, ?int $deadlineDays = null): Course {
        if (!$this->roleService->isInstructor($userId)) {
            throw new \Exception('Only instructors can create courses');
        }
        $profile = $profile ?? self::PROFILE_IT;
        if (!in_array($profile, self::COURSE_PROFILES, true)) {
            throw new \InvalidArgumentException('Unknown course profile');
        }

        $title = trim($title);
        // SEC-MED-3: Use mb_strlen for multibyte-safe length check
        if (mb_strlen($title) < 1 || mb_strlen($title) > 255) {
            throw new \Exception('Course title must be 1-255 characters');
        }

        // SEC-MED-3: Limit description length to prevent DB bloat
        $descTrimmed = $description ? trim($description) : null;
        if ($descTrimmed !== null && mb_strlen($descTrimmed) > 5000) {
            throw new \Exception('Course description must not exceed 5000 characters');
        }

        $now = time();
        $course = new Course();
        $course->setTitle($title);
        $course->setDescription($descTrimmed);
        $course->setInstructorId($userId);
        $course->setNcGroupId($ncGroupId ?: null);
        $course->setStatus('active');
        $course->setCreatedAt($now);
        $course->setUpdatedAt($now);
        $course->setAllowedCampaigns(json_encode(self::DEFAULT_CAMPAIGNS));
        $course->setCourseType($profile === self::PROFILE_NOTICE ? self::COURSE_TYPE_NOTICE : self::COURSE_TYPE_COURSE);
        if ($profile === self::PROFILE_NOTICE) {
            return $this->createNotice($course, $ncGroupId, $deadlineDays);
        }
        // GitHub #36: on an instance without gamification a new course starts without the
        // competition modes; the instructor can still switch them on. With gamification on the
        // mode config stays empty (= the defaults), as before. Existing courses are not touched.
        if ($profile === self::PROFILE_MANDATORY) {
            // GitHub #67: the certification is prepared (switched on, default pass mark, no
            // required pools = any passed exam of the course counts), so its settings are open.
            $course->setModeConfig(json_encode(self::MODE_CONFIG_MANDATORY));
            $course->setCertEnabled(true);
            // GitHub #75: every renewal asks for the required documents again.
            $course->setReconfirmPerCycle(true);
            // GitHub #87: three counting attempts per pool, then the instructor decides (new cycle).
            ExamAttemptLimitService::applyLimit($course, ExamAttemptLimitService::MANDATORY_PROFILE_DEFAULT, $now);
            // GitHub #86: a required document is confirmed only after it was opened.
            $course->setOpenBeforeConfirm(true);
            // GitHub #89: a document ticked "Required" holds the exam back until it is confirmed;
            // without the switch the mark only tracks reading (still possible: switch it off).
            $course->setVideoGateEnabled(true);
        } elseif (!$this->xpService->isGamificationEnabled()) {
            $course->setModeConfig(json_encode(self::MODE_CONFIG_WITHOUT_GAMIFICATION));
        }

        return $this->courseMapper->insert($course);
    }

    /**
     * The notice part of create(): its fixed switches, the settings row (deadline, timezone
     * snapshot) and the server-made document folder, all or nothing. A notice course has no
     * course group (groups are assigned to the notice instead, continuously).
     */
    private function createNotice(Course $course, ?string $ncGroupId, ?int $deadlineDays): Course {
        if ($ncGroupId !== null && $ncGroupId !== '') {
            throw new CourseTypeException('A notice course has no course group');
        }
        $deadlineDays = NoticeService::normalizeDeadlineDays($deadlineDays);
        $course->setModeConfig(json_encode(self::MODE_CONFIG_NOTICE));
        $course->setCertEnabled(false);
        $course->setVideoGateEnabled(false);
        $course->setReconfirmPerCycle(false);
        // A notice is confirmed only after the document was opened (spec: fixed for notices).
        $course->setOpenBeforeConfirm(true);

        // Course row and notice row in one transaction.
        $this->db->beginTransaction();
        try {
            /** @var Course $course */
            $course = $this->courseMapper->insert($course);
            $this->noticeService()->createFor($course, $deadlineDays);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        // The folder only after the commit: the files layer writes its own rows (file cache) over
        // the same connection, and an error it catches inside our transaction would turn the
        // COMMIT into a silent rollback on PostgreSQL. If the folder fails, both rows go again.
        try {
            $this->noticeDocuments()->ensureFolder($course);
        } catch (\Throwable $e) {
            $this->removeUnfinishedNotice($course);
            throw $e;
        }
        return $course;
    }

    /** Compensation for a notice whose folder could not be made: no course is left behind. */
    private function removeUnfinishedNotice(Course $course): void {
        try {
            $this->db->beginTransaction();
            $qb = $this->db->getQueryBuilder();
            $qb->delete('learning_notices')
                ->where($qb->expr()->eq('course_id', $qb->createNamedParameter((int)$course->getId(), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            $qb->executeStatement();
            $this->courseMapper->delete($course);
            $this->db->commit();
        } catch (\Throwable $cleanup) {
            $this->db->rollBack();
            \OCP\Server::get(\Psr\Log\LoggerInterface::class)->error('Notice course {id} without a folder could not be removed: {msg}', [
                'id' => (int)$course->getId(),
                'msg' => $cleanup->getMessage(),
            ]);
        }
    }

    /** @internal test seam; production resolves the notice services lazily (see the properties). */
    public function useNoticeServices(?NoticeService $notices = null, ?NoticeDocumentService $documents = null, ?NoticeAssignmentService $assignments = null, ?NoticeReportService $reports = null): void {
        $this->noticeService = $notices ?? $this->noticeService;
        $this->noticeDocuments = $documents ?? $this->noticeDocuments;
        $this->noticeAssignments = $assignments ?? $this->noticeAssignments;
        $this->noticeReports = $reports ?? $this->noticeReports;
    }

    private function noticeService(): NoticeService {
        return $this->noticeService ??= \OCP\Server::get(NoticeService::class);
    }

    private function noticeDocuments(): NoticeDocumentService {
        return $this->noticeDocuments ??= \OCP\Server::get(NoticeDocumentService::class);
    }

    private function noticeAssignments(): NoticeAssignmentService {
        return $this->noticeAssignments ??= \OCP\Server::get(NoticeAssignmentService::class);
    }

    private function noticeReports(): NoticeReportService {
        return $this->noticeReports ??= \OCP\Server::get(NoticeReportService::class);
    }

    /**
     * Update course (instructor only)
     */
    /**
     * @param ?string $ncGroupId null leaves the course group unchanged, '' removes it (GitHub #35).
     *                           The caller checks that the group may be used and enrols its members.
     */
    public function update(int $courseId, ?string $title, ?string $description, ?string $status, string $userId, ?string $ncGroupId = null): Course {
        $course = $this->courseMapper->findById($courseId);

        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new \Exception('No permission to update this course');
        }

        if ($title !== null) {
            $title = trim($title);
            // SEC-MED-3: Use mb_strlen for multibyte-safe length check
            if (mb_strlen($title) < 1 || mb_strlen($title) > 255) {
                throw new \Exception('Course title must be 1-255 characters');
            }
            $course->setTitle($title);
        }
        if ($description !== null) {
            $descTrimmed = trim($description);
            // SEC-MED-3: Limit description length
            if (mb_strlen($descTrimmed) > 5000) {
                throw new \Exception('Course description must not exceed 5000 characters');
            }
            $course->setDescription($descTrimmed);
        }
        if ($status !== null && in_array($status, ['active', 'archived'])) {
            $course->setStatus($status);
        }
        if ($ncGroupId !== null) {
            $course->setNcGroupId($ncGroupId === '' ? null : $ncGroupId);
        }
        $course->setUpdatedAt(time());

        return $this->courseMapper->update($course);
    }

    /**
     * Course-scoped rows that go with the course (audit #155). Until then only the pool links
     * and the members were removed, and announcements, team-lead scopes (myTeamLeadScopes kept
     * a scope on a course that no longer existed), feed, kudos and videos stayed behind.
     *
     * Deliberately kept, with their course_id:
     *   - learning_certificates, learning_audit_events: compliance evidence (DSGVO-01, Art.17(3)(b));
     *     the retention job ages them out.
     *   - learning_cert_assets (GitHub #43): the stamp and signature those certificates are drawn
     *     with; they stay as long as the certificates do.
     *   - learning_assignments: evidence of the obligation; only the active period is closed
     *     (active_period_key = NULL), as RetentionService expects of a finished period.
     *   - learning_course_snapshots: a student's summary is "permanent" and stays readable for the
     *     student without the course (SummaryController::getSnapshot); an archive snapshot is the
     *     course's backup.
     *   - learning sessions, duels, gameshows, leagues and support tickets: the users' own history.
     *
     * Tables from rename migrations can be missing on an install (Codeberg #7), so each table is
     * checked before it is touched: a failed DELETE would poison the PostgreSQL transaction.
     */
    private const COURSE_SCOPED_TABLES = [
        'learning_course_pools',
        'learning_course_members',
        'learning_course_announcements',
        'learning_course_curriculum_scopes',
        'learning_course_question_overrides',
        'learning_course_exam_slots',
        'learning_course_schedule',
        'learning_course_documents',
        'learning_course_videos',
        'learning_feed_items',
        'learning_kudos',
        'learning_oversight',
        'learning_rag_chunks',
        // Course type "notice": its settings, versions, groups, ledger, deadlines and reminders.
        'learning_notices',
        'learning_notice_versions',
        'learning_notice_groups',
        'learning_notice_assign',
        'learning_notice_periods',
        'learning_notice_dues',
        'learning_notice_reminders',
    ];

    /**
     * Delete course (creator only), with its course-scoped rows, in one transaction.
     *
     * Refused while certificates of the course are valid: only its instructors can withdraw one
     * (CertificateController::revoke()), so a certificate that turns out to be wrong later could
     * not be withdrawn any more. Such a course can be archived.
     *
     * @throws CourseHasCertificatesException
     */
    public function delete(int $courseId, string $userId): void {
        $course = $this->courseMapper->findById($courseId);

        if ($course->getInstructorId() !== $userId) {
            throw new \Exception('Only the course creator can delete it');
        }
        $certificates = $this->certificateMapper?->countValidByCourse($courseId, time()) ?? 0;
        if ($certificates > 0) {
            throw new CourseHasCertificatesException($certificates);
        }

        $this->db->beginTransaction();
        try {
            // Video progress hangs off the video rows (content_id), not off the course. Completion
            // proofs are in the compliance chain (course.video.completed), not here.
            $videoIds = [];
            $qb = $this->db->getQueryBuilder();
            $qb->select('id')->from('learning_course_videos')
                ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            $result = $qb->executeQuery();
            while (($id = $result->fetchOne()) !== false) {
                $videoIds[] = (int)$id;
            }
            $result->closeCursor();
            foreach (array_chunk($videoIds, 500) as $chunk) {
                $qb = $this->db->getQueryBuilder();
                $qb->delete('learning_video_progress')
                    ->where($qb->expr()->in('content_id', $qb->createNamedParameter($chunk, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
                $qb->executeStatement();
            }
            // GitHub #75: read confirmations of required documents carry the course id.
            $qb = $this->db->getQueryBuilder();
            $qb->delete('learning_doc_confirms')
                ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            $qb->executeStatement();
            // GitHub #86: when learners opened its required documents.
            $qb = $this->db->getQueryBuilder();
            $qb->delete('learning_doc_opens')
                ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            $qb->executeStatement();

            foreach (self::COURSE_SCOPED_TABLES as $table) {
                if (!$this->db->tableExists($table)) {
                    continue;
                }
                $qb = $this->db->getQueryBuilder();
                $qb->delete($table)
                    ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
                $qb->executeStatement();
            }

            $qb = $this->db->getQueryBuilder();
            $qb->update('learning_assignments')
                ->set('active_period_key', $qb->createNamedParameter(null, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_NULL))
                ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            $qb->executeStatement();

            $this->courseMapper->delete($course);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Add a pool to a course
     */
    public function addPool(int $courseId, int $poolId, int $sortOrder, bool $required, string $userId): CoursePool {
        $course = $this->courseMapper->findById($courseId);

        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new ForbiddenException('No permission');
        }
        NoticePolicy::assertNotNotice($course);

        // FIX-HI-2: Verify pool exists AND user has access (prevents IDOR)
        if (!$this->canEditPool($poolId, $userId)) {
            // GitHub #97: a read share learns why; anyone else still learns nothing about the pool.
            if ($this->hasReadShare($poolId, $userId)) {
                throw new PoolViewOnlyException('Pool is shared view only');
            }
            throw new NotFoundException('Pool not found');
        }

        $cp = new CoursePool();
        $cp->setCourseId($courseId);
        $cp->setPoolId($poolId);
        $cp->setSortOrder($sortOrder);
        $cp->setRequired($required);
        $cp->setRequiredEnforced(false);
        $cp->setFilterExamKey(null);
        $cp->setFilterChapterKey(null);
        $cp->setFilterQuestionIds(null);

        $inserted = $this->coursePoolMapper->insert($cp);

        // Auto-create feed item for pool addition
        $poolName = $this->getPoolName($poolId);
        $this->feedService->createAutoItem(
            $courseId,
            'pool_added',
            // The stored title stays German for older clients; the feed shows it in the reader's
            // language from meta.pool_name (audit #154).
            'Neuer Fragenpool: ' . $poolName,
            null,
            $userId,
            ['pool_id' => $poolId, 'pool_name' => $poolName]
        );

        return $inserted;
    }

    /**
     * Remove a pool from a course
     */
    public function removePool(int $courseId, int $poolId, string $userId): void {
        $course = $this->courseMapper->findById($courseId);

        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new \Exception('No permission');
        }

        $cp = $this->coursePoolMapper->findByCourseAndPool($courseId, $poolId);
        $this->coursePoolMapper->delete($cp);
    }

    /**
     * Get members of a course (instructor only). GitHub #87 (review): each row also carries the
     * member's display_name — on an LDAP/SSO instance the uid is a GUID or personnel number, and
     * the instructors' "attempts used up" notification names the learner by display name. An
     * account the user backend no longer knows falls back to its uid.
     *
     * @return list<array<string, mixed>>
     */
    public function getMembers(int $courseId, string $userId): array {
        $course = $this->courseMapper->findById($courseId);

        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new \Exception('No permission');
        }

        return $this->memberRows($courseId);
    }

    /**
     * The members with display_name and account_disabled, people with a disabled account last.
     *
     * @return list<array<string, mixed>>
     */
    private function memberRows(int $courseId): array {
        $rows = array_values(array_map(static fn ($m): array => $m->jsonSerialize(), $this->courseMemberMapper->findByCourse($courseId)));
        $disabled = DisabledAccounts::among($this->userManager, array_map(static fn (array $row): string => (string)$row['user_id'], $rows));
        foreach ($rows as &$row) {
            // Nextcloud's shared name cache: findById() also only checks access, for every member of a big course.
            $row['display_name'] = $this->userManager->getDisplayName((string)$row['user_id']) ?? (string)$row['user_id'];
            $row['account_disabled'] = isset($disabled[$row['user_id']]);
        }
        unset($row);
        usort($rows, static fn (array $a, array $b): int => $a['account_disabled'] <=> $b['account_disabled']);
        return $rows;
    }

    /**
     * Remove a member from a course (instructor only)
     * $memberId can be a numeric row ID or a username string
     */
    public function removeMember(int $courseId, string $memberId, string $userId): void {
        $course = $this->courseMapper->findById($courseId);

        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new \Exception('No permission');
        }

        // Try numeric row ID first (frontend sends member.id), then fall back to username
        if (ctype_digit($memberId)) {
            $member = $this->courseMemberMapper->findById((int)$memberId);
            if ($member->getCourseId() !== $courseId) {
                throw new DoesNotExistException('Member not found in this course');
            }
        } else {
            $member = $this->courseMemberMapper->findByCourseAndUser($courseId, $memberId);
        }

        // A notice keeps the opens and confirmations of someone who leaves: its ledger closes the
        // period, only the access row goes (NoticeAssignmentService).
        if (NoticePolicy::isNotice($course)) {
            $this->noticeAssignments()->removeDirect($course, $member);
            return;
        }

        // GitHub #86 (review): when the learner last opened the course's required documents is
        // only a precondition for a new confirmation, without evidence value; once they leave the
        // course nothing needs it. It goes with the membership, in one transaction, instead of
        // staying until the retention period (or forever with retention switched off).
        $this->db->beginTransaction();
        try {
            $this->courseMemberMapper->delete($member);
            $qb = $this->db->getQueryBuilder();
            $qb->delete('learning_doc_opens')
                ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter((string)$member->getUserId())));
            $qb->executeStatement();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Self-enroll in a course (if it has an NC group, user must be in that group)
     */
    public function enroll(int $courseId, string $userId): CourseMember {
        $course = $this->courseMapper->findById($courseId);
        // A notice is assigned by its instructors; nobody assigns themselves.
        NoticePolicy::assertNotNotice($course);

        // Return early if already enrolled (idempotent enrollment)
        try {
            return $this->courseMemberMapper->findByCourseAndUser($courseId, $userId);
        } catch (DoesNotExistException $e) {
            // proceed to new enrollment
        }

        // SEC-HIGH-1: If course has an NC group restriction, verify membership (only for new enrollments)
        $ncGroupId = $course->getNcGroupId();
        if ($ncGroupId !== null && $ncGroupId !== '') {
            if (!$this->groupManager->isInGroup($userId, $ncGroupId)) {
                throw new \Exception('You are not in the required group for this course');
            }
        }

        $member = new CourseMember();
        $member->setCourseId($courseId);
        $member->setUserId($userId);
        $member->setRole('student');
        $member->setEnrolledAt(time());

        return $this->courseMemberMapper->insert($member);
    }

    /** @var array<string, string> Request-local display name cache */
    private array $displayNameCache = [];

    /**
     * Resolve display name for a user ID (cached per request).
     */
    private function getDisplayName(string $userId): string {
        if (isset($this->displayNameCache[$userId])) {
            return $this->displayNameCache[$userId];
        }
        $user = $this->userManager->get($userId);
        $name = $user ? $user->getDisplayName() : $userId;
        $this->displayNameCache[$userId] = $name;
        return $name;
    }

    /**
     * GitHub #49: the name a leaderboard row shows. The whole display name when the viewer may
     * see it, otherwise the initials of its words ("Doe Jane" -> "D. J."). The leaderboard used
     * to show the first word as the first name, which read "Doe" for "Doe Jane"; initials need
     * no guess about the word order and show less than that first word did.
     *
     * The one name rule for competitions, shared with LeagueService: the whole name for
     * instructors, for the learner themselves and for peers with a visible class register profile
     * in a course with the class register on.
     *
     * @param ?string $visibility the class register visibility of $userId (null: no profile, private)
     */
    public static function competitionName(
        string $userId,
        string $displayName,
        string $viewerId,
        bool $viewerIsInstructor,
        bool $classbookOn,
        ?string $visibility
    ): string {
        $full = trim($displayName);
        if ($viewerIsInstructor || $userId === $viewerId || ($classbookOn && ($visibility ?: 'private') !== 'private')) {
            return $full !== '' ? $full : $userId;
        }
        // Without a display name the initial of the uid, never the uid itself (it often is the name).
        $words = preg_split('/\s+/u', $full !== '' ? $full : $userId, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = array_map(static fn(string $word): string => mb_strtoupper(mb_substr($word, 0, 1)) . '.', $words);
        return $initials !== [] ? implode(' ', $initials) : '?';
    }

    /**
     * Batch-load pool names for a set of pool IDs.
     */
    private function getPoolNames(array $poolIds): array {
        if (empty($poolIds)) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'name')
            ->from('learning_pools')
            ->where($qb->expr()->in('id', $qb->createNamedParameter($poolIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        $result = $qb->executeQuery();
        $names = [];
        while ($row = $result->fetch()) {
            $names[(int)$row['id']] = $row['name'];
        }
        $result->closeCursor();
        return $names;
    }

    /**
     * Batch-load the chapter key of each pool (null when the pool has none).
     *
     * @param int[] $poolIds
     * @return array<int, string|null>
     */
    private function getPoolChapterKeys(array $poolIds): array {
        if (empty($poolIds)) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'chapter_key')
            ->from('learning_pools')
            ->where($qb->expr()->in('id', $qb->createNamedParameter($poolIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        $result = $qb->executeQuery();
        $keys = [];
        while ($row = $result->fetch()) {
            $key = $row['chapter_key'] ?? null;
            $keys[(int)$row['id']] = ($key === null || $key === '') ? null : (string)$key;
        }
        $result->closeCursor();
        return $keys;
    }

    /**
     * Batch-load question counts per pool.
     */
    private function getQuestionCounts(array $poolIds): array {
        if (empty($poolIds)) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('pool_id', $qb->createFunction('COUNT(*) as cnt'))
            ->from('learning_questions')
            ->where($qb->expr()->in('pool_id', $qb->createNamedParameter($poolIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
            ->groupBy('pool_id');
        $result = $qb->executeQuery();
        $counts = [];
        while ($row = $result->fetch()) {
            $counts[(int)$row['pool_id']] = (int)$row['cnt'];
        }
        $result->closeCursor();
        return $counts;
    }

    /**
     * Batch-load Leitner mastery (box 5 count) per user per pool.
     * Returns: [user_id => [pool_id => mastered_count]]
     */
    private function getBatchMastery(array $studentIds, array $poolIds): array {
        if (empty($studentIds) || empty($poolIds)) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id', 'pool_id', $qb->createFunction('COUNT(*) as cnt'))
            ->from('learning_leitner_items')
            ->where($qb->expr()->in('user_id', $qb->createNamedParameter($studentIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->in('pool_id', $qb->createNamedParameter($poolIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($qb->expr()->eq('box', $qb->createNamedParameter(5)))
            ->groupBy('user_id', 'pool_id');
        $result = $qb->executeQuery();
        $data = [];
        while ($row = $result->fetch()) {
            $data[$row['user_id']][(int)$row['pool_id']] = (int)$row['cnt'];
        }
        $result->closeCursor();
        return $data;
    }

    /**
     * Batch-load reviewed FSRS cards and critical-card counts per student.
     * Returns: [user_id => ['critical' => int, 'reviewed' => int]]
     */
    private function getBatchCriticalCardStats(array $studentIds, array $poolIds): array {
        if (empty($studentIds) || empty($poolIds)) {
            return [];
        }

        $criticalRatioThreshold = log(0.7) / log(0.9);
        $now = time();

        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id', 'stability', 'last_reviewed')
            ->from('learning_leitner_items')
            ->where($qb->expr()->in('user_id', $qb->createNamedParameter($studentIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->in('pool_id', $qb->createNamedParameter($poolIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($qb->expr()->isNotNull('stability'))
            ->andWhere($qb->expr()->isNotNull('last_reviewed'));

        $result = $qb->executeQuery();
        $data = [];
        while ($row = $result->fetch()) {
            $studentId = (string)$row['user_id'];
            $stability = (float)($row['stability'] ?? 0);
            $lastReviewed = (int)($row['last_reviewed'] ?? 0);

            if (!isset($data[$studentId])) {
                $data[$studentId] = [
                    'critical' => 0,
                    'reviewed' => 0,
                ];
            }

            if ($stability <= 0 || $lastReviewed <= 0) {
                continue;
            }

            $data[$studentId]['reviewed']++;
            $elapsedDays = max(0, $now - $lastReviewed) / 86400;
            $elapsedRatio = $elapsedDays / $stability;

            if ($elapsedRatio > $criticalRatioThreshold) {
                $data[$studentId]['critical']++;
            }
        }
        $result->closeCursor();

        return $data;
    }

    /**
     * Batch-load session stats (accuracy + last active) per user per pool.
     * Returns: [user_id => [pool_id => [total_q, correct, last_active]]]
     */
    private function getBatchSessionStats(array $studentIds, array $poolIds): array {
        if (empty($studentIds) || empty($poolIds)) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select(
                'user_id', 'pool_id',
                $qb->createFunction('COALESCE(SUM(total_questions), 0) as total_q'),
                $qb->createFunction('COALESCE(SUM(correct_answers), 0) as correct'),
                $qb->createFunction('MAX(completed_at) as last_active')
            )
            ->from('learning_sessions')
            ->where($qb->expr()->in('user_id', $qb->createNamedParameter($studentIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->in('pool_id', $qb->createNamedParameter($poolIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($qb->expr()->isNotNull('completed_at'))
            ->groupBy('user_id', 'pool_id');
        $result = $qb->executeQuery();
        $data = [];
        while ($row = $result->fetch()) {
            $data[$row['user_id']][(int)$row['pool_id']] = [
                'total_q' => (int)$row['total_q'],
                'correct' => (int)$row['correct'],
                'last_active' => $row['last_active'] ? (int)$row['last_active'] : null,
            ];
        }
        $result->closeCursor();
        return $data;
    }

    /**
     * Batch-load user stats (XP, level, streak, etc.) for a set of user IDs.
     * Returns: [user_id => [total_xp, current_level, current_streak, total_sessions, last_activity_date]]
     */
    private function getBatchUserStats(array $userIds): array {
        if (empty($userIds)) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id', 'total_xp', 'current_level', 'current_streak', 'longest_streak', 'total_sessions', 'total_mastered', 'last_activity_date')
            ->from('learning_user_stats')
            ->where($qb->expr()->in('user_id', $qb->createNamedParameter($userIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
        $result = $qb->executeQuery();
        $data = [];
        while ($row = $result->fetch()) {
            $data[$row['user_id']] = [
                'total_xp' => (int)$row['total_xp'],
                'current_level' => (int)$row['current_level'],
                'current_streak' => (int)$row['current_streak'],
                'longest_streak' => (int)$row['longest_streak'],
                'total_sessions' => (int)$row['total_sessions'],
                'total_mastered' => (int)$row['total_mastered'],
                'last_activity_date' => $row['last_activity_date'],
            ];
        }
        $result->closeCursor();
        return $data;
    }

    /**
     * Get course progress — instructors see all students with stats, students see only their own.
     * Uses batch queries to avoid N+1 problem.
     */
    public function getCourseProgress(
        int $courseId,
        string $userId,
        int $limit = 25,
        int $offset = 0,
        ?string $sortKey = null,
        ?string $sortDir = null
    ): array {
        $course = $this->courseMapper->findById($courseId);
        $isInstructor = $this->isInstructorOfCourse($course, $userId);

        if (!$isInstructor && !$this->hasAccess($course, $userId)) {
            throw new \Exception('No permission');
        }

        // Normalize pagination/sorting inputs.
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $allowedSortKeys = ['user_id', 'current_level', 'total_xp', 'critical_cards_count', 'overall_mastery', 'last_activity_date'];
        $sortKey = in_array($sortKey, $allowedSortKeys, true) ? $sortKey : 'total_xp';
        $sortDir = strtolower((string)$sortDir) === 'asc' ? 'asc' : 'desc';
        // GitHub #36: with gamification off XP and level are frozen old values (or 0/1), so a
        // ranking by them is meaningless; the table hides both columns and sorts by name.
        if (in_array($sortKey, ['total_xp', 'current_level'], true) && !$this->xpService->isGamificationEnabled()) {
            $sortKey = 'user_id';
            $sortDir = 'asc';
        }
        // GitHub #68: without Leitner the table shows exam results and hit rates; critical cards
        // are a Leitner/FSRS figure and their column is gone, so it cannot be the sort order.
        $examBasis = $isInstructor && !$this->isLeitnerEnabledFor($course);
        if ($examBasis && $sortKey === 'critical_cards_count') {
            $sortKey = 'user_id';
            $sortDir = 'asc';
        }

        $coursePools = $this->coursePoolMapper->findByCourse($courseId);
        $poolIds = array_map(fn($cp) => $cp->getPoolId(), $coursePools);

        // Determine which students to include
        if ($isInstructor) {
            $members = $this->courseMemberMapper->findByCourse($courseId);
            $studentMembers = array_filter($members, fn($m) => $m->getRole() === 'student');
        } else {
            try {
                $member = $this->courseMemberMapper->findByCourseAndUser($courseId, $userId);
                $studentMembers = [$member];
            } catch (DoesNotExistException $e) {
                $studentMembers = [];
            }
        }

        $studentIds = array_map(fn($m) => $m->getUserId(), $studentMembers);
        $enrolledAtMap = [];
        foreach ($studentMembers as $m) {
            $enrolledAtMap[$m->getUserId()] = $m->getEnrolledAt();
        }
        $disabled = $isInstructor ? DisabledAccounts::among($this->userManager, $studentIds) : [];

        if (empty($studentIds)) {
            return [
                'students' => [],
                'meta' => [
                    'total' => 0,
                    'limit' => $limit,
                    'offset' => $offset,
                    'sort_key' => $sortKey,
                    'sort_dir' => $sortDir,
                ],
            ];
        }

        // Empty pools: return students with stats but no pool progress
        if (empty($poolIds)) {
            $userStats = $this->getBatchUserStats($studentIds);
            $students = [];
            foreach ($studentIds as $sid) {
                $stats = $userStats[$sid] ?? null;
                $students[] = [
                    'user_id' => $sid,
                    'display_name' => $this->getDisplayName($sid),
                    'account_disabled' => isset($disabled[$sid]),
                    'enrolled_at' => $enrolledAtMap[$sid] ?? null,
                    'total_xp' => $stats ? $stats['total_xp'] : 0,
                    'current_level' => $stats ? $stats['current_level'] : 1,
                    'current_streak' => $stats ? $stats['current_streak'] : 0,
                    'critical_cards_count' => 0,
                    'last_activity_date' => $stats ? $stats['last_activity_date'] : null,
                    'overall_mastery' => null,
                    'pools' => [],
                ];
            }
            $students = $this->sortCourseProgressStudents($students, $sortKey, $sortDir);
            $total = count($students);
            $students = array_slice($students, $offset, $limit);
            return [
                'students' => $students,
                'meta' => array_merge([
                    'total' => $total,
                    'disabled' => count($disabled),
                    'limit' => $limit,
                    'offset' => $offset,
                    'sort_key' => $sortKey,
                    'sort_dir' => $sortDir,
                ], $examBasis ? ['progress_basis' => 'exams'] : []),
            ];
        }

        // Batch queries (replaces N×4 per student per pool)
        $poolNames = $this->getPoolNames($poolIds);
        $questionCounts = $this->getQuestionCounts($poolIds);
        $masteryData = $this->getBatchMastery($studentIds, $poolIds);
        $sessionData = $this->getBatchSessionStats($studentIds, $poolIds);
        $criticalCardData = $this->getBatchCriticalCardStats($studentIds, $poolIds);
        $userStats = $this->getBatchUserStats($studentIds);

        // Assemble per-student results
        $students = [];
        foreach ($studentIds as $sid) {
            $poolProgress = [];
            $totalQuestions = 0;
            $totalMastered = 0;
            foreach ($poolIds as $pid) {
                $totalQ = $questionCounts[$pid] ?? 0;
                $mastered = $masteryData[$sid][$pid] ?? 0;
                $sess = $sessionData[$sid][$pid] ?? null;
                $totalAnswered = $sess ? $sess['total_q'] : 0;
                $totalCorrect = $sess ? $sess['correct'] : 0;
                $accuracy = $totalAnswered > 0 ? round($totalCorrect / $totalAnswered * 100) : 0;

                $totalQuestions += $totalQ;
                $totalMastered += $mastered;

                $poolProgress[] = [
                    'pool_id' => $pid,
                    'pool_name' => $poolNames[$pid] ?? '(deleted)',
                    'total_questions' => $totalQ,
                    'mastered' => $mastered,
                    'answered' => $totalAnswered,
                    'accuracy' => $accuracy,
                    'last_active' => $sess ? $sess['last_active'] : null,
                ];
            }

            $overallMastery = $totalQuestions > 0
                ? (int)round($totalMastered / $totalQuestions * 100)
                : null;
            $stats = $userStats[$sid] ?? null;
            $criticalCards = $criticalCardData[$sid]['critical'] ?? 0;
            $students[] = [
                'user_id' => $sid,
                'display_name' => $this->getDisplayName($sid),
                'account_disabled' => isset($disabled[$sid]),
                'enrolled_at' => $enrolledAtMap[$sid] ?? null,
                'total_xp' => $stats ? $stats['total_xp'] : 0,
                'current_level' => $stats ? $stats['current_level'] : 1,
                'current_streak' => $stats ? $stats['current_streak'] : 0,
                'critical_cards_count' => $criticalCards,
                'last_activity_date' => $stats ? $stats['last_activity_date'] : null,
                'overall_mastery' => $overallMastery,
                'pools' => $poolProgress,
            ];
        }

        $examMeta = [];
        if ($examBasis) {
            [$students, $examMeta] = $this->applyExamBasis($courseId, $students, $sessionData);
        }

        $students = $this->sortCourseProgressStudents($students, $sortKey, $sortDir);
        $total = count($students);
        $students = array_slice($students, $offset, $limit);

        return [
            'students' => $students,
            'meta' => array_merge([
                'total' => $total,
                'disabled' => count($disabled),
                'limit' => $limit,
                'offset' => $offset,
                'sort_key' => $sortKey,
                'sort_dir' => $sortDir,
            ], $examMeta),
        ];
    }

    /**
     * GitHub #68: a course without Leitner never fills the Leitner boxes, so the mastery figures
     * stayed at 0 % for a learner who had passed every exam. Here the progress row is rebuilt from
     * what such a course does record:
     *   - a required pool of a certifying course: the best counting exam on that pool and whether
     *     it passed, from PassCriteriaService::examStandings() (the pass rule of the completion
     *     tab, read-only, renewal window included);
     *   - every other pool: the hit rate of the learner's sessions on it (practice and exams),
     *     null without an answer;
     *   - overall: in a certifying course passed / not passed with the score the pass is based on
     *     (the lowest best score over the required pools, or the best counting exam of the
     *     course); without certificates the hit rate over all course pools.
     * overall_mastery carries that number, so the "Overall" column keeps sorting.
     *
     * @param list<array<string, mixed>> $students rows built by getCourseProgress()
     * @param array<string, array<int, array{total_q: int, correct: int, last_active: int|null}>> $sessionData
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    private function applyExamBasis(int $courseId, array $students, array $sessionData): array {
        $standings = $this->passCriteria !== null
            ? $this->passCriteria->examStandings($courseId, array_map(static fn(array $s): string => (string)$s['user_id'], $students))
            : ['applicable' => false, 'threshold' => 80, 'requirement' => 'any_exam', 'required_pool_ids' => [], 'users' => []];
        $requiredPoolIds = array_map('intval', $standings['required_pool_ids']);

        foreach ($students as &$student) {
            $uid = (string)$student['user_id'];
            $standing = $standings['applicable'] ? ($standings['users'][$uid] ?? null) : null;
            $answered = 0;
            $correct = 0;
            foreach ($student['pools'] as &$pool) {
                $pid = (int)$pool['pool_id'];
                $sess = $sessionData[$uid][$pid] ?? null;
                $answered += $sess ? $sess['total_q'] : 0;
                $correct += $sess ? $sess['correct'] : 0;
                if ($standing !== null && in_array($pid, $requiredPoolIds, true)) {
                    $pool['metric'] = 'exam';
                    $pool['value'] = $standing['pools'][$pid]['best_score'] ?? null;
                    $pool['exam_passed'] = (bool)($standing['pools'][$pid]['passed'] ?? false);
                    $pool['required'] = true;
                } else {
                    $pool['metric'] = 'accuracy';
                    $pool['value'] = ($pool['answered'] ?? 0) > 0 ? (int)$pool['accuracy'] : null;
                    $pool['exam_passed'] = null;
                    $pool['required'] = false;
                }
            }
            unset($pool);
            if ($standing !== null) {
                $student['overall_metric'] = 'exam';
                $student['overall_passed'] = (bool)$standing['passed'];
                $student['overall_mastery'] = $standing['score'];
                // In the renewal window only the new exams count, so a learner whose certificate
                // is still valid is "not passed" until renewed; the row says so instead of
                // reading like someone who never passed (the coverage report: renewal_open).
                $student['certificate_valid'] = (bool)$standing['certificate_valid'];
                $student['renewal_open'] = (bool)$standing['renewal_open'];
            } else {
                $student['overall_metric'] = 'accuracy';
                $student['overall_passed'] = null;
                $student['overall_mastery'] = $answered > 0 ? (int)round($correct / $answered * 100) : null;
            }
        }
        unset($student);

        return [$students, [
            'progress_basis' => 'exams',
            'cert_applicable' => (bool)$standings['applicable'],
            'pass_threshold' => (int)$standings['threshold'],
        ]];
    }

    /**
     * Sort course progress students by supported columns; whatever the order, people with a
     * disabled account come last.
     */
    private function sortCourseProgressStudents(array $students, string $sortKey, string $sortDir): array {
        $isAsc = $sortDir === 'asc';

        usort($students, function (array $a, array $b) use ($sortKey, $isAsc): int {
            if (($a['account_disabled'] ?? false) !== ($b['account_disabled'] ?? false)) {
                return ($a['account_disabled'] ?? false) ? 1 : -1;
            }
            switch ($sortKey) {
                case 'user_id':
                    // UX: "Student" column sorts by visible display name first.
                    $va = mb_strtolower((string)($a['display_name'] ?? $a['user_id'] ?? ''));
                    $vb = mb_strtolower((string)($b['display_name'] ?? $b['user_id'] ?? ''));
                    $cmp = strcmp($va, $vb);
                    break;
                case 'last_activity_date':
                    $va = (string)($a['last_activity_date'] ?? '');
                    $vb = (string)($b['last_activity_date'] ?? '');
                    $cmp = strcmp($va, $vb);
                    break;
                default:
                    $va = (int)($a[$sortKey] ?? 0);
                    $vb = (int)($b[$sortKey] ?? 0);
                    $cmp = $va <=> $vb;
                    break;
            }

            if ($cmp === 0) {
                // Stable-ish fallback to deterministic order.
                $cmp = strcmp((string)($a['user_id'] ?? ''), (string)($b['user_id'] ?? ''));
            }

            return $isAsc ? $cmp : -$cmp;
        });

        return $students;
    }

    /**
     * Get progress for the current user in a course (role-independent).
     * Used for "My Progress" card in the course view.
     */
    public function getMyCourseProgress(int $courseId, string $userId): array {
        $course = $this->courseMapper->findById($courseId);

        if (!$this->hasAccess($course, $userId)) {
            throw new \Exception('No permission');
        }

        $coursePools = $this->coursePoolMapper->findByCourse($courseId);
        $poolIds = array_map(fn($cp) => $cp->getPoolId(), $coursePools);

        if (empty($poolIds)) {
            return ['pools' => []];
        }

        $poolNames = $this->getPoolNames($poolIds);
        $poolChapterKeys = $this->getPoolChapterKeys($poolIds);
        $questionCounts = $this->getQuestionCounts($poolIds);
        $masteryData = $this->getBatchMastery([$userId], $poolIds);
        $sessionData = $this->getBatchSessionStats([$userId], $poolIds);

        $pools = [];
        foreach ($poolIds as $pid) {
            $totalQ = $questionCounts[$pid] ?? 0;
            $mastered = $masteryData[$userId][$pid] ?? 0;
            $sess = $sessionData[$userId][$pid] ?? null;
            $totalAnswered = $sess ? $sess['total_q'] : 0;
            $totalCorrect = $sess ? $sess['correct'] : 0;
            $accuracy = $totalAnswered > 0 ? round($totalCorrect / $totalAnswered * 100) : 0;

            $pools[] = [
                'pool_id' => $pid,
                'pool_name' => $poolNames[$pid] ?? '(deleted)',
                // GitHub #35: the course timeline matches a schedule entry's chapter_ref against
                // this key. Without it only a chapter_ref equal to the pool name ever showed progress.
                'chapter_key' => $poolChapterKeys[$pid] ?? null,
                'total_questions' => $totalQ,
                'mastered' => $mastered,
                'answered' => $totalAnswered,
                'accuracy' => $accuracy,
                'last_active' => $sess ? $sess['last_active'] : null,
            ];
        }

        return ['pools' => $pools];
    }

    /**
     * Instructor dashboard: overview of all courses with aggregate stats
     */
    public function getDashboard(string $userId): array {
        if (!$this->roleService->isInstructor($userId)) {
            throw new \Exception('Not an instructor');
        }

        $courses = $this->findInstructedCourses($userId);
        $result = [];
        $students = [];
        $disabled = DisabledAccounts::all($this->userManager);

        foreach ($courses as $course) {
            $courseId = $course->getId();
            $poolCount = count($this->coursePoolMapper->findByCourse($courseId));
            $memberCount = 0;
            $disabledCount = 0;
            foreach ($this->courseMemberMapper->findByCourse($courseId) as $member) {
                if ($member->getRole() !== 'student') {
                    continue;
                }
                if (isset($disabled[$member->getUserId()])) {
                    $disabledCount++;
                    continue;
                }
                $memberCount++;
                $students[$member->getUserId()] = true;
            }

            $data = $course->jsonSerialize();
            $data['pool_count'] = $poolCount;
            $data['student_count'] = $memberCount;
            $data['disabled_count'] = $disabledCount;
            $result[] = $data;
        }

        return ['courses' => $result, 'unique_student_count' => count($students)];
    }

    /**
     * Courses the user teaches: owned (courses.instructor_id) and co-instructed (a course_members
     * row with role instructor), each once, newest first. Fresh-eyes review (GitHub #36): the
     * dashboard read only the owner column, so a co-instructor (there: the Nextcloud admin) saw
     * "0 courses" next to a course list that showed the course.
     *
     * @return list<Course>
     */
    private function findInstructedCourses(string $userId): array {
        $byId = [];
        foreach ($this->courseMapper->findByInstructor($userId) as $course) {
            $byId[$course->getId()] = $course;
        }
        foreach ($this->courseMemberMapper->findByUser($userId) as $member) {
            $courseId = $member->getCourseId();
            if ($member->getRole() !== 'instructor' || isset($byId[$courseId])) {
                continue;
            }
            try {
                $byId[$courseId] = $this->courseMapper->findById($courseId);
            } catch (DoesNotExistException $e) {
                // orphaned membership, skip
            }
        }
        $courses = array_values($byId);
        usort($courses, static fn (Course $a, Course $b): int => [(int)$b->getCreatedAt(), (int)$b->getId()] <=> [(int)$a->getCreatedAt(), (int)$a->getId()]);
        return $courses;
    }

    /**
     * Build ORDER BY for leaderboard based on allowed sort keys.
     */
    private function applyLeaderboardSorting($qb, string $sortKey, string $sortDir, bool $gamificationEnabled = true): void {
        $dir = strtoupper($sortDir) === 'ASC' ? 'ASC' : 'DESC';

        // GitHub #36: with gamification off XP is a frozen old value; it must not decide ties
        // (and with them the medals) either. The tie-break is the user id only.
        if (!$gamificationEnabled) {
            $column = match ($sortKey) {
                'user_id' => 'cm.user_id',
                'total_mastered' => 'total_mastered',
                'last_activity_date' => 'us.last_activity_date',
                default => 'total_sessions',
            };
            $qb->orderBy($column, $dir);
            if ($column !== 'cm.user_id') {
                $qb->addOrderBy('cm.user_id', 'ASC');
            }
            return;
        }

        switch ($sortKey) {
            case 'user_id':
                $qb->orderBy('cm.user_id', $dir);
                break;
            case 'current_level':
                $qb->orderBy('current_level', $dir)->addOrderBy('total_xp', 'DESC')->addOrderBy('cm.user_id', 'ASC');
                break;
            case 'total_mastered':
                $qb->orderBy('total_mastered', $dir)->addOrderBy('total_xp', 'DESC')->addOrderBy('cm.user_id', 'ASC');
                break;
            case 'current_streak':
                $qb->orderBy('current_streak', $dir)->addOrderBy('total_xp', 'DESC')->addOrderBy('cm.user_id', 'ASC');
                break;
            case 'total_sessions':
                $qb->orderBy('total_sessions', $dir)->addOrderBy('total_xp', 'DESC')->addOrderBy('cm.user_id', 'ASC');
                break;
            case 'last_activity_date':
                $qb->orderBy('us.last_activity_date', $dir)->addOrderBy('total_xp', 'DESC')->addOrderBy('cm.user_id', 'ASC');
                break;
            case 'total_xp':
            default:
                $qb->orderBy('total_xp', $dir)->addOrderBy('current_level', 'DESC')->addOrderBy('cm.user_id', 'ASC');
                break;
        }
    }

    /**
     * Get course leaderboard — paged and server-side sorted.
     * Instructors see all fields; students see limited fields (privacy).
     */
    public function getLeaderboard(
        int $courseId,
        string $userId,
        int $limit = 25,
        int $offset = 0,
        ?string $sortKey = null,
        ?string $sortDir = null,
        bool $activeOnly = false,
        int $activeWithinDays = 30
    ): array {
        $course = $this->courseMapper->findById($courseId);

        if (!$this->hasAccess($course, $userId)) {
            throw new ForbiddenException('No permission');
        }

        $isInstructor = $this->isInstructorOfCourse($course, $userId);
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $activeWithinDays = max(1, min(365, $activeWithinDays));
        $allowedSortKeys = ['user_id', 'total_xp', 'current_level', 'total_mastered', 'current_streak', 'total_sessions', 'last_activity_date'];
        $sortKey = in_array($sortKey, $allowedSortKeys, true) ? $sortKey : 'total_xp';
        $sortDir = strtolower((string)$sortDir) === 'asc' ? 'asc' : 'desc';
        // GitHub #36: with gamification off XP, level and streak are frozen old values; the
        // ranking (and its medals) goes by mastered cards, or by sessions without Leitner.
        $gamificationEnabled = $this->xpService->isGamificationEnabled();
        if (in_array($sortKey, ['total_xp', 'current_level', 'current_streak'], true) && !$gamificationEnabled) {
            $sortKey = $this->isLeitnerEnabledFor($course) ? 'total_mastered' : 'total_sessions';
            $sortDir = 'desc';
        }
        // GitHub #36/#70: with gamification off nobody has a leaderboard, instructors included
        // (the competition tab is gone, utils/courseView.js wettbewerbTabIds); the API hands out
        // nothing either, as the class register and buddy endpoints do once their area is off.
        // Access is still checked first: a non-member gets 403, not an empty list.
        if (!$gamificationEnabled) {
            return [
                'leaderboard' => [],
                'my_rank' => null,
                'meta' => [
                    'total' => 0,
                    'limit' => $limit,
                    'offset' => $offset,
                    'sort_key' => $sortKey,
                    'sort_dir' => $sortDir,
                    'active_only' => $activeOnly,
                    'active_within_days' => $activeWithinDays,
                ],
            ];
        }
        $activeSince = gmdate('Y-m-d H:i:s', time() - ($activeWithinDays * 86400));

        // Count total with the same filter.
        $qbCount = $this->db->getQueryBuilder();
        $qbCount->select($qbCount->createFunction('COUNT(*) AS cnt'))
            ->from('learning_course_members', 'cm')
            ->leftJoin('cm', 'learning_user_stats', 'us', $qbCount->expr()->eq('cm.user_id', 'us.user_id'))
            ->where($qbCount->expr()->eq('cm.course_id', $qbCount->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qbCount->expr()->eq('cm.role', $qbCount->createNamedParameter('student')))
            ->andWhere($qbCount->expr()->notLike('cm.user_id', $qbCount->createNamedParameter('demo-%')));
        if ($activeOnly) {
            $qbCount->andWhere($qbCount->expr()->isNotNull('us.last_activity_date'))
                ->andWhere($qbCount->expr()->gte('us.last_activity_date', $qbCount->createNamedParameter($activeSince)));
        }
        $countResult = $qbCount->executeQuery();
        $total = (int)$countResult->fetchOne();
        $countResult->closeCursor();

        // Paged rows via SQL — avoids loading all students into PHP.
        $qb = $this->db->getQueryBuilder();
        $qb->select('cm.user_id')
            ->addSelect($qb->createFunction('COALESCE(us.total_xp, 0) AS total_xp'))
            ->addSelect($qb->createFunction('COALESCE(us.current_level, 1) AS current_level'))
            ->addSelect($qb->createFunction('COALESCE(us.total_mastered, 0) AS total_mastered'))
            ->addSelect($qb->createFunction('COALESCE(us.current_streak, 0) AS current_streak'))
            ->addSelect($qb->createFunction('COALESCE(us.total_sessions, 0) AS total_sessions'))
            ->addSelect('us.last_activity_date')
            // GitHub #49: the class register visibility decides whether fellow learners see the
            // whole name (user_id is unique in learning_user_telos, so the join adds no rows).
            ->addSelect('ut.visibility')
            ->from('learning_course_members', 'cm')
            ->leftJoin('cm', 'learning_user_stats', 'us', $qb->expr()->eq('cm.user_id', 'us.user_id'))
            ->leftJoin('cm', 'learning_user_telos', 'ut', $qb->expr()->eq('cm.user_id', 'ut.user_id'))
            ->where($qb->expr()->eq('cm.course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('cm.role', $qb->createNamedParameter('student')))
            ->andWhere($qb->expr()->notLike('cm.user_id', $qb->createNamedParameter('demo-%')));
        if ($activeOnly) {
            $qb->andWhere($qb->expr()->isNotNull('us.last_activity_date'))
                ->andWhere($qb->expr()->gte('us.last_activity_date', $qb->createNamedParameter($activeSince)));
        }
        $this->applyLeaderboardSorting($qb, $sortKey, $sortDir, $gamificationEnabled);
        $qb->setFirstResult($offset)->setMaxResults($limit);
        $result = $qb->executeQuery();

        // GitHub #49: a visible class register profile counts only where the course has its class
        // register switched on; with it off, fellow learners see nobody's profile in this course.
        $classbookOn = self::isModeEnabledInConfig($course->getModeConfig(), 'classbook');
        $entries = [];
        $rank = $offset;
        while ($row = $result->fetch()) {
            $rank++;
            $entries[] = [
                'user_id' => $row['user_id'],
                // GitHub #49: the whole display name. Learners only get it for themselves and for
                // fellow learners who made their class register profile visible in a course with
                // the class register on; for everyone else they get initials (competitionName()).
                'display_name' => self::competitionName(
                    $row['user_id'],
                    $this->getDisplayName($row['user_id']),
                    $userId,
                    $isInstructor,
                    $classbookOn,
                    $row['visibility'] ?? null
                ),
                'total_xp' => (int)$row['total_xp'],
                'current_level' => (int)$row['current_level'],
                'total_mastered' => (int)$row['total_mastered'],
                'current_streak' => (int)$row['current_streak'],
                'total_sessions' => (int)$row['total_sessions'],
                'last_activity_date' => $row['last_activity_date'],
                'rank' => $rank,
            ];
        }
        $result->closeCursor();

        // Calculate requesting user's rank only for default leaderboard mode.
        $myRank = null;
        if (
            !$isInstructor
            && !$activeOnly
            && $sortKey === 'total_xp'
            && $sortDir === 'desc'
        ) {
            foreach ($entries as $entry) {
                if ($entry['user_id'] === $userId) {
                    $myRank = $entry['rank'];
                    break;
                }
            }
            if ($myRank === null) {
                // User not in current page — count students ranked higher (XP DESC, Level DESC, user_id ASC)
                $qb2 = $this->db->getQueryBuilder();
                $qb2->select($qb2->createFunction('COUNT(*) AS cnt'))
                    ->from('learning_course_members', 'cm')
                    ->leftJoin('cm', 'learning_user_stats', 'us', $qb2->expr()->eq('cm.user_id', 'us.user_id'))
                    ->leftJoin('cm', 'learning_user_stats', 'my', $qb2->expr()->andX(
                        $qb2->expr()->eq('my.user_id', $qb2->createNamedParameter($userId))
                    ))
                    ->where($qb2->expr()->eq('cm.course_id', $qb2->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                    ->andWhere($qb2->expr()->eq('cm.role', $qb2->createNamedParameter('student')))
                    ->andWhere($qb2->expr()->notLike('cm.user_id', $qb2->createNamedParameter('demo-%')))
                    ->andWhere($qb2->expr()->orX(
                        // Higher XP
                        $qb2->expr()->gt(
                            $qb2->createFunction('COALESCE(us.total_xp, 0)'),
                            $qb2->createFunction('COALESCE(my.total_xp, 0)')
                        ),
                        // Same XP, higher level
                        $qb2->expr()->andX(
                            $qb2->expr()->eq(
                                $qb2->createFunction('COALESCE(us.total_xp, 0)'),
                                $qb2->createFunction('COALESCE(my.total_xp, 0)')
                            ),
                            $qb2->expr()->gt(
                                $qb2->createFunction('COALESCE(us.current_level, 1)'),
                                $qb2->createFunction('COALESCE(my.current_level, 1)')
                            )
                        ),
                        // Same XP + level, earlier user_id (stable sort)
                        $qb2->expr()->andX(
                            $qb2->expr()->eq(
                                $qb2->createFunction('COALESCE(us.total_xp, 0)'),
                                $qb2->createFunction('COALESCE(my.total_xp, 0)')
                            ),
                            $qb2->expr()->eq(
                                $qb2->createFunction('COALESCE(us.current_level, 1)'),
                                $qb2->createFunction('COALESCE(my.current_level, 1)')
                            ),
                            $qb2->expr()->lt('cm.user_id', $qb2->createNamedParameter($userId))
                        )
                    ));
                $r2 = $qb2->executeQuery();
                $above = (int)$r2->fetchOne();
                $r2->closeCursor();
                $myRank = $above + 1;
            }
        }

        // Privacy: students see limited fields (no user_id, no streak, no sessions)
        if (!$isInstructor) {
            // With gamification off nobody reaches this point (early return above, #70), so the
            // frozen XP and level are never handed out here.
            $entries = array_map(function ($entry) use ($userId) {
                return [
                    'rank' => $entry['rank'],
                    'display_name' => $entry['display_name'],
                    'is_me' => $entry['user_id'] === $userId,
                    'total_xp' => $entry['total_xp'],
                    'current_level' => $entry['current_level'],
                    'total_mastered' => $entry['total_mastered'],
                ];
            }, $entries);
        }

        return [
            'leaderboard' => $entries,
            'my_rank' => $myRank,
            'meta' => [
                'total' => $total,
                'limit' => $limit,
                'offset' => $offset,
                'sort_key' => $sortKey,
                'sort_dir' => $sortDir,
                'active_only' => $activeOnly,
                'active_within_days' => $activeWithinDays,
            ],
        ];
    }

    /** GitHub #68: an assignment deadline this close (in days) counts as near. */
    private const AT_RISK_DEADLINE_NEAR_DAYS = 14;

    /**
     * GitHub #68: the at-risk list of a course without Leitner. No Leitner signal (critical cards,
     * box-1 share) and no "few sessions" — a mandatory training is done in a few sittings, so a
     * quiet fortnight is normal, not a warning.
     *
     * Certifying course ('exams'): a learner who passed (the pass rule of the completion tab,
     * read-only via PassCriteriaService::examStandings(), renewal window included) is never at
     * risk; everyone else is at risk as soon as something makes it urgent:
     *   - the assignment deadline has passed (+3) or ends within AT_RISK_DEADLINE_NEAR_DAYS (+2),
     *   - the certificate has expired (+3) or its renewal is open and not done yet (+2),
     *   - no activity for more than 7 days or never active (+2).
     * Not passed alone is not enough: a learner who started this week without a deadline is fine.
     *
     * Course without certificates ('practice'): there is no pass, so inactivity (+2) and a hit
     * rate below 50 % (+2) decide.
     *
     * At risk from score 2, high from 4. Rows have the shape of getAtRiskStudents().
     *
     * @param list<string> $studentIds
     * @param list<int> $poolIds
     * @return array{at_risk: list<array<string, mixed>>, basis: string}
     */
    private function getAtRiskWithoutLeitner(int $courseId, array $studentIds, array $poolIds): array {
        $userStats = $this->getBatchUserStats($studentIds);
        $sessionStats = $poolIds !== [] ? $this->getBatchSessionStats($studentIds, $poolIds) : [];
        $standings = $this->passCriteria !== null
            ? $this->passCriteria->examStandings($courseId, $studentIds)
            : ['applicable' => false, 'users' => []];
        $certBasis = (bool)$standings['applicable'];
        $states = $certBasis && $this->assignmentService !== null
            ? $this->assignmentService->getStatesForCourseAndUsers($courseId, $studentIds)
            : [];

        $now = time();
        $today = new \DateTime('today', new \DateTimeZone('UTC'));
        $atRisk = [];
        foreach ($studentIds as $sid) {
            $standing = $standings['users'][$sid] ?? null;
            if ($certBasis && $standing !== null && $standing['passed']) {
                continue;
            }
            $reasons = [];
            $reasonCodes = [];
            $score = 0;

            // Last activity: the newest session on the course pools (always written, also with
            // gamification off), else the stats row.
            $lastTs = null;
            $totalQ = 0;
            $totalCorrect = 0;
            foreach ($sessionStats[$sid] ?? [] as $poolStat) {
                $totalQ += $poolStat['total_q'];
                $totalCorrect += $poolStat['correct'];
                if ($poolStat['last_active'] !== null && ($lastTs === null || $poolStat['last_active'] > $lastTs)) {
                    $lastTs = $poolStat['last_active'];
                }
            }
            $lastActive = $lastTs !== null ? gmdate('Y-m-d', $lastTs) : ($userStats[$sid]['last_activity_date'] ?? null);
            $accuracy = $totalQ > 0 ? round($totalCorrect / $totalQ * 100) : null;

            if ($certBasis) {
                // A valid certificate in its renewal window is no "not passed": the progress table
                // says "valid, renewal open", the card names only the open renewal.
                if ($standing === null || !$standing['certificate_valid']) {
                    $reasons[] = 'Noch nicht bestanden';
                    $reasonCodes[] = ['code' => 'not_passed'];
                }
                $state = $states[$sid] ?? null;
                $due = $state !== null && $state['due_date'] !== null && $state['status'] !== 'passed' ? (int)$state['due_date'] : null;
                if ($due !== null && $due < $now) {
                    $reasons[] = 'Frist überschritten';
                    $reasonCodes[] = ['code' => 'deadline_overdue'];
                    $score += 3;
                } elseif ($due !== null && $due - $now <= self::AT_RISK_DEADLINE_NEAR_DAYS * 86400) {
                    $days = max(0, (int)ceil(($due - $now) / 86400));
                    $reasons[] = "Tage bis Fristende: {$days}";
                    $reasonCodes[] = ['code' => 'deadline_days', 'n' => $days];
                    $score += 2;
                }
                if ($standing !== null && $standing['certificate_expired']) {
                    $reasons[] = 'Zertifikat abgelaufen';
                    $reasonCodes[] = ['code' => 'certificate_expired'];
                    $score += 3;
                } elseif ($standing !== null && $standing['renewal_open']) {
                    $reasons[] = 'Erneuerung offen';
                    $reasonCodes[] = ['code' => 'renewal_open'];
                    $score += 2;
                }
            }

            $daysSinceActive = null;
            if ($lastActive) {
                try {
                    $daysSinceActive = (int)$today->diff(new \DateTime($lastActive, new \DateTimeZone('UTC')))->days;
                } catch (\Exception $e) {
                    $daysSinceActive = null;
                }
            }
            if ($lastActive === null || ($daysSinceActive !== null && $daysSinceActive > 7)) {
                if ($daysSinceActive !== null) {
                    $reasons[] = "Inaktiv seit {$daysSinceActive} Tagen";
                    $reasonCodes[] = ['code' => 'inactive_days', 'n' => $daysSinceActive];
                } else {
                    $reasons[] = 'Noch nie aktiv gewesen';
                    $reasonCodes[] = ['code' => 'never_active'];
                }
                $score += 2;
            }

            if (!$certBasis && $accuracy !== null && $accuracy < 50) {
                $reasons[] = "Accuracy {$accuracy}%";
                $reasonCodes[] = ['code' => 'low_accuracy', 'n' => (int)$accuracy];
                $score += 2;
            }

            if ($score >= 2) {
                $atRisk[] = [
                    'user_id' => $sid,
                    'display_name' => $this->getDisplayName($sid),
                    'risk_level' => $score >= 4 ? 'high' : 'medium',
                    'risk_score' => $score,
                    'risk_reasons' => $reasons,
                    'risk_reason_codes' => $reasonCodes,
                    'last_active' => $lastActive,
                    'accuracy' => $accuracy,
                    'critical_cards_count' => 0,
                ];
            }
        }

        usort($atRisk, static function (array $a, array $b): int {
            $scoreCmp = (int)$b['risk_score'] <=> (int)$a['risk_score'];
            return $scoreCmp !== 0 ? $scoreCmp : strcmp((string)$a['user_id'], (string)$b['user_id']);
        });

        return ['at_risk' => $atRisk, 'basis' => $certBasis ? 'exams' : 'practice'];
    }

    /**
     * Get at-risk students for a course (instructor only).
     * Uses rule-based signals: inactivity, low accuracy, FSRS critical cards, lost streak, few sessions.
     */
    public function getAtRiskStudents(int $courseId, string $userId): array {
        $course = $this->courseMapper->findById($courseId);

        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new ForbiddenException('No permission');
        }

        $members = $this->courseMemberMapper->findByCourse($courseId);
        $studentMembers = array_filter($members, fn($m) => $m->getRole() === 'student');
        $studentIds = array_map(fn($m) => $m->getUserId(), $studentMembers);
        // The list says whom to approach; with a disabled account nobody can catch up.
        $disabled = DisabledAccounts::among($this->userManager, $studentIds);
        $studentIds = array_values(array_filter($studentIds, static fn ($sid): bool => !isset($disabled[$sid])));

        if (empty($studentIds)) {
            return ['at_risk' => []];
        }

        $coursePools = $this->coursePoolMapper->findByCourse($courseId);
        $poolIds = array_map(fn($cp) => $cp->getPoolId(), $coursePools);

        // GitHub #68: critical cards and the box-1 share are Leitner signals; a course without
        // Leitner never produces them, and its learners are judged by their exams instead.
        if (!$this->isLeitnerEnabledFor($course)) {
            return $this->getAtRiskWithoutLeitner($courseId, $studentIds, $poolIds);
        }

        // Batch data
        $userStats = $this->getBatchUserStats($studentIds);
        $sessionStats = !empty($poolIds) ? $this->getBatchSessionStats($studentIds, $poolIds) : [];
        $criticalCardData = !empty($poolIds) ? $this->getBatchCriticalCardStats($studentIds, $poolIds) : [];

        // Batch: box distribution per student across course pools
        $boxData = [];
        if (!empty($poolIds)) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('user_id', 'box', $qb->createFunction('COUNT(*) as cnt'))
                ->from('learning_leitner_items')
                ->where($qb->expr()->in('user_id', $qb->createNamedParameter($studentIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
                ->andWhere($qb->expr()->in('pool_id', $qb->createNamedParameter($poolIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
                ->groupBy('user_id', 'box');
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                $boxData[$row['user_id']][(int)$row['box']] = (int)$row['cnt'];
            }
            $result->closeCursor();
        }

        // Batch: session count last 14 days per student
        $recentSessionCounts = [];
        $fourteenDaysAgo = time() - (14 * 86400);
        if (!empty($poolIds)) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('user_id', $qb->createFunction('COUNT(*) as cnt'))
                ->from('learning_sessions')
                ->where($qb->expr()->in('user_id', $qb->createNamedParameter($studentIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
                ->andWhere($qb->expr()->in('pool_id', $qb->createNamedParameter($poolIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->isNotNull('completed_at'))
                ->andWhere($qb->expr()->gte('completed_at', $qb->createNamedParameter($fourteenDaysAgo)))
                ->groupBy('user_id');
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                $recentSessionCounts[$row['user_id']] = (int)$row['cnt'];
            }
            $result->closeCursor();
        }

        $atRisk = [];
        $today = new \DateTime('today', new \DateTimeZone('UTC'));
        $gamificationEnabled = $this->xpService->isGamificationEnabled();

        foreach ($studentIds as $sid) {
            $stats = $userStats[$sid] ?? null;
            $reasons = [];
            // The same reasons as codes, which the frontend translates; $reasons stays German for
            // the CSV export and older clients (audit #154).
            $reasonCodes = [];
            $score = 0;

            // Signal 1: Inactive >7 days (HIGH)
            $lastActive = $stats ? ($stats['last_activity_date'] ?? null) : null;
            $daysSinceActive = null;
            if ($lastActive) {
                try {
                    $lastDate = new \DateTime($lastActive, new \DateTimeZone('UTC'));
                    $daysSinceActive = (int)$today->diff($lastDate)->days;
                } catch (\Exception $e) {
                    $daysSinceActive = null;
                }
            }
            if ($lastActive === null || ($daysSinceActive !== null && $daysSinceActive > 7)) {
                if ($daysSinceActive !== null) {
                    $reasons[] = "Inaktiv seit {$daysSinceActive} Tagen";
                    $reasonCodes[] = ['code' => 'inactive_days', 'n' => $daysSinceActive];
                } else {
                    $reasons[] = "Noch nie aktiv gewesen";
                    $reasonCodes[] = ['code' => 'never_active'];
                }
                $score += 2;
            }

            // Signal 2: Low accuracy <50% (HIGH)
            $totalQ = 0;
            $totalCorrect = 0;
            if (isset($sessionStats[$sid])) {
                foreach ($sessionStats[$sid] as $poolStat) {
                    $totalQ += $poolStat['total_q'];
                    $totalCorrect += $poolStat['correct'];
                }
            }
            $accuracy = $totalQ > 0 ? round($totalCorrect / $totalQ * 100) : null;
            if ($accuracy !== null && $accuracy < 50) {
                $reasons[] = "Accuracy {$accuracy}%";
                $reasonCodes[] = ['code' => 'low_accuracy', 'n' => (int)$accuracy];
                $score += 2;
            }

            // Signal 3: FSRS critical cards, with legacy box-1 fallback.
            $criticalCards = $criticalCardData[$sid]['critical'] ?? 0;
            $reviewedFsrsCards = $criticalCardData[$sid]['reviewed'] ?? 0;
            $boxes = $boxData[$sid] ?? [];
            $totalCards = array_sum($boxes);
            $box1Count = $boxes[1] ?? 0;

            if ($reviewedFsrsCards > 0) {
                $criticalShare = $criticalCards / $reviewedFsrsCards;
                if ($criticalCards >= 10 || $criticalShare >= 0.35) {
                    $reasons[] = "{$criticalCards} kritische Karten";
                    $reasonCodes[] = ['code' => 'critical_cards', 'n' => (int)$criticalCards];
                    $score += 2;
                } elseif ($criticalCards >= 3 || $criticalShare >= 0.2) {
                    $reasons[] = "{$criticalCards} kritische Karten";
                    $reasonCodes[] = ['code' => 'critical_cards', 'n' => (int)$criticalCards];
                    $score += 1;
                }
            } elseif ($totalCards > 0 && ($box1Count / $totalCards) > 0.6) {
                $pct = round($box1Count / $totalCards * 100);
                $reasons[] = "{$pct}% der Karten in Box 1";
                $reasonCodes[] = ['code' => 'box_one_share', 'n' => (int)$pct];
                $score += 1;
            }

            // Signal 4: Lost streak (was >7, now 0) (MEDIUM). GitHub #36: not with gamification
            // off — no streak is kept then, every former streak would read as lost.
            if ($gamificationEnabled && $stats && $stats['current_streak'] === 0) {
                // From the batch read above, not one query per student (audit #208).
                $longestStreak = $stats['longest_streak'];
                if ($longestStreak > 7) {
                    $reasons[] = "Streak verloren (war {$longestStreak})";
                    $reasonCodes[] = ['code' => 'streak_lost', 'n' => $longestStreak];
                    $score += 1;
                }
            }

            // Signal 5: Few sessions last 14 days (LOW)
            $recentSessions = $recentSessionCounts[$sid] ?? 0;
            if ($recentSessions < 3) {
                $reasons[] = "Nur {$recentSessions} Sessions in 14 Tagen";
                $reasonCodes[] = ['code' => 'few_sessions', 'n' => $recentSessions];
                $score += 1;
            }

            if ($score >= 3) {
                $riskLevel = $score >= 5 ? 'high' : 'medium';
                $atRisk[] = [
                    'user_id' => $sid,
                    'display_name' => $this->getDisplayName($sid),
                    'risk_level' => $riskLevel,
                    'risk_score' => $score,
                    'risk_reasons' => $reasons,
                    'risk_reason_codes' => $reasonCodes,
                    'last_active' => $lastActive,
                    'accuracy' => $accuracy,
                    'critical_cards_count' => $criticalCards,
                ];
            }
        }

        // Sort by risk score descending, then by critical cards descending.
        usort($atRisk, static function (array $a, array $b): int {
            $scoreCmp = (int)$b['risk_score'] <=> (int)$a['risk_score'];
            if ($scoreCmp !== 0) {
                return $scoreCmp;
            }

            $criticalCmp = (int)$b['critical_cards_count'] <=> (int)$a['critical_cards_count'];
            if ($criticalCmp !== 0) {
                return $criticalCmp;
            }

            return strcmp((string)($a['user_id'] ?? ''), (string)($b['user_id'] ?? ''));
        });

        return ['at_risk' => $atRisk];
    }

    /**
     * Get detailed student view for instructors.
     * Returns XP, badges, streak, Leitner boxes per pool, recent sessions.
     */
    public function getStudentDetail(int $courseId, string $studentId, string $userId): array {
        $course = $this->courseMapper->findById($courseId);

        // Access: instructors of this course, or the student viewing their own detail
        if (!$this->isInstructorOfCourse($course, $userId) && $userId !== $studentId) {
            throw new ForbiddenException('No permission');
        }

        // Verify student is enrolled in this course with student role
        try {
            $member = $this->courseMemberMapper->findByCourseAndUser($courseId, $studentId);
        } catch (DoesNotExistException $e) {
            throw new NotFoundException('Student not found in this course');
        }
        if ($member->getRole() !== 'student') {
            throw new NotFoundException('Student not found in this course');
        }

        // Get course pools
        $coursePools = $this->coursePoolMapper->findByCourse($courseId);
        $poolIds = array_map(fn($cp) => $cp->getPoolId(), $coursePools);

        // GitHub #36: Leitner switched off in the course leaves learning_leitner_items empty, so
        // the box rows would read five zeros per pool. The frontend shows accuracy per pool then.
        $leitnerEnabled = $this->isLeitnerEnabledFor($course);
        $gamificationEnabled = $this->xpService->isGamificationEnabled();

        // 1. XP + Level (global — intentional, shows full gamification profile)
        $xpData = $this->xpService->calculateXp($studentId);

        // 2. Badges (global). GitHub #36: with gamification off none is ever awarded, the list
        // would be a grid of locked badges — not read at all.
        $badges = $gamificationEnabled ? $this->badgeService->getUserBadges($studentId) : [];
        $badgeProgress = $gamificationEnabled ? $this->badgeService->getBadgeProgress($studentId) : [];

        // 3. Streak (global)
        $streak = $this->streakService->getStreak($studentId);

        // 4. Leitner boxes per course pool (course-scoped)
        $poolsData = [];
        if (!empty($poolIds)) {
            $poolNames = $this->getPoolNames($poolIds);
            $questionCounts = $this->getQuestionCounts($poolIds);

            // Batch: all boxes per pool for this student (skipped without Leitner, GitHub #36)
            $boxData = [];
            if ($leitnerEnabled) {
                $qb = $this->db->getQueryBuilder();
                $qb->select('pool_id', 'box', $qb->createFunction('COUNT(*) as cnt'))
                    ->from('learning_leitner_items')
                    ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($studentId)))
                    ->andWhere($qb->expr()->in('pool_id', $qb->createNamedParameter($poolIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
                    ->groupBy('pool_id', 'box');
                $result = $qb->executeQuery();
                while ($row = $result->fetch()) {
                    $boxData[(int)$row['pool_id']][(int)$row['box']] = (int)$row['cnt'];
                }
                $result->closeCursor();
            }

            // Batch: accuracy per pool
            $sessionStats = $this->getBatchSessionStats([$studentId], $poolIds);
            $studentSessions = $sessionStats[$studentId] ?? [];

            foreach ($poolIds as $pid) {
                $boxes = $boxData[$pid] ?? [];
                $total = array_sum($boxes);
                $mastered = $boxes[5] ?? 0;
                $sess = $studentSessions[$pid] ?? null;
                $totalAnswered = $sess ? $sess['total_q'] : 0;
                $totalCorrect = $sess ? $sess['correct'] : 0;
                $accuracy = $totalAnswered > 0 ? (int)round($totalCorrect / $totalAnswered * 100) : 0;

                $poolsData[] = [
                    'pool_id' => $pid,
                    'pool_name' => $poolNames[$pid] ?? '(deleted)',
                    'boxes' => [
                        'box_1' => $boxes[1] ?? 0,
                        'box_2' => $boxes[2] ?? 0,
                        'box_3' => $boxes[3] ?? 0,
                        'box_4' => $boxes[4] ?? 0,
                        'box_5' => $boxes[5] ?? 0,
                    ],
                    'total' => $total,
                    'mastered' => $mastered,
                    'mastery_pct' => $total > 0 ? (int)round($mastered / $total * 100) : 0,
                    'accuracy' => $accuracy,
                ];
            }
        }

        // 5. Recent sessions (course-scoped, last 10)
        $recentSessions = [];
        if (!empty($poolIds)) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('pool_id', 'mode', 'exam_kind', 'total_questions', 'correct_answers', 'completed_at')
                ->from('learning_sessions')
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($studentId)))
                ->andWhere($qb->expr()->in('pool_id', $qb->createNamedParameter($poolIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->isNotNull('completed_at'))
                ->orderBy('completed_at', 'DESC')
                ->setMaxResults(10);
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                $recentSessions[] = [
                    'pool_name' => $poolNames[(int)$row['pool_id']] ?? '(deleted)',
                    'mode' => $row['mode'],
                    // Every non-NULL exam_kind is a practice attempt that never counts.
                    'is_practice' => ($row['exam_kind'] ?? null) !== null,
                    'score' => $row['correct_answers'] . '/' . $row['total_questions'],
                    'completed_at' => (int)$row['completed_at'],
                ];
            }
            $result->closeCursor();
        }

        // Stats from denormalized table
        $statsData = $this->getBatchUserStats([$studentId]);
        $stats = $statsData[$studentId] ?? null;

        return [
            'user_id' => $studentId,
            'display_name' => $this->getDisplayName($studentId),
            'xp' => $xpData,
            'streak' => $streak,
            'badges' => $badges,
            'badge_progress' => $badgeProgress,
            'pools' => $poolsData,
            'recent_sessions' => $recentSessions,
            'leitner_enabled' => $leitnerEnabled,
            'stats' => [
                'total_sessions' => $stats ? $stats['total_sessions'] : 0,
                'total_mastered' => $stats ? $stats['total_mastered'] : 0,
                'enrolled_at' => $member->getEnrolledAt(),
                // GitHub #36: "Last active" came from the streak, which is empty with
                // gamification off. The sessions are the source that is always written.
                'last_activity_date' => $this->getLastSessionDate($studentId) ?? ($stats['last_activity_date'] ?? null),
            ],
        ];
    }

    /**
     * Whether the course offers the Leitner mode. A missing key counts as on, like the frontend
     * (normalizeModeConfig) and updateModeConfig's defaults (GitHub #36).
     */
    private function isLeitnerEnabledFor(Course $course): bool {
        return self::isModeEnabledInConfig($course->getModeConfig(), 'leitner');
    }

    /**
     * GitHub #67: whether certificates of this course offer "Add to LinkedIn". Read for the owner
     * of a certificate, who may have left the course since, so there is no membership check here;
     * it reveals one switch of the course the certificate names. A deleted course or an unreadable
     * config keeps the button (the behaviour before the switch existed).
     */
    public function isLinkedInShareEnabled(int $courseId): bool {
        try {
            $course = $this->courseMapper->findById($courseId);
        } catch (\Throwable $e) {
            return true;
        }
        return self::isModeEnabledInConfig($course->getModeConfig(), 'linkedin');
    }

    /**
     * GitHub #95: whether learners see "Technical details" with the signed credential file (JSON)
     * on their certificates of this course. Only hides the section in the learner's view: the
     * download route, the verification page and the data export stay as they are. Read for the
     * owner of a certificate like isLinkedInShareEnabled, with the same fallback: a deleted course
     * or an unreadable config shows the section (the behaviour before the switch existed).
     */
    public function isCredentialDownloadEnabled(int $courseId): bool {
        try {
            $course = $this->courseMapper->findById($courseId);
        } catch (\Throwable $e) {
            return true;
        }
        return self::isModeEnabledInConfig($course->getModeConfig(), 'credential_download');
    }

    /**
     * Whether a course's mode_config switches a mode on. A missing key, an empty or broken config
     * counts as on, like the frontend (normalizeModeConfig) and updateModeConfig's defaults.
     */
    public static function isModeEnabledInConfig(mixed $raw, string $modeKey): bool {
        $config = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        return !is_array($config) || ($config[$modeKey] ?? true) !== false;
    }

    /**
     * GitHub #39 (B1): the course switches for Training, Leitner and the exam (mode_config keys
     * 'training', 'leitner', 'exam') hid only the tabs; the API served the modes anyway, so a pool
     * of a compliance course stayed a source for the answers of its certificate exam.
     *
     * Returns the pools among $poolIds (all of the user's course pools when null) that the user
     * reaches through courses only where the mode is off: every course holding the pool that the
     * user belongs to is one they learn in (not instructor of) and that has the mode switched off.
     * A pool also held by a course with the mode on, or by a course the user leads (the instructor
     * preview), stays open. Pools outside any of the user's courses are never returned, so a pool
     * without a course (self-study) is untouched. Ownership and pool shares are the caller's
     * business: an owner or share recipient reaches the pool without a course.
     *
     * @param int[]|null $poolIds
     * @return int[]
     */
    public function getPoolIdsClosedForMode(string $userId, string $modeKey, ?array $poolIds = null): array {
        if ($poolIds !== null && $poolIds === []) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $expr = $qb->expr();
        $qb->select('cp.pool_id', 'c.instructor_id', 'c.mode_config', 'cm.role')
           ->from('learning_course_pools', 'cp')
           ->innerJoin('cp', 'learning_courses', 'c', $expr->eq('cp.course_id', 'c.id'))
           ->leftJoin('c', 'learning_course_members', 'cm', $expr->andX(
               $expr->eq('cm.course_id', 'c.id'),
               $expr->eq('cm.user_id', $qb->createNamedParameter($userId))
           ))
           ->where($expr->orX(
               $expr->eq('c.instructor_id', $qb->createNamedParameter($userId)),
               $expr->isNotNull('cm.id')
           ));
        if ($poolIds !== null) {
            $qb->andWhere($expr->in('cp.pool_id', $qb->createNamedParameter(array_values(array_map('intval', $poolIds)), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        }
        $result = $qb->executeQuery();
        $open = [];
        $closed = [];
        while ($row = $result->fetch()) {
            $poolId = (int)$row['pool_id'];
            $leads = $row['instructor_id'] === $userId || ($row['role'] ?? null) === 'instructor';
            if ($leads || self::isModeEnabledInConfig($row['mode_config'] ?? null, $modeKey)) {
                $open[$poolId] = true;
            } else {
                $closed[$poolId] = true;
            }
        }
        $result->closeCursor();
        return array_values(array_map('intval', array_keys(array_diff_key($closed, $open))));
    }

    /**
     * GitHub #39 (B1): whether the course switches close $modeKey on this pool for the user.
     * With a course context the switch of that course decides (its instructors keep the preview);
     * without one, every course the user reaches the pool through (getPoolIdsClosedForMode).
     * A course context the user has no access to is left to the caller's access checks.
     */
    public function isPoolModeClosedByCourses(int $poolId, string $userId, string $modeKey, ?int $courseId = null): bool {
        if ($courseId !== null) {
            try {
                $course = $this->courseMapper->findById($courseId);
            } catch (DoesNotExistException $e) {
                return false;
            }
            if (!$this->hasAccess($course, $userId) || $this->isInstructorOfCourse($course, $userId)) {
                return false;
            }
            return !self::isModeEnabledInConfig($course->getModeConfig(), $modeKey);
        }
        return in_array($poolId, $this->getPoolIdsClosedForMode($userId, $modeKey, [$poolId]), true);
    }

    /**
     * The UTC day (Y-m-d) of the student's latest completed session, or null without one.
     * Same day format as learning_user_stats.last_activity_date.
     */
    private function getLastSessionDate(string $userId): ?string {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('MAX(completed_at) as last_completed'))
            ->from('learning_sessions')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->isNotNull('completed_at'));
        $result = $qb->executeQuery();
        $value = $result->fetchOne();
        $result->closeCursor();
        if ($value === null || $value === false || (int)$value <= 0) {
            return null;
        }
        return gmdate('Y-m-d', (int)$value);
    }

    // ─── Mode Config ─────────────────────────────────────────────────────────

    /**
     * Update the mode configuration for a course (instructor only).
     * $modeConfig keys: training, leitner, swipe, exam, duel, gameshow, league, oldschool,
     * abenteuer, course_summary, tools, classbook, buddies, linkedin, credential_download (bool each).
     * A missing key gets its default.
     *
     * classbook (GitHub #36) shows learners the class register in the participants area.
     * Default true, so a course saved before the switch existed keeps it.
     *
     * buddies (GitHub #40) shows learners the learning partners in the communication area.
     * Default true for the same reason.
     *
     * tools (GitHub #35) is the course's master switch for the simulator tools: false hides the
     * Werkzeuge tab and the tool hints, whatever enabled_tools says. Default true, so a course
     * saved before the switch existed keeps its tools.
     *
     * linkedin (GitHub #67) offers learners "Add to LinkedIn" on their certificates of this course.
     * Default true, so a course saved before the switch existed keeps the button.
     *
     * credential_download (GitHub #95) shows learners "Technical details" with the signed
     * credential file on their certificates of this course. Default true for the same reason.
     */
    public function updateModeConfig(int $courseId, string $userId, array $modeConfig, ?string $talkRoomToken = null, ?bool $leitnerSprint = null): array {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new ForbiddenException('Only instructors can update course mode config');
        }
        NoticePolicy::assertNotNotice($course);

        $allowed = ['training', 'leitner', 'swipe', 'exam', 'duel', 'gameshow', 'league', 'oldschool', 'abenteuer', 'course_summary', 'tools', 'classbook', 'buddies', 'linkedin', 'credential_download'];
        // A key the request leaves out keeps its stored value (a client may send a subset); only a
        // key the stored config lacks too gets its default. Unreadable stored JSON counts as none.
        $stored = json_decode((string)$course->getModeConfig(), true);
        $stored = is_array($stored) ? $stored : [];
        $clean = [];
        foreach ($allowed as $key) {
            $defaultValue = $key === 'course_summary' ? false : true;
            if (array_key_exists($key, $modeConfig)) {
                $clean[$key] = (bool)$modeConfig[$key];
            } else {
                $clean[$key] = array_key_exists($key, $stored) ? (bool)$stored[$key] : $defaultValue;
            }
        }

        $course->setModeConfig(json_encode($clean));

        // Persist optional DevCloud integration fields
        if ($talkRoomToken !== null) {
            $course->setTalkRoomToken($talkRoomToken ?: null);
        }
        if ($leitnerSprint !== null) {
            $course->setLeitnerSprint($leitnerSprint);
        }

        $course->setUpdatedAt(time());
        $this->courseMapper->update($course);

        return $clean;
    }

    public function getCourseTools(int $courseId, string $userId): ?array {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->hasAccess($course, $userId)) {
            throw new DoesNotExistException('Course not found');
        }

        return $this->decodeEnabledTools($course->getEnabledTools());
    }

    public function updateCourseTools(int $courseId, string $userId, ?array $enabledTools): ?array {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new ForbiddenException('Only instructors can update course tools');
        }

        $clean = $this->sanitizeEnabledTools($enabledTools);
        $course->setEnabledTools($clean === null ? null : json_encode($clean));
        $course->setUpdatedAt(time());
        $this->courseMapper->update($course);

        return $clean;
    }

    /**
     * Get IDs of questions paused for a specific course.
     */
    /**
     * Run a read query, degrading to an empty result when the table is absent.
     *
     * Codeberg #7: the three learning_course_* tables are produced by a rename migration
     * that aborts rather than creating an empty table over existing data, so an install can
     * legitimately be missing them. A missing table should cost the feature that needs it,
     * not the whole course view.
     *
     * Read paths only. Writes deliberately keep throwing: reporting success for a save that
     * stored nothing is the worse failure, and the caller must be able to tell the user.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchRowsTolerant(\OCP\DB\QueryBuilder\IQueryBuilder $qb, string $table): array {
        try {
            $result = $qb->executeQuery();
            $rows = $result->fetchAll();
            $result->closeCursor();
            return $rows;
        } catch (\Throwable $e) {
            if (!\OCA\Learning\Db\DbErrors::isMissingTable($e)) {
                throw $e;
            }
            \OCP\Server::get(\Psr\Log\LoggerInterface::class)->warning(
                'learning: table ' . $table . ' is missing — the feature backed by it is disabled for this request. '
                . 'Version009900 never ran on this install (a fresh install records it as executed without running its post-schema step). Version010100 recreates the table: update the app and run "occ upgrade".',
                ['exception' => $e, 'app' => 'learning']
            );
            return [];
        }
    }

    private function getPausedQuestionIds(int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('question_id')
            ->from('learning_course_question_overrides')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('paused', $qb->createNamedParameter(true, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL)));
        $ids = [];
        foreach ($this->fetchRowsTolerant($qb, 'learning_course_question_overrides') as $row) {
            $ids[] = (int)$row['question_id'];
        }
        return $ids;
    }

    // ─── Curriculum Scope ────────────────────────────────────────────────────

    /**
     * Return the curriculum scope for a course together with available chapters.
     */
    public function getCurriculumScope(int $courseId, string $userId): array {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->hasAccess($course, $userId)) {
            throw new DoesNotExistException('Course not found');
        }

        $scope = $this->curriculumScopeMapper->findByCourse($courseId);
        $available = $this->getAvailableCurriculumChapters($courseId);

        return [
            'enabled'          => $scope ? $scope->getEnabled() : false,
            'handbook_key'     => $scope ? $scope->getHandbookKey() : null,
            'handbook_title'   => $scope ? $scope->getHandbookTitle() : null,
            'selected_chapter_keys' => $scope ? $scope->getChapterKeys() : [],
            'available_chapters'    => $available,
        ];
    }

    /**
     * Save curriculum scope (instructor only).
     */
    public function saveCurriculumScope(
        int $courseId,
        string $userId,
        bool $enabled,
        array $chapterKeys,
        ?string $handbookKey = null,
        ?string $handbookTitle = null
    ): array {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new ForbiddenException('Only instructors can update the curriculum scope');
        }

        $scope = $this->curriculumScopeMapper->findByCourse($courseId);
        $now = time();

        if ($scope === null) {
            $scope = new CurriculumScope();
            $scope->setCourseId($courseId);
            $scope->setCreatedAt($now);
        }

        $scope->setEnabled($enabled);
        $scope->setChapterKeys($chapterKeys);
        $scope->setHandbookKey($handbookKey);
        $scope->setHandbookTitle($handbookTitle);
        $scope->setUpdatedAt($now);

        if ($scope->getId() === null) {
            $scope = $this->curriculumScopeMapper->insert($scope);
        } else {
            $scope = $this->curriculumScopeMapper->update($scope);
        }

        return $this->getCurriculumScope($courseId, $userId);
    }

    /**
     * Aggregate all distinct chapters from questions in all pools of this course.
     * Groups by handbook_key.
     */
    public function getAvailableCurriculumChapters(int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->selectDistinct(['q.chapter_key', 'q.chapter_title', 'q.chapter_order', 'q.handbook_key', 'q.handbook_title'])
           ->from('learning_questions', 'q')
           ->innerJoin('q', 'learning_course_pools', 'cp', $qb->expr()->eq('cp.pool_id', 'q.pool_id'))
           ->where($qb->expr()->eq('cp.course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->isNotNull('q.chapter_key'))
           ->andWhere($qb->expr()->neq('q.chapter_key', $qb->createNamedParameter('')))
           ->orderBy('q.handbook_key')
           ->addOrderBy('q.chapter_order')
           ->addOrderBy('q.chapter_key');

        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();

        // Deduplicate and group by handbook
        $seen = [];
        $chapters = [];
        foreach ($rows as $row) {
            $key = $row['chapter_key'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $chapters[] = [
                'chapter_key'    => $row['chapter_key'],
                'chapter_title'  => $row['chapter_title'] ?? $row['chapter_key'],
                'chapter_order'  => (int)($row['chapter_order'] ?? 0),
                'handbook_key'   => $row['handbook_key'] ?? null,
                'handbook_title' => $row['handbook_title'] ?? null,
            ];
        }

        return $chapters;
    }

    // ─── Instructor Course Tools ──────────────────────────────────────────────

    /**
     * Check if the given user can manage (is instructor of) a course.
     */
    public function canManageCourse(int $courseId, string $userId): bool {
        try {
            $course = $this->courseMapper->findById($courseId);
            return $this->isInstructorOfCourse($course, $userId);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Get per-chapter answer stats for a course (instructor only).
     */
    public function getChapterHeatmap(int $courseId, string $userId): array {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new ForbiddenException('No permission');
        }

        // user_answers has no user_id; get it via sessions.
        // Join order: ua → s (user_id) first, then ua → q → cp → cm (cm references s.user_id)
        // GitHub #44: questions without a chapter are grouped per pool (one row per pool, named
        // after it) instead of all pools of the course falling into one nameless row.
        $poolGroup = self::chapterlessPoolGroupSql();
        $qb = $this->db->getQueryBuilder();
        $qb->select(
            'q.chapter_key',
            'q.chapter_title',
            'q.chapter_order',
            $qb->createFunction($poolGroup . ' AS group_pool_id'),
            $qb->createFunction('MAX(p.name) AS pool_name'),
            $qb->createFunction('COUNT(ua.id) AS total_answers'),
            $qb->createFunction('SUM(CASE WHEN ua.is_correct THEN 1 ELSE 0 END) AS correct_answers'),
            $qb->createFunction('COUNT(DISTINCT s.user_id) AS unique_learners')
        )
        ->from('learning_user_answers', 'ua')
        ->innerJoin('ua', 'learning_sessions', 's', $qb->expr()->eq('s.id', 'ua.session_id'))
        ->innerJoin('ua', 'learning_questions', 'q', $qb->expr()->eq('ua.question_id', 'q.id'))
        ->innerJoin('q', 'learning_pools', 'p', $qb->expr()->eq('p.id', 'q.pool_id'))
        ->innerJoin('q', 'learning_course_pools', 'cp', $qb->expr()->eq('cp.pool_id', 'q.pool_id'))
        ->innerJoin('cp', 'learning_course_members', 'cm', $qb->expr()->andX(
            $qb->expr()->eq('cm.course_id', 'cp.course_id'),
            $qb->expr()->eq('cm.user_id', 's.user_id')
        ))
        ->where($qb->expr()->eq('cp.course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        // Learners only. Members are 'student' or 'instructor' (co-instructors included); the
        // former filter also listed a role 'co_instructor' that never exists (audit #50, #156, #226).
        ->andWhere($qb->expr()->eq('cm.role', $qb->createNamedParameter('student')))
        ->groupBy('q.chapter_key', 'q.chapter_title', 'q.chapter_order')
        ->addGroupBy($qb->createFunction($poolGroup))
        ->orderBy($qb->createFunction('(SUM(CASE WHEN ua.is_correct THEN 1 ELSE 0 END) * 1.0 / NULLIF(COUNT(ua.id), 0))'), 'ASC');

        $result = $qb->executeQuery();
        $chapters = [];
        while ($row = $result->fetch()) {
            $chapters[] = $row;
        }
        $result->closeCursor();

        // Top worst questions (batched): use q.text (not q.question). Same population as the
        // chapter query above, the students of this course: without the session and member joins
        // it counted every answer to the pool's questions, from other courses sharing the pool
        // and from instructors, so the two numbers contradicted each other (audit #156).
        $qb2 = $this->db->getQueryBuilder();
        $qb2->select(
            'q.id',
            'q.text AS question_text',
            'q.chapter_key',
            'q.pool_id',
            $qb2->createFunction('COUNT(ua.id) AS total'),
            $qb2->createFunction('SUM(CASE WHEN ua.is_correct THEN 1 ELSE 0 END) AS correct')
        )
        ->from('learning_user_answers', 'ua')
        ->innerJoin('ua', 'learning_questions', 'q', $qb2->expr()->eq('ua.question_id', 'q.id'))
        ->innerJoin('q', 'learning_course_pools', 'cp', $qb2->expr()->eq('cp.pool_id', 'q.pool_id'))
        ->where($qb2->expr()->eq('cp.course_id', $qb2->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        // The same learners as the chapter rows above: the top questions no longer mix in
        // answers from other courses sharing the pool (audit #50)
        $this->restrictToCourseStudents($qb2, $courseId);
        // GitHub #44: no global LIMIT 50 any more. It cut across all chapters, so chapters further
        // down the ranking got no questions at all; each chapter keeps its five below.
        $qb2->groupBy('q.id', 'q.text', 'q.chapter_key', 'q.pool_id')
        ->having($qb2->createFunction('COUNT(ua.id) >= ' . self::MIN_ANSWERS_PER_QUESTION))
        ->orderBy($qb2->createFunction('(SUM(CASE WHEN ua.is_correct THEN 1 ELSE 0 END) * 1.0 / NULLIF(COUNT(ua.id), 0))'), 'ASC');

        $result2 = $qb2->executeQuery();
        $worstByChapter = [];
        while ($row = $result2->fetch()) {
            $total = (int)$row['total'];
            $correct = (int)$row['correct'];
            if ($total <= $correct) {
                continue; // never answered wrong: no "worst question"
            }
            $groupKey = self::heatmapGroupKey($row['chapter_key'] ?? null, (int)$row['pool_id']);
            $worstByChapter[$groupKey][] = [
                'id' => (int)$row['id'],
                'text' => mb_substr((string)$row['question_text'], 0, 120),
                'wrong_rate' => round((1 - $correct / $total) * 100, 1),
                'wrong_answers' => $total - $correct,
                'total_answers' => $total,
            ];
        }
        $result2->closeCursor();

        $output = [];
        foreach ($chapters as $row) {
            $total = (int)$row['total_answers'];
            $correct = (int)$row['correct_answers'];
            $successRate = $total > 0 ? round($correct / $total * 100, 1) : 0.0;
            $groupKey = self::heatmapGroupKey($row['chapter_key'] ?? null, (int)($row['group_pool_id'] ?? 0));
            $topWrong = array_slice($worstByChapter[$groupKey] ?? [], 0, 5);
            $chapterless = ($row['chapter_key'] ?? '') === '';
            if ($successRate < 50) {
                $severity = 'red';
            } elseif ($successRate < 70) {
                $severity = 'yellow';
            } else {
                $severity = 'green';
            }
            $output[] = [
                // A chapter-less row is the pool's: a key of its own and the pool name as title.
                'chapter_key' => $groupKey,
                'chapter_title' => $chapterless ? (string)($row['pool_name'] ?? '') : ($row['chapter_title'] ?? $groupKey),
                'chapter_order' => isset($row['chapter_order']) ? (int)$row['chapter_order'] : null,
                'is_pool' => $chapterless,
                'total_answers' => $total,
                'correct_answers' => $correct,
                'success_rate' => $successRate,
                'unique_learners' => (int)$row['unique_learners'],
                'severity' => $severity,
                'top_wrong_questions' => $topWrong,
            ];
        }

        return $output;
    }

    /**
     * GitHub #44: the pool id a chapter-less question is grouped by in the heatmap, 0 for a
     * question with a chapter (those stay grouped by chapter across pools, as before).
     */
    private static function chapterlessPoolGroupSql(): string {
        return "(CASE WHEN q.chapter_key IS NULL OR q.chapter_key = '' THEN q.pool_id ELSE 0 END)";
    }

    private static function heatmapGroupKey(?string $chapterKey, int $poolId): string {
        return ($chapterKey ?? '') !== '' ? $chapterKey : 'pool:' . $poolId;
    }

    /** GitHub #68: how many of the hardest questions the pool statistics list. */
    private const POOL_HARDEST_QUESTIONS = 5;

    /**
     * GitHub #68: answer statistics of a pool for its statistics tab, for a pool that hangs in
     * courses without Leitner — there the box distribution of the viewer's own Leitner items stays
     * empty forever ("0 questions" next to a pool of eight).
     *
     * leitner_in_use: some course holding the pool offers Leitner, or no course holds it
     * (self-study keeps Leitner); the tab then keeps the box distribution.
     *
     * Aggregates only, over the answers of the learners (role student) of those courses holding
     * the pool that the viewer leads (owner or co-instructor), like the weak questions of a
     * course: attempts (sessions with an answer on the pool), answers, hit rate and the hardest
     * questions (at least MIN_ANSWERS_PER_QUESTION answers, highest wrong rate first). No learner
     * is named, and the learners of another instructor's course never count: with one learner the
     * "aggregate" would be that person's results. The pool's owner or an edit share may read
     * them (the people who maintain the questions), and since GitHub #69 also an instructor of a
     * course holding the pool (owner or co-instructor) without an edit right.
     *
     * led_courses: how many of the courses holding the pool the viewer leads. With 0 the counts
     * stay 0 although other courses may have answers — the tab says so instead of "0 answers".
     *
     * @return array{leitner_in_use: bool, question_count: int, led_courses: int, learners: int, attempts: int, answers: int, correct: int, accuracy: int|null, hardest: list<array{question_id: int, question_text: string, total_answers: int, wrong_rate: float}>}
     * @throws ForbiddenException neither owner nor edit share of the pool, nor instructor of a course holding it
     */
    public function getPoolAnswerStats(int $poolId, string $userId): array {
        // GitHub #69: an instructor of a course holding the pool reads them too, without an edit
        // right: "Pools meiner Kurse" opens such a pool read-only, and its statistics tab fell
        // back to the viewer's own, empty Leitner boxes. The counts below are the learners of
        // the courses the viewer leads either way, so nobody sees another course's learners.
        $mayEdit = $this->canEditPool($poolId, $userId);

        $qb = $this->db->getQueryBuilder();
        $qb->select('c.id', 'c.mode_config', 'c.instructor_id')
            ->from('learning_course_pools', 'cp')
            ->innerJoin('cp', 'learning_courses', 'c', $qb->expr()->eq('cp.course_id', 'c.id'))
            ->where($qb->expr()->eq('cp.pool_id', $qb->createNamedParameter($poolId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $courseIds = [];
        $ledCourseIds = [];
        $leitnerInUse = false;
        while ($row = $result->fetch()) {
            $courseIds[] = (int)$row['id'];
            if ((string)($row['instructor_id'] ?? '') === $userId) {
                $ledCourseIds[(int)$row['id']] = true;
            }
            if (self::isModeEnabledInConfig($row['mode_config'] ?? null, 'leitner')) {
                $leitnerInUse = true;
            }
        }
        $result->closeCursor();
        if ($courseIds === [] && !$mayEdit) {
            throw new ForbiddenException('No permission');
        }
        if ($courseIds === []) {
            $leitnerInUse = true;
        }

        $stats = [
            'leitner_in_use' => $leitnerInUse,
            'question_count' => $this->countQuestionsInPool($poolId),
            'led_courses' => 0,
            'learners' => 0,
            'attempts' => 0,
            'answers' => 0,
            'correct' => 0,
            'accuracy' => null,
            'hardest' => [],
        ];
        if ($courseIds === []) {
            return $stats;
        }

        // Members of the courses holding the pool: the viewer's co-instructor rows decide which of
        // them they lead, the students of those courses are the learners counted.
        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id', 'course_id', 'role')
            ->from('learning_course_members')
            ->where($qb->expr()->in('course_id', $qb->createNamedParameter(array_values(array_unique($courseIds)), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        $result = $qb->executeQuery();
        $studentsByCourse = [];
        while ($row = $result->fetch()) {
            $cid = (int)$row['course_id'];
            if ($row['role'] === 'instructor' && (string)$row['user_id'] === $userId) {
                $ledCourseIds[$cid] = true;
            } elseif ($row['role'] === 'student') {
                $studentsByCourse[$cid][] = (string)$row['user_id'];
            }
        }
        $result->closeCursor();
        if (!$mayEdit && $ledCourseIds === []) {
            throw new ForbiddenException('No permission');
        }
        $stats['led_courses'] = count($ledCourseIds);
        $learnerIds = [];
        foreach (array_keys($ledCourseIds) as $cid) {
            foreach ($studentsByCourse[$cid] ?? [] as $uid) {
                $learnerIds[$uid] = true;
            }
        }
        $learnerIds = array_map('strval', array_keys($learnerIds));
        if ($learnerIds === []) {
            return $stats;
        }

        // From, joins and filter of both reads below: the pool's questions, answered by the learners.
        $answersOfLearners = function () use ($poolId, $learnerIds) {
            $qb = $this->db->getQueryBuilder();
            $qb->from('learning_user_answers', 'ua')
                ->innerJoin('ua', 'learning_questions', 'q', $qb->expr()->eq('ua.question_id', 'q.id'))
                ->innerJoin('ua', 'learning_sessions', 's', $qb->expr()->eq('s.id', 'ua.session_id'))
                ->where($qb->expr()->eq('q.pool_id', $qb->createNamedParameter($poolId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->in('s.user_id', $qb->createNamedParameter($learnerIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
            return $qb;
        };

        $qb = $answersOfLearners();
        $qb->select(
            $qb->createFunction('COUNT(ua.id) AS total_answers'),
            $qb->createFunction('SUM(CASE WHEN ua.is_correct THEN 1 ELSE 0 END) AS correct_answers'),
            $qb->createFunction('COUNT(DISTINCT s.user_id) AS learners'),
            $qb->createFunction('COUNT(DISTINCT s.id) AS attempts')
        );
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        $answers = is_array($row) ? (int)$row['total_answers'] : 0;
        $correct = is_array($row) ? (int)$row['correct_answers'] : 0;
        $stats['answers'] = $answers;
        $stats['correct'] = $correct;
        $stats['learners'] = is_array($row) ? (int)$row['learners'] : 0;
        $stats['attempts'] = is_array($row) ? (int)$row['attempts'] : 0;
        $stats['accuracy'] = $answers > 0 ? (int)round($correct / $answers * 100) : null;
        if ($answers === 0) {
            return $stats;
        }

        $qb = $answersOfLearners();
        $qb->select(
            'q.id AS question_id',
            'q.text AS question_text',
            $qb->createFunction('COUNT(ua.id) AS total_answers'),
            $qb->createFunction('SUM(CASE WHEN ua.is_correct THEN 1 ELSE 0 END) AS correct_answers')
        )
            ->groupBy('q.id', 'q.text')
            ->having($qb->createFunction('COUNT(ua.id) >= ' . self::MIN_ANSWERS_PER_QUESTION))
            ->orderBy($qb->createFunction('(SUM(CASE WHEN ua.is_correct THEN 1 ELSE 0 END) * 1.0 / NULLIF(COUNT(ua.id), 0))'), 'ASC')
            ->setMaxResults(self::POOL_HARDEST_QUESTIONS);
        $result = $qb->executeQuery();
        while ($row = $result->fetch()) {
            $total = (int)$row['total_answers'];
            $right = (int)$row['correct_answers'];
            if ($total < self::MIN_ANSWERS_PER_QUESTION || $right >= $total) {
                continue; // never answered wrong: not hard
            }
            $stats['hardest'][] = [
                'question_id' => (int)$row['question_id'],
                'question_text' => self::shortQuestionText((string)$row['question_text']),
                'total_answers' => $total,
                'wrong_rate' => round((1 - $right / $total) * 100, 1),
            ];
        }
        $result->closeCursor();

        return $stats;
    }

    /**
     * Get weakest questions for a course (instructor only).
     */
    public function getWeakQuestions(int $courseId, string $userId, int $limit = 10): array {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new ForbiddenException('No permission');
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select(
            'q.id AS question_id',
            'q.text AS question_text',
            'q.chapter_key',
            'q.chapter_title',
            $qb->createFunction('COUNT(ua.id) AS total_answers'),
            $qb->createFunction('SUM(CASE WHEN ua.is_correct THEN 1 ELSE 0 END) AS correct_answers')
        )
        ->from('learning_user_answers', 'ua')
        ->innerJoin('ua', 'learning_questions', 'q', $qb->expr()->eq('ua.question_id', 'q.id'))
        ->innerJoin('q', 'learning_course_pools', 'cp', $qb->expr()->eq('cp.pool_id', 'q.pool_id'))
        ->where($qb->expr()->eq('cp.course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $this->restrictToCourseStudents($qb, $courseId);
        $qb->groupBy('q.id', 'q.text', 'q.chapter_key', 'q.chapter_title')
        ->having($qb->createFunction('COUNT(ua.id) >= ' . self::MIN_ANSWERS_PER_QUESTION))
        ->orderBy($qb->createFunction('(SUM(CASE WHEN ua.is_correct THEN 1 ELSE 0 END) * 1.0 / NULLIF(COUNT(ua.id), 0))'), 'ASC')
        ->setMaxResults(max(1, min(100, $limit)));

        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();

        if (empty($rows)) {
            return [];
        }

        // Fetch override status for these questions
        $questionIds = array_map(fn($r) => (int)$r['question_id'], $rows);
        $overrides = [];
        $qbO = $this->db->getQueryBuilder();
        $qbO->select('question_id', 'paused')
            ->from('learning_course_question_overrides')
            ->where($qbO->expr()->eq('course_id', $qbO->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qbO->expr()->in('question_id', $qbO->createNamedParameter($questionIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
        foreach ($this->fetchRowsTolerant($qbO, 'learning_course_question_overrides') as $row) {
            $overrides[(int)$row['question_id']] = (bool)$row['paused'];
        }

        $output = [];
        foreach ($rows as $row) {
            $qid = (int)$row['question_id'];
            $total = (int)$row['total_answers'];
            $correct = (int)$row['correct_answers'];
            $wrongRate = $total > 0 ? round((1 - $correct / $total) * 100, 1) : 0.0;
            $output[] = [
                'question_id' => $qid,
                'question_text' => self::shortQuestionText((string)$row['question_text']),
                'chapter_key' => $row['chapter_key'] ?? null,
                'chapter_title' => $row['chapter_title'] ?? null,
                'total_answers' => $total,
                'wrong_rate' => $wrongRate,
                'is_paused' => $overrides[$qid] ?? false,
            ];
        }

        return $output;
    }

    /**
     * A question text for a list row, at most $max characters. A cut text ends with "…", so that
     * nobody reads the cut-off end as the question (persona sweep C9b, weak questions, #96).
     */
    public static function shortQuestionText(string $text, int $max = 120): string {
        $text = trim($text);
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, $max - 1)) . '…';
    }

    /**
     * Set (upsert) a question override for a course.
     */
    public function setQuestionOverride(int $courseId, int $questionId, bool $paused, bool $highlight, string $userId): array {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new ForbiddenException('No permission');
        }

        $now = time();

        // Try UPDATE first
        $qbU = $this->db->getQueryBuilder();
        $qbU->update('learning_course_question_overrides')
            ->set('paused', $qbU->createNamedParameter($paused, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL))
            ->set('highlight', $qbU->createNamedParameter($highlight, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL))
            ->set('updated_at', $qbU->createNamedParameter($now))
            ->where($qbU->expr()->eq('course_id', $qbU->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qbU->expr()->eq('question_id', $qbU->createNamedParameter($questionId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $affected = $qbU->executeStatement();

        if ($affected === 0) {
            $qbI = $this->db->getQueryBuilder();
            $qbI->insert('learning_course_question_overrides')
                ->values([
                    'course_id' => $qbI->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
                    'question_id' => $qbI->createNamedParameter($questionId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
                    'paused' => $qbI->createNamedParameter($paused, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
                    'highlight' => $qbI->createNamedParameter($highlight, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
                    'created_at' => $qbI->createNamedParameter($now),
                    'updated_at' => $qbI->createNamedParameter($now),
                ]);
            $qbI->executeStatement();
        }

        return ['question_id' => $questionId, 'paused' => $paused, 'highlight' => $highlight];
    }

    /**
     * Join learning_course_members as cm onto a query over learning_sessions aliased s: only
     * sessions of students of $courseId remain. A pool can belong to several courses and to
     * self-learners; course figures count the course's own students only (audit #50).
     */
    private function joinCourseStudents(\OCP\DB\QueryBuilder\IQueryBuilder $qb, int $courseId): void {
        $qb->innerJoin('s', 'learning_course_members', 'cm', $qb->expr()->andX(
            $qb->expr()->eq('cm.user_id', 's.user_id'),
            $qb->expr()->eq('cm.course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)),
            $qb->expr()->eq('cm.role', $qb->createNamedParameter('student'))
        ));
    }

    /**
     * The same restriction for a query over learning_user_answers aliased ua, which has no
     * user_id: through the answer's session.
     */
    private function restrictToCourseStudents(\OCP\DB\QueryBuilder\IQueryBuilder $qb, int $courseId): void {
        $qb->innerJoin('ua', 'learning_sessions', 's', $qb->expr()->eq('s.id', 'ua.session_id'));
        $this->joinCourseStudents($qb, $courseId);
    }

    /**
     * Get per-course instructor dashboard with activity stats.
     */
    public function getCourseDashboard(int $courseId, string $userId): array {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new ForbiddenException('No permission');
        }

        $sevenDaysAgo = time() - 7 * 86400;
        $fourteenDaysAgo = time() - 14 * 86400;

        // Get pool IDs for this course
        $coursePools = $this->coursePoolMapper->findByCourse($courseId);
        $poolIds = array_map(fn($cp) => $cp->getPoolId(), $coursePools);

        // Query 1: Active learners in last 7 days
        $activeLearners = 0;
        if (!empty($poolIds)) {
            $qb = $this->db->getQueryBuilder();
            $qb->select($qb->createFunction('COUNT(DISTINCT s.user_id) AS cnt'))
                ->from('learning_sessions', 's')
                ->where($qb->expr()->in('s.pool_id', $qb->createNamedParameter($poolIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb->expr()->gte('s.started_at', $qb->createNamedParameter($sevenDaysAgo)));
            $this->joinCourseStudents($qb, $courseId);
            $r = $qb->executeQuery();
            $activeLearners = (int)$r->fetchOne();
            $r->closeCursor();
        }

        // Total members (students), without disabled accounts: they are not "inactive" either
        $studentIds = [];
        foreach ($this->courseMemberMapper->findByCourse($courseId) as $member) {
            if ($member->getRole() === 'student') {
                $studentIds[] = (string)$member->getUserId();
            }
        }
        $disabled = DisabledAccounts::among($this->userManager, $studentIds);
        $studentIds = array_values(array_filter($studentIds, static fn (string $sid): bool => !isset($disabled[$sid])));
        $totalMembers = count($studentIds);

        // Query 3: New answers in last 7 days
        $newAnswers = 0;
        $avgSuccessRate = null;
        if (!empty($poolIds)) {
            $qb3 = $this->db->getQueryBuilder();
            $qb3->select(
                $qb3->createFunction('COUNT(ua.id) AS total'),
                $qb3->createFunction('SUM(CASE WHEN ua.is_correct THEN 1 ELSE 0 END) AS correct')
            )
            ->from('learning_user_answers', 'ua')
            ->innerJoin('ua', 'learning_questions', 'q', $qb3->expr()->eq('ua.question_id', 'q.id'))
            ->innerJoin('q', 'learning_course_pools', 'cp', $qb3->expr()->eq('cp.pool_id', 'q.pool_id'))
            ->where($qb3->expr()->eq('cp.course_id', $qb3->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb3->expr()->gte('ua.answered_at', $qb3->createNamedParameter($sevenDaysAgo)));
            $this->restrictToCourseStudents($qb3, $courseId);
            $r3 = $qb3->executeQuery();
            $row3 = $r3->fetch();
            $r3->closeCursor();
            $newAnswers = (int)($row3['total'] ?? 0);
            $avgSuccessRate = $newAnswers > 0 ? round((int)($row3['correct'] ?? 0) / $newAnswers * 100, 1) : null;
        }

        // Query 4: Recent activity — last 20 sessions
        $recentActivity = [];
        if (!empty($poolIds)) {
            $qb4 = $this->db->getQueryBuilder();
            $qb4->select('s.pool_id', 's.mode', 's.user_id', 's.completed_at')
                ->from('learning_sessions', 's')
                ->where($qb4->expr()->in('s.pool_id', $qb4->createNamedParameter($poolIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($qb4->expr()->isNotNull('s.completed_at'));
            // Only this course's students: the pool may be shared with other courses and
            // self-learners, whose user IDs are none of this instructor's business (audit #50)
            $this->joinCourseStudents($qb4, $courseId);
            $qb4->orderBy('s.completed_at', 'DESC')
                ->setMaxResults(20);
            $r4 = $qb4->executeQuery();
            while ($row = $r4->fetch()) {
                $recentActivity[] = [
                    'pool_id' => (int)$row['pool_id'],
                    'mode' => $row['mode'],
                    'user_id' => $row['user_id'],
                    'completed_at' => (int)$row['completed_at'],
                ];
            }
            $r4->closeCursor();
        }

        // Warnings: members with no sessions in last 14 days
        $warnings = [];
        if ($totalMembers > 0) {
            if (!empty($poolIds)) {
                $qbW = $this->db->getQueryBuilder();
                $qbW->selectDistinct('user_id')
                    ->from('learning_sessions')
                    ->where($qbW->expr()->in('pool_id', $qbW->createNamedParameter($poolIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
                    ->andWhere($qbW->expr()->gte('started_at', $qbW->createNamedParameter($fourteenDaysAgo)))
                    ->andWhere($qbW->expr()->in('user_id', $qbW->createNamedParameter($studentIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
                $rW = $qbW->executeQuery();
                $activeUserIds = array_column($rW->fetchAll(), 'user_id');
                $rW->closeCursor();
                $inactiveIds = array_diff($studentIds, $activeUserIds);
                if (!empty($inactiveIds)) {
                    $warnings[] = ['type' => 'inactive_14d', 'count' => count($inactiveIds), 'user_ids' => array_values($inactiveIds)];
                }
            }
        }

        return [
            'course_id' => $courseId,
            'active_learners_7d' => $activeLearners,
            'total_members' => $totalMembers,
            'new_answers_7d' => $newAnswers,
            'avg_success_rate_7d' => $avgSuccessRate,
            'recent_activity' => $recentActivity,
            'warnings' => $warnings,
        ];
    }

    /**
     * Get active (non-expired) announcements for a course.
     */
    public function getAnnouncements(int $courseId, string $userId): array {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->hasAccess($course, $userId)) {
            throw new ForbiddenException('No access');
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from('learning_course_announcements')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->isNull('expires_at'),
                $qb->expr()->gt('expires_at', $qb->createNamedParameter(time()))
            ))
            ->orderBy('created_at', 'DESC');
        $rows = $this->fetchRowsTolerant($qb, 'learning_course_announcements');

        return array_map(fn($r) => [
            'id' => (int)$r['id'],
            'course_id' => (int)$r['course_id'],
            'instructor_id' => $r['instructor_id'],
            'title' => $r['title'],
            'body' => $r['body'],
            'created_at' => (int)$r['created_at'],
            'expires_at' => $r['expires_at'] !== null ? (int)$r['expires_at'] : null,
        ], $rows);
    }

    /**
     * Create a course announcement (instructor only).
     */
    public function createAnnouncement(int $courseId, string $userId, string $title, string $body, ?int $expiresAt = null): array {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new ForbiddenException('No permission');
        }

        $now = time();
        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_course_announcements')
            ->values([
                'course_id' => $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
                'instructor_id' => $qb->createNamedParameter($userId),
                'title' => $qb->createNamedParameter(mb_substr($title, 0, 255)),
                'body' => $qb->createNamedParameter($body),
                'created_at' => $qb->createNamedParameter($now),
                'expires_at' => $qb->createNamedParameter($expiresAt),
            ]);
        $qb->executeStatement();
        // AUDIT v5.2.1 (review follow-up to MED-12): use the prefix-agnostic insert id instead
        // of a hardcoded 'oc_' sequence name, which breaks on non-default Nextcloud table prefixes.
        $newId = $qb->getLastInsertId();

        // Auto-create feed item for the announcement. GitHub #40: the feed row names its
        // announcement, so deleting the announcement can remove it from the feed as well.
        $this->feedService->createAutoItem($courseId, 'announcement', $title, $body, $userId, ['announcement_id' => (int)$newId]);

        return [
            'id' => (int)$newId,
            'course_id' => $courseId,
            'instructor_id' => $userId,
            'title' => $title,
            'body' => $body,
            'created_at' => $now,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Edit a course announcement (instructor only, GitHub #40).
     *
     * Same rights as the delete: only an instructor of the course. The row is looked up by id AND
     * course id before it is changed; a missing row is a DoesNotExistException and is never
     * inferred from the affected-row count (MySQL reports 0 for an UPDATE that changes nothing).
     * created_at stays, so the feed order does not move. The feed copy gets the new text and
     * meta.edited_at in the same transaction; a legacy copy without meta.announcement_id is found
     * by the old title and gets the link.
     *
     * @throws ForbiddenException
     * @throws \OCP\AppFramework\Db\DoesNotExistException
     * @throws \InvalidArgumentException empty title
     */
    public function updateAnnouncement(int $courseId, int $announcementId, string $userId, string $title, string $body): array {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new ForbiddenException('No permission');
        }
        if (trim($title) === '') {
            throw new \InvalidArgumentException('Title is required');
        }
        $title = mb_substr($title, 0, 255);
        $editedAt = time();

        $this->db->beginTransaction();
        try {
            $find = $this->db->getQueryBuilder();
            $find->select('id', 'instructor_id', 'title', 'created_at', 'expires_at')
                ->from('learning_course_announcements')
                ->where($find->expr()->eq('id', $find->createNamedParameter($announcementId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($find->expr()->eq('course_id', $find->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            $result = $find->executeQuery();
            $row = $result->fetch();
            $result->closeCursor();
            if (!is_array($row)) {
                throw new \OCP\AppFramework\Db\DoesNotExistException('Announcement not found');
            }

            $qb = $this->db->getQueryBuilder();
            $qb->update('learning_course_announcements')
                ->set('title', $qb->createNamedParameter($title))
                ->set('body', $qb->createNamedParameter($body))
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($announcementId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            $qb->executeStatement();

            $this->feedService->updateAnnouncementItems(
                $courseId,
                $announcementId,
                (string)$row['title'],
                (int)$row['created_at'],
                $title,
                $body,
                $editedAt
            );
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return [
            'id' => $announcementId,
            'course_id' => $courseId,
            'instructor_id' => (string)$row['instructor_id'],
            'title' => $title,
            'body' => $body,
            'created_at' => (int)$row['created_at'],
            'expires_at' => $row['expires_at'] !== null ? (int)$row['expires_at'] : null,
            'edited_at' => $editedAt,
        ];
    }

    /**
     * Delete a course announcement (instructor only).
     */
    public function deleteAnnouncement(int $courseId, int $announcementId, string $userId): void {
        $course = $this->courseMapper->findById($courseId);
        if (!$this->isInstructorOfCourse($course, $userId)) {
            throw new ForbiddenException('No permission');
        }

        // GitHub #40: the announcement used to vanish only from the instructor's list while its
        // feed copy stayed visible to every course member. Both go in one transaction, so a failed
        // feed delete cannot leave a half-deleted announcement behind a success response.
        $this->db->beginTransaction();
        try {
            $find = $this->db->getQueryBuilder();
            $find->select('title', 'created_at')
                ->from('learning_course_announcements')
                ->where($find->expr()->eq('id', $find->createNamedParameter($announcementId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($find->expr()->eq('course_id', $find->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            $result = $find->executeQuery();
            $row = $result->fetch();
            $result->closeCursor();

            $qb = $this->db->getQueryBuilder();
            $qb->delete('learning_course_announcements')
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($announcementId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
            $qb->executeStatement();

            // Without the announcement row only a feed copy linked by meta can still be matched.
            $this->feedService->deleteAnnouncementItems(
                $courseId,
                $announcementId,
                is_array($row) ? (string)$row['title'] : null,
                is_array($row) ? (int)$row['created_at'] : null
            );
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Filter question IDs by the active curriculum scope of a course.
     * Returns the original array unchanged if scope is disabled or not set.
     */
    public function applyCurriculumScope(int $courseId, array $questionIds): array {
        if (empty($questionIds)) {
            return $questionIds;
        }

        $scope = $this->curriculumScopeMapper->findByCourse($courseId);
        if ($scope === null || !$scope->getEnabled()) {
            return $questionIds;
        }

        $activeKeys = $scope->getChapterKeys();
        if (empty($activeKeys)) {
            return $questionIds;
        }

        // Keep only questions whose chapter_key is in the active set
        $filtered = [];
        foreach (array_chunk($questionIds, 999) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('id')
               ->from('learning_questions')
               ->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
               ->andWhere($qb->expr()->in('chapter_key', $qb->createNamedParameter($activeKeys, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
            $res = $qb->executeQuery();
            while ($row = $res->fetch()) {
                $filtered[] = (int)$row['id'];
            }
            $res->closeCursor();
        }

        return $filtered;
    }
}
