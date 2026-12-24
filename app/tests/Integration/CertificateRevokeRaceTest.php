<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Db\Certificate;
use OCA\Learning\Db\CertificateMapper;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\CertificateRevocationService;
use OCA\Learning\Service\CertificationCycleService;
use OCA\Learning\Service\ComplianceAuditException;
use OCA\Learning\Service\ComplianceEventTypes;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Two instructors (or an instructor and occ) withdraw the same certificate at the same moment: one
 * revocation, the first date, one CERT_REVOKED event, one notification. Which call is the first is
 * decided by the database, not by the certificate each of them read before.
 * Runs on PostgreSQL and MariaDB (scripts/nc-integration.sh, ENGINE=pgsql|mysql).
 */
final class CertificateRevokeRaceTest extends TestCase {
    private const LEARNER = 'p2e-revoke-learner';
    private const WORKERS = 8;
    private const FIRST = 1_700_000_000;

    private IDBConnection $db;
    private CertificateMapper $certificates;
    private int $courseId = 0;
    private string $vid = '';

    protected function setUp(): void {
        $this->db = Server::get(IDBConnection::class);
        $this->certificates = Server::get(CertificateMapper::class);
        $now = time();
        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_courses')->values([
            'title' => $qb->createNamedParameter('Revoke race course'),
            'instructor_id' => $qb->createNamedParameter('p2e-revoke-teacher'),
            'status' => $qb->createNamedParameter('active'),
            'created_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            'updated_at' => $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT),
        ])->executeStatement();
        $this->courseId = $qb->getLastInsertId();

        $hex = bin2hex(random_bytes(16));
        $this->vid = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-8' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
        $certificate = new Certificate();
        $certificate->setVerificationId($this->vid);
        $certificate->setUserId(self::LEARNER);
        $certificate->setCourseId($this->courseId);
        $certificate->setKeyId('p2e-key');
        $certificate->setCredentialJson('h.p.s');
        $certificate->setRevoked(false);
        $certificate->setIssuedAt(self::FIRST - 86400);
        $certificate->setActiveIdemKey(self::LEARNER . ':' . $this->courseId);
        $this->certificates->insert($certificate);
    }

    protected function tearDown(): void {
        // The audit events stay: the chain must not lose rows.
        foreach (['learning_certificates' => ['verification_id', $this->vid], 'notifications' => ['object_id', $this->vid], 'learning_courses' => ['id', $this->courseId]] as $table => [$column, $value]) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($value)))->executeStatement();
        }
    }

    public function testTheSecondOfTwoCallsThatBothReadTheOpenCertificateChangesNothing(): void {
        $readByA = $this->certificates->findByVerificationId($this->vid);
        $readByB = $this->certificates->findByVerificationId($this->vid);
        $cycles = $this->createMock(CertificationCycleService::class);
        $cycles->expects($this->once())->method('notifyRevoked');

        $this->assertTrue($this->service(self::FIRST, $cycles)->revoke($readByA, 'p2e-a'));
        $this->assertFalse($this->service(self::FIRST + 60, $cycles)->revoke($readByB, 'p2e-b'), 'the second call did not withdraw it');

        $stored = $this->certificates->findByVerificationId($this->vid);
        $this->assertTrue((bool)$stored->getRevoked());
        $this->assertSame(self::FIRST, $stored->getRevokedAt(), 'the first date stays');
        $this->assertNull($stored->getActiveIdemKey(), 'the slot is free for a new certificate');
        $this->assertSame(['p2e-a'], $this->revokedEventActors());
    }

    public function testAFailedAuditEventLeavesTheCertificateOpenForTheNextCall(): void {
        $audit = $this->createMock(AuditService::class);
        $audit->method('logComplianceEvent')->willThrowException(new ComplianceAuditException('chain append failed'));
        $cycles = $this->createMock(CertificationCycleService::class);
        $cycles->expects($this->once())->method('notifyRevoked');
        $certificate = $this->certificates->findByVerificationId($this->vid);

        try {
            $this->service(self::FIRST, $cycles, $audit)->revoke($certificate, 'p2e-a');
            $this->fail('the audit failure must reach the caller');
        } catch (ComplianceAuditException $e) {
            // expected
        }
        $stored = $this->certificates->findByVerificationId($this->vid);
        $this->assertFalse((bool)$stored->getRevoked());
        $this->assertNull($stored->getRevokedAt());
        $this->assertNotNull($stored->getActiveIdemKey());

        $this->assertTrue($this->service(self::FIRST + 60, $cycles)->revoke($certificate, 'p2e-b'));
        $this->assertSame(self::FIRST + 60, $this->certificates->findByVerificationId($this->vid)->getRevokedAt());
        $this->assertSame(['p2e-b'], $this->revokedEventActors());
    }

    public function testParallelRevokesOnTheirOwnConnectionsWithdrawItOnce(): void {
        $outcomes = $this->runWorkers();
        $seen = 'outcomes: ' . implode(', ', $outcomes);

        $this->assertCount(1, $this->revokedEventActors(), "one CERT_REVOKED event ({$seen})");
        $this->assertCount(1, array_keys($outcomes, 'FIRST', true), $seen);
        $this->assertCount(self::WORKERS - 1, array_keys($outcomes, 'REPEAT', true), $seen);
        $this->assertTrue((bool)$this->certificates->findByVerificationId($this->vid)->getRevoked());

        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))->from('notifications')
            ->where($qb->expr()->eq('app', $qb->createNamedParameter('learning')))
            ->andWhere($qb->expr()->eq('object_id', $qb->createNamedParameter($this->vid)));
        $result = $qb->executeQuery();
        $notifications = (int)$result->fetchOne();
        $result->closeCursor();
        $this->assertSame(1, $notifications, 'the learner is told once');
    }

    private function service(int $now, CertificationCycleService $cycles, ?AuditService $audit = null): CertificateRevocationService {
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn($now);
        return new CertificateRevocationService($this->certificates, $audit ?? Server::get(AuditService::class), $this->db, $time, $cycles);
    }

    /** @return list<string> the actor of every CERT_REVOKED event of this certificate */
    private function revokedEventActors(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id', 'context_json')->from('learning_audit_events')
            ->where($qb->expr()->eq('event_key', $qb->createNamedParameter(ComplianceEventTypes::CERT_REVOKED)))
            ->orderBy('id', 'ASC');
        $result = $qb->executeQuery();
        $actors = [];
        while (($row = $result->fetch()) !== false) {
            $context = json_decode((string)$row['context_json'], true);
            if (($context['verification_id'] ?? null) === $this->vid) {
                $actors[] = (string)$row['user_id'];
            }
        }
        $result->closeCursor();
        return $actors;
    }

    /**
     * WORKERS processes, each with its own connection; every one has read the open certificate
     * before the first may write (READY). Worker 0 takes the occ command, the others the service.
     *
     * @return list<string> one result line per worker
     */
    private function runWorkers(): array {
        $procs = [];
        $pipes = [];
        try {
            for ($i = 0; $i < self::WORKERS; $i++) {
                $cmd = [PHP_BINARY, __DIR__ . '/Support/cert_revoke_worker.php', $this->vid, $i === 0 ? 'occ' : 'service', "p2e-worker-{$i}"];
                $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p);
                $this->assertIsResource($proc, "worker {$i} did not start");
                $procs[$i] = $proc;
                $pipes[$i] = $p;
            }
            foreach ($pipes as $i => $p) {
                $line = trim((string)fgets($p[1]));
                if ($line !== 'READY') {
                    $this->fail("worker {$i}: {$line} " . stream_get_contents($p[2]));
                }
            }
            foreach ($pipes as $p) {
                fwrite($p[0], "GO\n");
            }
            foreach ($pipes as $p) {
                fclose($p[0]);
            }
            $outcomes = [];
            foreach ($pipes as $i => $p) {
                $out = trim((string)stream_get_contents($p[1]));
                $err = trim((string)stream_get_contents($p[2]));
                fclose($p[1]);
                fclose($p[2]);
                $code = proc_close($procs[$i]);
                unset($procs[$i]);
                $this->assertSame(0, $code, "worker {$i} exit {$code}: {$out} {$err}");
                $outcomes[] = $out;
            }
            return $outcomes;
        } finally {
            foreach ($procs as $proc) {
                proc_terminate($proc);
            }
        }
    }
}
