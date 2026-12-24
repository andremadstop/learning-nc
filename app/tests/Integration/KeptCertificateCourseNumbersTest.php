<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Repair\ReserveCertificateCourseIds;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * A certificate kept over an uninstall names a course number the new course table has not given
 * out yet. After the repair step no later course gets that number. The whole path (uninstall,
 * reinstall) runs in scripts/lifecycle-probe.sh, scenario "reinstall".
 * Runs on PostgreSQL and MariaDB (scripts/nc-integration.sh, ENGINE=pgsql|mysql).
 */
final class KeptCertificateCourseNumbersTest extends TestCase {
    private const LEARNER = 'p2e-kept-learner';

    private IDBConnection $db;

    protected function setUp(): void {
        $this->db = Server::get(IDBConnection::class);
    }

    protected function tearDown(): void {
        foreach (['learning_certificates' => 'user_id', 'learning_courses' => 'instructor_id'] as $table => $column) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter(self::LEARNER)))->executeStatement();
        }
    }

    public function testNoLaterCourseGetsTheNumberOfAKeptCertificate(): void {
        $kept = $this->createCourse() + 2;
        $this->keepCertificate($kept);
        $coursesBefore = $this->countCourses();

        $this->runStep();

        $this->assertSame($coursesBefore, $this->countCourses(), 'the step leaves no course behind');
        $this->assertSame($kept + 1, $this->createCourse());
        $this->runStep();
        $this->assertSame($kept + 2, $this->createCourse(), 'a second run changes nothing');
    }

    public function testTheStepNeverGivesTheNumberOfADeletedCourseOutAgain(): void {
        $low = $this->createCourse();
        $this->createCourse();
        $deleted = $this->createCourse();
        $this->deleteCourse($deleted);
        $this->keepCertificate($low);

        $this->runStep();
        $last = $this->createCourse();
        $this->assertSame($deleted + 1, $last);

        // also when the deleted course is the one the newest certificate names
        $this->deleteCourse($last);
        $this->keepCertificate($last);
        $this->runStep();
        $this->assertSame($last + 1, $this->createCourse());
    }

    private function runStep(): void {
        Server::get(ReserveCertificateCourseIds::class)->run($this->createMock(IOutput::class));
    }

    private function createCourse(): int {
        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_courses')->values([
            'title' => $qb->createNamedParameter('Kept certificate course'),
            'instructor_id' => $qb->createNamedParameter(self::LEARNER),
            'status' => $qb->createNamedParameter('active'),
            'created_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
            'updated_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
        ])->executeStatement();
        return $qb->getLastInsertId();
    }

    private function deleteCourse(int $id): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete('learning_courses')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
    }

    private function countCourses(): int {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select($qb->func()->count('*', 'n'))->from('learning_courses')->executeQuery();
        $n = (int)$result->fetchOne();
        $result->closeCursor();
        return $n;
    }

    /** A withdrawn certificate: it counts nowhere, but its number is still taken. */
    private function keepCertificate(int $courseId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_certificates')->values([
            'verification_id' => $qb->createNamedParameter(bin2hex(random_bytes(18))),
            'user_id' => $qb->createNamedParameter(self::LEARNER),
            'course_id' => $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT),
            'key_id' => $qb->createNamedParameter('p2e-key'),
            'credential_json' => $qb->createNamedParameter('h.p.s'),
            'revoked' => $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL),
            'issued_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
        ])->executeStatement();
    }
}
