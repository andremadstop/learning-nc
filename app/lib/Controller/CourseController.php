<?php
declare(strict_types=1);
namespace OCA\Learning\Controller;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Service\CourseArchiveService;
use OCA\Learning\Service\CourseEnrollmentService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\CsvFormulaGuard;
use OCA\Learning\Service\ExamAttemptPolicy;
use OCA\Learning\Service\ExamScope;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\GroupUnavailableException;
use OCA\Learning\Service\NotFoundException;
use OCA\Learning\Service\Notice\CourseTypeException;
use OCA\Learning\Service\Notice\NoticePolicy;
use OCA\Learning\Service\Notice\NoticeService;
use OCA\Learning\Service\PoolViewOnlyException;
use OCA\Learning\Service\PassCriteriaService;
use OCA\Learning\Service\RoleService;
use OCA\Learning\Service\ScheduleService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;

#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
class CourseController extends Controller {
    private CourseMapper $courseMapper;
    private CourseMemberMapper $courseMemberMapper;
    private CourseArchiveService $archiveService;
    private CourseService $courseService;
    private RoleService $roleService;
    private ScheduleService $scheduleService;
    private PassCriteriaService $passCriteriaService;
    private ExamAttemptPolicy $examAttemptPolicy;
    private CourseEnrollmentService $enrollment;
    private LoggerInterface $logger;
    private ?string $userId;
    private \OCA\Learning\Service\CsvExportL10n $csvL10n;
    private ?\OCA\Learning\Service\AuditService $auditService;
    private ?\OCP\IDBConnection $db;

    public function __construct(
        string $appName,
        IRequest $request,
        CourseMapper $courseMapper,
        CourseMemberMapper $courseMemberMapper,
        CourseArchiveService $archiveService,
        CourseService $courseService,
        RoleService $roleService,
        ScheduleService $scheduleService,
        PassCriteriaService $passCriteriaService,
        ExamAttemptPolicy $examAttemptPolicy,
        CourseEnrollmentService $enrollment,
        LoggerInterface $logger,
        ?string $userId,
        ?\OCP\IL10N $l10n = null,
        ?\OCA\Learning\Service\AuditService $auditService = null,
        ?\OCP\IDBConnection $db = null,
        private ?\OCA\Learning\Service\ExamAttemptLimitService $examAttemptLimit = null,
        private ?\OCA\Learning\Service\ExamStartWindow $examStartWindow = null,
    ) {
        parent::__construct($appName, $request);
        $this->courseMapper = $courseMapper;
        $this->courseMemberMapper = $courseMemberMapper;
        $this->archiveService = $archiveService;
        $this->courseService = $courseService;
        $this->roleService = $roleService;
        $this->scheduleService = $scheduleService;
        $this->passCriteriaService = $passCriteriaService;
        $this->examAttemptPolicy = $examAttemptPolicy;
        $this->enrollment = $enrollment;
        $this->logger = $logger;
        $this->userId = $userId;
        $this->csvL10n = new \OCA\Learning\Service\CsvExportL10n($l10n);
        $this->auditService = $auditService;
        $this->db = $db;
    }

    #[NoAdminRequired]
    public function role(): DataResponse {
        $groups = $this->roleService->getInstructorGroups();
        return new DataResponse([
            'role' => $this->roleService->getRole($this->userId),
            // Named in the hint "ask to be added to the group …". With several groups the first one
            // may be the wrong one (the default group next to the one in use): then none is named.
            'group' => count($groups) === 1 ? $groups[0] : '',
        ]);
    }

    #[NoAdminRequired]
    public function index(): DataResponse {
        try {
            return new DataResponse($this->courseService->findAll($this->userId));
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Failed to list courses'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    public function show(int $courseId): DataResponse {
        try {
            return new DataResponse($this->courseService->findById($courseId, $this->userId));
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'Access denied'], Http::STATUS_FORBIDDEN);
        } catch (\Exception $e) {
            \OCP\Server::get(\Psr\Log\LoggerInterface::class)->error('Failed to load course: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Failed to load course'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 60)]
    public function create(string $title, ?string $description = null, ?string $ncGroupId = null, ?string $profile = null, ?int $deadlineDays = null): DataResponse {
        // GitHub #67: the course profile is a preselection of the course switches. An unknown
        // value is refused before anything is saved, instead of quietly creating an IT course.
        if ($profile !== null && !in_array($profile, CourseService::COURSE_PROFILES, true)) {
            return new DataResponse(['error' => 'Unknown course profile', 'code' => 'unknown_profile'], Http::STATUS_BAD_REQUEST);
        }
        // A notice course: the deadline is checked here, and it gets no course group (its people
        // are assigned to the notice, not enrolled as a snapshot of a group).
        if ($profile === CourseService::PROFILE_NOTICE) {
            if ($ncGroupId !== null && trim($ncGroupId) !== '') {
                return $this->notForNotice();
            }
            try {
                $deadlineDays = NoticeService::normalizeDeadlineDays($deadlineDays);
            } catch (\InvalidArgumentException $e) {
                return new DataResponse([
                    'error' => 'Deadline must be 1-365 days',
                    'code' => 'invalid_deadline',
                    'min' => NoticeService::MIN_DEADLINE_DAYS,
                    'max' => NoticeService::MAX_DEADLINE_DAYS,
                ], Http::STATUS_BAD_REQUEST);
            }
        } else {
            $deadlineDays = null;
        }
        // GitHub #35: the group field promised auto-enrolment and did nothing. Now the group's
        // current members are enrolled when the course is saved. The group is checked BEFORE the
        // course exists, so a mistyped or invisible group does not leave a half-made course behind.
        $groupId = $ncGroupId === null ? '' : trim($ncGroupId);
        if ($groupId !== '') {
            if (!$this->roleService->isInstructor($this->userId)) {
                return new DataResponse(['error' => 'Failed to create course'], Http::STATUS_BAD_REQUEST);
            }
            $rejected = null;
            $groupId = $this->preflightGroup($groupId, $rejected);
            if ($rejected !== null) {
                return $rejected;
            }
        }
        try {
            $course = $this->courseService->create($title, $description, $groupId !== '' ? $groupId : null, $this->userId, $profile, $deadlineDays);
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Failed to create course'], Http::STATUS_BAD_REQUEST);
        }
        $data = $course->jsonSerialize();
        if ($groupId !== '') {
            $data['enrollment'] = $this->enrolGroupSnapshot($course, $groupId);
        }
        return new DataResponse($data, Http::STATUS_CREATED);
    }

    /** 409 for an action a notice course does not offer (NoticePolicy). */
    private function notForNotice(): DataResponse {
        return new DataResponse(['error' => CourseTypeException::CODE, 'code' => CourseTypeException::CODE], Http::STATUS_CONFLICT);
    }

    /**
     * Checks the course group BEFORE anything is saved: usable for this caller and small enough to
     * enrol in one step. Otherwise the course would keep a group whose members were never
     * enrolled, while the form says "enrol all current members of this group".
     *
     * @param-out ?DataResponse $rejected the 400 response when the group cannot be used
     * @return string the group's canonical id
     */
    private function preflightGroup(string $groupId, ?DataResponse &$rejected): string {
        try {
            return $this->enrollment->assertGroupEnrollable($groupId, (string)$this->userId);
        } catch (GroupUnavailableException $e) {
            $rejected = new DataResponse(['error' => 'Group not available', 'code' => 'group_unavailable'], Http::STATUS_BAD_REQUEST);
        } catch (\InvalidArgumentException $e) {
            $rejected = new DataResponse([
                'error' => 'Group too large',
                'code' => 'too_many',
                'max' => CourseEnrollmentService::MAX_ENROLMENTS,
            ], Http::STATUS_BAD_REQUEST);
        }
        return $groupId;
    }

    /**
     * Enrol the group's current members and summarise the outcome for the course form. A failure
     * is reported in the response (the course itself is saved), never swallowed.
     *
     * @return array{group_id: string, added: int, already: int, failed: int, error: ?string}
     */
    private function enrolGroupSnapshot(Course $course, string $groupId): array {
        try {
            $result = $this->enrollment->enrolGroupSnapshot($course, $groupId, (string)$this->userId);
            return [
                'group_id' => $groupId,
                'added' => count($result['added']),
                'already' => count($result['already']),
                'failed' => count($result['failed']),
                'error' => $result['failed'] === [] ? null : 'failed',
            ];
        } catch (\Throwable $e) {
            $this->logger->error('Enrolling the course group failed: ' . $e->getMessage(), ['app' => 'learning']);
            $code = $e instanceof GroupUnavailableException ? 'group_unavailable'
                : (($e instanceof \InvalidArgumentException && $e->getMessage() === 'too_many') ? 'too_many' : 'failed');
            return ['group_id' => $groupId, 'added' => 0, 'already' => 0, 'failed' => 0, 'error' => $code];
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function update(int $courseId, ?string $title = null, ?string $description = null, ?string $status = null, ?string $ncGroupId = null): DataResponse {
        try {
            // GitHub #35: the edit form always sent ncGroupId and nothing read it. null = leave the
            // group alone, '' = remove it. A changed group enrols its current members; saving the
            // course again with the same group does not re-add people who were removed by hand.
            $groupId = null;
            if ($ncGroupId !== null) {
                $existing = $this->courseService->assertInstructorOfCourse($courseId, (string)$this->userId);
                $requested = trim($ncGroupId);
                $current = (string)($existing->getNcGroupId() ?? '');
                if ($requested !== $current) {
                    if (NoticePolicy::isNotice($existing)) {
                        return $this->notForNotice();
                    }
                    $groupId = $requested;
                    if ($groupId !== '') {
                        $rejected = null;
                        $groupId = $this->preflightGroup($groupId, $rejected);
                        if ($rejected !== null) {
                            return $rejected;
                        }
                        if ($groupId === $current) {
                            $groupId = null; // the same group, typed in another case
                        }
                    }
                }
            }
            $course = $this->courseService->update($courseId, $title, $description, $status, $this->userId, $groupId);
            $data = $course->jsonSerialize();
            if ($groupId !== null && $groupId !== '') {
                $data['enrollment'] = $this->enrolGroupSnapshot($course, $groupId);
            }
            return new DataResponse($data);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Failed to update course'], Http::STATUS_BAD_REQUEST);
        }
    }

    /**
     * Instructor toggles the server-side video/material gate (Phase 162, B3) and, GitHub #75,
     * whether required documents are confirmed again in every certification cycle and, GitHub
     * #86, only after the learner opened them. Each field is optional; an omitted one stays as it is.
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function setVideoGate(int $courseId, ?bool $enabled = null, ?bool $reconfirmPerCycle = null, ?bool $openBeforeConfirm = null): DataResponse {
        try {
            $course = $this->courseService->setRequiredContentOptions($courseId, $this->userId, $enabled, $reconfirmPerCycle, $openBeforeConfirm);
            return new DataResponse([
                'course_id' => $courseId,
                'video_gate_enabled' => $course->getVideoGateEnabled() ?? false,
                'reconfirm_per_cycle' => $course->getReconfirmPerCycle() ?? false,
                'open_before_confirm' => $course->getOpenBeforeConfirm() ?? false,
            ]);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'Access denied'], Http::STATUS_FORBIDDEN);
        } catch (CourseTypeException $e) {
            return $this->notForNotice();
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Failed to update video gate'], Http::STATUS_BAD_REQUEST);
        }
    }

    /**
     * Deletes the course (creator only).
     *
     * @param int $courseId the course
     * @return DataResponse<Http::STATUS_NO_CONTENT, list<empty>, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array{error: string}, array{}>|DataResponse<Http::STATUS_CONFLICT, array{error: 'valid_certificates', certificates: int}, array{}>
     *
     * 204: Deleted
     * 403: Not the creator of the course
     * 404: No such course
     * 409: The course has valid certificates (certificates = how many); it can be archived instead
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function destroy(int $courseId): DataResponse {
        try {
            $this->courseService->delete($courseId, $this->userId);
            return new DataResponse([], Http::STATUS_NO_CONTENT);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\OCA\Learning\Service\CourseHasCertificatesException $e) {
            return new DataResponse(['error' => 'valid_certificates', 'certificates' => $e->certificates()], Http::STATUS_CONFLICT);
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Failed to delete course'], Http::STATUS_FORBIDDEN);
        }
    }

    #[NoAdminRequired]
    public function listPools(int $courseId): DataResponse {
        try {
            $data = $this->courseService->findById($courseId, $this->userId);
            return new DataResponse($data['pools'] ?? []);
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Failed to list pools'], Http::STATUS_BAD_REQUEST);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function addPool(int $courseId, int $poolId, int $sortOrder = 0, bool $required = true): DataResponse {
        // GitHub #97: each refusal carries a code the dialog turns into a sentence; it used to be a
        // bare 400 "Failed to add pool" for every reason.
        try {
            $cp = $this->courseService->addPool($courseId, $poolId, $sortOrder, $required, $this->userId);
            return new DataResponse($cp, Http::STATUS_CREATED);
        } catch (DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found', 'code' => 'course_not_found'], Http::STATUS_NOT_FOUND);
        } catch (PoolViewOnlyException $e) {
            return new DataResponse(['error' => 'Only the owner or editors can add this pool to a course', 'code' => 'pool_view_only'], Http::STATUS_FORBIDDEN);
        } catch (CourseTypeException $e) {
            return $this->notForNotice();
        } catch (ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission', 'code' => 'no_permission'], Http::STATUS_FORBIDDEN);
        } catch (NotFoundException $e) {
            return new DataResponse(['error' => 'Pool not found', 'code' => 'pool_not_found'], Http::STATUS_NOT_FOUND);
        } catch (DbException $e) {
            if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return new DataResponse(['error' => 'Pool is already in this course', 'code' => 'already_added'], Http::STATUS_CONFLICT);
            }
            return new DataResponse(['error' => 'Failed to add pool'], Http::STATUS_BAD_REQUEST);
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Failed to add pool'], Http::STATUS_BAD_REQUEST);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function updatePool(
        int $courseId,
        int $poolId,
        bool $required = true,
        bool $requiredEnforced = false,
        ?string $filterExamKey = null,
        ?string $filterChapterKey = null,
        ?array $filterQuestionIds = null,
        ?bool $examRelevant = null,
        ?int $examQuestions = null,
        ?int $examMinutes = null
    ): DataResponse {
        try {
            $cp = $this->courseService->updatePoolRules(
                $courseId,
                $poolId,
                $required,
                $requiredEnforced,
                $filterExamKey,
                $filterChapterKey,
                $filterQuestionIds,
                $this->userId,
                $examRelevant,
                $examQuestions,
                $examMinutes
            );
            return new DataResponse($cp);
        } catch (\InvalidArgumentException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Failed to update pool rules'], Http::STATUS_BAD_REQUEST);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function removePool(int $courseId, int $poolId): DataResponse {
        try {
            $this->courseService->removePool($courseId, $poolId, $this->userId);
            return new DataResponse([], Http::STATUS_NO_CONTENT);
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Failed to remove pool'], Http::STATUS_BAD_REQUEST);
        }
    }

    #[NoAdminRequired]
    public function listMembers(int $courseId): DataResponse {
        try {
            return new DataResponse($this->courseService->getMembers($courseId, $this->userId));
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'No permission to view members'], Http::STATUS_FORBIDDEN);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function removeMember(int $courseId, string $memberId): DataResponse {
        try {
            $this->courseService->removeMember($courseId, $memberId, $this->userId);
            return new DataResponse([], Http::STATUS_NO_CONTENT);
        } catch (\OCA\Learning\Service\Notice\NoticeException $e) {
            // a notice: someone assigned through a linked group (409 assigned_via_group), or busy
            return new DataResponse(['error' => $e->errorCode()] + $e->details(), $e->status());
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Failed to remove member'], Http::STATUS_BAD_REQUEST);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function enroll(int $courseId): DataResponse {
        try {
            $member = $this->courseService->enroll($courseId, $this->userId);
            return new DataResponse($member, Http::STATUS_CREATED);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (CourseTypeException $e) {
            return $this->notForNotice();
        } catch (\Exception $e) {
            // FIX-LO-1: Return 403 for auth/group errors, 400 for others
            $msg = $e->getMessage();
            if (strpos($msg, 'not in the required group') !== false) {
                return new DataResponse(['error' => 'Not authorized to enroll'], Http::STATUS_FORBIDDEN);
            }
            return new DataResponse(['error' => 'Failed to enroll in course'], Http::STATUS_BAD_REQUEST);
        }
    }

    #[NoAdminRequired]
    public function progress(
        int $courseId,
        int $limit = 25,
        int $offset = 0,
        ?string $sortKey = null,
        ?string $sortDir = null
    ): DataResponse {
        try {
            return new DataResponse($this->courseService->getCourseProgress(
                $courseId,
                $this->userId,
                $limit,
                $offset,
                $sortKey,
                $sortDir
            ));
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'No permission to view progress'], Http::STATUS_FORBIDDEN);
        }
    }

    #[NoAdminRequired]
    public function myProgress(int $courseId): DataResponse {
        try {
            return new DataResponse($this->courseService->getMyCourseProgress($courseId, $this->userId));
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'No permission to view progress'], Http::STATUS_FORBIDDEN);
        }
    }

    #[NoAdminRequired]
    public function dashboard(): DataResponse {
        try {
            return new DataResponse($this->courseService->getDashboard($this->userId));
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Not authorized for dashboard'], Http::STATUS_FORBIDDEN);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function leaderboard(
        int $courseId,
        int $limit = 25,
        int $offset = 0,
        ?string $sortKey = null,
        ?string $sortDir = null,
        bool $activeOnly = false,
        int $activeWithinDays = 30
    ): DataResponse {
        try {
            return new DataResponse($this->courseService->getLeaderboard(
                $courseId,
                $this->userId,
                $limit,
                $offset,
                $sortKey,
                $sortDir,
                $activeOnly,
                $activeWithinDays
            ));
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\Exception $e) {
            $this->logger->error('leaderboard error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function atRisk(int $courseId): DataResponse {
        try {
            return new DataResponse($this->courseService->getAtRiskStudents($courseId, $this->userId));
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\Exception $e) {
            $this->logger->error('atRisk error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * GitHub #45: the "Export CSV" button of the at-risk list navigates the browser here (no
     * request token), so without the CSRF exemption the instructor got "CSRF check failed".
     * Read-only GET; the instructor gate in getAtRiskStudents (ForbiddenException → 403) and the
     * rate limit stay in force.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function exportAtRiskCsv(int $courseId): Http\Response {
        try {
            $students = $this->courseService->getAtRiskStudents($courseId, $this->userId);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }

        $handle = fopen('php://temp', 'r+');
        // GitHub #48: headers, risk level and reasons in the exporting user's language; the
        // reasons come from their codes (they were German sentences).
        CsvFormulaGuard::writeRow($handle, $this->csvL10n->atRiskHeader());
        foreach (($students['at_risk'] ?? []) as $s) {
            // the display name is chosen by the learner: never let it become a spreadsheet formula
            CsvFormulaGuard::writeRow($handle, [
                $s['display_name'] ?? $s['user_id'] ?? '',
                $this->csvL10n->riskLevel((string)($s['risk_level'] ?? '')),
                $s['critical_cards_count'] ?? 0,
                $this->csvL10n->riskReasons($s),
                $s['accuracy'] ?? '',
                $s['last_active'] ?? '',
            ]);
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return new DataDownloadResponse(\OCA\Learning\Service\CsvExportL10n::BOM . $csv, 'at-risk-course-' . $courseId . '.csv', \OCA\Learning\Service\CsvExportL10n::CONTENT_TYPE);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function studentDetail(int $courseId, string $studentId): DataResponse {
        try {
            return new DataResponse($this->courseService->getStudentDetail($courseId, $studentId, $this->userId));
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\OCA\Learning\Service\NotFoundException $e) {
            return new DataResponse(['error' => 'Student not found in this course'], Http::STATUS_NOT_FOUND);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\Exception $e) {
            $this->logger->error('studentDetail error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function chapterHeatmap(int $courseId): DataResponse {
        try {
            return new DataResponse($this->courseService->getChapterHeatmap($courseId, $this->userId));
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('chapterHeatmap error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function weakQuestions(int $courseId, int $limit = 10): DataResponse {
        try {
            return new DataResponse($this->courseService->getWeakQuestions($courseId, $this->userId, $limit));
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('weakQuestions error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * GitHub #68: answer statistics of a pool (owner or edit share) and whether a course holding
     * it offers Leitner.
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function poolAnswerStats(int $poolId): DataResponse {
        try {
            return new DataResponse($this->courseService->getPoolAnswerStats($poolId, (string)$this->userId));
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\Exception $e) {
            $this->logger->error('poolAnswerStats error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function setQuestionOverride(int $courseId, int $questionId, bool $paused = false, bool $highlight = false): DataResponse {
        try {
            return new DataResponse($this->courseService->setQuestionOverride($courseId, $questionId, $paused, $highlight, $this->userId));
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('setQuestionOverride error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function courseDashboard(int $courseId): DataResponse {
        try {
            return new DataResponse($this->courseService->getCourseDashboard($courseId, $this->userId));
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('courseDashboard error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function getAnnouncements(int $courseId): DataResponse {
        try {
            return new DataResponse(['announcements' => $this->courseService->getAnnouncements($courseId, $this->userId)]);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('getAnnouncements error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function createAnnouncement(int $courseId, string $title = '', string $body = '', ?int $expiresAt = null): DataResponse {
        try {
            $announcement = $this->courseService->createAnnouncement($courseId, $this->userId, $title, $body, $expiresAt);
            return new DataResponse(['announcement' => $announcement], Http::STATUS_CREATED);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('createAnnouncement error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * GitHub #40: edit an announcement; the feed copy changes with it.
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function updateAnnouncement(int $courseId, int $announcementId, string $title = '', string $body = ''): DataResponse {
        try {
            $announcement = $this->courseService->updateAnnouncement($courseId, $announcementId, $this->userId, $title, $body);
            return new DataResponse(['announcement' => $announcement]);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Announcement not found'], Http::STATUS_NOT_FOUND);
        } catch (\InvalidArgumentException $e) {
            return new DataResponse(['error' => 'Title is required'], Http::STATUS_BAD_REQUEST);
        } catch (\Exception $e) {
            $this->logger->error('updateAnnouncement error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function deleteAnnouncement(int $courseId, int $announcementId): DataResponse {
        try {
            $this->courseService->deleteAnnouncement($courseId, $announcementId, $this->userId);
            return new DataResponse([], Http::STATUS_NO_CONTENT);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('deleteAnnouncement error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function updateModeConfig(int $courseId, array $modeConfig = [], ?string $talkRoomToken = null, ?bool $leitnerSprint = null): DataResponse {
        try {
            // Sanitize talkRoomToken: trim, max 255 chars, alphanumeric only (NC Talk tokens)
            if ($talkRoomToken !== null) {
                $talkRoomToken = substr(trim($talkRoomToken), 0, 255);
                if ($talkRoomToken !== '' && !preg_match('/^[a-zA-Z0-9]+$/', $talkRoomToken)) {
                    return new DataResponse(['error' => 'Invalid talk room token format'], Http::STATUS_BAD_REQUEST);
                }
                // '' stays '': the service stores it as NULL and so clears the token. Turning it
                // into null here meant "leave the token alone", so an emptied field never cleared it.
            }
            $config = $this->courseService->updateModeConfig($courseId, $this->userId, $modeConfig, $talkRoomToken, $leitnerSprint);
            return new DataResponse(['mode_config' => $config]);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (CourseTypeException $e) {
            return $this->notForNotice();
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('updateModeConfig error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function updateExamDate(int $courseId, ?string $examDate = null): DataResponse {
        try {
            if ($this->userId === null) {
                return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
            }

            $course = $this->courseMapper->findById($courseId);
            if (!$this->canManageCourse($course, $this->userId)) {
                return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
            }
            if (NoticePolicy::isNotice($course)) {
                return $this->notForNotice();
            }

            $course->setExamDate($this->normalizeExamDate($examDate));
            $course->setUpdatedAt(time());
            $this->courseMapper->update($course);

            return new DataResponse([
                'exam_date' => $course->getExamDate(),
            ]);
        } catch (\InvalidArgumentException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('updateExamDate error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Update the certification configuration for a course (instructor-only).
     *
     * Each field is optional; only provided fields are updated. Pool IDs are normalized
     * (positive ints, deduped) and validated against the course's own pool list.
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function updateCertConfig(
        int $courseId,
        ?bool $certEnabled = null,
        ?int $certPassPercent = null,
        ?array $certRequiredPoolIds = null,
        ?int $certValidityDays = null,
        ?int $certValidityMonths = null,
        ?int $examQuestions = null,
        ?int $examMinutes = null,
        ?array $certLayout = null,
        ?string $certValidityUnit = null,
        ?int $examAttemptLimit = null,
        ?string $examReview = null,
    ): DataResponse {
        try {
            if ($this->userId === null) {
                return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
            }
            $course = $this->courseMapper->findById($courseId);
            if (!$this->canManageCourse($course, $this->userId)) {
                return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
            }
            if (NoticePolicy::isNotice($course)) {
                return $this->notForNotice();
            }

            // GitHub #43: introduction text, element switches and signer of the certificate.
            // Validated before anything changes, so a rejected layout saves nothing. The images are
            // not settable here (CertLayoutController checks the file); the standard layout is NULL.
            $issuerChange = null;
            if ($certLayout !== null) {
                $before = \OCA\Learning\Service\CertLayout::decode($course->getCertLayout());
                try {
                    $layout = \OCA\Learning\Service\CertLayout::apply($certLayout, $before);
                } catch (\InvalidArgumentException $e) {
                    return new DataResponse(['error' => 'cert_layout: ' . $e->getMessage()], Http::STATUS_BAD_REQUEST);
                }
                $course->setCertLayout(\OCA\Learning\Service\CertLayout::encode($layout));
                // GitHub #77 (review): the organisation name is signed into every new certificate
                // as its issuer and shown on the public verify page, and any manager of the course
                // can set it. Who changed it, from what to what, goes into the compliance chain.
                if ($layout['issuer_name'] !== $before['issuer_name']) {
                    $issuerChange = [
                        'course_id' => $courseId,
                        'issuer_name' => $layout['issuer_name'],
                        'previous' => $before['issuer_name'],
                    ];
                }
            }

            if ($certEnabled !== null) {
                $course->setCertEnabled($certEnabled);
            }
            if ($certPassPercent !== null) {
                if ($certPassPercent < 1 || $certPassPercent > 100) {
                    return new DataResponse(['error' => 'cert_pass_percent must be 1–100'], Http::STATUS_BAD_REQUEST);
                }
                $course->setCertPassPercent($certPassPercent);
            }
            if ($certRequiredPoolIds !== null) {
                // Normalize: cast to positive integers, dedup
                $normalizedIds = [];
                foreach ($certRequiredPoolIds as $rawId) {
                    $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($id === false) {
                        return new DataResponse(
                            ['error' => 'certRequiredPoolIds must contain positive integers'],
                            Http::STATUS_BAD_REQUEST
                        );
                    }
                    $normalizedIds[$id] = $id;
                }
                $certRequiredPoolIds = array_values($normalizedIds); // deduped, reset keys

                // Validate each ID belongs to a pool assigned to this course.
                // NOTE: each pool entry's 'id' is the course-pool MAPPING row id; the actual
                // pool id is 'pool_id' (CoursePool::jsonSerialize). Cast to int so the strict
                // in_array() comparison is robust against string-typed DB columns.
                if (!empty($certRequiredPoolIds)) {
                    $courseData = $this->courseService->findById($courseId, $this->userId);
                    $validPoolIds = array_map('intval', array_column($courseData['pools'] ?? [], 'pool_id'));
                    foreach ($certRequiredPoolIds as $poolId) {
                        if (!in_array($poolId, $validPoolIds, true)) {
                            return new DataResponse(
                                ['error' => "Pool {$poolId} does not belong to this course"],
                                Http::STATUS_BAD_REQUEST
                            );
                        }
                    }
                }

                // Store as JSON text; empty array → null (no required pools)
                $course->setCertRequiredPoolIds(
                    empty($certRequiredPoolIds) ? null : json_encode($certRequiredPoolIds)
                );
            }
            if ($certValidityDays !== null) {
                if ($certValidityDays < 0) {
                    return new DataResponse(['error' => 'cert_validity_days must be >= 0'], Http::STATUS_BAD_REQUEST);
                }
                $course->setCertValidityDays($certValidityDays);
            }
            // RECERT-02 (164-04 post-impl HIGH 4): months-based validity is the authoritative
            // expiry driver when set; 0 = explicit no-expiry. Unset (never provided) leaves the
            // column NULL → IssuanceService::computeExpiry falls back to legacy cert_validity_days.
            if ($certValidityMonths !== null) {
                if ($certValidityMonths < 0) {
                    return new DataResponse(['error' => 'cert_validity_months must be >= 0'], Http::STATUS_BAD_REQUEST);
                }
                $course->setCertValidityMonths($certValidityMonths);
            }
            // GitHub #75: the unit of the validity field. 'months' (a year = 12 months) needs
            // certValidityMonths; 'days' unsets the months so the days value governs again
            // (months = 0 would mean "no expiry", NULL = "use the days"). Omitted = unchanged.
            if ($certValidityUnit !== null) {
                if ($certValidityUnit === 'days') {
                    $course->setCertValidityMonths(null);
                } elseif ($certValidityUnit !== 'months' || $certValidityMonths === null) {
                    return new DataResponse(['error' => "cert_validity_unit must be 'days', or 'months' together with cert_validity_months"], Http::STATUS_BAD_REQUEST);
                }
            }
            // GitHub #47: course default of the exam scope, used by every pool without its own
            // value. Omitted = unchanged, 0 = no course default (stored as NULL).
            if ($examQuestions !== null) {
                if ($examQuestions !== 0 && ($examQuestions < ExamScope::MIN_QUESTIONS || $examQuestions > ExamScope::MAX_QUESTIONS)) {
                    return new DataResponse(['error' => sprintf('exam_questions must be %d–%d (0 = no course default)', ExamScope::MIN_QUESTIONS, ExamScope::MAX_QUESTIONS)], Http::STATUS_BAD_REQUEST);
                }
                $course->setExamQuestions($examQuestions === 0 ? null : $examQuestions);
            }
            if ($examMinutes !== null) {
                if ($examMinutes !== 0 && ($examMinutes < ExamScope::MIN_MINUTES || $examMinutes > ExamScope::MAX_MINUTES)) {
                    return new DataResponse(['error' => sprintf('exam_minutes must be %d–%d (0 = no course default)', ExamScope::MIN_MINUTES, ExamScope::MAX_MINUTES)], Http::STATUS_BAD_REQUEST);
                }
                $course->setExamMinutes($examMinutes === 0 ? null : $examMinutes);
            }

            // GitHub #87: total counting exam attempts per pool in a certification cycle.
            // Omitted = unchanged, 0 = unlimited (stored as NULL).
            if ($examAttemptLimit !== null) {
                if ($examAttemptLimit < 0 || $examAttemptLimit > \OCA\Learning\Service\ExamAttemptLimitService::MAX_LIMIT) {
                    return new DataResponse(['error' => sprintf('exam_attempt_limit must be 1–%d (0 = unlimited)', \OCA\Learning\Service\ExamAttemptLimitService::MAX_LIMIT)], Http::STATUS_BAD_REQUEST);
                }
                \OCA\Learning\Service\ExamAttemptLimitService::applyLimit($course, $examAttemptLimit === 0 ? null : $examAttemptLimit, time());
            }

            // How much a learner sees after a graded exam: full, wrong or score (ExamReviewLevel).
            // Omitted = unchanged.
            if ($examReview !== null) {
                if (!\OCA\Learning\Service\ExamReviewLevel::isValid($examReview)) {
                    return new DataResponse(['error' => "exam_review must be 'full', 'wrong' or 'score'"], Http::STATUS_BAD_REQUEST);
                }
                $course->setExamReview($examReview === \OCA\Learning\Service\ExamReviewLevel::FULL ? null : $examReview);
            }

            $course->setUpdatedAt(time());
            if ($issuerChange !== null && $this->auditService !== null && $this->db !== null) {
                // both or neither: no new name without its record
                $this->db->beginTransaction();
                try {
                    $this->courseMapper->update($course);
                    $this->auditService->logComplianceEvent(\OCA\Learning\Service\ComplianceEventTypes::CERT_ISSUER_CHANGED, $this->userId, $issuerChange);
                    $this->db->commit();
                } catch (\Throwable $e) {
                    $this->db->rollBack();
                    throw $e;
                }
            } else {
                $this->courseMapper->update($course);
            }

            return new DataResponse([
                'certEnabled'         => $course->getCertEnabled() ?? false,
                'certPassPercent'     => $course->getCertPassPercent() ?? 80,
                'certRequiredPoolIds' => $course->getCertRequiredPoolIds() !== null
                    ? json_decode($course->getCertRequiredPoolIds(), true) ?? []
                    : [],
                'certValidityDays'    => $course->getCertValidityDays() ?? 0,
                'certValidityMonths'  => $course->getCertValidityMonths(),
                'examQuestions'       => $course->getExamQuestions(),
                'examMinutes'         => $course->getExamMinutes(),
                'examAttemptLimit'    => $course->getExamAttemptLimit(),
                'examReview'          => \OCA\Learning\Service\ExamReviewLevel::normalize($course->getExamReview()),
                'certLayout'          => \OCA\Learning\Service\CertLayout::forSettings($course->getCertLayout()),
            ]);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('updateCertConfig error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Configure the course's practice exam (Codeberg #9, instructor-only). Each field is
     * optional; only provided fields change. Practice exams never count towards a certificate.
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function updatePracticeConfig(
        int $courseId,
        ?bool $practiceEnabled = null,
        ?int $practiceQuestions = null,
        ?int $practiceMinutes = null,
        ?int $practicePassPercent = null,
        ?bool $practiceRequiredOnly = null,
    ): DataResponse {
        try {
            if ($this->userId === null) {
                return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
            }
            $course = $this->courseMapper->findById($courseId);
            if (!$this->canManageCourse($course, $this->userId)) {
                return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
            }
            if (NoticePolicy::isNotice($course)) {
                return $this->notForNotice();
            }
            if ($practiceQuestions !== null && ($practiceQuestions < 1 || $practiceQuestions > 500)) {
                return new DataResponse(['error' => 'practice_questions must be 1–500'], Http::STATUS_BAD_REQUEST);
            }
            if ($practiceMinutes !== null && ($practiceMinutes < 0 || $practiceMinutes > 600)) {
                return new DataResponse(['error' => 'practice_minutes must be 0–600 (0 = untimed)'], Http::STATUS_BAD_REQUEST);
            }
            if ($practicePassPercent !== null && ($practicePassPercent < 1 || $practicePassPercent > 100)) {
                return new DataResponse(['error' => 'practice_pass_percent must be 1–100'], Http::STATUS_BAD_REQUEST);
            }

            if ($practiceEnabled !== null) {
                $course->setPracticeEnabled($practiceEnabled);
            }
            if ($practiceQuestions !== null) {
                $course->setPracticeQuestions($practiceQuestions);
            }
            if ($practiceMinutes !== null) {
                $course->setPracticeMinutes($practiceMinutes);
            }
            if ($practicePassPercent !== null) {
                $course->setPracticePassPercent($practicePassPercent);
            }
            if ($practiceRequiredOnly !== null) {
                $course->setPracticeRequiredOnly($practiceRequiredOnly);
            }
            $course->setUpdatedAt(time());
            $this->courseMapper->update($course);

            return new DataResponse([
                'practice_enabled' => $course->getPracticeEnabled() ?? false,
                'practice_questions' => $course->getPracticeQuestions() ?? 20,
                'practice_minutes' => $course->getPracticeMinutes() ?? 0,
                'practice_pass_percent' => $course->getPracticePassPercent() ?? 75,
                'practice_required_only' => $course->getPracticeRequiredOnly() ?? false,
            ]);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('updatePracticeConfig error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Returns the pass status of the current user for the given course.
     *
     * IDOR guard: verifies the requesting user is enrolled in or owns the course
     * before delegating to PassCriteriaService::evaluate(). Non-enrolled users → 403.
     * Uses canAccessCourse() which accepts any enrollment role (not just instructor).
     *
     * PASS-07 lazy trigger: PassCriteriaService::evaluate() emits a course.passed audit event
     * the first time this endpoint is called for a qualifying student. Subsequent calls are safe
     * (idempotent guard inside PassCriteriaService::emitPassEventIfFirst()).
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function getPassStatus(int $courseId): DataResponse {
        try {
            if ($this->userId === null) {
                return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
            }
            $course = $this->courseMapper->findById($courseId);
            if (!$this->canAccessCourse($course, $this->userId)) {
                return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
            }
            $result = $this->passCriteriaService->evaluate($this->userId, $courseId);
            $payload = $result->toArray();
            // GitHub #35: learners see the retake rules that are actually enforced.
            $payload['attempt_policy'] = $this->examAttemptPolicy->toArray();
            // GitHub #87: plus the course's total limit and the attempts of the current cycle.
            if ($this->examAttemptLimit !== null) {
                $payload['attempt_policy'] += $this->examAttemptLimit->policyFor($this->userId, $course);
            }
            // GitHub #92: the Exam tab counts down to the next possible start on a pool also when
            // the learner comes back to it, not only on the result page. server_time lets the
            // client correct for its own clock, like the exam start does.
            $now = time();
            // A failing read costs the countdown, never the pass status: the client treats a missing
            // field as "no wait known", and the start itself stays the server's decision.
            if ($this->examStartWindow !== null) {
                try {
                    $payload['attempt_policy']['next_start_by_pool'] = (object)$this->examStartWindow->nextStartByPool($this->userId, $courseId, $now);
                    $payload['attempt_policy']['running_pools'] = $this->examStartWindow->runningPools($this->userId, $courseId, $now);
                } catch (\Throwable $e) {
                    $this->logger->warning('getPassStatus: next exam start unavailable: ' . $e->getMessage(), ['app' => 'learning']);
                }
            }
            $payload['server_time'] = $now;
            return new DataResponse($payload);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('getPassStatus error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function getTools(int $courseId): DataResponse {
        try {
            return new DataResponse([
                'enabled_tools' => $this->courseService->getCourseTools($courseId, $this->userId),
            ]);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('getTools error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function updateTools(int $courseId, ?array $enabledTools = null): DataResponse {
        try {
            return new DataResponse([
                'enabled_tools' => $this->courseService->updateCourseTools($courseId, $this->userId, $enabledTools),
            ]);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('updateTools error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function getCurriculumScope(int $courseId): DataResponse {
        try {
            return new DataResponse($this->courseService->getCurriculumScope($courseId, $this->userId));
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('getCurriculumScope error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function updateCurriculumScope(
        int $courseId,
        bool $enabled = false,
        array $chapterKeys = [],
        ?string $handbookKey = null,
        ?string $handbookTitle = null
    ): DataResponse {
        try {
            return new DataResponse(
                $this->courseService->saveCurriculumScope($courseId, $this->userId, $enabled, $chapterKeys, $handbookKey, $handbookTitle)
            );
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('updateCurriculumScope error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Update allowed campaigns for a course.
     * NULL means all campaigns available, empty array means none.
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function updateCampaignSelection(int $courseId, ?array $campaignIds = null): DataResponse {
        try {
            if ($this->userId === null) {
                return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
            }

            $course = $this->courseMapper->findById($courseId);
            if (!$this->canManageCourse($course, $this->userId)) {
                return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
            }

            if ($campaignIds !== null) {
                // Sanitize: only allow non-empty string IDs, max 100
                $campaignIds = array_values(array_filter(
                    array_slice($campaignIds, 0, 100),
                    fn($id) => is_string($id) && trim($id) !== ''
                ));
                $course->setAllowedCampaigns(json_encode($campaignIds));
            } else {
                $course->setAllowedCampaigns(null);
            }
            $course->setUpdatedAt(time());
            $this->courseMapper->update($course);

            return new DataResponse([
                'allowed_campaigns' => $campaignIds,
            ]);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('updateCampaignSelection error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function getSchedule(int $courseId): DataResponse {
        try {
            if ($this->userId === null) {
                return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
            }
            return new DataResponse($this->scheduleService->getSchedule($courseId, $this->userId));
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('getSchedule error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function setSchedule(int $courseId, array $entries = []): DataResponse {
        try {
            if ($this->userId === null) {
                return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
            }
            return new DataResponse($this->scheduleService->setSchedule($courseId, $entries, $this->userId));
        } catch (\InvalidArgumentException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('setSchedule error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function deleteSchedule(int $courseId): DataResponse {
        try {
            if ($this->userId === null) {
                return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
            }
            $this->scheduleService->deleteSchedule($courseId, $this->userId);
            return new DataResponse([], Http::STATUS_NO_CONTENT);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('deleteSchedule error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    private function canManageCourse(Course $course, string $userId): bool {
        if ($course->getInstructorId() === $userId) {
            return true;
        }

        try {
            $member = $this->courseMemberMapper->findByCourseAndUser($course->getId(), $userId);
            return $member->getRole() === 'instructor';
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return false;
        }
    }

    /**
     * Returns true if $userId owns the course OR is enrolled as any role (student, instructor).
     * Used for endpoints accessible to all course participants (e.g., getPassStatus).
     *
     * Use canManageCourse() instead for instructor-only write endpoints (updateCertConfig, etc.).
     *
     * Note: getPassStatus() returns an explicit 403 (not the usual 404-for-both obscurity) when
     * this returns false. This is intentional — the pass-status endpoint is student-facing and
     * clear error semantics are correct here. See 154-CONTEXT.md IDOR guard requirement.
     *
     * Implementation mirrors CourseService::hasAccess() (private — not reachable from controller).
     */
    private function canAccessCourse(Course $course, string $userId): bool {
        if ($course->getInstructorId() === $userId) {
            return true;
        }
        try {
            $this->courseMemberMapper->findByCourseAndUser($course->getId(), $userId);
            return true; // any enrollment role (student or instructor) grants access
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return false;
        }
    }

    private function normalizeExamDate(?string $examDate): ?string {
        if ($examDate === null) {
            return null;
        }

        $examDate = trim($examDate);
        if ($examDate === '') {
            return null;
        }

        // Accept "YYYY-MM-DDTHH:MM" (datetime-local) or legacy "YYYY-MM-DD"
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $examDate)) {
            $parsed = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $examDate);
            $errors = \DateTimeImmutable::getLastErrors();
            $hasWarnings = is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0);
            if ($parsed === false || $hasWarnings) {
                throw new \InvalidArgumentException('Invalid exam date');
            }
            return $examDate;
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $examDate)) {
            throw new \InvalidArgumentException('Invalid exam date format');
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $examDate);
        $errors = \DateTimeImmutable::getLastErrors();
        $hasWarnings = is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0);
        if ($parsed === false || $hasWarnings || $parsed->format('Y-m-d') !== $examDate) {
            throw new \InvalidArgumentException('Invalid exam date');
        }

        return $examDate;
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function archiveCourse(int $courseId): DataResponse {
        try {
            $result = $this->archiveService->archiveCourse($courseId, $this->userId);
            return new DataResponse($result);
        } catch (\OCP\AppFramework\Db\DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'Not authorized'], Http::STATUS_FORBIDDEN);
        } catch (\Exception $e) {
            $this->logger->error('Archive failed: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Failed to archive course'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    public function listSnapshots(int $courseId): DataResponse {
        try {
            $snapshots = $this->archiveService->listSnapshots($courseId, $this->userId);
            return new DataResponse($snapshots);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'Not authorized'], Http::STATUS_FORBIDDEN);
        } catch (\Exception $e) {
            $this->logger->error('List snapshots failed: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Failed to list snapshots'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    #[NoAdminRequired]
    public function showSnapshot(int $courseId, int $snapshotId): DataResponse {
        try {
            $snapshot = $this->archiveService->getSnapshot($snapshotId, $this->userId);
            if ($snapshot === null) {
                return new DataResponse(['error' => 'Snapshot not found'], Http::STATUS_NOT_FOUND);
            }
            if ((int) $snapshot['course_id'] !== $courseId) {
                return new DataResponse(['error' => 'Snapshot does not belong to this course'], Http::STATUS_BAD_REQUEST);
            }
            return new DataResponse($snapshot);
        } catch (\OCA\Learning\Service\ForbiddenException $e) {
            return new DataResponse(['error' => 'Not authorized'], Http::STATUS_FORBIDDEN);
        } catch (\Exception $e) {
            $this->logger->error('Get snapshot failed: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Failed to get snapshot'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }
}
