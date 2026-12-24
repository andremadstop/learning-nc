<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\Certificate;
use OCA\Learning\Db\CertificateMapper;
use OCA\Learning\Service\RetentionService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

/**
 * Phase 164 (DSGVO-03) — RetentionService crypto-erasure correctness.
 *
 * Expected-RED: all tests in this file FAIL/ERROR against the no-op skeleton (impl in 164-07).
 */
#[AllowMockObjectsWithoutExpectations]
class RetentionServiceTest extends TestCase {

    /**
     * DSGVO-03 erasure + audit-chain integrity invariant.
     *
     * A cert older than the retention window must be:
     *   (1a) user_id   → null        (pseudonymization)
     *   (1b) credential_json → ''    (crypto-erasure; breaks sig verifiability — accepted;
     *                                 the public verify route reads anonymized_at IS NOT NULL
     *                                 as the "data erased" terminal state)
     *   (1c) anonymized_at → non-null (tombstone set by RetentionService; 164-07 must also
     *                                 add getAnonymizedAt() / setAnonymizedAt() to Certificate.php)
     *
     * Linked learning_audit_events rows:
     *   (2) user_id → null   (via IDBConnection::getQueryBuilder() direct UPDATE)
     *   chain_hash MUST NOT change — the hash function does NOT include user_id,
     *   so nulling user_id is chain-immutable by construction (verified at integration level).
     *
     * Clock: ITimeFactory pinned to a fixed "now" so the retention-years window is deterministic.
     *
     * RED mechanism: RetentionService::anonymizeExpired() throws LogicException('164-07')
     *   on the first call → test ERRORS → RED.
     * GREEN trigger (164-07): method implemented; all (1a/1b/1c) assertions pass.
     */
    public function testAnonymizeKeepsChain(): void {
        $now           = 1750000000;
        $retentionYears = 3;
        // 4 years ago — past the 3-year retention window (ConfigDefaults::RETENTION_YEARS_DEFAULT)
        $issuedAt = $now - ($retentionYears + 1) * 365 * 86400;

        // Cert with PII-bearing credential_json and live user_id (not yet anonymized)
        $cert = new Certificate();
        $cert->setId(99);
        $cert->setUserId('alice');
        $cert->setCredentialJson('eyJhbGciOiJFZERTQSJ9.{"sub":"alice","name":"Alice Musterfrau"}.sig');
        $cert->setIssuedAt($issuedAt);
        $cert->setExpiresAt($issuedAt + 365 * 86400); // long expired
        // anonymized_at: Certificate entity gains this property in 164-07 (migration col exists).

        /** @var Certificate|null $updatedCert captured by mapper mock */
        $updatedCert = null;
        $certMapper  = $this->createMock(CertificateMapper::class);
        // 164-07 harness: the retention sweep reads its candidates via findAnonymizableBefore
        // (anonymized_at IS NULL AND active_idem_key IS NULL AND issued_at < cutoff).
        $certMapper->method('findAnonymizableBefore')->willReturn([$cert]);
        $certMapper->method('update')
            ->willReturnCallback(static function (Certificate $c) use (&$updatedCert): Certificate {
                $updatedCert = $c;
                return $c;
            });

        $fakeDb       = new FakeDbConnection();

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')
            ->willReturn((string) $retentionYears);

        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn($now);

        $logger = $this->createMock(LoggerInterface::class);

        $service = new RetentionService($certMapper, $fakeDb, $config, $time, $logger);

        // RED: anonymizeExpired() throws LogicException('164-07') → test ERRORS → RED.
        // GREEN (164-07): the method is implemented; assertions below then hold.
        $service->anonymizeExpired();

        // (1a) user_id nulled (pseudonymization)
        $this->assertNotNull($updatedCert,
            'DSGVO-03: anonymizeExpired() must call certMapper->update()');
        $this->assertNull($updatedCert->getUserId(),
            'DSGVO-03: user_id must be null after erasure');

        // (1b) credential_json scrubbed (crypto-erasure; removes PII from signed JWT)
        $this->assertEmpty($updatedCert->getCredentialJson(),
            'DSGVO-03: credential_json must be empty string after crypto-erasure');

        // (1c) anonymized_at tombstone (entity property added in 164-06; column since 164-01)
        $this->assertSame($now, $updatedCert->getAnonymizedAt(),
            'DSGVO-03: anonymized_at must be the erasure timestamp (tombstone)');

        // (2) Audit chain integrity: RetentionService must UPDATE learning_audit_events
        //   with SET user_id = NULL but MUST NOT touch chain_hash.
        //   FakeDbConnection::issuedBuilders[] captures every getQueryBuilder() call;
        //   FakeQueryBuilder::setCalls is keyed by field name.
        //   → asserting chain_hash absent from any UPDATE SET clause locks the
        //     "chain-immutable-by-construction" invariant at unit-test level.
        //   GREEN (164-07): impl calls $db->getQueryBuilder()->update(...)
        //     ->set('user_id', null)->where(...)—without set('chain_hash', ...).
        $auditUpdate = null;
        foreach ($fakeDb->issuedBuilders as $issuedQb) {
            if ($issuedQb->operation === 'update') {
                $auditUpdate = $issuedQb;
                break;
            }
        }
        $this->assertNotNull($auditUpdate,
            'DSGVO-03: RetentionService must issue an UPDATE via IDBConnection to null audit user_id');
        $this->assertArrayHasKey('user_id', $auditUpdate->setCalls,
            'DSGVO-03: user_id must appear in audit UPDATE SET clause');
        $this->assertArrayNotHasKey('chain_hash', $auditUpdate->setCalls,
            'DSGVO-03: chain_hash must NOT appear in audit UPDATE — chain-immutability by construction');
    }

    /**
     * occ learning:notices:verify reads the same cutoff the retention job uses: calendar-exact
     * retention_years back from now, none when retention is disabled.
     */
    public function testTheCutoffIsTheRetentionJobsOwn(): void {
        $now = 1750000000;
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn($now);
        $service = function (string $years) use ($time): RetentionService {
            $config = $this->createMock(IConfig::class);
            $config->method('getAppValue')->willReturn($years);
            return new RetentionService($this->createMock(CertificateMapper::class), new FakeDbConnection(), $config, $time, $this->createMock(LoggerInterface::class));
        };
        $expected = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->modify('-3 years')->getTimestamp();
        $this->assertSame($expected, $service('3')->cutoff());
        $this->assertNull($service('0')->cutoff());
    }

    /**
     * GitHub #86: when a learner opened a required document follows the retention window: rows
     * older than the cutoff are deleted (no evidence, so not pseudonymised).
     */
    public function testOpensOfRequiredDocumentsAgeOut(): void {
        $now = 1750000000;
        $certMapper = $this->createMock(CertificateMapper::class);
        $certMapper->method('findAnonymizableBefore')->willReturn([]);
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturn('3');
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn($now);
        $fakeDb = new FakeDbConnection();

        (new RetentionService($certMapper, $fakeDb, $config, $time, $this->createMock(LoggerInterface::class)))->anonymizeExpired();

        $cutoff = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->modify('-3 years')->getTimestamp();
        $deletes = array_values(array_filter($fakeDb->issuedBuilders, static fn($qb): bool => $qb->operation === 'delete' && $qb->table === 'learning_doc_opens'));
        $this->assertCount(1, $deletes, 'the opens are deleted');
        $this->assertSame(['type' => 'lt', 'left' => 'opened_at', 'right' => ['value' => $cutoff, 'type' => \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT]], $deletes[0]->whereCalls[0]);
    }

    /**
     * Notices: a ledger row whose period ended before the cutoff is deleted, then that person's
     * deadline rows and reminder slots of that notice from before the cutoff. A row whose delete
     * hits nothing (the person was assigned again meanwhile, left_at is null) keeps everything.
     */
    public function testAgedNoticeRowsAgeOutButNotAfterAReassignment(): void {
        $now = 1750000000;
        $certMapper = $this->createMock(CertificateMapper::class);
        $certMapper->method('findAnonymizableBefore')->willReturn([]);
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturn('3');
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn($now);
        $select = new \OCA\Learning\Tests\Support\FakeQueryBuilder(\OCA\Learning\Tests\Support\FakeResult::fromFetchAll([
            ['id' => 7, 'course_id' => 42, 'user_id' => 'lea'],
            ['id' => 8, 'course_id' => 42, 'user_id' => 'max'],
        ]));
        $fakeDb = new FakeDbConnection([
            new \OCA\Learning\Tests\Support\FakeQueryBuilder(),
            new \OCA\Learning\Tests\Support\FakeQueryBuilder(),
            new \OCA\Learning\Tests\Support\FakeQueryBuilder(),
            $select,
            new \OCA\Learning\Tests\Support\FakeQueryBuilder(null, 1), // lea: ledger row deleted
            new \OCA\Learning\Tests\Support\FakeQueryBuilder(),
            new \OCA\Learning\Tests\Support\FakeQueryBuilder(),
            new \OCA\Learning\Tests\Support\FakeQueryBuilder(),
            new \OCA\Learning\Tests\Support\FakeQueryBuilder(null, 0), // max: assigned again, nothing deleted
        ]);

        (new RetentionService($certMapper, $fakeDb, $config, $time, $this->createMock(LoggerInterface::class)))->anonymizeExpired();

        $cutoff = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->modify('-3 years')->getTimestamp();
        $this->assertSame('learning_notice_assign', $select->from['table']);
        $this->assertSame(['type' => 'isNotNull', 'field' => 'left_at'], $select->whereCalls[0]);
        $this->assertSame($cutoff, $select->andWhereCalls[0]['right']['value']);

        $notice = array_values(array_filter($fakeDb->issuedBuilders, static fn ($qb): bool => $qb->operation === 'delete' && str_starts_with((string)$qb->table, 'learning_notice')));
        $this->assertSame(
            ['learning_notice_assign', 'learning_notice_reminders', 'learning_notice_dues', 'learning_notice_periods', 'learning_notice_assign'],
            array_map(static fn ($qb) => $qb->table, $notice),
            'max was assigned again: no rounds or reminders of his are deleted',
        );
        // the ledger delete re-checks that the period is still closed
        $this->assertSame(7, $notice[0]->whereCalls[0]['right']['value']);
        $this->assertSame('isNotNull', $notice[0]->andWhereCalls[0]['type']);
        // the rounds and reminders are those of that person in that notice, before the cutoff
        $this->assertSame([42, 'lea', $cutoff], array_map(static fn ($p) => $p['value'], $notice[2]->namedParameters));
        $this->assertSame('created_at', $notice[2]->andWhereCalls[1]['left']);
        $this->assertSame('sent_at', $notice[1]->andWhereCalls[1]['left']);
    }

    /**
     * Codex review: the ledger row is deleted, then the delete of that person's reminders fails.
     * Both run in one transaction that is rolled back, so the ledger row survives and the next
     * run finds the person again; the failure is only logged.
     */
    public function testAFailedNoticeCleanupKeepsTheLedgerRowForTheNextRun(): void {
        $certMapper = $this->createMock(CertificateMapper::class);
        $certMapper->method('findAnonymizableBefore')->willReturn([]);
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturn('3');
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(1750000000);
        $failing = new class extends \OCA\Learning\Tests\Support\FakeQueryBuilder {
            public function executeStatement(): int {
                throw new \RuntimeException('connection lost');
            }
        };
        $fakeDb = new FakeDbConnection([
            new \OCA\Learning\Tests\Support\FakeQueryBuilder(),
            new \OCA\Learning\Tests\Support\FakeQueryBuilder(),
            new \OCA\Learning\Tests\Support\FakeQueryBuilder(),
            new \OCA\Learning\Tests\Support\FakeQueryBuilder(\OCA\Learning\Tests\Support\FakeResult::fromFetchAll([
                ['id' => 7, 'course_id' => 42, 'user_id' => 'lea'],
            ])),
            new \OCA\Learning\Tests\Support\FakeQueryBuilder(null, 1), // lea: ledger row deleted
            $failing,                                                       // her reminders: fails
        ]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        (new RetentionService($certMapper, $fakeDb, $config, $time, $logger))->anonymizeExpired();

        $this->assertSame(1, $fakeDb->beginTransactionCalls);
        $this->assertSame(0, $fakeDb->commitCalls, 'the ledger delete is not committed');
        $this->assertSame(1, $fakeDb->rollBackCalls, 'it is rolled back with the failed delete');
    }
}
