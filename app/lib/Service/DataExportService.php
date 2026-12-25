<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCA\Learning\Db\AiChatMemory;
use OCA\Learning\Db\AiChatMemoryMapper;
use OCA\Learning\Db\Certificate;
use OCA\Learning\Db\CertificateMapper;
use OCA\Learning\Db\DbErrors;
use OCA\Learning\Db\UserTelos;
use OCA\Learning\Db\UserTelosMapper;
use OCA\Learning\Service\Llm\ConsentService;
use OCP\IDBConnection;

class DataExportService {
    private IDBConnection $db;
    private UserTelosMapper $userTelosMapper;
    private XpService $xpService;
    private StreakService $streakService;
    private BadgeService $badgeService;
    private CertificateMapper $certificateMapper;
    private ConsentService $consentService;
    private AiChatMemoryMapper $chatMemoryMapper;

    public function __construct(
        IDBConnection $db,
        UserTelosMapper $userTelosMapper,
        XpService $xpService,
        StreakService $streakService,
        BadgeService $badgeService,
        CertificateMapper $certificateMapper,
        ConsentService $consentService,
        AiChatMemoryMapper $chatMemoryMapper,
        private EncryptionService $encryptionService
    ) {
        $this->db = $db;
        $this->userTelosMapper = $userTelosMapper;
        $this->xpService = $xpService;
        $this->streakService = $streakService;
        $this->badgeService = $badgeService;
        $this->certificateMapper = $certificateMapper;
        $this->consentService = $consentService;
        $this->chatMemoryMapper = $chatMemoryMapper;
    }

    /**
     * Everything or nothing: a read that fails throws, so that no block looks empty that is not.
     *
     * @return array<string, mixed>
     * @throws \Throwable a table could not be read
     */
    public function exportForUser(string $userId): array {
        $telos = $this->userTelosMapper->findByUserIdOrNull($userId);
        // The stored values: the gamification switch hides them in the interface, not here.
        $xp = $this->xpService->storedXp($userId);
        $noticeAssignments = $this->exportRows('learning_notice_assign',
            ['course_id', 'direct', 'first_assigned_at', 'assigned_at', 'left_at', 'left_reason'], $userId, 'first_assigned_at');

        return [
            'user_stats' => [
                'xp' => (int)($xp['total_xp'] ?? 0),
                'level' => (int)($xp['level'] ?? 1),
                'streak' => $this->streakService->storedStreak($userId),
                // last update of the stored xp and level; null: not known, or added up just now
                'stored_at' => $xp['stored_at'] ?? null,
            ],
            'telos_profile' => [
                'help_offer' => $telos ? $telos->getHelpOfferList() : [],
                'help_wanted' => $telos ? $telos->getHelpWantedList() : [],
                'bio' => $telos ? (string)$this->encryptionService->decrypt($telos->getBio()) : '',
                'visibility' => $telos ? $telos->getVisibility() : 'private',
                'telos' => $telos ? (json_decode((string)$this->encryptionService->decrypt($telos->getTelosJson()), true) ?? []) : [],
            ],
            'ai_consent' => $this->exportAiConsent($telos),
            // Server-side chat memory: the learner's own messages, the answers and the summaries that
            // are sent to the AI recipient as context (5.7.0, spec 5.6). All rows, not a page.
            'ai_chat_memory' => array_map(
                static fn(AiChatMemory $m): array => [
                    'role' => (string)$m->getRole(),
                    'message' => (string)$m->getMessage(),
                    'created_at' => (int)$m->getCreatedAt(),
                    'swarm_sourced' => $m->getSwarmSourced() === null ? null : (int)$m->getSwarmSourced() === 1,
                ],
                $this->chatMemoryMapper->findAllByUser($userId)
            ),
            'badges' => array_values(array_filter(
                $this->badgeService->storedBadges($userId),
                static fn(array $badge): bool => ($badge['earned'] ?? false) === true
            )),
            'leitner_items' => $this->exportLeitnerItems($userId),
            'sessions' => $this->exportSessions($userId),
            'answers' => $this->exportAnswers($userId),
            'pools' => $this->exportPools($userId),
            'courses' => $this->exportCourses($userId),
            'campaign_progress' => $this->exportCampaignProgress($userId),
            'kudos_received' => $this->exportKudos($userId, 'to_user'),
            'kudos_given' => $this->exportKudos($userId, 'from_user'),
            // GitHub #86: when the user opened required documents (version of the served file).
            'document_opens' => $this->exportDocumentOpens($userId),
            // GitHub #75/#86: each "Confirm I have read this" the user gave (append-only, version of the file).
            'document_confirmations' => $this->exportDocumentConfirmations($userId),
            // Notices: the user's own assignments, every assignment period, deadlines per round
            // and reminder slots.
            'notice_assignments' => $noticeAssignments,
            'notice_periods' => $this->exportNoticePeriods($userId, $noticeAssignments),
            'notice_deadlines' => $this->exportRows('learning_notice_dues',
                ['course_id', 'document_id', 'version_no', 'period_start', 'starts_at', 'due_at', 'deadline_days', 'timezone'], $userId, 'due_at'),
            'notice_reminders' => $this->exportRows('learning_notice_reminders',
                ['course_id', 'due_id', 'slot', 'sent_at', 'delivered_at'], $userId, 'sent_at'),
            // Art.20 DSGVO — own-data export: raw VC-JWT + metadata (163-04).
            // SESSION-ONLY: $userId comes from the session, no external param exists —
            // a foreign export is impossible by construction.
            'certificates' => array_map(
                static function (Certificate $cert): array {
                    return [
                        'verification_id' => $cert->getVerificationId(),
                        'course_id' => (int)$cert->getCourseId(),
                        'issued_at' => (int)$cert->getIssuedAt(),
                        'expires_at' => $cert->getExpiresAt() !== null ? (int)$cert->getExpiresAt() : null,
                        'revoked' => (bool)$cert->getRevoked(),
                        'credential_jwt' => $cert->getCredentialJson(),
                    ];
                },
                $this->certificateMapper->findByUserId($userId)
            ),
            'exported_at' => time(),
        ];
    }

    /**
     * The consent as it is stored for the user (not whether it is valid for today's recipient):
     * text version, source, time and the readable name of the recipient it was given for.
     * `revocations` counts the withdrawals so far (a revocation clears the rest).
     *
     * @return array<string, mixed>
     */
    private function exportAiConsent(?UserTelos $telos): array {
        $revocations = $telos !== null ? (int)$telos->getConsentEpoch() : 0;
        $version = $telos?->getAiConsentVersion();
        if ($telos === null || $version === null || $version === '') {
            return ['given' => false, 'revocations' => $revocations];
        }

        return [
            'given' => true,
            'version' => $version,
            'source' => $telos->getAiConsentSource(),
            'given_at' => $telos->getAiConsentAt() !== null ? (int)$telos->getAiConsentAt() : null,
            'recipient' => $this->consentService->recipientNameFor($telos->getAiConsentFingerprint()),
            'revocations' => $revocations,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function exportLeitnerItems(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select(
            'question_id',
            'pool_id',
            'box',
            'stability',
            'difficulty',
            'last_reviewed',
            'next_review',
            'correct_count',
            'incorrect_count'
        )
            ->from('learning_leitner_items')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->orderBy('id', 'ASC');

        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();

        return array_map(static function (array $row): array {
            return [
                'question_id' => (int)$row['question_id'],
                'pool_id' => (int)$row['pool_id'],
                'box' => (int)$row['box'],
                'stability' => $row['stability'] !== null ? (float)$row['stability'] : null,
                'difficulty' => $row['difficulty'] !== null ? (float)$row['difficulty'] : null,
                'last_review' => $row['last_reviewed'] !== null ? (int)$row['last_reviewed'] : null,
                'next_review' => $row['next_review'] !== null ? (int)$row['next_review'] : null,
                'correct_count' => (int)$row['correct_count'],
                'incorrect_count' => (int)$row['incorrect_count'],
            ];
        }, $rows);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function exportSessions(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'pool_id', 'mode', 'exam_kind', 'total_questions', 'correct_answers', 'started_at', 'completed_at', 'question_order_json')
            ->from('learning_sessions')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->orderBy('started_at', 'DESC');

        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();

        // The score of a running counting exam is not out yet, and neither is the score of any
        // other session on its pool, finished or not: it holds the answers taken during the exam,
        // so two exports would tell whether an answer was right (same rule as exportAnswers()).
        // A practice attempt is stored on one anchor pool but spans the pools of its question list.
        $runningExamPools = $rows === [] ? [] : array_flip(ExamLock::activePoolIds($this->db, $userId));
        $practicePools = $runningExamPools === [] ? [] : ExamLock::practiceSessionPools($this->db, $rows);
        return array_map(static function (array $row) use ($runningExamPools, $practicePools): array {
            $sessionPools = $practicePools[(int)$row['id']] ?? [(int)$row['pool_id']];
            $withheld = self::isOpenCountingExam($row)
                || array_intersect_key($runningExamPools, array_flip($sessionPools)) !== [];
            return [
                'id' => (int)$row['id'],
                'pool_id' => (int)$row['pool_id'],
                'type' => (string)$row['mode'],
                'score' => $withheld ? null : (int)$row['correct_answers'],
                'total_questions' => (int)$row['total_questions'],
                'started_at' => (int)$row['started_at'],
                'completed_at' => $row['completed_at'] !== null ? (int)$row['completed_at'] : null,
            ];
        }, $rows);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function exportAnswers(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('ua.question_id', 'ua.answer_id', 'ua.answer_ids', 'ua.is_correct', 'ua.answered_at', 's.id AS session_id',
                's.pool_id', 's.mode', 's.exam_kind', 's.course_id', 's.completed_at', 'q.pool_id AS question_pool_id')
            ->from('learning_user_answers', 'ua')
            ->innerJoin('ua', 'learning_sessions', 's', $qb->expr()->eq('ua.session_id', 's.id'))
            ->leftJoin('ua', 'learning_questions', 'q', $qb->expr()->eq('ua.question_id', 'q.id'))
            ->where($qb->expr()->eq('s.user_id', $qb->createNamedParameter($userId)))
            ->orderBy('ua.answered_at', 'DESC');

        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        if ($rows === []) {
            return [];
        }

        // Whether an answer was right stays out of the export where the app itself withholds it:
        // every answer on a pool with a running counting exam (the exam included) — the pool of
        // the question, since a practice attempt spans several pools and is stored on one of
        // them —, and a graded exam whose course shows the score only (ExamReviewLevel::SCORE).
        // Otherwise one answer and one export would tell it during the exam. The own answer
        // (answer_id) stays.
        $runningExamPools = array_flip(ExamLock::activePoolIds($this->db, $userId));
        $withheldBySession = [];
        return array_map(function (array $row) use ($runningExamPools, &$withheldBySession): array {
            $sessionId = (int)$row['session_id'];
            $withheldBySession[$sessionId] ??= isset($runningExamPools[(int)$row['pool_id']])
                || self::isOpenCountingExam($row)
                || (self::isCountingExam($row)
                    && ExamReviewLevel::ofGradedExam($this->db, (int)($row['course_id'] ?? 0), (int)$row['pool_id']) === ExamReviewLevel::SCORE);
            $questionPoolId = isset($row['question_pool_id']) ? (int)$row['question_pool_id'] : null;
            $withheld = $withheldBySession[$sessionId]
                || ($questionPoolId !== null && isset($runningExamPools[$questionPoolId]));
            return [
                'session_id' => $sessionId,
                'question_id' => (int)$row['question_id'],
                // Multi-select, open and PBQ answers have no single answer: null, not 0.
                'answer_id' => $row['answer_id'] === null ? null : (int)$row['answer_id'],
                'correct' => $withheld ? null : (bool)$row['is_correct'],
                'created_at' => (int)$row['answered_at'],
                'response' => self::exportResponse($row['answer_ids'] ?? null),
            ];
        }, $rows);
    }

    /** A graded exam (ExamLock: mode exam, no exam_kind); practice attempts never count. */
    private static function isCountingExam(array $row): bool {
        return ($row['mode'] ?? null) === 'exam' && ($row['exam_kind'] ?? null) === null;
    }

    private static function isOpenCountingExam(array $row): bool {
        return self::isCountingExam($row) && ($row['completed_at'] ?? null) === null;
    }

    /**
     * The user's own input stored in learning_user_answers.answer_ids: free text of an open
     * question, the chosen answer IDs of a multi-select question, the PBQ input. The PBQ grading
     * stored with it (points, max_points) is left out. Null when nothing readable is stored.
     *
     * @return array<string, mixed>|null
     */
    private static function exportResponse(mixed $raw): ?array {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        if (array_is_list($data)) {
            return ['type' => 'ids', 'ids' => array_map('intval', $data)];
        }
        if (($data['pbq'] ?? false) === true) {
            return ['type' => 'pbq', 'answers' => $data['answers'] ?? null];
        }
        if (array_key_exists('text', $data)) {
            return ['type' => 'text', 'text' => (string)$data['text']];
        }
        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function exportPools(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('p.id', 'p.name', 'p.description')
            ->addSelect($qb->createFunction('COUNT(q.id) AS question_count'))
            ->from('learning_pools', 'p')
            ->leftJoin('p', 'learning_questions', 'q', $qb->expr()->eq('q.pool_id', 'p.id'))
            ->where($qb->expr()->eq('p.user_id', $qb->createNamedParameter($userId)))
            ->groupBy('p.id', 'p.name', 'p.description')
            ->orderBy('p.updated_at', 'DESC');

        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();

        return array_map(static function (array $row): array {
            return [
                'id' => (int)$row['id'],
                'title' => (string)$row['name'],
                'description' => (string)($row['description'] ?? ''),
                'questions_count' => (int)$row['question_count'],
            ];
        }, $rows);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function exportCourses(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('c.id', 'c.title', 'c.status', 'c.exam_date', 'cm.role', 'cm.enrolled_at')
            ->from('learning_course_members', 'cm')
            ->innerJoin('cm', 'learning_courses', 'c', $qb->expr()->eq('cm.course_id', 'c.id'))
            ->where($qb->expr()->eq('cm.user_id', $qb->createNamedParameter($userId)))
            ->orderBy('cm.enrolled_at', 'DESC');

        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();

        return array_map(static function (array $row): array {
            return [
                'id' => (int)$row['id'],
                'title' => (string)$row['title'],
                'role' => (string)$row['role'],
                'status' => (string)($row['status'] ?? 'active'),
                'exam_date' => $row['exam_date'],
                'enrolled_at' => (int)$row['enrolled_at'],
            ];
        }, $rows);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function exportCampaignProgress(string $userId): array {
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select('campaign_id', 'graph_position', 'state_bag', 'act_number', 'status', 'character_class', 'choices_json', 'score', 'updated_at')
                ->from('learning_campaign_state')
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->orderBy('updated_at', 'DESC');

            $result = $qb->executeQuery();
            $rows = $result->fetchAll();
            $result->closeCursor();

            return array_map(static function (array $row): array {
                return [
                    'campaign_id' => (string)$row['campaign_id'],
                    'graph_position' => (string)($row['graph_position'] ?? ''),
                    'act_number' => (int)($row['act_number'] ?? 0),
                    'status' => (string)($row['status'] ?? ''),
                    'character_class' => (string)($row['character_class'] ?? ''),
                    'score' => (int)($row['score'] ?? 0),
                    'state_bag' => json_decode((string)($row['state_bag'] ?? '{}'), true) ?? [],
                    'choices' => json_decode((string)($row['choices_json'] ?? '[]'), true) ?? [],
                    'updated_at' => (int)($row['updated_at'] ?? 0),
                ];
            }, $rows);
        } catch (\Throwable $e) {
            return self::emptyIfTableIsMissing($e);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function exportKudos(string $userId, string $column): array {
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select('id', 'course_id', 'from_user', 'to_user', 'message', 'created_at')
                ->from('learning_kudos')
                ->where($qb->expr()->eq($column, $qb->createNamedParameter($userId)))
                ->orderBy('created_at', 'DESC');

            $result = $qb->executeQuery();
            $rows = $result->fetchAll();
            $result->closeCursor();

            // The counterpart column holds a THIRD party's uid. If that uid is email-shaped,
            // mask it so an own-data (Art.20) export never carries another user's plaintext email.
            // The session user's own column is their own data and stays as-is.
            $counterpart = $column === 'to_user' ? 'from_user' : 'to_user';

            return array_map(static function (array $row) use ($counterpart): array {
                return [
                    'id' => (int)$row['id'],
                    'course_id' => (int)$row['course_id'],
                    'from_user' => $counterpart === 'from_user'
                        ? self::maskIfEmail((string)$row['from_user'])
                        : (string)$row['from_user'],
                    'to_user' => $counterpart === 'to_user'
                        ? self::maskIfEmail((string)$row['to_user'])
                        : (string)$row['to_user'],
                    'message' => (string)($row['message'] ?? ''),
                    'created_at' => (int)$row['created_at'],
                ];
            }, $rows);
        } catch (\Throwable $e) {
            return self::emptyIfTableIsMissing($e);
        }
    }

    /**
     * The last open of each required document. An open in a notice course also names the notice
     * version it served (notice_version_no); rows of other courses have none and keep their shape.
     *
     * @return array<int, array<string, mixed>>
     */
    private function exportDocumentOpens(string $userId): array {
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select('course_id', 'document_id', 'doc_version', 'opened_at', 'notice_version_no')
                ->from('learning_doc_opens')
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->orderBy('opened_at', 'DESC');

            $result = $qb->executeQuery();
            $rows = $result->fetchAll();
            $result->closeCursor();

            return array_map(static function (array $row): array {
                return [
                    'course_id' => (int)$row['course_id'],
                    'document_id' => (int)$row['document_id'],
                    'document_version' => (string)$row['doc_version'],
                    'opened_at' => (int)$row['opened_at'],
                ] + self::noticeVersionOf($row);
            }, $rows);
        } catch (\Throwable $e) {
            return self::emptyIfTableIsMissing($e);
        }
    }

    /**
     * notice_version_no of an open or confirmation row, only when it has one (a notice course).
     *
     * @param array<string, mixed> $row
     * @return array{notice_version_no?: int}
     */
    private static function noticeVersionOf(array $row): array {
        return isset($row['notice_version_no']) ? ['notice_version_no' => (int)$row['notice_version_no']] : [];
    }

    /**
     * The read confirmations of required documents (learning_doc_confirms), all rows: the table is
     * append-only, an older confirmation is part of the user's history, not a stale copy.
     * document_id is null for a confirmation of a legacy path row (then content_id names it). A
     * confirmation in a notice course also names the notice version it was for.
     *
     * @return array<int, array<string, mixed>>
     */
    private function exportDocumentConfirmations(string $userId): array {
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select('course_id', 'document_id', 'content_id', 'doc_version', 'confirmed_at', 'notice_version_no')
                ->from('learning_doc_confirms')
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->orderBy('confirmed_at', 'DESC');

            $result = $qb->executeQuery();
            $rows = $result->fetchAll();
            $result->closeCursor();

            return array_map(static function (array $row): array {
                return [
                    'course_id' => (int)$row['course_id'],
                    'document_id' => $row['document_id'] === null ? null : (int)$row['document_id'],
                    'content_id' => (int)$row['content_id'],
                    'document_version' => $row['doc_version'] === null ? null : (string)$row['doc_version'],
                    'confirmed_at' => (int)$row['confirmed_at'],
                ] + self::noticeVersionOf($row);
            }, $rows);
        } catch (\Throwable $e) {
            return self::emptyIfTableIsMissing($e);
        }
    }

    /**
     * A table that is not there on an old schema holds no data of the user; every other error is
     * a failed read and ends the export.
     *
     * @return array{}
     */
    private static function emptyIfTableIsMissing(\Throwable $e): array {
        if (DbErrors::isMissingTable($e)) {
            return [];
        }
        throw $e;
    }

    /**
     * Every assignment period, newest first: the current or last one from the ledger, the ones
     * before a rejoin from learning_notice_periods. status: open, closed, or end_unknown for a
     * period an older version overwrote without a trace of its end.
     *
     * @param list<array<string, int|string|bool|null>> $assignments the ledger rows, read before the earlier periods
     * @return list<array{course_id: int, started_at: int, ended_at: ?int, reason: ?string, status: string}>
     */
    private function exportNoticePeriods(string $userId, array $assignments): array {
        $periods = [];
        foreach ($assignments as $row) {
            $periods[] = self::noticePeriod((int)$row['course_id'], (int)$row['assigned_at'], $row, 'open');
        }
        foreach ($this->exportRows('learning_notice_periods', ['course_id', 'started_at', 'left_at', 'left_reason'], $userId, 'started_at') as $row) {
            $period = self::noticePeriod((int)$row['course_id'], (int)$row['started_at'], $row, 'end_unknown');
            // reopened between the two reads: the ledger row above still shows the same period
            if (!in_array($period, $periods, true)) {
                $periods[] = $period;
            }
        }
        usort($periods, static fn (array $a, array $b): int => $b['started_at'] <=> $a['started_at']);
        return $periods;
    }

    /**
     * @param array<string, int|string|bool|null> $row left_at and left_reason
     * @return array{course_id: int, started_at: int, ended_at: ?int, reason: ?string, status: string}
     */
    private static function noticePeriod(int $courseId, int $startedAt, array $row, string $withoutEnd): array {
        return [
            'course_id' => $courseId,
            'started_at' => $startedAt,
            'ended_at' => $row['left_at'] === null ? null : (int)$row['left_at'],
            'reason' => $row['left_reason'] === null ? null : (string)$row['left_reason'],
            'status' => $row['left_at'] === null ? $withoutEnd : 'closed',
        ];
    }

    /**
     * The user's own rows of a notice table, the listed columns only, newest first. Numbers come
     * back as integers, NULL stays NULL; text columns (timezone, slot, reason) stay strings. A
     * missing table gives an empty list, as the other blocks do.
     *
     * @param list<string> $columns
     * @return list<array<string, int|string|bool|null>>
     */
    private function exportRows(string $table, array $columns, string $userId, string $orderBy): array {
        $text = ['timezone', 'slot', 'left_reason'];
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select(...$columns)
                ->from($table)
                ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
                ->orderBy($orderBy, 'DESC');

            $result = $qb->executeQuery();
            $rows = $result->fetchAll();
            $result->closeCursor();

            $out = [];
            foreach ($rows as $row) {
                $item = [];
                foreach ($columns as $column) {
                    $value = $row[$column] ?? null;
                    if ($value === null) {
                        $item[$column] = null;
                    } elseif ($column === 'direct') {
                        $item[$column] = (bool)$value;
                    } elseif (in_array($column, $text, true)) {
                        $item[$column] = (string)$value;
                    } else {
                        $item[$column] = (int)$value;
                    }
                }
                $out[] = $item;
            }
            return $out;
        } catch (\Throwable $e) {
            return self::emptyIfTableIsMissing($e);
        }
    }

    /**
     * Replace an email-shaped counterpart uid with a neutral placeholder so a third party's
     * plaintext email cannot appear in another user's own-data export (DSGVO-02 minimisation).
     */
    private static function maskIfEmail(string $uid): string {
        return preg_match('/[^@\s]+@[^@\s]+\.[^@\s]+/', trim($uid)) === 1 ? '(hidden)' : $uid;
    }
}
