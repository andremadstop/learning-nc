<?php
declare(strict_types=1);
namespace OCA\Learning\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * @extends QBMapper<Certificate>
 */
class CertificateMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'learning_certificates', Certificate::class);
    }

    /**
     * Resolve a certificate by its public verification_id (the verify-route lookup key).
     *
     * @throws DoesNotExistException if no certificate matches
     */
    public function findByVerificationId(string $verificationId): Certificate {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('verification_id', $qb->createNamedParameter($verificationId)))
           ->setMaxResults(1);
        /** @var Certificate */
        return $this->findEntity($qb);
    }

    /**
     * Owner-scoped lookup for the student controller: the certificate with this verification_id that
     * belongs to $userId. Throws DoesNotExistException for BOTH a missing id AND a foreign-owned one,
     * so the controller can return a uniform 404 (no 403-vs-404 existence oracle / IDOR side-channel).
     *
     * @throws DoesNotExistException if no certificate with this verification_id is owned by $userId
     */
    public function findByVerificationIdAndUserId(string $verificationId, string $userId): Certificate {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('verification_id', $qb->createNamedParameter($verificationId)))
           ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->setMaxResults(1);
        /** @var Certificate */
        return $this->findEntity($qb);
    }

    /**
     * Idempotency guard for issuance (used by 155-04): the existing certificate for a
     * user+course, or null if none has been issued yet.
     */
    public function findByUserAndCourse(string $userId, int $courseId): ?Certificate {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
           ->orderBy('issued_at', 'DESC')
           // Tie-break (GitHub #35): a renewal adds a row per term; two rows issued within one
           // second must still resolve to the later one.
           ->addOrderBy('id', 'DESC')
           ->setMaxResults(1);
        try {
            /** @var Certificate */
            return $this->findEntity($qb);
        } catch (DoesNotExistException $e) {
            return null;
        }
    }

    /**
     * Renewal CAS (GitHub #35): free the idempotency slot of the certificate being renewed, so
     * its successor can take it. Pinned to the specific row AND its current slot value — a
     * concurrent renewal that already released it (or a newer certificate owning the slot)
     * matches 0 rows. Leaves expires_at and revoked untouched: a renewed certificate stays valid
     * until its own expiry, it is superseded, not withdrawn.
     *
     * @return int affected rows: 1 = this caller won the slot, 0 = it lost
     */
    public function releaseSlot(int $certId, string $idemKey): int {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
           ->set('active_idem_key', $qb->createNamedParameter(null, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_NULL))
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($certId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->eq('active_idem_key', $qb->createNamedParameter($idemKey)));
        return $qb->executeStatement();
    }

    /**
     * Withdraw a certificate that is still open: revoked, its date and the freed idempotency slot in
     * one UPDATE. Only the first of several callers matches the row (the others wait for its lock
     * and then see the date), so the affected rows decide who withdrew it, not an earlier read.
     *
     * @return int affected rows: 1 = this caller withdrew it, 0 = it was withdrawn before
     */
    public function revokeIfOpen(int $certId, int $revokedAt): int {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
           ->set('revoked', $qb->createNamedParameter(true, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL))
           ->set('revoked_at', $qb->createNamedParameter($revokedAt, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
           ->set('active_idem_key', $qb->createNamedParameter(null, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_NULL))
           ->where($qb->expr()->eq('id', $qb->createNamedParameter($certId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->isNull('revoked_at'));
        return $qb->executeStatement();
    }

    /**
     * Retention sweep query (DSGVO-03, 164-07): certs eligible for crypto-erasure — issued
     * before the retention cutoff, not yet anonymized, and NOT the subject's current active
     * cert (active_idem_key IS NULL = superseded by a later period, closed, or revoked).
     * An ACTIVE cert is still serving its purpose (Art. 6 basis persists) — it ages out only
     * after a period-close/revoke frees its idem slot.
     *
     * @return Certificate[]
     */
    public function findAnonymizableBefore(int $issuedBefore): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->isNull('anonymized_at'))
           ->andWhere($qb->expr()->isNull('active_idem_key'))
           ->andWhere($qb->expr()->lt('issued_at', $qb->createNamedParameter($issuedBefore, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        return $this->findEntities($qb);
    }

    /**
     * Reminder-window query (RECERT-06, 164-06): the ACTIVE certs (still own their idem slot,
     * not revoked, not anonymized) whose expiry falls inside (after, before] — i.e. certs that
     * are approaching expiry but not yet expired. user-facing reminders only ever target the
     * CURRENT period's cert; closed/superseded certs (active_idem_key NULL) never remind.
     *
     * @return Certificate[]
     */
    public function findActiveExpiringBetween(int $after, int $before): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('revoked', $qb->createNamedParameter(false, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL)))
           ->andWhere($qb->expr()->isNotNull('active_idem_key'))
           ->andWhere($qb->expr()->isNull('anonymized_at'))
           ->andWhere($qb->expr()->isNotNull('expires_at'))
           ->andWhere($qb->expr()->gt('expires_at', $qb->createNamedParameter($after, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->lte('expires_at', $qb->createNamedParameter($before, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        return $this->findEntities($qb);
    }

    /**
     * Expired-sweep query (GitHub #85): the certs that expired inside (after, before], not
     * revoked and not anonymized — WHETHER OR NOT they still own their idem slot. The daily
     * RecertPeriodCloseJob releases the slot once expires_at < now - recert_grace_days; with a
     * grace of 0 that can happen before the "certificate expired" activity went out. The caller
     * tells a released slot of the same period from a renewal (a newer cert for user+course).
     *
     * @return Certificate[]
     */
    public function findExpiredBetween(int $after, int $before): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('revoked', $qb->createNamedParameter(false, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL)))
           ->andWhere($qb->expr()->isNull('anonymized_at'))
           ->andWhere($qb->expr()->isNotNull('expires_at'))
           ->andWhere($qb->expr()->gt('expires_at', $qb->createNamedParameter($after, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->lte('expires_at', $qb->createNamedParameter($before, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        return $this->findEntities($qb);
    }

    /**
     * Owner-scoped compliance-report query (156-01): the non-revoked certificates of one course,
     * newest first, with optional server-side filtering. TIME-FREE by design — the caller (service)
     * owns the clock and passes an ABSOLUTE unix cutoff for the expiry window, so this mapper stays
     * deterministic and unit-testable without an injected ITimeFactory.
     *
     * @param int      $courseId      the course whose certificates to list
     * @param int|null $from          issued_at >= from (inclusive), when not null
     * @param int|null $to            issued_at <= to (inclusive), when not null
     * @param int|null $expiresBefore absolute unix cutoff: expires_at IS NOT NULL AND <= cutoff
     *                                (already-expired INCLUDED — the report marks them `expired`;
     *                                never-expiring EXCLUDED), when not null
     * @return Certificate[]
     */
    public function findByCourseId(int $courseId, ?int $from, ?int $to, ?int $expiresBefore): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->eq('revoked', $qb->createNamedParameter(false, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL)))
           // DSGVO-03 (164-07 review HIGH 2): erased tombstones never enter reports — their
           // credential_json is scrubbed (undecodable) and user_id is NULL (safeDisplayName
           // expects a string). An anonymized row has no reportable subject by definition.
           ->andWhere($qb->expr()->isNull('anonymized_at'));

        if ($from !== null) {
            $qb->andWhere($qb->expr()->gte('issued_at', $qb->createNamedParameter($from, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        }
        if ($to !== null) {
            $qb->andWhere($qb->expr()->lte('issued_at', $qb->createNamedParameter($to, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        }
        if ($expiresBefore !== null) {
            $qb->andWhere($qb->expr()->isNotNull('expires_at'))
               ->andWhere($qb->expr()->lte('expires_at', $qb->createNamedParameter($expiresBefore, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        }

        $qb->orderBy('issued_at', 'DESC');
        return $this->findEntities($qb);
    }

    /**
     * How many certificates of the course still verify as valid at $now: not withdrawn, not expired,
     * not erased by the retention job. Superseded ones count, they verify until they expire.
     */
    public function countValidByCourse(int $courseId, int $now): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->createFunction('COUNT(*)'))
           ->from($this->getTableName())
           ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
           ->andWhere($qb->expr()->eq('revoked', $qb->createNamedParameter(false, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL)))
           ->andWhere($qb->expr()->isNull('anonymized_at'))
           ->andWhere($qb->expr()->orX(
               $qb->expr()->isNull('expires_at'),
               $qb->expr()->gt('expires_at', $qb->createNamedParameter($now, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
           ));
        $result = $qb->executeQuery();
        $count = (int)$result->fetchOne();
        $result->closeCursor();
        return $count;
    }

    /**
     * The non-revoked certificates of a course, restricted to the given user IDs. No expiry filter:
     * the group report classifies every certificate itself (audit #222 removed the unused cutoff).
     *
     * Empty $userIds returns [] immediately — no IN () malformed query.
     * Chunks to 999 per NC QueryBuilder PARAM_STR_ARRAY limits.
     *
     * @param list<string> $userIds
     * @return Certificate[]
     */
    public function findByCourseIdForUsers(int $courseId, array $userIds): array {
        if ($userIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($userIds, 999) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')
               ->from($this->getTableName())
               ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
               ->andWhere($qb->expr()->eq('revoked', $qb->createNamedParameter(false, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL)))
               ->andWhere($qb->expr()->in('user_id', $qb->createNamedParameter($chunk, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
            $out = array_merge($out, $this->findEntities($qb));
        }
        return $out;
    }

    /**
     * GitHub #75: the two newest certificates per user of a course — revoked ones included, in
     * the order findByUserAndCourse() uses (issued_at DESC, id DESC) — in one query per 999 users
     * instead of one per learner. [0] is the newest, [1] its predecessor if any.
     *
     * @param list<string> $userIds
     * @return array<string, list<Certificate>> user => newest first, at most two
     */
    public function findNewestTwoByCourseForUsers(int $courseId, array $userIds): array {
        $userIds = array_values(array_unique($userIds));
        if ($userIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($userIds, 999) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')
               ->from($this->getTableName())
               ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
               ->andWhere($qb->expr()->in('user_id', $qb->createNamedParameter($chunk, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))
               ->orderBy('issued_at', 'DESC')
               ->addOrderBy('id', 'DESC');
            /** @var Certificate $cert */
            foreach ($this->findEntities($qb) as $cert) {
                $uid = (string)$cert->getUserId();
                if (count($out[$uid] ?? []) < 2) {
                    $out[$uid][] = $cert;
                }
            }
        }
        return $out;
    }

    /**
     * All certificates issued to a user, newest first.
     *
     * @return Certificate[]
     */
    public function findByUserId(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
           ->from($this->getTableName())
           ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
           ->orderBy('issued_at', 'DESC');
        return $this->findEntities($qb);
    }
}
