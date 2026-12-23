<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

use OCA\Learning\Activity\ActivityPublisher;
use OCA\Learning\AppInfo\ConfigDefaults;
use OCA\Learning\Db\Certificate;
use OCA\Learning\Db\CertificateMapper;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\RecertReminderMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Notification\IManager;
use Psr\Log\LoggerInterface;

/**
 * Sends T-30 / T-7 cert-expiry reminder notifications (RECERT-06).
 *
 * Idempotency contract:
 *   For each active cert (owns its idem slot, not revoked, not anonymized) inside the reminder
 *   window (expires_at within max(threshold) days, not yet expired):
 *     1. Compute each threshold boundary as expires_at − N days via DateTimeImmutable::modify()
 *        in the server timezone (DST-safe — never N*86400).
 *     2. When now has reached a boundary, call RecertReminderMapper::insertOnce(certId, N, now):
 *        - true  → first send → create Notification (IManager) → subject: 'recert_reminder'
 *        - false → UNIQUE(cert_id, threshold_days) hit ("already sent") → skip
 *
 * INotificationManager is the primary, mail-less-safe channel (RECERT-06): every reminder lands
 * in the NC bell even for accounts without an email address.
 *
 * Clock: ITimeFactory is always injected — never call time() directly in testable date logic.
 * Thresholds: IConfig app value 'recert_reminder_thresholds' (CSV of days), default
 * ConfigDefaults::RECERT_REMINDER_THRESHOLDS = [30, 7].
 *
 * @see \OCA\Learning\AppInfo\ConfigDefaults::RECERT_REMINDER_THRESHOLDS
 */
class RecertReminderService {
    private const APP_ID = 'learning';

    public function __construct(
        private readonly CertificateMapper $certMapper,
        private readonly RecertReminderMapper $reminderMapper,
        private readonly IManager $notificationManager,
        private readonly ITimeFactory $timeFactory,
        private readonly IConfig $config,
        private readonly LoggerInterface $logger,
        private readonly CourseMapper $courseMapper,
        private readonly ActivityPublisher $activityPublisher,
        private readonly ?IUserManager $userManager = null,
    ) {}

    /**
     * GitHub #85: the threshold value of the once-only claim for the "certificate expired"
     * activity. 0 can never be a reminder threshold (ConfigDefaults::reminderThresholds keeps
     * only values > 0), so the claim never collides with a T-30/T-7 reminder row.
     */
    public const EXPIRED_THRESHOLD = 0;

    /** How far back the expired sweep looks: a cert that expired while cron was down still counts. */
    private const EXPIRED_LOOKBACK_SECONDS = 7 * 86400;

    /**
     * Scan all expiring certs and send T-30/T-7 reminders. Returns count of reminders sent.
     *
     * Idempotent: safe to call any number of times (hourly job, re-runs, crash-retries);
     * UNIQUE(cert_id, threshold_days) in learning_recert_reminders prevents double-sends.
     * Per-cert isolation: one failing cert (logged) never blocks the rest of the sweep.
     */
    public function sendRecertReminders(): int {
        $now = $this->timeFactory->getTime();
        $thresholds = $this->thresholds();
        if ($thresholds === []) {
            return 0;
        }

        // Nobody can read a reminder to a disabled account. Skipped before the claim, so what is
        // still due goes out once the account is enabled again.
        $disabled = $this->userManager === null ? [] : DisabledAccounts::all($this->userManager);

        // GitHub #85: certificates that have just expired, before the reminder window (which is
        // strictly not yet expired). Activity only — there was never a bell for this.
        $this->announceExpired($now, $disabled);

        // Window: certs expiring within max(threshold) days, strictly not yet expired —
        // expired certs are the RecertPeriodCloseJob's territory, not the reminder's.
        $certs = $this->certMapper->findActiveExpiringBetween($now, $now + max($thresholds) * 86400);

        $sent = 0;
        foreach ($certs as $cert) {
            if (isset($disabled[(string)$cert->getUserId()])) {
                continue;
            }
            try {
                $sent += $this->remindCert($cert, $thresholds, $now);
            } catch (\Throwable $e) {
                $this->logger->warning(
                    'sendRecertReminders: cert {cert} failed, retrying next run: {msg}',
                    ['cert' => (int)$cert->getId(), 'msg' => $e->getMessage()]
                );
            }
        }
        return $sent;
    }

    /**
     * A pending claim (delivered_at NULL) older than this is considered failed/crashed and is
     * retried. Well above any realistic notify() latency, well below the daily job cadence —
     * a same-instant concurrent runner is never double-delivered, a failed delivery is
     * retried on the next daily run.
     */
    private const PENDING_RETRY_AFTER_SECONDS = 3600;

    /**
     * Fire the nearest threshold that `now` has reached for this cert. Outbox semantics (164-07
     * review pass 2): insertOnce = CLAIM, markDelivered = PROOF. A claim whose delivery failed
     * (or whose runner crashed) leaves delivered_at NULL and is retried once stale — the row
     * is never treated as "sent" just because it exists. This survives even the failure mode
     * where compensation itself would fail (the old delete-on-error approach did not).
     *
     * @param int[] $thresholds days-before-expiry values, e.g. [30, 7]
     */
    private function remindCert(Certificate $cert, array $thresholds, int $now): int {
        $exp = $cert->getExpiresAt();
        if ($exp === null) {
            return 0;
        }
        $tz = new \DateTimeZone(date_default_timezone_get());
        $certId = (int)$cert->getId();
        $due = [];
        foreach ($thresholds as $days) {
            // DST-safe boundary: expires_at − N calendar days in the server timezone.
            $fireAt = (new \DateTimeImmutable('@' . $exp))
                ->setTimezone($tz)
                ->modify('-' . $days . ' days')
                ->getTimestamp();
            if ($now < $fireAt) {
                continue; // boundary not reached yet
            }
            $due[] = $days;
        }
        if ($due === []) {
            return 0;
        }
        // One reminder even when several boundaries have passed (the account was disabled, or cron
        // was down): the nearest one goes out, the earlier ones are closed without a message.
        $nearest = min($due);
        $sent = 0;
        foreach ($due as $days) {
            $existing = $this->reminderMapper->findByCertAndThreshold($certId, $days);
            if ($days !== $nearest) {
                if ($existing === null) {
                    $this->reminderMapper->insertOnce($certId, $days, $now);
                }
                if ($existing === null || $existing->getDeliveredAt() === null) {
                    $this->reminderMapper->markDelivered($certId, $days, $now);
                }
                continue;
            }
            if ($existing !== null) {
                if ($existing->getDeliveredAt() !== null) {
                    continue; // delivered — permanent skip
                }
                if ($now - (int)$existing->getSentAt() < self::PENDING_RETRY_AFTER_SECONDS) {
                    continue; // fresh claim — most likely a concurrent runner mid-delivery
                }
                // Stale pending claim (earlier delivery failed/crashed) → atomic RE-CLAIM
                // (pass-3 fix): the CAS UPDATE lets exactly ONE of two concurrent retry
                // runners proceed; the loser sees 0 affected rows and skips (no double-bell).
                if (!$this->reminderMapper->reclaimStale($certId, $days, $now, $now - self::PENDING_RETRY_AFTER_SECONDS)) {
                    continue; // another runner re-claimed this stale row first
                }
            } elseif (!$this->reminderMapper->insertOnce($certId, $days, $now)) {
                continue; // lost the claim race to a concurrent runner — leave it to them
            }

            // notify() is NC-level deduped (getCount on the identical notification), so even
            // the markDelivered-throws-after-successful-notify edge cannot double-bell.
            // The days really left, not the threshold: a late reminder must not say "in 30 days".
            $this->notify($cert, $days, max(1, (int)ceil(($exp - $now) / 86400)));
            $this->reminderMapper->markDelivered($certId, $days, $now);
            $sent++;
        }
        return $sent;
    }

    /**
     * One NC bell notification per (cert, threshold). The course title is resolved here
     * (sender-side, mirrors the compliance_reminder pattern) so the Notifier stays dumb.
     */
    private function notify(Certificate $cert, int $thresholdDays, int $daysLeft): void {
        $courseTitle = '';
        try {
            $courseTitle = (string)$this->courseMapper->findById($cert->getCourseId())->getTitle();
        } catch (\Throwable $e) {
            // course deleted/unresolvable — reminder still goes out, just without the title
        }

        $notification = $this->notificationManager->createNotification();
        $notification->setApp(self::APP_ID)
            ->setUser((string)$cert->getUserId())
            // objectId carries cert + threshold so T-30 and T-7 are distinct notifications
            ->setObject('recert_reminder', $cert->getVerificationId() . ':' . $thresholdDays)
            ->setSubject('recert_reminder', [
                'course_title' => $courseTitle,
                'days_left'    => $daysLeft,
                'expires_at'   => $cert->getExpiresAt(),
            ]);

        // NC-level dedupe (mirrors IssuanceService::notify): the identical notification already
        // in the bell means an earlier delivery DID succeed but markDelivered failed/crashed —
        // do not double-bell on the retry.
        if ($this->notificationManager->getCount($notification) === 0) {
            $notification->setDateTime($this->timeFactory->getDateTime());
            $this->notificationManager->notify($notification);
            // GitHub #85: the same reminder as an activity, once per threshold (the retry of an
            // earlier delivery finds the bell and skips both). Best effort inside.
            $this->activityPublisher->toUser(
                ActivityPublisher::SUBJECT_CERT_EXPIRING,
                (string)$cert->getUserId(),
                (int)$cert->getCourseId(),
                $courseTitle,
                ['days_left' => $daysLeft]
            );
        }
    }

    /**
     * One "certificate expired" activity per certificate (GitHub #85), for certificates (not
     * revoked, not anonymized) that expired within the lookback. The slot is not a criterion:
     * RecertPeriodCloseJob releases it at expiry + recert_grace_days, and with a grace of 0 that
     * can happen before this sweep runs. A renewed certificate is skipped — a newer certificate
     * for the same user and course exists — so a learner who renewed in time hears nothing.
     * Claimed once via the reminder outbox with threshold EXPIRED_THRESHOLD; the publisher never
     * throws, so a won claim is delivered right away.
     *
     * @param array<array-key, true> $disabled user ids whose account is disabled
     */
    private function announceExpired(int $now, array $disabled): void {
        try {
            $certs = $this->certMapper->findExpiredBetween($now - self::EXPIRED_LOOKBACK_SECONDS, $now);
        } catch (\Throwable $e) {
            $this->logger->warning('sendRecertReminders: expired sweep failed: {msg}', ['msg' => $e->getMessage(), 'app' => self::APP_ID]);
            return;
        }
        foreach ($certs as $cert) {
            if (isset($disabled[(string)$cert->getUserId()])) {
                continue;
            }
            try {
                $expiresAt = $cert->getExpiresAt();
                if ($expiresAt === null || (int)$expiresAt > $now) {
                    continue; // not expired (the query already says so; cheap to be sure)
                }
                $certId = (int)$cert->getId();
                if ($cert->getActiveIdemKey() === null) {
                    // Slot released: by the period close (still the newest cert → announce) or
                    // by a renewal (a newer cert exists → the learner is covered, stay silent).
                    $newest = $this->certMapper->findByUserAndCourse((string)$cert->getUserId(), (int)$cert->getCourseId());
                    if ($newest === null || (int)$newest->getId() !== $certId) {
                        continue;
                    }
                }
                // The sweep sees an expired certificate on every run of its lookback week: read
                // first, so the claim INSERT (and its UNIQUE violation) happens once.
                if ($this->reminderMapper->findByCertAndThreshold($certId, self::EXPIRED_THRESHOLD) !== null
                    || !$this->reminderMapper->insertOnce($certId, self::EXPIRED_THRESHOLD, $now)) {
                    continue;
                }
                $this->activityPublisher->toUser(ActivityPublisher::SUBJECT_CERT_EXPIRED, (string)$cert->getUserId(), (int)$cert->getCourseId());
                $this->reminderMapper->markDelivered($certId, self::EXPIRED_THRESHOLD, $now);
            } catch (\Throwable $e) {
                $this->logger->warning('sendRecertReminders: expired activity for cert {cert} failed: {msg}', ['cert' => (int)$cert->getId(), 'msg' => $e->getMessage(), 'app' => self::APP_ID]);
            }
        }
    }

    /**
     * Reminder thresholds in days-before-expiry, descending — the SHARED parser
     * (ConfigDefaults::reminderThresholds) so the send decision and the lifecycle
     * 'expiring' window can never diverge (164-07 review MED 5).
     *
     * @return int[]
     */
    private function thresholds(): array {
        return ConfigDefaults::reminderThresholds($this->config);
    }
}
