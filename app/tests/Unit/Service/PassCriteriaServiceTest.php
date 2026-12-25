<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\Certificate;
use OCA\Learning\Db\CertificateMapper;
use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseMember;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Service\AssignmentService;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\ComplianceAuditException;
use OCA\Learning\Service\ComplianceEventTypes;
use OCA\Learning\Service\CourseSummaryService;
use OCA\Learning\Service\IssuanceService;
use OCA\Learning\Service\IssueResult;
use OCA\Learning\Service\PassCriteriaService;
use OCA\Learning\Service\PassResult;
use OCA\Learning\Service\SigningUnavailableException;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

/**
 * Behavioral contract for PassCriteriaService::evaluate(). GitHub #35 replaced the two-gate rule
 * (best exam + Leitner mastery) with: every required pool needs its own counting exam >= the
 * pass mark; without required pools the best counting exam of the course decides.
 *
 * PASS-05 structural note: "lucky-guess exclusion" is structural, NOT a DB column.
 * Verified against the codebase: there is no is_guessed column in app/lib/, and the
 * "Guessed" self-rating button exists ONLY in LeitnerMode.vue (the FSRS spaced-repetition
 * UI). Exam-mode sessions score correct_answers objectively via the batch-submit path; a
 * guess cannot inflate an exam score. Gate 1 reads getExamScore() which queries
 * learning_sessions WHERE mode='exam' — so guessed Leitner answers never reach it.
 * NOTE: getExamScore()/getMasteryStats() are mocked here, so these tests prove the GATE
 * LOGIC; the guess exclusion itself is a structural property of the data source, asserted
 * in CourseSummaryServiceTest (mode='exam' + completed_at filters) and documented in SUMMARY.
 */
#[AllowMockObjectsWithoutExpectations]
class PassCriteriaServiceTest extends TestCase {

    private const COURSE_ID = 7;
    private const USER = 'alice';

    private function makeCourse(bool $enabled, int $percent = 80, ?string $poolIds = null, int $validityDays = 0): Course {
        $course = new Course();
        $course->setCertEnabled($enabled);
        $course->setCertPassPercent($percent);
        $course->setCertRequiredPoolIds($poolIds);
        $course->setCertValidityDays($validityDays);
        return $course;
    }

    /**
     * @param FakeQueryBuilder[] $builders
     */
    private function makeService(
        Course $course,
        ?int $examScore,
        ?array $masteryStats,
        array $builders,
        AuditService $audit,
        ?IssuanceService $issuance = null,
        ?CertificateMapper $certMapper = null,
        ?AssignmentService $assignmentService = null,
        ?FakeDbConnection $db = null,
        array $bestByPool = [],
        array $poolTitles = [],
        ?LoggerInterface $logger = null,
        ?array $coursePoolIds = null,
        ?CourseMemberMapper $members = null,
    ): PassCriteriaService {
        $courseMapper = $this->createMock(CourseMapper::class);
        $courseMapper->method('findById')->willReturn($course);

        $summary = $this->createMock(CourseSummaryService::class);
        $summary->method('getExamScore')->willReturn($examScore);
        $summary->method('getBestExamScoresByPool')->willReturn($bestByPool);
        $summary->method('getPoolTitles')->willReturn($poolTitles);
        // Default: every configured required pool is still linked to the course.
        $summary->method('getCoursePoolIds')->willReturn(
            $coursePoolIds ?? array_map('intval', (array)json_decode((string)$course->getCertRequiredPoolIds(), true))
        );
        if ($masteryStats !== null) {
            $summary->method('getMasteryStats')->willReturn($masteryStats);
        }

        $db = $db ?? new FakeDbConnection($builders);

        // Default certMapper: no cert ever issued → Branch A → mayIssue=true.
        if ($certMapper === null) {
            $certMapper = $this->createMock(CertificateMapper::class);
            $certMapper->method('findByUserAndCourse')->willReturn(null);
        }

        // Default assignmentService: no open period → Branch B false (Branch A covers it anyway).
        if ($assignmentService === null) {
            $assignmentService = $this->createMock(AssignmentService::class);
            $assignmentService->method('getStatesForCourseAndUsers')->willReturn([]);
        }

        // Default issuance: returns IssueResult(cert, wasCreated=true) so emit fires in passing tests.
        if ($issuance === null) {
            $issuance = $this->createMock(IssuanceService::class);
            $issuance->method('issueIfPassedResult')
                ->willReturn(new IssueResult(new Certificate(), true));
        }

        $logger = $logger ?? $this->createMock(LoggerInterface::class);
        return new PassCriteriaService($courseMapper, $summary, $audit, $db, $issuance, $logger, $certMapper, $assignmentService,
            $members ?? $this->members([]), $this->config());
    }

    /**
     * Course memberships by user id => role; anyone else is no member.
     *
     * @param array<string, string> $roles
     */
    private function members(array $roles): CourseMemberMapper {
        $mapper = $this->createMock(CourseMemberMapper::class);
        $mapper->method('findByCourseAndUser')->willReturnCallback(static function (int $courseId, string $userId) use ($roles): CourseMember {
            if (!isset($roles[$userId])) {
                throw new DoesNotExistException('no member');
            }
            $member = new CourseMember();
            $member->setRole($roles[$userId]);
            return $member;
        });
        return $mapper;
    }

    /** App config with every value at its shipped default (reminders 30/7 → renewal window 30 days). */
    private function config(): IConfig {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn(string $app, string $key, mixed $default = ''): string => (string)$default
        );
        return $config;
    }

    /**
     * Builds the single SELECT result builder a passing evaluate() consumes.
     * 164-04: emit is gated on issueIfPassedResult.wasCreated, NOT on findPassEvent dedup.
     * Only getPassedAt() queries the DB now — one builder per passing evaluate() call.
     */
    private function passingBuilders(int $passedAt = 1700000000): array {
        $existingRow = ['context_json' => json_encode(['course_id' => self::COURSE_ID, 'passed_at' => $passedAt])];
        return [
            new FakeQueryBuilder(new FakeResult(fetchQueue: [$existingRow])), // getPassedAt
        ];
    }

    /**
     * Audit #166: retention nulls user_id on every audit row older than retention_years, so the
     * course.passed event is no longer found for a learner who still holds a valid certificate.
     * passedAt then falls back to that certificate's issue time instead of disappearing.
     */
    public function testPassedAtFallsBackToTheActiveCertificateWhenTheAuditEventAgedOut(): void {
        $cert = new Certificate();
        $cert->setVerificationId('vid-active');
        $cert->setRevoked(false);
        $cert->setIssuedAt(1690000000);
        $cert->setActiveIdemKey(self::USER . ':' . self::COURSE_ID);
        $certMapper = $this->createMock(CertificateMapper::class);
        $certMapper->method('findByUserAndCourse')->willReturn($cert);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');

        $service = $this->makeService(
            $this->makeCourse(true, 80), 92, null,
            [new FakeQueryBuilder(new FakeResult())], // getPassedAt: the event lost its user_id
            $this->createMock(AuditService::class), $issuance, $certMapper
        );
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertTrue($result->isPassed());
        $this->assertSame(1690000000, $result->toArray()['passedAt']);
    }

    /** A revoked certificate stands for no pass: without the audit event there is no date. */
    public function testPassedAtStaysEmptyWhenOnlyARevokedCertificateIsLeft(): void {
        $cert = new Certificate();
        $cert->setVerificationId('vid-revoked');
        $cert->setRevoked(true);
        $cert->setIssuedAt(1690000000);
        $certMapper = $this->createMock(CertificateMapper::class);
        $certMapper->method('findByUserAndCourse')->willReturn($cert);

        $service = $this->makeService(
            $this->makeCourse(true, 80), 92, null,
            [new FakeQueryBuilder(new FakeResult())],
            $this->createMock(AuditService::class), null, $certMapper
        );

        $this->assertNull($service->evaluate(self::USER, self::COURSE_ID)->toArray()['passedAt']);
    }

    // PASS-01: cert_enabled=false → PassResult::notApplicable() returned, no DB writes
    public function testEvaluateReturnsNotApplicableWhenCertDisabled(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->never())->method('logComplianceEvent');

        $service = $this->makeService($this->makeCourse(false), null, null, [], $audit);
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertInstanceOf(PassResult::class, $result);
        $this->assertFalse($result->toArray()['applicable']);
        $this->assertFalse($result->isPassed());
    }

    // PASS-02 + PASS-05: exam score == threshold → Gate 1 passes, qualifies (no required pools)
    public function testEvaluatePassesWhenExamScoreMeetsThreshold(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->once())->method('logComplianceEvent')
            ->with(ComplianceEventTypes::COURSE_PASSED, self::USER, $this->callback(
                fn(array $ctx): bool => ($ctx['course_id'] ?? null) === self::COURSE_ID && ($ctx['score'] ?? null) === 80
            ));

        $service = $this->makeService($this->makeCourse(true, 80), 80, null, $this->passingBuilders(), $audit);
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertTrue($result->isPassed());
        $this->assertSame(80, $result->getScore());
        $this->assertSame(80, $result->getThreshold());
        $this->assertTrue($result->toArray()['poolsMastered']);
        $this->assertSame(1700000000, $result->toArray()['passedAt']);
    }

    // PASS-02 + PASS-05: exam score < threshold → Gate 1 fails, passed=false, no audit event
    public function testEvaluateFailsWhenExamScoreBelowThreshold(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->never())->method('logComplianceEvent');

        $service = $this->makeService($this->makeCourse(true, 80), 79, null, [], $audit);
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertFalse($result->isPassed());
        $this->assertSame(79, $result->getScore());
        $this->assertSame(80, $result->getThreshold());
        $this->assertNull($result->toArray()['passedAt']);
    }

    // PASS-03: required_pool_ids=[] → poolsMastered=true (trivially satisfied), qualifies
    public function testEvaluatePoolsMasteredTrueWhenNoRequiredPools(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->once())->method('logComplianceEvent');

        // poolIds null → empty required pools; getMasteryStats must NOT be consulted
        $service = $this->makeService($this->makeCourse(true, 80, null), 85, null, $this->passingBuilders(), $audit);
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertTrue($result->isPassed());
        $this->assertTrue($result->toArray()['poolsMastered']);
        $this->assertSame(85, $result->getScore());
    }

    /**
     * GitHub #35: with required pools, EVERY pool needs its own counting exam >= threshold.
     * Leitner mastery is no longer part of certification: it is mocked as perfect here and must
     * not rescue a failed pool (old Gate 2 would have read one box-5 card as 100 %).
     */
    public function testRequiredPoolsAllPassedIssues(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->once())->method('logComplianceEvent');

        $service = $this->makeService(
            $this->makeCourse(true, 80, json_encode([1, 2])),
            null, // no course-wide best exam needed for the pool rule
            null,
            $this->passingBuilders(),
            $audit,
            bestByPool: [1 => 92, 2 => 81],
            poolTitles: [1 => 'Brandschutz', 2 => 'Erste Hilfe'],
        );
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertTrue($result->isPassed());
        $this->assertTrue($result->toArray()['poolsMastered']);
        $this->assertSame(81, $result->getScore(), 'the pass rests on the lowest best-per-pool score');
        $this->assertSame(PassResult::REQUIREMENT_REQUIRED_POOLS, $result->getRequirement());
        $this->assertSame([
            ['pool_id' => 1, 'title' => 'Brandschutz', 'best_score' => 92, 'passed' => true],
            ['pool_id' => 2, 'title' => 'Erste Hilfe', 'best_score' => 81, 'passed' => true],
        ], $result->getPools());
        $this->assertSame($result->getPools(), $result->toArray()['pools']);
    }

    // GitHub #43: the PassResult handed to issuance carries the required pools with their
    // titles, so the certificate can name them.
    public function testIssuanceReceivesTheRequiredPools(): void {
        $audit = $this->createMock(AuditService::class);
        $received = null;
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->once())->method('issueIfPassedResult')
            ->willReturnCallback(static function (string $u, int $c, PassResult $r) use (&$received): IssueResult {
                $received = $r;
                return new IssueResult(new Certificate(), true);
            });

        $service = $this->makeService(
            $this->makeCourse(true, 80, json_encode([2, 1])),
            null,
            null,
            $this->passingBuilders(),
            $audit,
            $issuance,
            bestByPool: [1 => 92, 2 => 81],
            poolTitles: [1 => 'Brandschutz', 2 => 'Erste Hilfe'],
        );
        $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertInstanceOf(PassResult::class, $received);
        $this->assertSame(PassResult::REQUIREMENT_REQUIRED_POOLS, $received->getRequirement());
        $this->assertSame(
            ['Erste Hilfe', 'Brandschutz'],
            array_column($received->getPools(), 'title'),
            'configured order is kept'
        );
    }

    // GitHub #35: one required pool below the pass mark blocks the certificate.
    public function testOneFailedRequiredPoolBlocks(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->never())->method('logComplianceEvent');
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');

        $service = $this->makeService(
            $this->makeCourse(true, 80, json_encode([1, 2])),
            95, // a great exam elsewhere in the course does not replace a required pool
            ['total_mastered' => 100, 'total_questions' => 100, 'mastery_rate' => 100.0],
            [],
            $audit,
            $issuance,
            bestByPool: [1 => 95, 2 => 79],
        );
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertFalse($result->isPassed());
        $this->assertFalse($result->toArray()['poolsMastered']);
        $this->assertSame(79, $result->getScore());
        $this->assertFalse($result->getPools()[1]['passed']);
        $this->assertNull($result->toArray()['passedAt']);
    }

    /**
     * GitHub #35: a required pool without any counting exam is not passed. A pool whose name
     * cannot be read is still listed, by id (title null).
     */
    public function testRequiredPoolWithoutExamIsNotPassed(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->never())->method('logComplianceEvent');

        $service = $this->makeService(
            $this->makeCourse(true, 80, json_encode([1, 2])),
            90,
            null,
            [],
            $audit,
            bestByPool: [1 => 90],
            poolTitles: [1 => 'Brandschutz'],
        );
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertFalse($result->isPassed());
        $this->assertNull($result->getScore(), 'no score while a required pool has no counting exam');
        $this->assertSame(['pool_id' => 2, 'title' => null, 'best_score' => null, 'passed' => false], $result->getPools()[1]);
    }

    /**
     * GitHub #35 (review): a required pool that is no longer part of the course (removed, or
     * deleted — the FK cascade drops its course link) cannot be examined any more, because exams
     * start only on course pools. It must not block the certificate for every learner; only the
     * required pools still in the course count, and they are the only ones listed.
     */
    public function testRequiredPoolNoLongerInCourseNeitherBlocksNorIsListed(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->once())->method('logComplianceEvent');

        $service = $this->makeService(
            $this->makeCourse(true, 80, json_encode([1, 2])),
            null,
            null,
            $this->passingBuilders(),
            $audit,
            bestByPool: [1 => 90],
            poolTitles: [1 => 'Brandschutz', 2 => 'Alter Pool'],
            coursePoolIds: [1, 3],
        );
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertTrue($result->isPassed());
        $this->assertSame(90, $result->getScore());
        $this->assertSame([['pool_id' => 1, 'title' => 'Brandschutz', 'best_score' => 90, 'passed' => true]], $result->getPools());
    }

    // GitHub #35 (review): no configured required pool is left in the course → any counting exam.
    public function testAllRequiredPoolsGoneFallsBackToAnyExam(): void {
        $audit = $this->createMock(AuditService::class);

        $service = $this->makeService(
            $this->makeCourse(true, 80, json_encode([2])),
            84,
            null,
            $this->passingBuilders(),
            $audit,
            coursePoolIds: [1, 3],
        );
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertTrue($result->isPassed());
        $this->assertSame(PassResult::REQUIREMENT_ANY_EXAM, $result->getRequirement());
        $this->assertSame(84, $result->getScore());
        $this->assertSame([], $result->getPools());
    }

    /**
     * GitHub #35 (review): the instructor sees who passed without getting a certificate, whatever
     * made issuance fail. Read-only: nothing is issued, emitted or written. Listed: passed and no
     * certificate, or an open recertification period with only an expired one. Not listed: not
     * passed; holds a valid certificate (also during an open period); revoked without an open
     * recertification period (no automatic reissue after a revoke).
     */
    public function testFindPassedWithoutCertificateIsReadOnlyAndRespectsUnionGuard(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->never())->method('logComplianceEvent');
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');

        $valid = new Certificate();
        $valid->setVerificationId('vid-valid');
        $valid->setIssuedAt(1700000000);
        $valid->setRevoked(false);
        $revoked = new Certificate();
        $revoked->setVerificationId('vid-revoked');
        $revoked->setIssuedAt(1700000000);
        $revoked->setRevoked(true);
        $expired = new Certificate();
        $expired->setVerificationId('vid-expired');
        $expired->setIssuedAt(1600000000);
        $expired->setExpiresAt(1650000000);
        $expired->setRevoked(false);
        $certMapper = $this->createMock(CertificateMapper::class);
        $certMapper->method('findByUserAndCourse')->willReturnCallback(
            static fn(string $uid): ?Certificate => match ($uid) {
                'holder', 'recert-valid' => $valid,
                'revoked' => $revoked,
                'recert-expired' => $expired,
                default => null,
            }
        );

        $courseMapper = $this->createMock(CourseMapper::class);
        $courseMapper->method('findById')->willReturn($this->makeCourse(true, 80, json_encode([1])));
        $summary = $this->createMock(CourseSummaryService::class);
        $summary->method('getCoursePoolIds')->willReturn([1]);
        $summary->method('getBestExamScoresByPool')->willReturnCallback(
            static fn(string $uid): array => $uid === 'failed' ? [1 => 60] : [1 => 90]
        );
        // Open recertification period (union guard branch B) for the two recert learners only.
        $assignment = $this->createMock(AssignmentService::class);
        $assignment->method('getStatesForCourseAndUsers')->willReturnCallback(
            static fn(int $courseId, array $uids): array => in_array($uids[0], ['recert-valid', 'recert-expired'], true)
                ? [$uids[0] => ['status' => 'assigned', 'due_date' => null]]
                : []
        );
        $db = new FakeDbConnection([]);

        $service = new PassCriteriaService($courseMapper, $summary, $audit, $db, $issuance,
            $this->createMock(LoggerInterface::class), $certMapper, $assignment, $this->members([]), $this->config());

        // recert-valid: open period, but the current certificate is still valid → not missing one.
        // recert-expired: open period and only an expired certificate → evaluate() would issue.
        $this->assertSame(
            ['nocert', 'recert-expired'],
            $service->findPassedWithoutCertificate(self::COURSE_ID, ['failed', 'holder', 'revoked', 'nocert', 'recert-valid', 'recert-expired'])
        );
        $this->assertSame([], $db->issuedBuilders, 'no query besides the mocked services — certainly no write');
    }

    public function testFindPassedWithoutCertificateForNonCertifyingCourseIsEmpty(): void {
        $service = $this->makeService($this->makeCourse(false), 95, null, [], $this->createMock(AuditService::class));
        $this->assertSame([], $service->findPassedWithoutCertificate(self::COURSE_ID, ['alice']));
    }

    // GitHub #35: the Leitner mastery gate is gone — evaluate() never reads it.
    public function testMasteryIsNotConsultedForCertification(): void {
        $audit = $this->createMock(AuditService::class);
        $summary = $this->createMock(CourseSummaryService::class);
        $summary->expects($this->never())->method('getMasteryStats');
        $summary->method('getBestExamScoresByPool')->willReturn([1 => 85]);
        $summary->method('getCoursePoolIds')->willReturn([1]);

        $courseMapper = $this->createMock(CourseMapper::class);
        $courseMapper->method('findById')->willReturn($this->makeCourse(true, 80, json_encode([1])));
        $certMapper = $this->createMock(CertificateMapper::class);
        $assignment = $this->createMock(AssignmentService::class);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->method('issueIfPassedResult')->willReturn(new IssueResult(new Certificate(), true));

        $service = new PassCriteriaService($courseMapper, $summary, $audit, new FakeDbConnection($this->passingBuilders()),
            $issuance, $this->createMock(LoggerInterface::class), $certMapper, $assignment, $this->members([]), $this->config());

        $this->assertTrue($service->evaluate(self::USER, self::COURSE_ID)->isPassed());
    }

    // PASS-05: structural — ReadinessService is never referenced in PassCriteriaService source
    public function testPassCriteriaServiceDoesNotReferenceReadinessService(): void {
        $source = file_get_contents(__DIR__ . '/../../../lib/Service/PassCriteriaService.php');
        $this->assertIsString($source);
        $this->assertStringNotContainsString('ReadinessService', $source,
            'PassCriteriaService must not reference ReadinessService — FSRS readiness is orthogonal to pass evaluation');
    }

    // PASS-07: first qualification emits exactly one audit event; second evaluate() does not duplicate it
    public function testEmitsPassEventOnlyOnFirstQualification(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->once())->method('logComplianceEvent');

        $existingRow = ['context_json' => json_encode(['course_id' => self::COURSE_ID, 'passed_at' => 1700000000])];
        $builders = [
            // call 1: getPassedAt returns the existing row (emit written by issuance)
            new FakeQueryBuilder(new FakeResult(fetchQueue: [$existingRow])),
            // call 2: getPassedAt returns the existing row (mayIssue=false, no emit)
            new FakeQueryBuilder(new FakeResult(fetchQueue: [$existingRow])),
        ];

        // 164-04 dedup mechanism: certMapper-based mayIssue.
        // call 1: certMapper returns null → hasEverIssuedCertificate=false → mayIssue=true → emit fires
        // call 2: certMapper returns cert → hasEverIssuedCertificate=true + no open period → mayIssue=false → no emit
        $cert = new Certificate();
        $certMapper = $this->createMock(CertificateMapper::class);
        $certMapper->expects($this->exactly(2))->method('findByUserAndCourse')
            ->willReturnOnConsecutiveCalls(null, $cert);

        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->once())->method('issueIfPassedResult')
            ->willReturn(new IssueResult($cert, true));

        $service = $this->makeService($this->makeCourse(true, 80), 90, null, $builders, $audit, $issuance, $certMapper);

        $first = $service->evaluate(self::USER, self::COURSE_ID);
        $second = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertTrue($first->isPassed());
        $this->assertTrue($second->isPassed());
        $this->assertSame(1700000000, $second->toArray()['passedAt']);
    }

    // PASS-04: cert_validity_days is stored but NOT evaluated in Phase 154 (expiry logic is Phase 155)
    public function testCertValidityDaysIsNotEvaluatedByPassCriteria(): void {
        $source = file_get_contents(__DIR__ . '/../../../lib/Service/PassCriteriaService.php');
        $this->assertIsString($source);
        $this->assertStringNotContainsString('validity_days', $source,
            'cert_validity_days must not be read or compared in Phase 154 evaluate() — expiry is Phase 155');
    }

    // AUDIT-03: evaluate() on a fresh pass fires logComplianceEvent(COURSE_PASSED) exactly once with course_id
    public function testEmitsComplianceEvent(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->once())
            ->method('logComplianceEvent')
            ->with(
                ComplianceEventTypes::COURSE_PASSED,
                self::USER,
                $this->callback(fn(array $ctx): bool => ($ctx['course_id'] ?? null) === self::COURSE_ID)
            );

        $service = $this->makeService($this->makeCourse(true, 80), 80, null, $this->passingBuilders(), $audit);
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertTrue($result->isPassed());
    }

    // CERT-05: a first pass triggers exactly one IssuanceService::issueIfPassedResult() call, with the PassResult
    public function testEvaluateIssuesCredentialExactlyOnceOnPass(): void {
        $audit = $this->createMock(AuditService::class);

        $issuance = $this->createMock(IssuanceService::class);
        // 164-04: evaluate() routes through issueIfPassedResult (not issueIfPassed)
        $issuance->expects($this->once())->method('issueIfPassedResult')
            ->with(self::USER, self::COURSE_ID, $this->callback(
                fn(PassResult $r): bool => $r->isPassed() && $r->getScore() === 88
            ))
            ->willReturn(new IssueResult(new Certificate(), true));

        $service = $this->makeService($this->makeCourse(true, 80), 88, null, $this->passingBuilders(), $audit, $issuance);
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertTrue($result->isPassed());
    }

    // CERT-05: a non-pass must NOT attempt issuance
    public function testEvaluateDoesNotIssueWhenNotPassed(): void {
        $audit = $this->createMock(AuditService::class);

        $issuance = $this->createMock(IssuanceService::class);
        // 164-04: evaluate() routes through issueIfPassedResult
        $issuance->expects($this->never())->method('issueIfPassedResult');

        $service = $this->makeService($this->makeCourse(true, 80), 50, null, [], $audit, $issuance);
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertFalse($result->isPassed());
    }

    /**
     * GitHub #35 (deliberate revision of testEvaluateSwallowsIssuanceFailure): a failed issuance
     * keeps the pass (it is a fact about the exams) but no longer looks like a complete success:
     * certificate_issued=false plus a reason code, never the exception text, and an error log.
     */
    public function testIssuanceFailureIsReportedNotSwallowed(): void {
        $audit = $this->createMock(AuditService::class);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->method('issueIfPassedResult')
            ->willThrowException(new \RuntimeException('DB went away while inserting'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $service = $this->makeService($this->makeCourse(true, 80), 95, null, $this->passingBuilders(), $audit, $issuance, logger: $logger);
        $result = $service->evaluate(self::USER, self::COURSE_ID);
        $payload = $result->toArray();

        $this->assertTrue($result->isPassed());
        $this->assertSame(95, $result->getScore());
        $this->assertFalse($payload['certificate_issued']);
        $this->assertNull($payload['certificate']);
        $this->assertSame('issuance_failed', $payload['issuance_error']);
        $this->assertStringNotContainsString('DB went away', json_encode($payload));
    }

    /**
     * GitHub #35: an instructor of the course is never certified there. The student view lets the
     * owner take the course's counting exam as a preview; before this guard the next evaluate()
     * issued a certificate, appended COURSE_PASSED to the compliance chain and marked the
     * assignment passed — none of which can be undone. Owner and co-instructor are covered; the
     * rule is still assessed and reported, with a reason instead of a certificate.
     */
    public function testInstructorsOfTheCourseAreNeverCertified(): void {
        foreach (['owner' => [], 'co-instructor' => [self::USER => 'instructor']] as $case => $roles) {
            $course = $this->makeCourse(true, 80);
            $course->setInstructorId($case === 'owner' ? self::USER : 'teacher');
            $audit = $this->createMock(AuditService::class);
            $audit->expects($this->never())->method('logComplianceEvent');
            $issuance = $this->createMock(IssuanceService::class);
            $issuance->expects($this->never())->method('issueIfPassedResult');
            $assignment = $this->createMock(AssignmentService::class);
            $assignment->expects($this->never())->method('markPassed');
            $db = new FakeDbConnection($this->passingBuilders());

            $service = $this->makeService($course, 95, null, [], $audit, $issuance, assignmentService: $assignment, db: $db,
                members: $this->members($roles));
            $payload = $service->evaluate(self::USER, self::COURSE_ID)->toArray();

            $this->assertTrue($payload['passed'], $case . ': the rule is still assessed');
            $this->assertSame(95, $payload['score'], $case);
            $this->assertFalse($payload['certificate_issued'], $case);
            $this->assertNull($payload['certificate'], $case);
            $this->assertSame(PassResult::ISSUANCE_INSTRUCTOR_OF_COURSE, $payload['issuance_error'], $case);
            $this->assertSame(0, $db->beginTransactionCalls, $case . ': no issuance transaction');
        }
    }

    // The guard is about the course role: a student member in the same setup is certified.
    public function testStudentMemberIsStillCertified(): void {
        $course = $this->makeCourse(true, 80);
        $course->setInstructorId('teacher');
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->once())->method('logComplianceEvent');
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->once())->method('issueIfPassedResult')->willReturn(new IssueResult(new Certificate(), true));

        $service = $this->makeService($course, 95, null, $this->passingBuilders(), $audit, $issuance,
            members: $this->members([self::USER => 'student', 'teacher' => 'instructor']));
        $payload = $service->evaluate(self::USER, self::COURSE_ID)->toArray();

        $this->assertTrue($payload['passed']);
        $this->assertNull($payload['issuance_error']);
    }

    // An instructor without a certificate is no failed issuance, so the report does not list them.
    public function testFindPassedWithoutCertificateSkipsInstructorsOfTheCourse(): void {
        $course = $this->makeCourse(true, 80);
        $course->setInstructorId('teacher');
        $service = $this->makeService($course, 95, null, [], $this->createMock(AuditService::class),
            members: $this->members(['co' => 'instructor', 'learner' => 'student']));

        $this->assertSame(['learner'], $service->findPassedWithoutCertificate(self::COURSE_ID, ['teacher', 'co', 'learner']));
    }

    // GitHub #35: a missing or undecryptable issuer key is named as such for the administrator.
    public function testSigningUnavailableIsReportedAsSuch(): void {
        $audit = $this->createMock(AuditService::class);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->method('issueIfPassedResult')
            ->willThrowException(new SigningUnavailableException('No active signing key — run occ'));

        $service = $this->makeService($this->makeCourse(true, 80), 95, null, $this->passingBuilders(), $audit, $issuance);
        $payload = $service->evaluate(self::USER, self::COURSE_ID)->toArray();

        $this->assertTrue($payload['passed']);
        $this->assertFalse($payload['certificate_issued']);
        $this->assertSame('signing_unavailable', $payload['issuance_error']);
        $this->assertStringNotContainsString('occ', json_encode($payload));
    }

    // GitHub #35: the response carries the issued certificate so the UI can open it.
    public function testIssuedCertificateIsReturned(): void {
        $audit = $this->createMock(AuditService::class);
        $cert = $this->makeCert('vid-new', revoked: false, expiresAt: null);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->method('issueIfPassedResult')->willReturn(new IssueResult($cert, true));

        $service = $this->makeService($this->makeCourse(true, 80), 90, null, $this->passingBuilders(), $audit, $issuance);
        $payload = $service->evaluate(self::USER, self::COURSE_ID)->toArray();

        $this->assertTrue($payload['certificate_issued']);
        $this->assertSame('vid-new', $payload['certificate']['verification_id']);
        $this->assertNull($payload['issuance_error']);
    }

    /**
     * GitHub #35: certificate_issued reflects the CURRENT certificate, not "this call issued".
     * After the first pass mayIssue() is false and nothing is issued — the existing valid cert
     * must still be reported, a revoked one must not be reported as an issuance failure, and an
     * expired one is not "issued".
     */
    public function testCertificateIssuedReflectsExistingCertificate(): void {
        $audit = $this->createMock(AuditService::class);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');

        $cases = [
            'valid'   => [$this->makeCert('vid-a', false, null), true],
            'revoked' => [$this->makeCert('vid-b', true, null), false],
            'expired' => [$this->makeCert('vid-c', false, time() - 10), false],
        ];
        foreach ($cases as $label => [$cert, $issued]) {
            $certMapper = $this->createMock(CertificateMapper::class);
            $certMapper->method('findByUserAndCourse')->willReturn($cert);
            $service = $this->makeService($this->makeCourse(true, 80), 90, null, $this->passingBuilders(), $audit, $issuance, $certMapper);
            $payload = $service->evaluate(self::USER, self::COURSE_ID)->toArray();

            $this->assertSame($issued, $payload['certificate_issued'], $label);
            $this->assertSame($cert->getVerificationId(), $payload['certificate']['verification_id'], $label);
            $this->assertNull($payload['issuance_error'], $label . ': no issuance was attempted, so none failed');
        }
    }

    /**
     * Union guard Branch B (previously untested): a certificate exists, but an open
     * recertification period with an issuable status allows a fresh issuance; a terminal status
     * does not.
     */
    public function testUnionGuardBranchBOpenPeriodAllowsIssuance(): void {
        foreach (['assigned' => 1, 'in_progress' => 1, 'overdue' => 1, 'passed' => 0, 'cancelled' => 0] as $status => $expectedIssues) {
            $audit = $this->createMock(AuditService::class);
            $audit->expects($this->exactly($expectedIssues))->method('logComplianceEvent');
            $certMapper = $this->createMock(CertificateMapper::class);
            $certMapper->method('findByUserAndCourse')->willReturn($this->makeCert('vid-old', false, time() - 100));
            $assignment = $this->createMock(AssignmentService::class);
            $assignment->method('getStatesForCourseAndUsers')->willReturn([self::USER => ['status' => $status]]);
            $issuance = $this->createMock(IssuanceService::class);
            $issuance->expects($this->exactly($expectedIssues))->method('issueIfPassedResult')
                ->willReturn(new IssueResult($this->makeCert('vid-renewed', false, null), true));

            $service = $this->makeService($this->makeCourse(true, 80), 90, null, $this->passingBuilders(), $audit, $issuance, $certMapper, $assignment);
            $payload = $service->evaluate(self::USER, self::COURSE_ID)->toArray();

            $this->assertSame($expectedIssues === 1 ? 'vid-renewed' : 'vid-old', $payload['certificate']['verification_id'], $status);
        }
    }

    private function makeCert(string $verificationId, bool $revoked, ?int $expiresAt): Certificate {
        $cert = new Certificate();
        $cert->setVerificationId($verificationId);
        $cert->setRevoked($revoked);
        $cert->setIssuedAt(time() - 1000);
        $cert->setExpiresAt($expiresAt);
        return $cert;
    }

    // ---- RECERT-05 locking tests (written RED in 164-02, GREEN since 164-04) ---------------
    // They were the executable specification for the union guard; 164-04 implemented it and
    // they pass. The "RED at Wave 2" / "GREEN in 164-04" notes below record why each
    // expectation exists — a failure here today is a regression, not a pending specification.

    /**
     * RECERT-05 guard: a NEW assignment period MUST allow a fresh pass+issuance even though
     * a COURSE_PASSED audit event already exists from the PREVIOUS period.
     *
     * Drive: two evaluate() calls.
     *   call 1 (initial pass)  — no prior event  → fires COURSE_PASSED + issues cert.
     *   call 2 (new period)    — old event exists → current audit dedup blocks the re-emit.
     * Expected: logComplianceEvent(COURSE_PASSED) fires TWICE (once per period).
     *          issueIfPassedResult() called TWICE (once per period) — 164-04 contract.
     *
     * Status allow-list (locked here, enforced in 164-04):
     *   ISSUE allowed  — status IN ('assigned', 'in_progress', 'overdue')   [open obligation]
     *   ISSUE blocked  — status IN ('passed', 'cancelled', 'withdrawn', 'closed', 'expired') [terminal]
     * Per-status enforcement requires AssignmentService injection — deferred to 164-04.
     *
     * RED at Wave 2 (two separate failures):
     *   1. emitPassEventIfFirst deduplicates on audit history → call 2 fires 0× → exactly(2) fails.
     *   2. evaluate() calls issueIfPassed (not issueIfPassedResult) → exactly(2) on issueIfPassedResult fails.
     * GREEN in 164-04: period-aware mayIssue() + issueIfPassedResult switch → both expectations met.
     */
    public function testReCertPeriodGuard(): void {
        $audit = $this->createMock(AuditService::class);
        // RECERT-05: a new period must re-emit COURSE_PASSED — one per completed period.
        // RED: current dedup sees the old audit event in call 2 → fires only once → fails.
        $audit->expects($this->exactly(2))->method('logComplianceEvent');

        $issuance = $this->createMock(IssuanceService::class);
        // 164-04 contract: each period pass routes through issueIfPassedResult, not issueIfPassed.
        // RED: current evaluate() calls issueIfPassed → issueIfPassedResult called 0 times → fails.
        $issuance->expects($this->exactly(2))
            ->method('issueIfPassedResult')
            ->willReturn(new IssueResult(new Certificate(), true));

        $oldEventRow = ['context_json' => json_encode(['course_id' => self::COURSE_ID, 'passed_at' => 1700000000])];
        $builders = [
            // call 1 — initial pass: findPassEvent finds nothing → fires logComplianceEvent
            new FakeQueryBuilder(new FakeResult(fetchQueue: [])),
            // call 1 — getPassedAt: event now exists
            new FakeQueryBuilder(new FakeResult(fetchQueue: [$oldEventRow])),
            // call 2 — new period: findPassEvent finds the OLD event → dedup blocks re-emit (RED)
            new FakeQueryBuilder(new FakeResult(fetchQueue: [$oldEventRow])),
            // call 2 — getPassedAt: returns old passed_at
            new FakeQueryBuilder(new FakeResult(fetchQueue: [$oldEventRow])),
        ];

        $service = $this->makeService($this->makeCourse(true, 80), 90, null, $builders, $audit, $issuance);

        $first = $service->evaluate(self::USER, self::COURSE_ID);   // period 1
        $second = $service->evaluate(self::USER, self::COURSE_ID);  // period 2 — new period, should re-emit

        $this->assertTrue($first->isPassed());
        $this->assertTrue($second->isPassed());
        // Both expects() verified by PHPUnit at teardown → RED now on two counts
    }

    /**
     * RECERT-05 punitive-revoke safety: a punitively revoked cert (revoked=true,
     * active_idem_key=NULL) with NO open assignment period MUST NOT trigger auto-reissue
     * on the student's next /pass-status.
     *
     * Expected: IssuanceService::issueIfPassed is NEVER called.
     *
     * RED at Wave 2: evaluate() calls issueIfPassed unconditionally when score passes
     * (no mayIssue guard) → never() expectation fails with "called 1 time, expected 0".
     * GREEN in 164-04: mayIssue(userId, courseId) detects revoked cert + no active period
     * → returns false → evaluate() short-circuits before issueIfPassed.
     */
    public function testRevokeNoAutoReissue(): void {
        $audit = $this->createMock(AuditService::class);
        // Student passed before (cert was issued), cert was then punitively revoked.
        // No new cert must be issued and no COURSE_PASSED must be emitted.
        $audit->expects($this->never())->method('logComplianceEvent');

        $issuance = $this->createMock(IssuanceService::class);
        // 164-04: mayIssue() returns false (revoked cert exists, no active period) → skip.
        // GREEN: issueIfPassedResult is never called because mayIssue guards the entry.
        $issuance->expects($this->never())->method('issueIfPassedResult');

        // certMapper returns a punitively-revoked cert → hasEverIssuedCertificate=true → Branch A false.
        // Default assignmentService returns no open period → Branch B false → mayIssue=false.
        $revokedCert = new Certificate();
        $revokedCert->setRevoked(true);
        $certMapper = $this->createMock(CertificateMapper::class);
        $certMapper->method('findByUserAndCourse')->willReturn($revokedCert);

        // getPassedAt uses the first (and only) builder — returns passedAt from the existing event.
        $existingEvent = ['context_json' => json_encode(['course_id' => self::COURSE_ID, 'passed_at' => 1700000000])];
        $builders = [
            // getPassedAt: returns the existing event so passedAt is set
            new FakeQueryBuilder(new FakeResult(fetchQueue: [$existingEvent])),
        ];

        $service = $this->makeService($this->makeCourse(true, 80), 92, null, $builders, $audit, $issuance, $certMapper);
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        // Score gate still passes — the union guard (not the score) blocks issuance.
        $this->assertTrue($result->isPassed());
        // Both expects(never()) verified at teardown → GREEN in 164-04
    }

    /**
     * RECERT-07: re-cert in a new period triggers a fresh issuance so that IssuanceService
     * can create a NEW Certificate row with a distinct verification_id. The old verification_id
     * must remain resolvable (immutable history — IssuanceService contract, separate lock).
     *
     * Expected:
     *   - logComplianceEvent(COURSE_PASSED) fires ONCE (new period event)
     *   - issueIfPassed called and returns a cert with a DIFFERENT vid than the old cert
     *
     * RED at Wave 2: emitPassEventIfFirst deduplicates on the old audit event → 0 actual
     * audit calls vs 1 expected → audit expectation fails → test FAILS (RED).
     * GREEN in 164-04: period-aware guard emits COURSE_PASSED for the new period → issueIfPassed
     * called → IssuanceService issues a new row (distinct vid because active_idem_key was nulled by closePeriod).
     */
    public function testReCertNewRowOldUrlResolves(): void {
        $audit = $this->createMock(AuditService::class);
        // New period emits a fresh COURSE_PASSED event — gated on wasCreated=true.
        // GREEN in 164-04: mayIssue=true (no cert) → issueIfPassedResult(wasCreated=true) → emit fires.
        $audit->expects($this->once())
            ->method('logComplianceEvent')
            ->with(
                ComplianceEventTypes::COURSE_PASSED,
                self::USER,
                $this->callback(fn(array $ctx): bool => ($ctx['course_id'] ?? null) === self::COURSE_ID)
            );

        // New cert with a fresh verification_id — what IssuanceService creates in a new period
        // after closePeriod nulled the old active_idem_key.
        $newCert = new Certificate();
        $newCert->setVerificationId('new-period-vid-00000001');
        $newCert->setUserId(self::USER);
        $newCert->setCourseId(self::COURSE_ID);
        $newCert->setRevoked(false);

        $issuance = $this->createMock(IssuanceService::class);
        // 164-04: route through issueIfPassedResult; wasCreated=true triggers the emit.
        $issuance->expects($this->once())->method('issueIfPassedResult')
            ->willReturn(new IssueResult($newCert, true));

        // getPassedAt builder: returns old passed_at timestamp.
        $oldEventRow = ['context_json' => json_encode(['course_id' => self::COURSE_ID, 'passed_at' => 1700000000])];
        $builders = [
            // getPassedAt: returns old event's timestamp
            new FakeQueryBuilder(new FakeResult(fetchQueue: [$oldEventRow])),
        ];

        $service = $this->makeService($this->makeCourse(true, 80), 88, null, $builders, $audit, $issuance);
        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertTrue($result->isPassed());
        // $audit->expects(once()) verified at teardown → GREEN in 164-04
        // The new cert (distinct vid) proves a new Certificate row was created (RECERT-07)
    }

    /**
     * RECERT-06 concurrency lock: two concurrent GET /pass-status calls that BOTH receive a
     * passing score for the same (user, course) in the same open period race on the DB UNIQUE
     * constraint (active_idem_key). Only the WINNER creates the cert row (wasCreated=true);
     * the LOSER dedupes onto it (wasCreated=false) WITHOUT emitting a duplicate COURSE_PASSED.
     *
     * Scenario: both requests check for an existing audit event at the SAME INSTANT and find
     * nothing (concurrent race window). Current code emits COURSE_PASSED for BOTH. 164-04 gates
     * emit on issueIfPassedResult.wasCreated so only the winner emits.
     *
     * Expected across both evaluate() calls:
     *   - logComplianceEvent(COURSE_PASSED) fires exactly ONCE (winner only)
     *   - issueIfPassedResult() called twice (once per request)
     *
     * Note: markPassed (AssignmentService) is not yet injectable into PassCriteriaService;
     * the "markPassed $this->never() on loser" contract lock is deferred to 164-04 wiring.
     *
     * RED at Wave 2: both dedup queries find nothing (concurrent) → emitPassEventIfFirst fires
     * twice → exactly(1) for logComplianceEvent fails with "expected 1, got 2".
     * GREEN in 164-04: evaluate() checks issueIfPassedResult.wasCreated; loser (wasCreated=false)
     * skips emitPassEventIfFirst → exactly(1) satisfied.
     */
    public function testConcurrentPassSingleEventAndCert(): void {
        $cert = new Certificate();

        // Winner-order lock: the LOSER resolves FIRST (wasCreated=false), the WINNER SECOND
        // (wasCreated=true). A correct impl consults wasCreated and emits COURSE_PASSED ONLY for
        // the winner. A wrong impl that dedupes on a stateful per-user flag (ignoring wasCreated)
        // would emit on the FIRST (loser) call → the assertSame([true]) below fails. This makes
        // "emit only on the insert winner" an EXECUTABLE lock, not a comment.
        $lastWasCreated = null;
        $seq = 0;
        $issuance = $this->createMock(IssuanceService::class);
        // The only issuance path is issueIfPassedResult (the legacy issueIfPassed is removed, audit #228).
        $issuance->expects($this->exactly(2))
            ->method('issueIfPassedResult')
            ->willReturnCallback(function () use (&$lastWasCreated, &$seq, $cert): IssueResult {
                $lastWasCreated = ($seq++ === 1); // call 0 → loser(false), call 1 → winner(true)
                return new IssueResult($cert, $lastWasCreated);
            });

        // COURSE_PASSED must fire exactly once, and only while the most-recent issuance result
        // was the winner. Capture wasCreated at emit time so the ORDER is asserted, not just the count.
        $emittedWasCreated = [];
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->exactly(1))
            ->method('logComplianceEvent')
            ->willReturnCallback(function () use (&$lastWasCreated, &$emittedWasCreated): void {
                $emittedWasCreated[] = $lastWasCreated;
            });

        // markPassed is called exactly once — only by the wasCreated=true winner (r2).
        $assignmentService = $this->createMock(AssignmentService::class);
        $assignmentService->method('getStatesForCourseAndUsers')->willReturn([]);
        $assignmentService->expects($this->once())->method('markPassed');

        // Both concurrent requests find NO existing cert (both enter mayIssue=true via Branch A).
        // After r1 (loser), the cert exists; r2 (winner) also passes Branch A (same certMapper mock).
        $builders = [
            new FakeQueryBuilder(new FakeResult(fetchQueue: [])),  // r1: getPassedAt
            new FakeQueryBuilder(new FakeResult(fetchQueue: [])),  // r2: getPassedAt
        ];

        $service = $this->makeService($this->makeCourse(true, 80), 90, null, $builders, $audit, $issuance, null, $assignmentService);

        $r1 = $service->evaluate(self::USER, self::COURSE_ID);  // concurrent loser (resolves first)
        $r2 = $service->evaluate(self::USER, self::COURSE_ID);  // concurrent winner (resolves second)

        $this->assertTrue($r1->isPassed());
        $this->assertTrue($r2->isPassed());
        // GREEN in 164-04: issueIfPassedResult(loser→false, winner→true); emit+markPassed only on winner.
        $this->assertSame([true], $emittedWasCreated,
            'COURSE_PASSED must be emitted exactly once, only on the wasCreated=true (winner) call');
    }

    /**
     * ASSIGN-03 per-user isolation: a group assignment is per-user. Alice passing the course
     * must NOT prevent Bob from independently qualifying, nor mark Bob's assignment period.
     *
     * Expected: issueIfPassedResult() called once per user (exactly 2 total) — 164-04 contract.
     *           logComplianceEvent(COURSE_PASSED) fired once per user (exactly 2 total).
     *
     * Note: group membership is not resolved here (expandGroup lives in AssignmentService);
     * this test drives evaluate() for two distinct userIds on the same service instance to
     * confirm they are treated independently. The per-period-state seam (mayIssue per user)
     * is deferred to 164-04 wiring.
     *
     * RED at Wave 2: evaluate() calls issueIfPassed (not issueIfPassedResult) →
     * exactly(2) on issueIfPassedResult fails with "expected 2, got 0".
     * GREEN in 164-04: switched to issueIfPassedResult, one call per user → exactly(2) satisfied.
     */
    public function testGroupPeriodIsPerUser(): void {
        $audit = $this->createMock(AuditService::class);
        // Each user earns their own COURSE_PASSED event — independent of each other.
        // This part is CURRENTLY SATISFIED (audit dedup is per-user); it locks the invariant.
        $audit->expects($this->exactly(2))->method('logComplianceEvent');

        $cert = new Certificate();
        $issuance = $this->createMock(IssuanceService::class);
        // RED: current evaluate() calls issueIfPassed → issueIfPassedResult never called → fails.
        $issuance->expects($this->exactly(2))
            ->method('issueIfPassedResult')
            ->willReturn(new IssueResult($cert, true));

        // Alice and Bob both find no existing pass event — independent histories.
        $builders = [
            new FakeQueryBuilder(new FakeResult(fetchQueue: [])),  // alice dedup: no event → fires
            new FakeQueryBuilder(new FakeResult(fetchQueue: [])),  // alice getPassedAt
            new FakeQueryBuilder(new FakeResult(fetchQueue: [])),  // bob dedup: no event → fires
            new FakeQueryBuilder(new FakeResult(fetchQueue: [])),  // bob getPassedAt
        ];

        $service = $this->makeService($this->makeCourse(true, 80), 90, null, $builders, $audit, $issuance);

        $alice = $service->evaluate('alice', self::COURSE_ID);
        $bob   = $service->evaluate('bob',   self::COURSE_ID);

        $this->assertTrue($alice->isPassed(), 'alice must independently pass');
        $this->assertTrue($bob->isPassed(),   'bob must independently pass');
        // $issuance->expects(exactly(2)) verified at teardown → RED now
    }

    /**
     * FIX-3 (non-swallow of compliance failures): a ComplianceAuditException from issuance is NOT a
     * provisioning error — the tamper-evident audit append failed and the cert was rolled back
     * (fail-closed). evaluate() MUST re-throw it (→ HTTP 500), never swallow-and-log it.
     */
    public function testEvaluatePropagatesComplianceAuditFailure(): void {
        $audit = $this->createMock(AuditService::class);

        $issuance = $this->createMock(IssuanceService::class);
        // 164-04: evaluate() routes through issueIfPassedResult
        $issuance->method('issueIfPassedResult')
            ->willThrowException(new ComplianceAuditException('chain append failed'));

        $service = $this->makeService($this->makeCourse(true, 80), 95, null, $this->passingBuilders(), $audit, $issuance);

        $this->expectException(ComplianceAuditException::class);
        $service->evaluate(self::USER, self::COURSE_ID);
    }

    // ---- 164-04 post-impl Codex review locks (HIGH 3: issue+emit atomicity) ----------------

    /**
     * HIGH 3: the winner path wraps issueIfPassedResult + COURSE_PASSED emit + markPassed in
     * ONE outer transaction (issuance's own begin/commit nests as a savepoint). Without it, a
     * crash after the cert commit but before the emit leaves a cert whose COURSE_PASSED event
     * can never be written — every later evaluate() takes the UNIQUE-loser path (wasCreated=
     * false) and skips the emit forever.
     */
    public function testEvaluateWrapsIssueEmitAndMarkPassedInOneTransaction(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->once())->method('logComplianceEvent');

        $issuance = $this->createMock(IssuanceService::class);
        $issuance->method('issueIfPassedResult')
            ->willReturn(new IssueResult(new Certificate(), true));

        $db = new FakeDbConnection($this->passingBuilders());
        $service = $this->makeService($this->makeCourse(true, 80), 90, null, [], $audit, $issuance, null, null, $db);

        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertTrue($result->isPassed());
        $this->assertSame(1, $db->beginTransactionCalls, 'issue+emit+markPassed open ONE outer transaction');
        $this->assertSame(1, $db->commitCalls, 'the winner path commits exactly once');
        $this->assertSame(0, $db->rollBackCalls, 'happy path never rolls back');
    }

    /**
     * HIGH 3 (rollback): when the COURSE_PASSED append fails AFTER issuance returned
     * wasCreated=true, the outer transaction must roll back — undoing the nested cert INSERT —
     * and the ComplianceAuditException propagates (fail-closed). No cert-without-event state
     * can ever commit.
     */
    public function testEvaluateRollsBackIssuanceWhenEmitFails(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->method('logComplianceEvent')
            ->willThrowException(new ComplianceAuditException('chain append failed'));

        $issuance = $this->createMock(IssuanceService::class);
        $issuance->method('issueIfPassedResult')
            ->willReturn(new IssueResult(new Certificate(), true));

        // markPassed must never run when the emit failed.
        $assignmentService = $this->createMock(AssignmentService::class);
        $assignmentService->method('getStatesForCourseAndUsers')->willReturn([]);
        $assignmentService->expects($this->never())->method('markPassed');

        $db = new FakeDbConnection([]);
        $service = $this->makeService($this->makeCourse(true, 80), 90, null, [], $audit, $issuance, null, $assignmentService, $db);

        try {
            $service->evaluate(self::USER, self::COURSE_ID);
            $this->fail('ComplianceAuditException must propagate (fail-closed)');
        } catch (ComplianceAuditException $e) {
            // expected
        }

        $this->assertSame(1, $db->rollBackCalls,
            'a failed COURSE_PASSED emit must roll back the outer transaction (incl. the nested cert INSERT)');
        $this->assertSame(0, $db->commitCalls, 'nothing commits when the emit fails');
    }

    // ---- GitHub #35: a recertification counts only the exams of its own period ------------------

    private const PERIOD_OPENED_AT = 1_800_000_000;

    /**
     * A summary service backed by exam rows [pool_id, score, completed_at] that applies the
     * completedAfter window like the real queries (completed_at >= completedAfter), and records
     * the windows it was asked for.
     *
     * @param list<array{0: int, 1: int, 2: int}> $exams
     * @param list<int|null> $windows filled with every completedAfter it receives
     */
    private function summaryWithExams(array $exams, array $coursePoolIds, array &$windows): CourseSummaryService {
        $summary = $this->createMock(CourseSummaryService::class);
        $summary->method('getCoursePoolIds')->willReturn($coursePoolIds);
        $summary->method('getPoolTitles')->willReturn([]);
        $summary->method('getBestExamScoresByPool')->willReturnCallback(
            static function (string $uid, int $courseId, array $poolIds, ?int $completedAfter = null) use ($exams, &$windows): array {
                $windows[] = $completedAfter;
                $best = [];
                foreach ($exams as [$poolId, $score, $completedAt]) {
                    if (!in_array($poolId, $poolIds, true) || ($completedAfter !== null && $completedAt < $completedAfter)) {
                        continue;
                    }
                    $best[$poolId] = max($best[$poolId] ?? 0, $score);
                }
                return $best;
            }
        );
        $summary->method('getExamScore')->willReturnCallback(
            static function (string $uid, int $courseId, ?int $completedAfter = null) use ($exams, &$windows): ?int {
                $windows[] = $completedAfter;
                $best = null;
                foreach ($exams as [, $score, $completedAt]) {
                    if ($completedAfter === null || $completedAt >= $completedAfter) {
                        $best = max($best ?? 0, $score);
                    }
                }
                return $best;
            }
        );
        return $summary;
    }

    /** An expired certificate plus an open recertification period opened at PERIOD_OPENED_AT. */
    private function recertService(CourseSummaryService $summary, AuditService $audit, IssuanceService $issuance, ?string $poolIds, array $builders): PassCriteriaService {
        $courseMapper = $this->createMock(CourseMapper::class);
        $courseMapper->method('findById')->willReturn($this->makeCourse(true, 75, $poolIds));
        $certMapper = $this->createMock(CertificateMapper::class);
        $certMapper->method('findByUserAndCourse')->willReturn($this->makeCert('vid-last-year', false, self::PERIOD_OPENED_AT - 86400));
        $assignment = $this->createMock(AssignmentService::class);
        $assignment->method('getStatesForCourseAndUsers')->willReturnCallback(
            static fn(int $courseId, array $uids): array => [$uids[0] => ['status' => 'assigned', 'due_date' => null, 'assigned_at' => self::PERIOD_OPENED_AT]]
        );
        return new PassCriteriaService($courseMapper, $summary, $audit, new FakeDbConnection($builders), $issuance,
            $this->createMock(LoggerInterface::class), $certMapper, $assignment, $this->members([]), $this->config());
    }

    public function testRecertificationIgnoresExamsFromBeforeThePeriod(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->never())->method('logComplianceEvent');
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');

        // Both required pools passed last year, nothing since the period opened.
        $windows = [];
        $summary = $this->summaryWithExams([[1, 90, self::PERIOD_OPENED_AT - 400 * 86400], [2, 85, self::PERIOD_OPENED_AT - 399 * 86400]], [1, 2], $windows);
        $service = $this->recertService($summary, $audit, $issuance, json_encode([1, 2]), []);

        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertFalse($result->isPassed(), 'last year\'s exams must not renew the certificate');
        $this->assertSame([self::PERIOD_OPENED_AT], $windows, 'the rule is read from the period start');
        $payload = $result->toArray();
        $this->assertNull($payload['pools'][0]['best_score']);
        $this->assertSame('vid-last-year', $payload['certificate']['verification_id']);
        $this->assertNull($payload['issuance_error']);
    }

    public function testRecertificationWithoutRequiredPoolsIgnoresExamsFromBeforeThePeriod(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->never())->method('logComplianceEvent');
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');

        $windows = [];
        $summary = $this->summaryWithExams([[1, 95, self::PERIOD_OPENED_AT - 1]], [1], $windows);
        $service = $this->recertService($summary, $audit, $issuance, null, []);

        $this->assertFalse($service->evaluate(self::USER, self::COURSE_ID)->isPassed());
        $this->assertSame([self::PERIOD_OPENED_AT], $windows);
    }

    public function testRecertificationIssuesAfterExamsOfThePeriod(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->once())->method('logComplianceEvent');
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->once())->method('issueIfPassedResult')
            ->willReturn(new IssueResult($this->makeCert('vid-this-year', false, null), true));

        // Last year's passes plus this period's exams on both pools (pool 2 only on the second try).
        $windows = [];
        $summary = $this->summaryWithExams([
            [1, 90, self::PERIOD_OPENED_AT - 400 * 86400],
            [2, 85, self::PERIOD_OPENED_AT - 399 * 86400],
            [1, 80, self::PERIOD_OPENED_AT],
            [2, 60, self::PERIOD_OPENED_AT + 3600],
            [2, 76, self::PERIOD_OPENED_AT + 7200],
        ], [1, 2], $windows);
        $service = $this->recertService($summary, $audit, $issuance, json_encode([1, 2]), $this->passingBuilders());

        $result = $service->evaluate(self::USER, self::COURSE_ID);

        $this->assertTrue($result->isPassed());
        $this->assertSame(76, $result->toArray()['score'], 'the lowest best score of this period');
        $this->assertSame('vid-this-year', $result->toArray()['certificate']['verification_id']);
    }

    public function testFindPassedWithoutCertificateIgnoresExamsFromBeforeThePeriod(): void {
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');
        $windows = [];
        $summary = $this->summaryWithExams([[1, 90, self::PERIOD_OPENED_AT - 400 * 86400]], [1], $windows);
        $service = $this->recertService($summary, $this->createMock(AuditService::class), $issuance, json_encode([1]), []);

        $this->assertSame([], $service->findPassedWithoutCertificate(self::COURSE_ID, ['old-pass']),
            'a learner in an open period with only last year\'s pass has not passed this period');
        $this->assertSame([self::PERIOD_OPENED_AT], $windows);
    }

    /** @return array<string, array{string, int, bool}> retention years, age of the exam in days, passed */
    public static function firstCertificationExams(): array {
        return [
            'within the retention period' => ['3', 1000, true],
            'older than the retention period' => ['3', 1200, false],
            'retention switched off' => ['0', 4000, true],
        ];
    }

    // Branch A (no certificate known) counts every counting exam of the retention period: an older
    // one may have earned a certificate that retention has anonymised.
    #[\PHPUnit\Framework\Attributes\DataProvider('firstCertificationExams')]
    public function testFirstCertificationCountsEveryExamOfTheRetentionPeriod(string $years, int $ageDays, bool $passed): void {
        $windows = [];
        $summary = $this->summaryWithExams([[1, 90, time() - $ageDays * 86400]], [1], $windows);
        $courseMapper = $this->createMock(CourseMapper::class);
        $courseMapper->method('findById')->willReturn($this->makeCourse(true, 75, json_encode([1])));
        $certMapper = $this->createMock(CertificateMapper::class);
        $certMapper->method('findByUserAndCourse')->willReturn(null);
        $assignment = $this->createMock(AssignmentService::class);
        $assignment->method('getStatesForCourseAndUsers')->willReturn([]);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->exactly($passed ? 1 : 0))->method('issueIfPassedResult')->willReturn(new IssueResult(new Certificate(), true));
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            static fn (string $app, string $key, mixed $default = ''): string => $key === 'retention_years' ? $years : (string)$default
        );
        $service = new PassCriteriaService($courseMapper, $summary, $this->createMock(AuditService::class),
            new FakeDbConnection($this->passingBuilders()), $issuance,
            $this->createMock(LoggerInterface::class), $certMapper, $assignment, $this->members([]), $config);

        $this->assertSame($passed, $service->evaluate(self::USER, self::COURSE_ID)->isPassed());
    }

    // ---- GitHub #35: the first reminder opens renewal ---------------------------------------

    /** The current certificate of a passed period: owns its slot, not revoked. */
    private function slotCert(int $issuedAt, int $expiresAt, bool $revoked = false, bool $ownsSlot = true): Certificate {
        $cert = new Certificate();
        $cert->setId(41);
        $cert->setVerificationId('vid-current');
        $cert->setRevoked($revoked);
        $cert->setIssuedAt($issuedAt);
        $cert->setExpiresAt($expiresAt);
        $cert->setActiveIdemKey($ownsSlot ? self::USER . ':' . self::COURSE_ID : null);
        return $cert;
    }

    /** Expiry minus 30 calendar days in the server timezone — the first reminder (shipped 30/7). */
    private function windowStart(int $expiresAt): int {
        return (new \DateTimeImmutable('@' . $expiresAt))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->modify('-30 days')
            ->getTimestamp();
    }

    /**
     * A learner holding $cert, with the assignment of the current period already 'passed' — the
     * renewal must not depend on it.
     */
    private function renewalService(Certificate $cert, CourseSummaryService $summary, AuditService $audit, IssuanceService $issuance, array $builders, ?Certificate $previous = null, ?array $state = null): PassCriteriaService {
        $courseMapper = $this->createMock(CourseMapper::class);
        $courseMapper->method('findById')->willReturn($this->makeCourse(true, 75, json_encode([1])));
        $certMapper = $this->createMock(CertificateMapper::class);
        $certMapper->method('findByUserAndCourse')->willReturn($cert);
        $certMapper->method('findNewestTwoByCourseForUsers')->willReturnCallback(
            static fn(int $courseId, array $uids): array => [$uids[0] => $previous !== null ? [$cert, $previous] : [$cert]]
        );
        $state ??= ['status' => 'passed', 'due_date' => null, 'assigned_at' => 1_600_000_000];
        $assignment = $this->createMock(AssignmentService::class);
        $assignment->method('getStatesForCourseAndUsers')->willReturnCallback(
            static fn(int $courseId, array $uids): array => [$uids[0] => $state]
        );
        return new PassCriteriaService($courseMapper, $summary, $audit, new FakeDbConnection($builders), $issuance,
            $this->createMock(LoggerInterface::class), $certMapper, $assignment, $this->members([]), $this->config());
    }

    /**
     * GitHub #75: the cycle a required-document confirmation must fall in is the one the exams
     * count in — none before the renewal window, its opening once it is open.
     */
    public function testConfirmationCycleStartsWithTheRenewalWindow(): void {
        $now = time();
        $summary = $this->createMock(CourseSummaryService::class);
        $audit = $this->createMock(AuditService::class);
        $issuance = $this->createMock(IssuanceService::class);
        $course = $this->makeCourse(true, 75, json_encode([1]));
        $course->setId(self::COURSE_ID);

        $closed = $this->slotCert($now - 300 * 86400, $now + 40 * 86400);
        $this->assertNull($this->renewalService($closed, $summary, $audit, $issuance, [])->confirmationCycleStarts($course, [self::USER])[self::USER]);

        $expires = $now + 10 * 86400;
        $open = $this->slotCert($now - 355 * 86400, $expires);
        $this->assertSame(
            max($now - 355 * 86400 + 1, $this->windowStart($expires)),
            $this->renewalService($open, $summary, $audit, $issuance, [])->confirmationCycleStarts($course, [self::USER])[self::USER]
        );
    }

    /**
     * GitHub #75 (review): after a renewal the new certificate's window is closed again, but the
     * cycle is still the one that issued it. The bound right after issuance equals the bound
     * right before it — a confirmation from before the window must not count again.
     */
    public function testAfterARenewalTheCycleStaysTheWindowThatIssuedIt(): void {
        $now = time();
        $summary = $this->createMock(CourseSummaryService::class);
        $audit = $this->createMock(AuditService::class);
        $issuance = $this->createMock(IssuanceService::class);
        $course = $this->makeCourse(true, 75, json_encode([1]));
        $course->setId(self::COURSE_ID);

        $expires = $now + 10 * 86400;
        $before = $this->slotCert($now - 355 * 86400, $expires);
        $boundBefore = $this->renewalService($before, $summary, $audit, $issuance, [])->confirmationCycleStarts($course, [self::USER])[self::USER];

        // Renewed a day ago: the predecessor released its slot, the successor's window is far off.
        $previous = $this->slotCert($now - 355 * 86400, $expires, false, false);
        $previous->setId(40);
        $renewed = $this->slotCert($now - 86400, $expires + 365 * 86400);
        $boundAfter = $this->renewalService($renewed, $summary, $audit, $issuance, [], $previous)->confirmationCycleStarts($course, [self::USER])[self::USER];

        $this->assertNotNull($boundAfter, 'a renewal keeps a cycle bound');
        $this->assertSame($boundBefore, $boundAfter);
        $this->assertGreaterThan($now - 355 * 86400, $boundAfter, 'a confirmation from the first cycle does not count');
    }

    /** Re-certified in a period opened after expiry: that period is the cycle. */
    public function testAfterARecertificationInAPeriodThePeriodIsTheCycle(): void {
        $now = time();
        $summary = $this->createMock(CourseSummaryService::class);
        $audit = $this->createMock(AuditService::class);
        $issuance = $this->createMock(IssuanceService::class);
        $course = $this->makeCourse(true, 75, json_encode([1]));
        $course->setId(self::COURSE_ID);
        $previous = $this->slotCert($now - 400 * 86400, $now - 35 * 86400, false, false);
        $previous->setId(40);
        $recertified = $this->slotCert($now - 5 * 86400, $now + 360 * 86400);
        $state = ['status' => 'passed', 'due_date' => null, 'assigned_at' => $now - 20 * 86400];

        $this->assertSame(
            $now - 20 * 86400,
            $this->renewalService($recertified, $summary, $audit, $issuance, [], $previous, $state)->confirmationCycleStarts($course, [self::USER])[self::USER]
        );
    }

    /** One certificate query and one assignment query for the whole coverage report. */
    public function testCycleStartsAreReadOnceForAllUsers(): void {
        $now = time();
        $courseMapper = $this->createMock(CourseMapper::class);
        $courseMapper->expects($this->never())->method('findById');
        $certMapper = $this->createMock(CertificateMapper::class);
        $certMapper->expects($this->never())->method('findByUserAndCourse');
        $first = $this->slotCert($now - 300 * 86400, $now + 40 * 86400);
        $certMapper->expects($this->once())->method('findNewestTwoByCourseForUsers')
            ->with(self::COURSE_ID, ['anna', 'ben', 'carl'])
            ->willReturn(['anna' => [$first]]);
        $assignment = $this->createMock(AssignmentService::class);
        $assignment->expects($this->once())->method('getStatesForCourseAndUsers')->willReturn([]);
        $service = new PassCriteriaService($courseMapper, $this->createMock(CourseSummaryService::class), $this->createMock(AuditService::class),
            new FakeDbConnection([]), $this->createMock(IssuanceService::class), $this->createMock(LoggerInterface::class),
            $certMapper, $assignment, $this->members([]), $this->config());
        $course = $this->makeCourse(true, 75, json_encode([1]));
        $course->setId(self::COURSE_ID);

        $this->assertSame(['anna' => null, 'ben' => null, 'carl' => null], $service->confirmationCycleStarts($course, ['anna', 'ben', 'carl']));
    }

    public function testBeforeTheRenewalWindowNothingIsIssued(): void {
        $now = time();
        $cert = $this->slotCert($now - 300 * 86400, $now + 40 * 86400);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->never())->method('logComplianceEvent');
        $windows = [];
        // Passed both before and after the certificate was issued — neither renews yet.
        $summary = $this->summaryWithExams([[1, 95, $now - 301 * 86400], [1, 95, $now - 86400]], [1], $windows);

        $result = $this->renewalService($cert, $summary, $audit, $issuance, $this->passingBuilders())->evaluate(self::USER, self::COURSE_ID);

        $payload = $result->toArray();
        $this->assertNull($payload['renewal_open_since']);
        $this->assertSame($this->windowStart($now + 40 * 86400), $payload['renewal_opens_at']);
        $this->assertSame('vid-current', $payload['certificate']['verification_id']);
    }

    public function testInsideTheRenewalWindowExamsOfTheWindowRenew(): void {
        $now = time();
        $expiresAt = $now + 20 * 86400;
        $cert = $this->slotCert($now - 345 * 86400, $expiresAt);
        $start = $this->windowStart($expiresAt);
        $renewed = $this->slotCert($now, $expiresAt + 365 * 86400);
        $renewed->setVerificationId('vid-renewed');
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->once())->method('issueIfPassedResult')
            ->with(self::USER, self::COURSE_ID, $this->isInstanceOf(PassResult::class), $this->identicalTo($cert))
            ->willReturn(new IssueResult($renewed, true));
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->once())->method('logComplianceEvent')->with(ComplianceEventTypes::COURSE_PASSED);
        $windows = [];
        $summary = $this->summaryWithExams([[1, 80, $start + 3600]], [1], $windows);

        $result = $this->renewalService($cert, $summary, $audit, $issuance, $this->passingBuilders())->evaluate(self::USER, self::COURSE_ID);

        $this->assertTrue($result->isPassed());
        $this->assertSame([$start], $windows, 'the rule is read from the window start');
        $payload = $result->toArray();
        $this->assertSame('vid-renewed', $payload['certificate']['verification_id']);
        $this->assertNull($payload['renewal_open_since'], 'the renewed certificate has its own, later window');
        $this->assertSame($this->windowStart($expiresAt + 365 * 86400), $payload['renewal_opens_at']);
    }

    public function testExamsFromBeforeTheWindowDoNotRenew(): void {
        $now = time();
        $expiresAt = $now + 20 * 86400;
        $start = $this->windowStart($expiresAt);
        $cert = $this->slotCert($now - 345 * 86400, $expiresAt);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->never())->method('logComplianceEvent');
        $windows = [];
        // The exam that earned the certificate, and one a second before the window opened.
        $summary = $this->summaryWithExams([[1, 99, $now - 345 * 86400], [1, 99, $start - 1]], [1], $windows);

        $result = $this->renewalService($cert, $summary, $audit, $issuance, [])->evaluate(self::USER, self::COURSE_ID);

        $this->assertFalse($result->isPassed());
        $this->assertSame([$start], $windows);
        $this->assertSame($start, $result->toArray()['renewal_open_since']);
        $this->assertNull($result->toArray()['renewal_opens_at']);
    }

    // A certificate shorter than the window: issued inside it. Its own exam must still not count.
    public function testTheExamThatEarnedTheCertificateNeverRenewsIt(): void {
        $now = time();
        $issuedAt = $now - 5 * 86400;
        $cert = $this->slotCert($issuedAt, $now + 10 * 86400);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');
        $windows = [];
        $summary = $this->summaryWithExams([[1, 99, $issuedAt]], [1], $windows);

        $result = $this->renewalService($cert, $summary, $this->createMock(AuditService::class), $issuance, [])->evaluate(self::USER, self::COURSE_ID);

        $this->assertFalse($result->isPassed());
        $this->assertSame([$issuedAt + 1], $windows, 'completed_after = issued_at + 1 when the window opened before issuance');
    }

    public function testAfterExpiryBeforeTheCloseJobStillRenews(): void {
        $now = time();
        $expiresAt = $now - 3 * 86400;
        $cert = $this->slotCert($now - 368 * 86400, $expiresAt);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->once())->method('issueIfPassedResult')
            ->with(self::USER, self::COURSE_ID, $this->isInstanceOf(PassResult::class), $this->identicalTo($cert))
            ->willReturn(new IssueResult($this->slotCert($now, $now + 365 * 86400), true));
        $windows = [];
        $summary = $this->summaryWithExams([[1, 90, $now - 3600]], [1], $windows);

        $result = $this->renewalService($cert, $summary, $this->createMock(AuditService::class), $issuance, $this->passingBuilders())->evaluate(self::USER, self::COURSE_ID);

        $this->assertTrue($result->isPassed());
        $this->assertSame([$this->windowStart($expiresAt)], $windows);
    }

    public function testRevokedCertificateIsNeverRenewed(): void {
        $now = time();
        // Even with a slot value left over, a revoked certificate opens no renewal.
        $cert = $this->slotCert($now - 345 * 86400, $now + 20 * 86400, revoked: true);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');
        $windows = [];
        $summary = $this->summaryWithExams([[1, 99, $now - 3600]], [1], $windows);

        $result = $this->renewalService($cert, $summary, $this->createMock(AuditService::class), $issuance, $this->passingBuilders())->evaluate(self::USER, self::COURSE_ID);

        $this->assertNull($result->toArray()['renewal_open_since']);
        $this->assertNull($result->toArray()['renewal_opens_at']);
    }

    // A closed period (slot released) is Branch B's: the renewal branch never takes it.
    public function testClosedPeriodCertificateOpensNoRenewal(): void {
        $now = time();
        $cert = $this->slotCert($now - 345 * 86400, $now + 20 * 86400, ownsSlot: false);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');
        $windows = [];
        $summary = $this->summaryWithExams([[1, 99, $now - 3600]], [1], $windows);

        $result = $this->renewalService($cert, $summary, $this->createMock(AuditService::class), $issuance, $this->passingBuilders())->evaluate(self::USER, self::COURSE_ID);

        $this->assertNull($result->toArray()['renewal_open_since']);
    }

    // ---- Lückencheck B2: required pools passed x/y for the coverage report -------------------

    public function testRequiredPoolProgressCountsPassedPoolsWithoutAnySideEffect(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->never())->method('logComplianceEvent');
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');
        $service = $this->makeService(
            $this->makeCourse(true, 80, json_encode([1, 2, 3])), null, null, [], $audit, $issuance,
            null, null, null, [1 => 90, 2 => 79]
        );

        $this->assertSame(
            ['anna' => ['passed' => 1, 'total' => 3], 'ben' => ['passed' => 1, 'total' => 3]],
            $service->requiredPoolProgress(self::COURSE_ID, ['anna', 'ben', 'anna'])
        );
    }

    public function testRequiredPoolProgressIsZeroOfZeroWithoutRequiredPools(): void {
        $audit = $this->createMock(AuditService::class);
        $withoutPools = $this->makeService($this->makeCourse(true, 80, null), 95, null, [], $audit);
        $this->assertSame(['anna' => ['passed' => 0, 'total' => 0]], $withoutPools->requiredPoolProgress(self::COURSE_ID, ['anna']));

        // Certificates off: the configured pools do not apply.
        $off = $this->makeService($this->makeCourse(false, 80, json_encode([1])), null, null, [], $audit, null, null, null, null, [1 => 90]);
        $this->assertSame(['anna' => ['passed' => 0, 'total' => 0]], $off->requiredPoolProgress(self::COURSE_ID, ['anna']));
    }

    // In an open renewal window only the exams of that window count, as on the completion tab.
    public function testRequiredPoolProgressInTheRenewalWindowCountsOnlyTheNewExams(): void {
        $now = time();
        $cert = $this->slotCert($now - 340 * 86400, $now + 10 * 86400);
        $windows = [];
        $summary = $this->summaryWithExams([[1, 95, $now - 340 * 86400]], [1], $windows);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');
        $service = $this->renewalService($cert, $summary, $this->createMock(AuditService::class), $issuance, []);

        $this->assertSame(['alice' => ['passed' => 0, 'total' => 1]], $service->requiredPoolProgress(self::COURSE_ID, ['alice']));
        $this->assertSame([max($now - 340 * 86400 + 1, $this->windowStart($now + 10 * 86400))], $windows);
    }

    // ---- GitHub #68: exam standings for the progress tab of a course without Leitner ---------

    public function testExamStandingsGiveTheBestScorePerRequiredPoolWithoutAnySideEffect(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->never())->method('logComplianceEvent');
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');
        $service = $this->makeService(
            $this->makeCourse(true, 80, json_encode([1, 2])), null, null, [], $audit, $issuance,
            null, null, null, [1 => 90, 2 => 85]
        );

        $standings = $service->examStandings(self::COURSE_ID, ['anna', 'anna']);

        $this->assertTrue($standings['applicable']);
        $this->assertSame(80, $standings['threshold']);
        $this->assertSame([1, 2], $standings['required_pool_ids']);
        $this->assertSame(['anna'], array_keys($standings['users']));
        $anna = $standings['users']['anna'];
        $this->assertTrue($anna['passed']);
        $this->assertSame(85, $anna['score'], 'the lowest best score over the required pools');
        $this->assertSame([1 => ['best_score' => 90, 'passed' => true], 2 => ['best_score' => 85, 'passed' => true]], $anna['pools']);
        $this->assertFalse($anna['certificate_valid']);
        $this->assertFalse($anna['renewal_open']);
    }

    public function testExamStandingsAreNotApplicableWithoutCertificates(): void {
        $service = $this->makeService($this->makeCourse(false, 80, json_encode([1])), null, null, [], $this->createMock(AuditService::class), null, null, null, null, [1 => 90]);
        $standings = $service->examStandings(self::COURSE_ID, ['anna']);
        $this->assertFalse($standings['applicable']);
        $this->assertSame([], $standings['users']);
    }

    // In an open renewal window only the new exams count, and the window is reported as open.
    public function testExamStandingsInTheRenewalWindowAreNotPassedUntilRenewed(): void {
        $now = time();
        $cert = $this->slotCert($now - 340 * 86400, $now + 10 * 86400);
        $windows = [];
        $summary = $this->summaryWithExams([[1, 95, $now - 340 * 86400]], [1], $windows);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');
        $service = $this->renewalService($cert, $summary, $this->createMock(AuditService::class), $issuance, []);

        $alice = $service->examStandings(self::COURSE_ID, ['alice'])['users']['alice'];
        $this->assertFalse($alice['passed']);
        $this->assertTrue($alice['renewal_open']);
        $this->assertTrue($alice['certificate_valid']);
        $this->assertFalse($alice['certificate_expired']);
    }
    // ---- GitHub #84 / #87: the cycle an instructor opened --------------------------------

    /** @param array<string, array{status: string, due_date: int|null, assigned_at: int, reopen_reason: string|null}> $states */
    private function cycleService(?Certificate $cert, array $states, CourseSummaryService $summary, IssuanceService $issuance, array $builders = []): PassCriteriaService {
        $courseMapper = $this->createMock(CourseMapper::class);
        $courseMapper->method('findById')->willReturn($this->makeCourse(true, 75, null));
        $certMapper = $this->createMock(CertificateMapper::class);
        $certMapper->method('findByUserAndCourse')->willReturn($cert);
        $assignment = $this->createMock(AssignmentService::class);
        $assignment->method('getStatesForCourseAndUsers')->willReturnCallback(
            static fn(int $courseId, array $uids): array => array_intersect_key($states, array_flip($uids))
        );
        return new PassCriteriaService($courseMapper, $summary, $this->createMock(AuditService::class), new FakeDbConnection($builders), $issuance,
            $this->createMock(LoggerInterface::class), $certMapper, $assignment, $this->members([]), $this->config());
    }

    /**
     * GitHub #84: after a revoke and the instructor's new cycle the old pass does not reissue, and
     * the learner is told a new cycle is open instead of "revoked, contact your instructor".
     */
    public function testAfterARevokeTheNewCycleIgnoresTheOldPassAndSaysSo(): void {
        $revoked = $this->makeCert('vid-revoked', true, null);
        $issuance = $this->createMock(IssuanceService::class);
        $issuance->expects($this->never())->method('issueIfPassedResult');
        $windows = [];
        $summary = $this->summaryWithExams([[1, 95, self::PERIOD_OPENED_AT - 86400]], [1], $windows);
        $states = [self::USER => ['status' => 'assigned', 'due_date' => null, 'assigned_at' => self::PERIOD_OPENED_AT, 'reopen_reason' => 'revoked']];

        $payload = $this->cycleService($revoked, $states, $summary, $issuance)->evaluate(self::USER, self::COURSE_ID)->toArray();

        $this->assertFalse($payload['passed']);
        $this->assertSame(['reason' => 'revoked', 'since' => self::PERIOD_OPENED_AT], $payload['new_cycle']);
        $this->assertTrue($payload['certificate']['revoked']);
    }

    public function testWithoutANewCycleThereIsNone(): void {
        $windows = [];
        $payload = $this->cycleService($this->makeCert('vid-revoked', true, null), [], $this->summaryWithExams([], [1], $windows), $this->createMock(IssuanceService::class))
            ->evaluate(self::USER, self::COURSE_ID)->toArray();
        $this->assertNull($payload['new_cycle']);
    }

    /**
     * Review C9 (#87): a new cycle for used-up attempts of a learner without a certificate
     * (Branch A) was never reported as new_cycle — the learner got the notification, but the
     * completion tab said nothing. Display only: the old exams still count in Branch A.
     */
    public function testANewCycleIsShownAlsoWithoutACertificate(): void {
        $windows = [];
        $states = [self::USER => ['status' => 'assigned', 'due_date' => null, 'assigned_at' => self::PERIOD_OPENED_AT, 'reopen_reason' => 'attempts']];
        $payload = $this->cycleService(null, $states, $this->summaryWithExams([], [1], $windows), $this->createMock(IssuanceService::class))
            ->evaluate(self::USER, self::COURSE_ID)->toArray();
        $this->assertSame(['reason' => 'attempts', 'since' => self::PERIOD_OPENED_AT], $payload['new_cycle']);
        $this->assertNotSame([], $windows);
        $this->assertNotContains(self::PERIOD_OPENED_AT, $windows, 'Branch A keeps counting the exams from before the new cycle');

        $closed = [self::USER => ['status' => 'passed', 'due_date' => null, 'assigned_at' => self::PERIOD_OPENED_AT, 'reopen_reason' => 'attempts']];
        $windows = [];
        $payload = $this->cycleService(null, $closed, $this->summaryWithExams([], [1], $windows), $this->createMock(IssuanceService::class))
            ->evaluate(self::USER, self::COURSE_ID)->toArray();
        $this->assertNull($payload['new_cycle'], 'a period that is no longer open is no open cycle');
    }

    /** GitHub #87: attempts count from the open period on — also for a learner without any certificate. */
    public function testAttemptsCountFromTheOpenPeriodAlsoWithoutACertificate(): void {
        $windows = [];
        $summary = $this->summaryWithExams([], [1], $windows);
        $states = [self::USER => ['status' => 'assigned', 'due_date' => null, 'assigned_at' => self::PERIOD_OPENED_AT, 'reopen_reason' => 'attempts']];
        $this->assertSame(self::PERIOD_OPENED_AT, $this->cycleService(null, $states, $summary, $this->createMock(IssuanceService::class))->attemptCycleStart(self::USER, self::COURSE_ID));
        $this->assertNull($this->cycleService(null, [], $summary, $this->createMock(IssuanceService::class))->attemptCycleStart(self::USER, self::COURSE_ID), 'no cycle yet: every attempt counts');
    }

    /** GitHub #84: only a cycle opened after a revoke asks for the documents again in every course. */
    public function testRevokeCycleStartsOnlyForCyclesOpenedAfterARevoke(): void {
        $windows = [];
        $states = [
            'anna' => ['status' => 'passed', 'due_date' => null, 'assigned_at' => 100, 'reopen_reason' => 'revoked'],
            'ben' => ['status' => 'assigned', 'due_date' => null, 'assigned_at' => 200, 'reopen_reason' => 'attempts'],
            'cleo' => ['status' => 'assigned', 'due_date' => null, 'assigned_at' => 300, 'reopen_reason' => null],
        ];
        $service = $this->cycleService(null, $states, $this->summaryWithExams([], [1], $windows), $this->createMock(IssuanceService::class));
        $this->assertSame(['anna' => 100], $service->revokeCycleStarts(self::COURSE_ID, ['anna', 'ben', 'cleo']),
            'still after the new certificate was issued in it (the period is then passed)');
    }
}
