<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCA\Learning\Db\Certificate;
use OCA\Learning\Db\CertificateMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Withdraws a certificate. Whether the caller may do so is decided before: by the course's
 * instructors (CertificateController::revoke()) or by whoever runs occ (RevokeCertificateCommand,
 * the only way once the course is gone).
 */
class CertificateRevocationService {
    public function __construct(
        private readonly CertificateMapper $certificateMapper,
        private readonly AuditService $auditService,
        private readonly IDBConnection $db,
        private readonly ITimeFactory $timeFactory,
        private readonly ?CertificationCycleService $cycles = null,
    ) {
    }

    /**
     * Idempotent, also for calls at the same moment: a repeated revoke keeps the first revoked_at,
     * writes no second audit event and sends no second notification.
     * The row stays as the tombstone the public verify page reads; its idempotency slot is freed,
     * so a new certificate can be issued.
     *
     * @param string $actor user id, or CourseArchiveService::SYSTEM_ACTOR for occ
     * @return bool true when this call withdrew it, false when it was withdrawn before
     * @throws \Throwable the withdrawal is rolled back when its compliance event cannot be written
     */
    public function revoke(Certificate $cert, string $actor): bool {
        $revokedAt = $this->timeFactory->getTime();

        // The mutation and its CERT_REVOKED event commit or roll back together (fail-closed): no
        // tombstone without a chained audit event. logComplianceEvent's own transaction nests here.
        $this->db->beginTransaction();
        try {
            // $cert may have been read before somebody else withdrew it: the UPDATE decides.
            $isFirstRevoke = $this->certificateMapper->revokeIfOpen((int)$cert->getId(), $revokedAt) === 1;
            if ($isFirstRevoke) {
                $this->auditService->logComplianceEvent(
                    ComplianceEventTypes::CERT_REVOKED,
                    $actor,
                    ['course_id' => $cert->getCourseId(), 'verification_id' => $cert->getVerificationId()]
                );
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        if (!$isFirstRevoke) {
            return false;
        }
        $cert->setRevoked(true);
        $cert->setRevokedAt($revokedAt);
        $cert->setActiveIdemKey(null);

        // GitHub #84: the learner is told, once, after the revoke is committed (best effort).
        if ($this->cycles !== null) {
            $this->cycles->notifyRevoked($cert);
        }
        return true;
    }
}
