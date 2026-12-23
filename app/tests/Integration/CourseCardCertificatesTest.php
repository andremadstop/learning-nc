<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Service\CertificateReportService;
use OCA\Learning\Service\CourseService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * The course card's "valid certificate: 2 of 6" against real persistence on both engines. It counts
 * in two queries what the coverage report lists person by person, so the two must never disagree.
 */
final class CourseCardCertificatesTest extends TestCase {
    private const OWNER = 'card-cert-owner';
    private const CO = 'card-cert-co';

    private IDBConnection $db;
    /** @var list<int> */
    private array $courseIds = [];

    protected function setUp(): void {
        $this->db = Server::get(IDBConnection::class);
    }

    protected function tearDown(): void {
        foreach (['learning_certificates' => 'course_id', 'learning_course_members' => 'course_id', 'learning_courses' => 'id'] as $table => $column) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter($this->courseIds, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
        }
    }

    private function course(bool $certifying): int {
        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_courses')->values([
            'title' => $qb->createNamedParameter('Card course'),
            'instructor_id' => $qb->createNamedParameter(self::OWNER),
            'status' => $qb->createNamedParameter('active'),
            'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
            'updated_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
            'cert_enabled' => $qb->createNamedParameter($certifying, IQueryBuilder::PARAM_BOOL),
        ])->executeStatement();
        return $this->courseIds[] = $qb->getLastInsertId();
    }

    private function member(int $courseId, string $userId, string $role = 'student'): void {
        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_course_members')->values([
            'course_id' => $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT),
            'user_id' => $qb->createNamedParameter($userId),
            'role' => $qb->createNamedParameter($role),
            'enrolled_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
        ])->executeStatement();
    }

    private function certificate(int $courseId, string $userId, int $issuedAt, ?int $expiresAt, bool $revoked = false): void {
        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_certificates')->values([
            'verification_id' => $qb->createNamedParameter(substr(bin2hex(random_bytes(18)), 0, 36)),
            'user_id' => $qb->createNamedParameter($userId),
            'course_id' => $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT),
            'key_id' => $qb->createNamedParameter('card-cert-key'),
            'credential_json' => $qb->createNamedParameter('{}'),
            'revoked' => $qb->createNamedParameter($revoked, IQueryBuilder::PARAM_BOOL),
            'issued_at' => $qb->createNamedParameter($issuedAt, IQueryBuilder::PARAM_INT),
            'expires_at' => $qb->createNamedParameter($expiresAt, $expiresAt === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
        ])->executeStatement();
    }

    /** @return array<string, mixed> */
    private function card(string $userId, string $list, int $courseId): array {
        foreach (Server::get(CourseService::class)->findAll($userId)[$list] as $course) {
            if ((int)$course['id'] === $courseId) {
                return $course;
            }
        }
        $this->fail("course $courseId is not in the list");
    }

    public function testTheCardCountsWhatTheCoverageReportLists(): void {
        $now = time();
        $day = 86400;
        $id = $this->course(true);
        $this->member($id, self::OWNER);
        $this->member($id, self::CO, 'instructor');
        foreach (['never', 'soon', 'renewed', 'expired', 'revoked', 'none'] as $learner) {
            $this->member($id, 'card-cert-' . $learner);
        }
        // an account name of digits only
        $this->member($id, '4711');
        $this->certificate($id, '4711', $now - $day, null);
        $this->certificate($id, 'card-cert-never', $now - $day, null);
        // still valid, renewal already open; a certificate of another course does not count here
        $this->certificate($id, 'card-cert-soon', $now - 364 * $day, $now + $day);
        $this->certificate($this->course(true), 'card-cert-none', $now - $day, null);
        $this->certificate($id, 'card-cert-renewed', $now - 400 * $day, $now - 35 * $day);
        $this->certificate($id, 'card-cert-renewed', $now - $day, $now + 364 * $day);
        // the newest one decides, although an older one would never expire
        $this->certificate($id, 'card-cert-expired', $now - 500 * $day, null);
        $this->certificate($id, 'card-cert-expired', $now - 400 * $day, $now - 35 * $day);
        $this->certificate($id, 'card-cert-revoked', $now - $day, null, true);
        // neither the owner, nor a colleague, nor someone who left the course
        foreach ([self::OWNER, self::CO, 'card-cert-left'] as $other) {
            $this->certificate($id, $other, $now - $day, null);
        }

        $own = $this->card(self::OWNER, 'own', $id);
        $this->assertSame([4, 7], [$own['certified_count'], $own['learner_count']]);

        $rows = Server::get(CertificateReportService::class)->getCoverageReport($id, self::OWNER, null)['rows'];
        $valid = array_filter($rows, static fn (array $row): bool => in_array($row['status'], ['current', 'renewal_open'], true));
        $this->assertSame([count($valid), count($rows)], [$own['certified_count'], $own['learner_count']]);

        $this->assertContains('renewal_open', array_column($rows, 'status'));

        $co = $this->card(self::CO, 'enrolled', $id);
        $this->assertSame([4, 7], [$co['certified_count'], $co['learner_count']], 'a co-instructor sees the same figures');
        $learner = $this->card('card-cert-never', 'enrolled', $id);
        $this->assertArrayNotHasKey('certified_count', $learner, 'learners do not see how others are doing');
        $this->assertArrayNotHasKey('learner_count', $learner);
    }

    public function testACourseWithoutCertificationHasNoFigures(): void {
        $id = $this->course(false);
        $this->member($id, 'card-cert-none');
        $this->assertArrayNotHasKey('certified_count', $this->card(self::OWNER, 'own', $id));
    }
}
