<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\CoursePoolMapper;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Service\CourseArchiveService;
use OCA\Learning\Service\RoleService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Service for merging courses (Jahrgangs-Merge).
 * Copies members and Leitner items (with FSRS values) from a source course into a target course.
 * User stats (XP, level, streak) are per user, not per course, so there is nothing to merge.
 */
class CourseMergeService {
    private CourseMapper $courseMapper;
    private CourseMemberMapper $courseMemberMapper;
    private CoursePoolMapper $coursePoolMapper;
    private PoolMapper $poolMapper;
    private CourseArchiveService $archiveService;
    private RoleService $roleService;
    private IDBConnection $db;
    private LoggerInterface $logger;

    public function __construct(
        CourseMapper $courseMapper,
        CourseMemberMapper $courseMemberMapper,
        CoursePoolMapper $coursePoolMapper,
        PoolMapper $poolMapper,
        CourseArchiveService $archiveService,
        RoleService $roleService,
        IDBConnection $db,
        LoggerInterface $logger
    ) {
        $this->courseMapper = $courseMapper;
        $this->courseMemberMapper = $courseMemberMapper;
        $this->coursePoolMapper = $coursePoolMapper;
        $this->poolMapper = $poolMapper;
        $this->archiveService = $archiveService;
        $this->roleService = $roleService;
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Merge source course into target course.
     *
     * @return array{members_copied: int, members_skipped: int, items_copied: int, items_skipped: int, snapshot_id: int|null}
     * @throws DoesNotExistException if course not found
     * @throws ForbiddenException if user is not admin/instructor
     */
    public function mergeCourse(int $sourceCourseId, int $targetCourseId, string $userId, bool $dryRun = false): array {
        // Only admins/instructors can merge
        if (!$this->roleService->isInstructor($userId)) {
            throw new ForbiddenException('Only instructors/admins can merge courses');
        }

        return $this->doMerge($sourceCourseId, $targetCourseId, $userId, $dryRun);
    }

    /**
     * Merge on behalf of the system (occ): there is no acting Nextcloud user, so no permission
     * check runs and the safety snapshot records CourseArchiveService::SYSTEM_ACTOR.
     * Never call this from a controller — use mergeCourse() with the session user.
     *
     * @return array{members_copied: int, members_skipped: int, items_copied: int, items_skipped: int, snapshot_id: int|null}
     * @throws DoesNotExistException if course not found
     */
    public function mergeCourseAsSystem(int $sourceCourseId, int $targetCourseId, bool $dryRun = false): array {
        return $this->doMerge($sourceCourseId, $targetCourseId, null, $dryRun);
    }

    /**
     * @param string|null $userId acting user; null = system (occ), already authorised by the caller
     * @return array{members_copied: int, members_skipped: int, items_copied: int, items_skipped: int, snapshot_id: int|null}
     */
    private function doMerge(int $sourceCourseId, int $targetCourseId, ?string $userId, bool $dryRun): array {
        // Validate both courses exist
        $sourceCourse = $this->courseMapper->findById($sourceCourseId);
        $targetCourse = $this->courseMapper->findById($targetCourseId);

        if ($sourceCourseId === $targetCourseId) {
            throw new \InvalidArgumentException('Source and target course must be different');
        }
        // A notice course has no pools or learning history to merge, and its ledger and
        // deadlines belong to it alone.
        \OCA\Learning\Service\Notice\NoticePolicy::assertNotNotice($sourceCourse);
        \OCA\Learning\Service\Notice\NoticePolicy::assertNotNotice($targetCourse);

        // Build pool mapping: source pool_id -> target pool_id (via chapter_key)
        $poolMapping = $this->buildPoolMapping($sourceCourseId, $targetCourseId);

        // Build question mapping for mapped pools: source question_id -> target question_id
        $questionMapping = $this->buildQuestionMapping($poolMapping);

        // Get source members
        $sourceMembers = $this->courseMemberMapper->findByCourse($sourceCourseId);
        $targetMembers = $this->courseMemberMapper->findByCourse($targetCourseId);
        $targetMemberUserIds = [];
        foreach ($targetMembers as $m) {
            $targetMemberUserIds[$m->getUserId()] = true;
        }

        $report = [
            'members_copied' => 0,
            'members_skipped' => 0,
            'items_copied' => 0,
            'items_skipped' => 0,
            'snapshot_id' => null,
        ];

        if ($dryRun) {
            return $this->dryRunReport($sourceMembers, $targetMemberUserIds, $poolMapping, $questionMapping);
        }

        // Safety: snapshot the source course before the merge. It becomes 'archived' only inside
        // the transaction, so a failed merge leaves it active (audit #153). From occ there is no
        // user to check (audit #8).
        $report['snapshot_id'] = $userId === null
            ? $this->archiveService->snapshotCourseFromConsole($sourceCourseId, CourseArchiveService::SYSTEM_ACTOR)
            : $this->archiveService->snapshotCourse($sourceCourseId, $userId);

        $this->db->beginTransaction();
        try {
            // 1. Copy members
            foreach ($sourceMembers as $member) {
                if (isset($targetMemberUserIds[$member->getUserId()])) {
                    $report['members_skipped']++;
                    continue;
                }

                $newMember = new CourseMember();
                $newMember->setCourseId($targetCourseId);
                $newMember->setUserId($member->getUserId());
                $newMember->setRole($member->getRole());
                $newMember->setEnrolledAt(time());
                $this->courseMemberMapper->insert($newMember);
                $report['members_copied']++;
            }

            // 2. Copy Leitner items with FSRS values
            $itemResult = $this->copyLeitnerItems($sourceMembers, $poolMapping, $questionMapping);
            $report['items_copied'] = $itemResult['copied'];
            $report['items_skipped'] = $itemResult['skipped'];

            // 3. Archive the source course, in the same transaction
            $this->archiveService->markArchived($sourceCourseId);

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $this->logger->info('Course merge {source} -> {target} by {user}: {members_copied} members, {items_copied} items', [
            'source' => $sourceCourseId,
            'target' => $targetCourseId,
            'user' => $userId ?? CourseArchiveService::SYSTEM_ACTOR,
            'members_copied' => $report['members_copied'],
            'items_copied' => $report['items_copied'],
            'app' => 'learning',
        ]);

        return $report;
    }

    /**
     * Build pool mapping from source to target using chapter_key.
     *
     * @return array<int, int> source_pool_id => target_pool_id
     */
    private function buildPoolMapping(int $sourceCourseId, int $targetCourseId): array {
        $sourcePools = $this->coursePoolMapper->findByCourse($sourceCourseId);
        $targetPools = $this->coursePoolMapper->findByCourse($targetCourseId);

        // Build chapter_key => pool_id map for target
        $targetByChapterKey = [];
        foreach ($targetPools as $tp) {
            $poolId = $tp->getPoolId();
            try {
                $pool = $this->poolMapper->findById($poolId);
                $chapterKey = $pool->getChapterKey();
                if ($chapterKey !== null && $chapterKey !== '') {
                    $targetByChapterKey[$chapterKey] = $poolId;
                }
            } catch (DoesNotExistException $e) {
                continue;
            }
        }

        $mapping = [];
        foreach ($sourcePools as $sp) {
            $sourcePoolId = $sp->getPoolId();
            try {
                $pool = $this->poolMapper->findById($sourcePoolId);
                $chapterKey = $pool->getChapterKey();
                if ($chapterKey !== null && $chapterKey !== '' && isset($targetByChapterKey[$chapterKey])) {
                    $mapping[$sourcePoolId] = $targetByChapterKey[$chapterKey];
                }
            } catch (DoesNotExistException $e) {
                continue;
            }
        }

        return $mapping;
    }

    /**
     * Build question mapping from source pool questions to target pool questions.
     * Matches by question text within mapped pools.
     *
     * @param array<int, int> $poolMapping
     * @return array<int, int> source_question_id => target_question_id
     */
    private function buildQuestionMapping(array $poolMapping): array {
        if (empty($poolMapping)) {
            return [];
        }

        $mapping = [];
        foreach ($poolMapping as $sourcePoolId => $targetPoolId) {
            // Get target questions indexed by text
            $targetQuestions = $this->getQuestionsByPool($targetPoolId);
            $targetByText = [];
            foreach ($targetQuestions as $tq) {
                $targetByText[$tq['text']] = (int) $tq['id'];
            }

            // Match source questions
            $sourceQuestions = $this->getQuestionsByPool($sourcePoolId);
            foreach ($sourceQuestions as $sq) {
                $text = $sq['text'];
                if (isset($targetByText[$text])) {
                    $mapping[(int) $sq['id']] = $targetByText[$text];
                }
            }
        }

        return $mapping;
    }

    /**
     * @return array<int, array{id: int|string, text: string}>
     */
    private function getQuestionsByPool(int $poolId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'text')
            ->from('learning_questions')
            ->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        return $rows;
    }

    /**
     * Copy Leitner items for all source members, preserving FSRS values.
     *
     * @param CourseMember[] $sourceMembers
     * @param array<int, int> $poolMapping
     * @param array<int, int> $questionMapping
     * @return array{copied: int, skipped: int}
     */
    private function copyLeitnerItems(array $sourceMembers, array $poolMapping, array $questionMapping): array {
        if (empty($poolMapping) || empty($questionMapping)) {
            return ['copied' => 0, 'skipped' => 0];
        }

        $sourcePoolIds = array_keys($poolMapping);
        $userIds = array_map(fn(CourseMember $m) => $m->getUserId(), $sourceMembers);

        if (empty($userIds)) {
            return ['copied' => 0, 'skipped' => 0];
        }

        // Fetch all Leitner items for source pools and users
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from('learning_leitner_items')
            ->where($qb->expr()->in('user_id', $qb->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->in('pool_id', $qb->createNamedParameter($sourcePoolIds, IQueryBuilder::PARAM_INT_ARRAY)));
        $result = $qb->executeQuery();

        $copied = 0;
        $skipped = 0;

        // Collect existing items in target to avoid duplicates
        $existingTargetItems = $this->getExistingTargetItems($userIds, $poolMapping);

        while ($row = $result->fetch()) {
            $sourceQuestionId = (int) $row['question_id'];
            $sourcePoolId = (int) $row['pool_id'];
            $targetUserId = $row['user_id'];

            // Check if question has a mapping
            if (!isset($questionMapping[$sourceQuestionId])) {
                $skipped++;
                continue;
            }

            $targetQuestionId = $questionMapping[$sourceQuestionId];
            $targetPoolId = $poolMapping[$sourcePoolId];

            // Skip if already exists in target
            $key = $targetUserId . ':' . $targetQuestionId;
            if (isset($existingTargetItems[$key])) {
                $skipped++;
                continue;
            }

            // Insert with preserved FSRS values
            $insertQb = $this->db->getQueryBuilder();
            $insertQb->insert('learning_leitner_items')
                ->values([
                    'user_id' => $insertQb->createNamedParameter($targetUserId),
                    'pool_id' => $insertQb->createNamedParameter($targetPoolId, IQueryBuilder::PARAM_INT),
                    'question_id' => $insertQb->createNamedParameter($targetQuestionId, IQueryBuilder::PARAM_INT),
                    'box' => $insertQb->createNamedParameter((int) $row['box'], IQueryBuilder::PARAM_INT),
                    'next_review' => $insertQb->createNamedParameter(
                        $row['next_review'] !== null ? (int) $row['next_review'] : null,
                        $row['next_review'] !== null ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_NULL
                    ),
                    'last_reviewed' => $insertQb->createNamedParameter(
                        $row['last_reviewed'] !== null ? (int) $row['last_reviewed'] : null,
                        $row['last_reviewed'] !== null ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_NULL
                    ),
                    'stability' => $insertQb->createNamedParameter(
                        $row['stability'] !== null ? (float) $row['stability'] : null
                    ),
                    'difficulty' => $insertQb->createNamedParameter(
                        $row['difficulty'] !== null ? (float) $row['difficulty'] : null
                    ),
                    'last_rating' => $insertQb->createNamedParameter(
                        $row['last_rating'] !== null ? (int) $row['last_rating'] : null,
                        $row['last_rating'] !== null ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_NULL
                    ),
                ]);
            $insertQb->executeStatement();
            $existingTargetItems[$key] = true;
            $copied++;
        }
        $result->closeCursor();

        return ['copied' => $copied, 'skipped' => $skipped];
    }

    /**
     * Get existing target Leitner items to avoid duplicates.
     *
     * @param string[] $userIds
     * @param array<int, int> $poolMapping
     * @return array<string, true> key = "userId:questionId"
     */
    private function getExistingTargetItems(array $userIds, array $poolMapping): array {
        $targetPoolIds = array_values($poolMapping);
        if (empty($userIds) || empty($targetPoolIds)) {
            return [];
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id', 'question_id')
            ->from('learning_leitner_items')
            ->where($qb->expr()->in('user_id', $qb->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->in('pool_id', $qb->createNamedParameter($targetPoolIds, IQueryBuilder::PARAM_INT_ARRAY)));
        $result = $qb->executeQuery();

        $existing = [];
        while ($row = $result->fetch()) {
            $existing[$row['user_id'] . ':' . $row['question_id']] = true;
        }
        $result->closeCursor();

        return $existing;
    }

    /**
     * Generate a dry-run report without modifying the database.
     *
     * @param CourseMember[] $sourceMembers
     * @param array<string, true> $targetMemberUserIds
     * @param array<int, int> $poolMapping
     * @param array<int, int> $questionMapping
     * @return array{members_copied: int, members_skipped: int, items_copied: int, items_skipped: int, snapshot_id: null, pool_mappings: array<int, int>, question_mappings_count: int}
     */
    private function dryRunReport(
        array $sourceMembers,
        array $targetMemberUserIds,
        array $poolMapping,
        array $questionMapping
    ): array {
        $membersCopied = 0;
        $membersSkipped = 0;

        foreach ($sourceMembers as $member) {
            if (isset($targetMemberUserIds[$member->getUserId()])) {
                $membersSkipped++;
            } else {
                $membersCopied++;
            }
        }

        // Estimate Leitner items
        $sourcePoolIds = array_keys($poolMapping);
        $userIds = array_map(fn(CourseMember $m) => $m->getUserId(), $sourceMembers);
        $itemsCopied = 0;
        $itemsSkipped = 0;

        if (!empty($sourcePoolIds) && !empty($userIds)) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('question_id')
                ->from('learning_leitner_items')
                ->where($qb->expr()->in('user_id', $qb->createNamedParameter($userIds, IQueryBuilder::PARAM_STR_ARRAY)))
                ->andWhere($qb->expr()->in('pool_id', $qb->createNamedParameter($sourcePoolIds, IQueryBuilder::PARAM_INT_ARRAY)));
            $result = $qb->executeQuery();
            while ($row = $result->fetch()) {
                if (isset($questionMapping[(int) $row['question_id']])) {
                    $itemsCopied++;
                } else {
                    $itemsSkipped++;
                }
            }
            $result->closeCursor();
        }

        return [
            'members_copied' => $membersCopied,
            'members_skipped' => $membersSkipped,
            'items_copied' => $itemsCopied,
            'items_skipped' => $itemsSkipped,
            'snapshot_id' => null,
            'pool_mappings' => $poolMapping,
            'question_mappings_count' => count($questionMapping),
        ];
    }
}
