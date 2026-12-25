<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCA\Learning\AppInfo\ConfigDefaults;
use OCA\Learning\Db\CertificateMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * DSGVO-03 retention / crypto-erasure service (Phase 164).
 *
 * anonymizeExpired() — impl in 164-07:
 *   For each cert where anonymized_at IS NULL AND issued_at < (now - retention_years * YEAR):
 *     1. Null user_id on the Certificate row (pseudonymization).
 *     2. Scrub credential_json ← empty string / tombstone (crypto-erasure; breaks signature
 *        verifiability — accepted: the DSGVO-03 semantics explicitly allow this, and the public
 *        verify route reads anonymized_at IS NOT NULL as a "data erased" terminal state).
 *     3. Set anonymized_at = now (tombstone, non-null) ← 164-01 migration column.
 *     4. EVERY learning_audit_events row older than the cutoff (not only the ones linked to the
 *        erased certs): null user_id ONLY — chain_hash is NOT recomputed (hash inputs do NOT
 *        include user_id → chain stays verifiable; see DSGVO-01 pattern). This also unlinks the
 *        course.passed event of a learner who still holds an active certificate; pass-status then
 *        falls back to that certificate's issue time (PassCriteriaService::getPassedAt, audit #166).
 *     5. Linked learning_assignments rows: null subject_id (best-effort, non-cascading).
 *
 * ⚠ RETENTION_YEARS_DEFAULT = '3' is FLAGGED for AWO/DSGVO confirmation before prod rollout.
 *    Art.17(3)(b) ArbSchG/AGG may require a longer window. See ConfigDefaults.
 *
 * ⚠ AWO Betriebsvereinbarung per BetrVG §87 Abs.1 Nr.6 required before production rollout.
 *    This is a non-code documentation item — not enforced here.
 *
 * Clock: ITimeFactory — never time() directly in testable retention logic.
 * Config key: 'retention_years' (IConfig app value, app='learning').
 */
class RetentionService {
    private const APP_ID = 'learning';

    // Deliberately NO AuditService dependency: retention touches the audit table ONLY via the
    // raw user_id-null UPDATE below — it never appends events and never recomputes the chain.
    public function __construct(
        private readonly CertificateMapper $certMapper,
        private readonly IDBConnection $db,
        private readonly IConfig $config,
        private readonly ITimeFactory $timeFactory,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The retention cutoff as a timestamp: rows older than this are anonymised by
     * anonymizeExpired() (audit events lose their user_id). Null when retention is disabled
     * (retention_years <= 0). Calendar-exact (mirrors computeExpiry: modify(), never N*31536000).
     * Also read by occ learning:notices:verify, which must know which audit events may have
     * lost their user_id.
     */
    public function cutoff(): ?int {
        return self::cutoffAt($this->timeFactory->getTime(), $this->retentionYears());
    }

    /** The cutoff at $now for a retention of $years; null: retention is off. */
    public static function cutoffAt(int $now, int $years): ?int {
        if ($years <= 0) {
            return null;
        }
        return (new \DateTimeImmutable('@' . $now))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->modify('-' . $years . ' years')
            ->getTimestamp();
    }

    private function retentionYears(): int {
        return (int)$this->config->getAppValue(
            self::APP_ID, 'retention_years', ConfigDefaults::RETENTION_YEARS_DEFAULT
        );
    }

    /**
     * Anonymize all certs that have exceeded the retention window. Returns count of certs erased.
     *
     * DSGVO-03 correctness invariant:
     *   After erasure: cert.credential_json is scrubbed AND cert.anonymized_at is non-null AND
     *   audit chain re-verification still passes (chain_hash unchanged — user_id is not an input
     *   to the hash function; see AuditService::logComplianceEvent). Scrubbing breaks the cert
     *   SIGNATURE by design — the public verify route reads the anonymized_at tombstone as the
     *   defined 'anonymized' state BEFORE any signature work (164-06), so no 500 is possible.
     *
     *   Scope guard: only certs whose active_idem_key is NULL age out (superseded / period-closed
     *   / revoked). The subject's CURRENT active cert still serves its purpose and is exempt
     *   until a later period or revoke frees the slot (see CertificateMapper::findAnonymizableBefore).
     */
    public function anonymizeExpired(): int {
        $now = $this->timeFactory->getTime();
        $years = $this->retentionYears();
        $cutoff = $this->cutoff();
        if ($cutoff === null) {
            return 0; // retention disabled by explicit config — never mass-erase on a bad value
        }

        // 1. Certs: null user_id + scrub credential_json + set the tombstone (per row, mapper
        //    update — keeps entity-level typing and lets tests capture the written state).
        $erased = 0;
        foreach ($this->certMapper->findAnonymizableBefore($cutoff) as $cert) {
            try {
                $cert->setUserId(null);
                $cert->setCredentialJson('');
                $cert->setAnonymizedAt($now);
                $this->certMapper->update($cert);
                $erased++;
            } catch (\Throwable $e) {
                $this->logger->warning(
                    'anonymizeExpired: cert {cert} failed, retrying next run: {msg}',
                    ['cert' => (int)$cert->getId(), 'msg' => $e->getMessage()]
                );
            }
        }

        // 2. Audit rows: null user_id ONLY (DSGVO-01 UserDeletedListener pattern), on every row
        //    older than the cutoff — not only those linked to the certificates erased above.
        //    chain_hash / context_json are NEVER touched — the canonical hash input excludes
        //    user_id, so the tamper-evident chain stays verifiable by construction.
        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_audit_events')
            ->set('user_id', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
            ->where($qb->expr()->andX(
                $qb->expr()->isNotNull('user_id'),
                $qb->expr()->lt('created_at', $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT))
            ));
        $qb->executeStatement();

        // 3. Assignments: null subject_id on aged CLOSED periods only (active_period_key IS NULL)
        //    — an open obligation still needs its subject; it ages out after its period closes.
        $qb2 = $this->db->getQueryBuilder();
        $qb2->update('learning_assignments')
            ->set('subject_id', $qb2->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
            ->where($qb2->expr()->andX(
                $qb2->expr()->isNotNull('subject_id'),
                $qb2->expr()->isNull('active_period_key'),
                $qb2->expr()->lt('assigned_at', $qb2->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT))
            ));
        $qb2->executeStatement();

        // 4. GitHub #86: when a learner opened a required document. No evidence (not in the
        //    compliance chain), only the precondition for confirming it: deleted, not pseudonymised.
        $qb3 = $this->db->getQueryBuilder();
        $qb3->delete('learning_doc_opens')
            ->where($qb3->expr()->lt('opened_at', $qb3->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)));
        $qb3->executeStatement();

        // 5. Notices: a ledger row whose period ended before the cutoff goes, with the person's
        //    deadlines and reminder slots of that notice. An open period stays whatever its age.
        //    An earlier period of someone who came back ages out by its own end.
        $this->deleteAgedNoticeRows($cutoff);

        if ($erased > 0) {
            $this->logger->info('anonymizeExpired: crypto-erased {count} certificate(s) past the {years}y retention window', [
                'count' => $erased,
                'years' => $years,
            ]);
        }
        return $erased;
    }

    /** Ledger rows handled per run; the rest follows on the next run. */
    private const NOTICE_BATCH = 1000;

    /**
     * Step 5 of anonymizeExpired(). Best effort: a failure is logged and the certificate part
     * above is not undone; the next run tries again.
     */
    private function deleteAgedNoticeRows(int $cutoff): void {
        try {
            $qb = $this->db->getQueryBuilder();
            $qb->select('id', 'course_id', 'user_id')
                ->from('learning_notice_assign')
                ->where($qb->expr()->isNotNull('left_at'))
                ->andWhere($qb->expr()->lt('left_at', $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)))
                ->orderBy('id', 'ASC')
                ->setMaxResults(self::NOTICE_BATCH);
            $result = $qb->executeQuery();
            $rows = $result->fetchAll();
            $result->closeCursor();

            foreach ($rows as $row) {
                // One transaction per person (Codex review): the ledger row is the only way the
                // next run finds this person again, so it must not go while their rounds or
                // reminders stay behind after a failed delete.
                $this->db->beginTransaction();
                try {
                    $this->deleteAgedNoticeRowsOf($row, $cutoff);
                    $this->db->commit();
                } catch (\Throwable $e) {
                    $this->db->rollBack();
                    throw $e;
                }
            }

            foreach ($this->agedEarlierPeriods($cutoff) as $row) {
                $this->db->beginTransaction();
                try {
                    $this->deleteAgedEarlierPeriod($row);
                    $this->db->commit();
                } catch (\Throwable $e) {
                    $this->db->rollBack();
                    throw $e;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('anonymizeExpired: aged notice rows not removed, retrying next run: {msg}', ['msg' => $e->getMessage()]);
        }
    }

    /** @param array{id: int|string, course_id: int|string, user_id: string} $row */
    private function deleteAgedNoticeRowsOf(array $row, int $cutoff): void {
        // The ledger row first, and only while its period is still closed: a person who
        // re-joined has an open period again and keeps everything.
        $del = $this->db->getQueryBuilder();
        $del->delete('learning_notice_assign')
            ->where($del->expr()->eq('id', $del->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($del->expr()->isNotNull('left_at'))
            ->andWhere($del->expr()->lt('left_at', $del->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)));
        if ($del->executeStatement() !== 1) {
            return;
        }
        // Then the rounds and reminders of that person in that notice from before the
        // cutoff; anything newer belongs to a later period.
        foreach (['learning_notice_reminders' => 'sent_at', 'learning_notice_dues' => 'created_at'] as $table => $timeColumn) {
            $del = $this->db->getQueryBuilder();
            $del->delete($table)
                ->where($del->expr()->eq('course_id', $del->createNamedParameter((int)$row['course_id'], IQueryBuilder::PARAM_INT)))
                ->andWhere($del->expr()->eq('user_id', $del->createNamedParameter((string)$row['user_id'])))
                ->andWhere($del->expr()->lt($timeColumn, $del->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)));
            $del->executeStatement();
        }
        // The earlier periods ended before this one, so they are aged too.
        $del = $this->db->getQueryBuilder();
        $del->delete('learning_notice_periods')
            ->where($del->expr()->eq('course_id', $del->createNamedParameter((int)$row['course_id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($del->expr()->eq('user_id', $del->createNamedParameter((string)$row['user_id'])));
        $del->executeStatement();
    }

    /**
     * Earlier periods (learning_notice_periods) that ended before the cutoff. Where the end is
     * not known, the start of the next period is the latest moment it can have been.
     *
     * @return list<array<string, mixed>>
     */
    private function agedEarlierPeriods(int $cutoff): array {
        $qb = $this->db->getQueryBuilder();
        $before = $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT);
        $qb->select('id', 'course_id', 'user_id', 'started_at', 'next_start_at')
            ->from('learning_notice_periods')
            ->where($qb->expr()->orX(
                $qb->expr()->lt('left_at', $before),
                $qb->expr()->andX($qb->expr()->isNull('left_at'), $qb->expr()->lt('next_start_at', $before))
            ))
            ->orderBy('id', 'ASC')
            ->setMaxResults(self::NOTICE_BATCH);
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        return $rows;
    }

    /**
     * Deletes one aged earlier period with its rounds and their reminders, and takes its start off
     * the ledger row (first_assigned_at becomes the oldest start still kept).
     *
     * @param array<string, mixed> $row
     */
    private function deleteAgedEarlierPeriod(array $row): void {
        $courseId = (int)$row['course_id'];
        $userId = (string)$row['user_id'];
        $ofPerson = static fn (IQueryBuilder $qb) => $qb->expr()->andX(
            $qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)),
            $qb->expr()->eq('user_id', $qb->createNamedParameter($userId))
        );

        $del = $this->db->getQueryBuilder();
        $del->delete('learning_notice_periods')
            ->where($del->expr()->eq('id', $del->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)));
        $del->executeStatement();

        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('learning_notice_dues')
            ->where($ofPerson($qb))
            ->andWhere($qb->expr()->gte('period_start', $qb->createNamedParameter((int)$row['started_at'], IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->lt('period_start', $qb->createNamedParameter((int)$row['next_start_at'], IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $dueIds = array_map(static fn (array $due): int => (int)$due['id'], $result->fetchAll());
        $result->closeCursor();
        foreach (array_chunk($dueIds, 500) as $chunk) {
            foreach (['learning_notice_reminders' => 'due_id', 'learning_notice_dues' => 'id'] as $table => $column) {
                $del = $this->db->getQueryBuilder();
                $del->delete($table)
                    ->where($del->expr()->in($column, $del->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
                $del->executeStatement();
            }
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->min('started_at'))->from('learning_notice_periods')->where($ofPerson($qb));
        $result = $qb->executeQuery();
        $oldest = $result->fetchOne();
        $result->closeCursor();
        $up = $this->db->getQueryBuilder();
        $up->update('learning_notice_assign')
            ->set('first_assigned_at', $oldest === null || $oldest === false
                ? $up->createFunction($up->getColumnName('assigned_at'))
                : $up->createNamedParameter((int)$oldest, IQueryBuilder::PARAM_INT))
            ->where($ofPerson($up));
        $up->executeStatement();
    }
}
