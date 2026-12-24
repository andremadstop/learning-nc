<?php
declare(strict_types=1);
namespace OCA\Learning\Service;

use OCA\Learning\Service\Llm\LlmConsentException;
use OCA\Learning\Service\Llm\LlmPurpose;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\RagChunkMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;


/**
 * Aggregates course-end summary data for students and instructors.
 *
 * Students see their own summary. Instructors see a class overview.
 */
class CourseSummaryService {
    /** learning_course_snapshots.snapshot_kind of a learner's summary (archives: CourseArchiveService). */
    public const SNAPSHOT_KIND = 'summary';
    /** People per IN list; Nextcloud supports at most 1000 values in one. */
    private const USER_CHUNK = 999;


    private IDBConnection $db;
    private CourseMemberMapper $courseMemberMapper;
    private BadgeService $badgeService;
    private StreakService $streakService;
    private RagChunkMapper $ragChunkMapper;
    private GeminiService $geminiService;
    private ?XpService $xpService;

    public function __construct(
        IDBConnection $db,
        CourseMemberMapper $courseMemberMapper,
        BadgeService $badgeService,
        StreakService $streakService,
        RagChunkMapper $ragChunkMapper,
        GeminiService $geminiService,
        ?XpService $xpService = null,
        private readonly ?\OCP\IUserManager $userManager = null
    ) {
        $this->db = $db;
        $this->courseMemberMapper = $courseMemberMapper;
        $this->badgeService = $badgeService;
        $this->streakService = $streakService;
        $this->ragChunkMapper = $ragChunkMapper;
        $this->geminiService = $geminiService;
        $this->xpService = $xpService;
    }

    /**
     * The admin's global gamification switch (GitHub #36). Without an XpService (older callers,
     * tests) it counts as on, the behaviour before the switch was honoured here.
     */
    private function isGamificationEnabled(): bool {
        return $this->xpService === null || $this->xpService->isGamificationEnabled();
    }

    /**
     * Get course summary for a single student.
     *
     * GitHub #36: with gamification off xp, badges, streak and duels are empty arrays. XP and
     * level in learning_user_stats are frozen old values then, and the export, the snapshot and
     * the AI reflection must not carry them.
     *
     * @return array{mastery: array, sessions: array, xp: array, badges: array, streak: array, swarm: array, duels: array, trouble_spots: array}
     */
    public function getStudentSummary(int $courseId, string $userId): array {
        $poolIds = $this->getCoursePoolIds($courseId);
        $gamification = $this->isGamificationEnabled();

        return [
            'mastery' => $this->getMasteryStats($userId, $poolIds),
            'sessions' => $this->getSessionStats($userId, $courseId, $poolIds),
            'xp' => $gamification ? $this->getUserStats($userId) : [],
            'badges' => $gamification ? $this->badgeService->getUserBadges($userId) : [],
            'streak' => $gamification ? $this->streakService->getStreak($userId) : [],
            'swarm' => $this->getSwarmStats($userId, $courseId),
            'duels' => $gamification ? $this->getDuelStats($userId) : [],
            'trouble_spots' => $this->getTroubleSpots($userId, $courseId, $poolIds),
        ];
    }

    /**
     * Returns the best exam score (0-100) for $userId in $courseId across all completed exam sessions.
     * Score per session: ExamScore::percent(), rounded down, so score >= pass mark is exact.
     * Best score is selected in a PHP loop (NOT SQL MAX with integer division, which truncates).
     * Returns null when no completed exam sessions exist.
     *
     * Only counts sessions WHERE mode='exam' AND completed_at IS NOT NULL.
     * Practice exams (exam_kind='practice', Codeberg #9) never count towards a certificate.
     * Training sessions and incomplete exams are excluded. This is also the structural
     * guess exclusion (PASS-05): guessed answers only exist in the Leitner/FSRS flow,
     * never in exam-mode sessions, so a guess can never inflate the exam score.
     *
     * $completedAfter (unix time) limits the count to exams completed at or after it: a
     * recertification period only counts its own exams (PassCriteriaService).
     */
    public function getExamScore(string $userId, int $courseId, ?int $completedAfter = null): ?int {
        $qb = $this->db->getQueryBuilder();
        $qb->select('correct_answers', 'total_questions')
            ->from('learning_sessions')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('mode', $qb->createNamedParameter('exam')))
            ->andWhere($qb->expr()->isNull('exam_kind'))
            ->andWhere($qb->expr()->isNotNull('completed_at'));
        if ($completedAfter !== null) {
            $qb->andWhere($qb->expr()->gte('completed_at', $qb->createNamedParameter($completedAfter, IQueryBuilder::PARAM_INT)));
        }

        $result = $qb->executeQuery();
        $bestScore = null;
        while ($row = $result->fetch()) {
            $total = (int)$row['total_questions'];
            if ($total > 0) {
                $score = ExamScore::percent((int)$row['correct_answers'], $total);
                if ($bestScore === null || $score > $bestScore) {
                    $bestScore = $score;
                }
            }
        }
        $result->closeCursor();
        return $bestScore;
    }

    /**
     * Best counting-exam score (0-100) per pool for $userId in $courseId, restricted to $poolIds
     * (GitHub #35: every required pool of a certifying course needs its own passed exam).
     *
     * Same counting rule and rounding as getExamScore(): mode='exam', exam_kind IS NULL (practice
     * exams never count, even though they store an anchor pool_id), the course the exam was started
     * from, completed, score = ExamScore::percent(). Pools without such an exam are absent
     * from the result. $completedAfter as in getExamScore().
     *
     * @param int[] $poolIds
     * @return array<int, int> pool id => best score
     */
    public function getBestExamScoresByPool(string $userId, int $courseId, array $poolIds, ?int $completedAfter = null): array {
        $poolIds = array_values(array_unique(array_map('intval', $poolIds)));
        if ($poolIds === []) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('pool_id', 'correct_answers', 'total_questions')
            ->from('learning_sessions')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->in('pool_id', $qb->createNamedParameter($poolIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($qb->expr()->eq('mode', $qb->createNamedParameter('exam')))
            ->andWhere($qb->expr()->isNull('exam_kind'))
            ->andWhere($qb->expr()->isNotNull('completed_at'));
        if ($completedAfter !== null) {
            $qb->andWhere($qb->expr()->gte('completed_at', $qb->createNamedParameter($completedAfter, IQueryBuilder::PARAM_INT)));
        }

        $result = $qb->executeQuery();
        $best = [];
        while ($row = $result->fetch()) {
            $total = (int)$row['total_questions'];
            if ($total <= 0) {
                continue;
            }
            $poolId = (int)$row['pool_id'];
            $score = ExamScore::percent((int)$row['correct_answers'], $total);
            if (!isset($best[$poolId]) || $score > $best[$poolId]) {
                $best[$poolId] = $score;
            }
        }
        $result->closeCursor();
        return $best;
    }

    /**
     * Pool names by id, for showing the required pools of a certifying course. Ids of pools that
     * no longer exist are absent; callers show them by id rather than dropping them.
     *
     * @param int[] $poolIds
     * @return array<int, string> pool id => name
     */
    public function getPoolTitles(array $poolIds): array {
        $poolIds = array_values(array_unique(array_map('intval', $poolIds)));
        if ($poolIds === []) {
            return [];
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'name')
            ->from('learning_pools')
            ->where($qb->expr()->in('id', $qb->createNamedParameter($poolIds, IQueryBuilder::PARAM_INT_ARRAY)));
        $result = $qb->executeQuery();
        $titles = [];
        while ($row = $result->fetch()) {
            $titles[(int)$row['id']] = (string)$row['name'];
        }
        $result->closeCursor();
        return $titles;
    }

    /**
     * Get class summary for an instructor. People with a disabled account come last and are left
     * out of the count and the averages.
     *
     * @return array{students: array, class_stats: array}
     */
    public function getClassSummary(int $courseId): array {
        [$studentIds, $disabled] = $this->classStudents($courseId);

        $summaries = [];
        $totalXp = 0;
        $totalAccuracy = 0;
        $totalMastered = 0;
        $count = count($studentIds) - count($disabled);

        foreach ($studentIds as $sid) {
            $summary = $this->getStudentSummary($courseId, $sid);
            $summary['account_disabled'] = isset($disabled[$sid]);
            $summaries[$sid] = $summary;
            if ($summary['account_disabled']) {
                continue;
            }
            $totalXp += $summary['xp']['total_xp'] ?? 0;
            $totalAccuracy += $summary['sessions']['overall_accuracy'] ?? 0;
            $totalMastered += $summary['mastery']['total_mastered'] ?? 0;
        }

        return [
            'students' => $summaries,
            'class_stats' => [
                'student_count' => $count,
                'disabled_count' => count($disabled),
                'avg_xp' => $count > 0 ? (int)round($totalXp / $count) : 0,
                'avg_accuracy' => $count > 0 ? round($totalAccuracy / $count, 1) : 0,
                'avg_mastered' => $count > 0 ? (int)round($totalMastered / $count) : 0,
            ],
        ];
    }

    /**
     * The course's learners, those with a disabled account last, and who of them is disabled.
     *
     * @return array{0: list<string>, 1: array<array-key, true>}
     */
    private function classStudents(int $courseId): array {
        $studentIds = [];
        foreach ($this->courseMemberMapper->findByCourse($courseId) as $member) {
            if ($member->getRole() === 'student') {
                $studentIds[] = (string)$member->getUserId();
            }
        }
        $disabled = $this->userManager !== null ? DisabledAccounts::among($this->userManager, $studentIds) : [];
        usort($studentIds, static fn (string $a, string $b): int => isset($disabled[$a]) <=> isset($disabled[$b]));
        return [$studentIds, $disabled];
    }

    /**
     * What the class summary CSV shows of every learner: the figures of getClassSummary(), read for
     * the whole class at once, so the number of queries does not grow with every learner. Same keys
     * as there, but only the values the export has a column for.
     *
     * @return array<array-key, array<string, mixed>> keyed by user id, disabled accounts last
     */
    public function getClassExport(int $courseId): array {
        [$studentIds, $disabled] = $this->classStudents($courseId);
        $rows = [];
        foreach (array_chunk($studentIds, self::USER_CHUNK) as $userIds) {
            $mastery = $this->getMasteryStatsOf($userIds, $courseId);
            $sessions = $this->getSessionStatsOf($userIds, $courseId);
            $games = $this->isGamificationEnabled() ? $this->getGameFiguresOf($userIds) : [];
            $swarm = $this->ragChunkMapper->countApprovedByUsers($userIds, $courseId);
            foreach ($userIds as $uid) {
                $rows[$uid] = [
                    'mastery' => $mastery[$uid] ?? self::masteryFigures(0, 0),
                    'sessions' => $sessions[$uid] ?? self::sessionFigures(0, 0, 0),
                    'swarm' => ['approved_contributions' => $swarm[$uid] ?? 0],
                    'account_disabled' => isset($disabled[$uid]),
                ] + ($games[$uid] ?? []);
            }
        }
        return $rows;
    }

    /**
     * Create a snapshot of the student's course summary for permanent storage.
     */
    public function createSnapshot(int $courseId, string $userId): int {
        $summary = $this->getStudentSummary($courseId, $userId);
        // ICS token is NOT auto-generated here (DSGVO: explicit opt-in via POST /api/ics/generate)
        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_course_snapshots')
            ->values([
                'user_id' => $qb->createNamedParameter($userId),
                'course_id' => $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT),
                'snapshot_data' => $qb->createNamedParameter(json_encode($summary)),
                'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
                'snapshot_kind' => $qb->createNamedParameter(self::SNAPSHOT_KIND),
            ]);
        $qb->executeStatement();
        return (int)$qb->getLastInsertId();
    }

    /**
     * Get an existing snapshot.
     */
    public function getSnapshot(int $courseId, string $userId): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from('learning_course_snapshots')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            // The table also holds course archives; an instructor who archived the course must
            // not get the export back as a summary, nor the narrative written into it (audit #51).
            ->andWhere($qb->expr()->eq('snapshot_kind', $qb->createNamedParameter(self::SNAPSHOT_KIND)))
            ->orderBy('created_at', 'DESC')
            ->setMaxResults(1);
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();

        if (!$row) {
            return null;
        }

        return [
            'id' => (int)$row['id'],
            'snapshot_data' => json_decode($row['snapshot_data'], true),
            'created_at' => (int)$row['created_at'],
        ];
    }

    /**
     * Generate and cache an AI narrative portfolio for the student's course summary.
     * Returns null if Gemini is not configured (graceful degradation).
     */
    public function generateAndCacheNarrative(int $courseId, string $userId): ?string {
        // 1. Check snapshot for cached narrative
        $snapshot = $this->getSnapshot($courseId, $userId);
        if ($snapshot && isset($snapshot['snapshot_data']['narrative'])) {
            return $snapshot['snapshot_data']['narrative'];
        }

        // 5.7.0: begin before the course data is assembled; the narrative is sent with this
        // session. Consent reaches the caller, anything else (AI off) means no narrative.
        try {
            $session = $this->geminiService->begin($userId, LlmPurpose::CourseNarrative);
        } catch (LlmConsentException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            return null;
        }

        // 2. Assemble summary data
        $summary = $this->getStudentSummary($courseId, $userId);

        // 3. Personal goals stay out (data minimisation). There is no separate Telos sharing
        // consent: the former getTelosConsent() read an attribute UserTelos never had and threw
        // for every user with a Telos row — i.e. every user with AI consent, since consent lives
        // there — so the narrative only ever worked without goals. 5.7.0 keeps that behaviour
        // explicit instead of failing (found by the spec 2.4 consent matrix).
        $telosGoals = '(consent not given)';
        $telosHelpWanted = '(consent not given)';

        // 4. Build prompt
        $systemPrompt = 'Du bist VirtuProf, ein erfahrener, empathischer und fachlich versierter '
            . 'Mentor fuer IT-Zertifizierungen (Netzwerk, Security, Cloud usw.).'
            . "\nDeine Aufgabe ist es, fuer einen Studenten am Ende eines intensiven 4-8 Wochen "
            . "Bootcamps eine persoenliche Reflexion (\"Narrative Portfolio\") zu verfassen."
            . "\nVERHALTENSREGELN:"
            . "\n- TONFALL: Ermutigend, konkret, professionell, aber nahbar. NICHT generisch, sondern datenbasiert."
            . "\n- SPRACHE: Deutsch."
            . "\n- LAENGE: Max. 300 Tokens."
            . "\n- STRUKTUR: 1. Persoenliche Zusammenfassung. 2. Staerken. 3. Wachstumsbereiche. 4. Next-Step-Empfehlung."
            . "\nWICHTIG: Falls telos_consent false ist, ignoriere persoenliche Ziele.";

        // A trouble spot is a question id with attempts and accuracy; it has no topic. The figures go
        // out, the question texts do not (data minimisation, as for the goals above).
        $spots = $summary['trouble_spots'] ?? [];
        $troubleSpots = $spots === [] ? 'Keine' : sprintf(
            '%d Fragen, die wiederholt falsch beantwortet wurden (Trefferquoten: %s)',
            count($spots),
            implode(', ', array_map(static fn (array $s): string => $s['accuracy'] . '% bei ' . $s['attempts'] . ' Versuchen', array_slice($spots, 0, 10)))
        );
        // audit #71: getUserBadges() has no 'badge_key' and lists unearned badges too, so the
        // prompt always said 'Keine' — only earned badges, by name
        $badges = implode(', ', array_column(
            array_filter($summary['badges'] ?? [], static fn ($b): bool => is_array($b) && ($b['earned'] ?? false) === true),
            'name'
        ));

        // GitHub #36: with gamification off there is no streak, XP or badge to reflect on — the
        // lines are left out instead of telling the model "0 XP, streak 0, no badges".
        $gamification = $this->isGamificationEnabled();
        $userPrompt = strtr(
            "Erstelle ein Narrative Portfolio basierend auf folgenden Daten:\n"
            . "- KURS: {{course_name}}\n"
            . "- STATISTIKEN:\n"
            . "  * Beantwortete Fragen: {{total_questions_answered}}\n"
            . "  * Gesamtgenauigkeit: {{accuracy_overall}}%\n"
            . "  * Mastered (Box 5): {{mastery_count}} Karten\n"
            . ($gamification ? "  * Streak (max): {{streak_max}} Tage\n" : '')
            . "  * Sessions (total): {{total_sessions}}\n"
            . ($gamification ? "  * XP: {{xp_total}}\n" : '')
            . "- SCHWACHSTELLEN: {{trouble_spots}}\n"
            . ($gamification ? "- VERDIENTE BADGES: {{badges_earned}}\n" : '')
            . "- TELOS-PROFIL (Consent: {{telos_consent}}):\n"
            . "  * Ziele: {{telos_goals}}\n"
            . "  * Hilfe gesucht fuer: {{telos_help_wanted}}",
            [
                '{{course_name}}' => 'Kurs ' . $courseId,
                '{{total_questions_answered}}' => (string)($summary['sessions']['total_questions'] ?? 0),
                '{{accuracy_overall}}' => (string)($summary['sessions']['overall_accuracy'] ?? 0),
                '{{mastery_count}}' => (string)($summary['mastery']['total_mastered'] ?? 0),
                '{{streak_max}}' => (string)($summary['streak']['longest_streak'] ?? 0),
                '{{total_sessions}}' => (string)($summary['sessions']['total_sessions'] ?? 0),
                '{{xp_total}}' => (string)($summary['xp']['total_xp'] ?? 0),
                '{{trouble_spots}}' => $troubleSpots,
                '{{badges_earned}}' => $badges ?: 'Keine',
                '{{telos_consent}}' => 'false',
                '{{telos_goals}}' => $telosGoals,
                '{{telos_help_wanted}}' => $telosHelpWanted,
            ]
        );

        // 5. Call Gemini (may throw RuntimeException)
        try {
            $narrative = $this->geminiService->generateNote($systemPrompt, $userPrompt, $userId, LlmPurpose::CourseNarrative, $session);
        } catch (LlmConsentException $e) {
            // a RuntimeException too, but the caller must answer consent_required, not "no narrative"
            throw $e;
        } catch (\RuntimeException $e) {
            return null;  // Gemini not configured — return null, not 500
        }

        // 6. Cache in snapshot blob (UPDATE if snapshot exists, else accept uncached)
        if ($snapshot) {
            $data = $snapshot['snapshot_data'];
            $data['narrative'] = $narrative;
            $qb = $this->db->getQueryBuilder();
            $qb->update('learning_course_snapshots')
                ->set('snapshot_data', $qb->createNamedParameter(json_encode($data)))
                ->where($qb->expr()->eq('id', $qb->createNamedParameter($snapshot['id'], IQueryBuilder::PARAM_INT)));
            $qb->executeStatement();
        }

        return $narrative;
    }

    /**
     * Ids of the pools currently linked to the course (learning_course_pools). Public since
     * GitHub #35: the certificate pass rule only requires pools that are still part of the course.
     *
     * @return list<int>
     */
    public function getCoursePoolIds(int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('pool_id')
            ->from('learning_course_pools')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $ids = [];
        while ($row = $result->fetch()) {
            $ids[] = (int)$row['pool_id'];
        }
        $result->closeCursor();
        return $ids;
    }

    // --- Private aggregation methods ---

    public function getMasteryStats(string $userId, array $poolIds): array {
        if (empty($poolIds)) {
            return self::masteryFigures(0, 0);
        }
        $qb = $this->db->getQueryBuilder();
        // Mastered (box 5)
        $qb->select($qb->createFunction('COUNT(*) as cnt'))
            ->from('learning_leitner_items')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->in('pool_id', $qb->createNamedParameter($poolIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($qb->expr()->eq('box', $qb->createNamedParameter(5)));
        $mastered = (int)$qb->executeQuery()->fetchOne();

        // Total in Leitner system
        $qb2 = $this->db->getQueryBuilder();
        $qb2->select($qb2->createFunction('COUNT(*) as cnt'))
            ->from('learning_leitner_items')
            ->where($qb2->expr()->eq('user_id', $qb2->createNamedParameter($userId)))
            ->andWhere($qb2->expr()->in('pool_id', $qb2->createNamedParameter($poolIds, IQueryBuilder::PARAM_INT_ARRAY)));
        $total = (int)$qb2->executeQuery()->fetchOne();

        return self::masteryFigures($mastered, $total);
    }

    /** @return array{total_mastered: int, total_questions: int, mastery_rate: float|int} */
    private static function masteryFigures(int $mastered, int $total): array {
        return [
            'total_mastered' => $mastered,
            'total_questions' => $total,
            'mastery_rate' => $total > 0 ? round($mastered / $total * 100, 1) : 0,
        ];
    }

    /** @return array{total_sessions: int, total_questions: int, correct_answers: int, overall_accuracy: float|int} */
    private static function sessionFigures(int $sessions, int $questions, int $correct): array {
        return [
            'total_sessions' => $sessions,
            'total_questions' => $questions,
            'correct_answers' => $correct,
            'overall_accuracy' => $questions > 0 ? round($correct / $questions * 100, 1) : 0,
        ];
    }

    /**
     * Sessions that count for the course: started in it, or practice without a course. Several
     * courses can share a pool, and a mixed practice attempt is stored on one of its pools only,
     * so the pool alone would also count attempts taken in another course.
     */
    private static function countsForCourse(IQueryBuilder $qb, int $courseId, string $column): mixed {
        return $qb->expr()->orX(
            $qb->expr()->eq($column, $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)),
            $qb->expr()->isNull($column)
        );
    }

    /**
     * getMasteryStats() of several people in one query.
     *
     * @param list<string> $userIds at most USER_CHUNK
     * @return array<array-key, array<string, float|int>> by user id; without cards absent
     */
    private function getMasteryStatsOf(array $userIds, int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('l.user_id',
                $qb->createFunction('COUNT(*) as total'),
                $qb->createFunction('SUM(CASE WHEN l.box = 5 THEN 1 ELSE 0 END) as mastered'))
            ->from('learning_leitner_items', 'l')
            ->innerJoin('l', 'learning_course_pools', 'cp', $qb->expr()->eq('cp.pool_id', 'l.pool_id'))
            ->where($qb->expr()->eq('cp.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->in('l.user_id', $qb->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)))
            ->groupBy('l.user_id');
        $result = $qb->executeQuery();
        $figures = [];
        while ($row = $result->fetch()) {
            $figures[$row['user_id']] = self::masteryFigures((int)$row['mastered'], (int)$row['total']);
        }
        $result->closeCursor();
        return $figures;
    }

    /**
     * getSessionStats() of several people in one query.
     *
     * @param list<string> $userIds at most USER_CHUNK
     * @return array<array-key, array<string, float|int>> by user id; without sessions absent
     */
    private function getSessionStatsOf(array $userIds, int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('s.user_id',
                $qb->createFunction('COUNT(*) as session_count'),
                $qb->createFunction('COALESCE(SUM(s.total_questions), 0) as total_q'),
                $qb->createFunction('COALESCE(SUM(s.correct_answers), 0) as correct'))
            ->from('learning_sessions', 's')
            ->innerJoin('s', 'learning_course_pools', 'cp', $qb->expr()->eq('cp.pool_id', 's.pool_id'))
            ->where($qb->expr()->eq('cp.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->in('s.user_id', $qb->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere(self::countsForCourse($qb, $courseId, 's.course_id'))
            ->andWhere($qb->expr()->isNotNull('s.completed_at'))
            ->groupBy('s.user_id');
        $result = $qb->executeQuery();
        $figures = [];
        while ($row = $result->fetch()) {
            $figures[$row['user_id']] = self::sessionFigures((int)$row['session_count'], (int)$row['total_q'], (int)$row['correct']);
        }
        $result->closeCursor();
        return $figures;
    }

    /**
     * XP, level, streak, earned badges and won duels of several people.
     *
     * @param list<string> $userIds at most USER_CHUNK
     * @return array<array-key, array<string, array<array-key, mixed>>> by user id
     */
    private function getGameFiguresOf(array $userIds): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id', 'total_xp', 'current_level')
            ->from('learning_user_stats')
            ->where($qb->expr()->in('user_id', $qb->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)));
        $result = $qb->executeQuery();
        $xp = [];
        while ($row = $result->fetch()) {
            $xp[$row['user_id']] = ['total_xp' => (int)$row['total_xp'], 'current_level' => (int)$row['current_level']];
        }
        $result->closeCursor();

        // As in getDuelStats(): only a finished duel has a winner, the one with more points.
        $wins = [];
        foreach ([['creator_uid', 'creator_score', 'opponent_score'], ['opponent_uid', 'opponent_score', 'creator_score']] as [$player, $own, $other]) {
            $qb = $this->db->getQueryBuilder();
            $qb->select($player, $qb->createFunction('COUNT(*) as wins'))
                ->from('learning_duel_sessions')
                ->where($qb->expr()->eq('status', $qb->createNamedParameter('finished')))
                ->andWhere($qb->expr()->in($player, $qb->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)))
                ->andWhere($qb->expr()->gt($own, $other))
                ->groupBy($player);
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                $wins[$row[$player]] = ($wins[$row[$player]] ?? 0) + (int)$row['wins'];
            }
            $result->closeCursor();
        }

        $badges = $this->badgeService->getEarnedBadgeIds($userIds);
        $streaks = $this->streakService->getCurrentStreaks($userIds);
        $figures = [];
        foreach ($userIds as $uid) {
            $figures[$uid] = [
                'xp' => $xp[$uid] ?? ['total_xp' => 0, 'current_level' => 1],
                'streak' => ['current_streak' => $streaks[$uid] ?? 0],
                'badges' => array_map(static fn (string $id): array => ['badge_id' => $id, 'earned' => true], $badges[$uid] ?? []),
                'duels' => ['wins' => $wins[$uid] ?? 0],
            ];
        }
        return $figures;
    }

    private function getSessionStats(string $userId, int $courseId, array $poolIds): array {
        if (empty($poolIds)) {
            return self::sessionFigures(0, 0, 0);
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select(
                $qb->createFunction('COUNT(*) as session_count'),
                $qb->createFunction('COALESCE(SUM(total_questions), 0) as total_q'),
                $qb->createFunction('COALESCE(SUM(correct_answers), 0) as correct')
            )
            ->from('learning_sessions')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->in('pool_id', $qb->createNamedParameter($poolIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere(self::countsForCourse($qb, $courseId, 'course_id'))
            ->andWhere($qb->expr()->isNotNull('completed_at'));
        $row = $qb->executeQuery()->fetch();

        return self::sessionFigures((int)($row['session_count'] ?? 0), (int)($row['total_q'] ?? 0), (int)($row['correct'] ?? 0));
    }

    private function getUserStats(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('total_xp', 'current_level', 'current_streak', 'total_sessions', 'total_mastered')
            ->from('learning_user_stats')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        $row = $qb->executeQuery()->fetch();

        if (!$row) {
            return ['total_xp' => 0, 'current_level' => 1, 'current_streak' => 0, 'total_sessions' => 0, 'total_mastered' => 0];
        }

        return [
            'total_xp' => (int)$row['total_xp'],
            'current_level' => (int)$row['current_level'],
            'current_streak' => (int)$row['current_streak'],
            'total_sessions' => (int)$row['total_sessions'],
            'total_mastered' => (int)$row['total_mastered'],
        ];
    }

    private function getSwarmStats(string $userId, int $courseId): array {
        $count = $this->ragChunkMapper->countByUserIdAndCourseId($userId, $courseId);
        $approved = 0;
        $chunks = $this->ragChunkMapper->findByUserIdAndCourseId($userId, $courseId);
        foreach ($chunks as $chunk) {
            if ($chunk->getStatus() === 'approved') {
                $approved++;
            }
        }
        return [
            'total_contributions' => $count,
            'approved_contributions' => $approved,
        ];
    }

    private function getDuelStats(string $userId): array {
        // Both counts are over FINISHED duels only. A duel that is still waiting for an opponent,
        // or that expired unplayed, has no winner, so counting it in the denominator would make
        // win_rate meaningless — on the dev instance that would have read 1 win out of 21 duels
        // (14 expired, 6 waiting, 1 finished) once the wins query below started working at all.
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*) as total'))
            ->from('learning_duel_sessions')
            ->where($qb->expr()->eq('status', $qb->createNamedParameter('finished')))
            ->andWhere(
                $qb->expr()->orX(
                    $qb->expr()->eq('creator_uid', $qb->createNamedParameter($userId)),
                    $qb->expr()->eq('opponent_uid', $qb->createNamedParameter($userId))
                )
            );
        $total = (int)$qb->executeQuery()->fetchOne();

        // Wins. learning_duel_sessions has no winner_uid column — that name only exists on the
        // league tables — so this query used to fail with SQLSTATE 42703 and take the whole
        // course summary (and its snapshots, narratives and exports) down with it. The winner is
        // derived from the scores, and only a finished duel can have one.
        $qb2 = $this->db->getQueryBuilder();
        $expr2 = $qb2->expr();
        $qb2->select($qb2->createFunction('COUNT(*) as wins'))
            ->from('learning_duel_sessions')
            ->where($expr2->eq('status', $qb2->createNamedParameter('finished')))
            ->andWhere($expr2->orX(
                $expr2->andX(
                    $expr2->eq('creator_uid', $qb2->createNamedParameter($userId)),
                    $expr2->gt('creator_score', 'opponent_score')
                ),
                $expr2->andX(
                    $expr2->eq('opponent_uid', $qb2->createNamedParameter($userId)),
                    $expr2->gt('opponent_score', 'creator_score')
                )
            ));
        $wins = (int)$qb2->executeQuery()->fetchOne();

        return [
            'total_duels' => $total,
            'wins' => $wins,
            'win_rate' => $total > 0 ? round($wins / $total * 100, 1) : 0,
        ];
    }

    private function getTroubleSpots(string $userId, int $courseId, array $poolIds): array {
        if (empty($poolIds)) {
            return [];
        }
        // Questions with 3+ wrong and <30% accuracy
        $qb = $this->db->getQueryBuilder();
        // Two defects fixed here, both of which made this query throw rather than return data:
        //   1. is_correct is a boolean column — comparing it to the integer 1 is a type error on
        //      PostgreSQL. Testing the column directly is portable across PostgreSQL and MariaDB.
        //   2. learning_user_answers has no user_id column; the user hangs off the session.
        $qb->select('ua.question_id',
                $qb->createFunction('COUNT(*) as attempts'),
                $qb->createFunction('SUM(CASE WHEN ua.is_correct THEN 1 ELSE 0 END) as correct'))
            ->from('learning_user_answers', 'ua')
            ->innerJoin('ua', 'learning_questions', 'q', $qb->expr()->eq('ua.question_id', 'q.id'))
            ->innerJoin('ua', 'learning_sessions', 's', $qb->expr()->eq('ua.session_id', 's.id'))
            ->where($qb->expr()->eq('s.user_id', $qb->createNamedParameter($userId)))
            ->andWhere(self::countsForCourse($qb, $courseId, 's.course_id'))
            ->andWhere($qb->expr()->in('q.pool_id', $qb->createNamedParameter($poolIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->groupBy('ua.question_id')
            ->having('COUNT(*) >= 3');
        $result = $qb->executeQuery();
        $spots = [];
        while ($row = $result->fetch()) {
            $attempts = (int)$row['attempts'];
            $correct = (int)$row['correct'];
            $accuracy = $attempts > 0 ? round($correct / $attempts * 100, 1) : 0;
            if ($accuracy < 30) {
                $spots[] = [
                    'question_id' => (int)$row['question_id'],
                    'attempts' => $attempts,
                    'accuracy' => $accuracy,
                ];
            }
        }
        $result->closeCursor();
        return $spots;
    }
}
