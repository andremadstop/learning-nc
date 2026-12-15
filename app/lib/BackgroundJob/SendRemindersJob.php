<?php
declare(strict_types=1);

namespace OCA\Learning\BackgroundJob;

use OCA\Learning\Service\Notice\NoticeReminderService;
use OCA\Learning\Service\RecertReminderService;
use OCA\Learning\Service\ReminderService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

class SendRemindersJob extends TimedJob {
    private ReminderService $reminderService;
    private RecertReminderService $recertReminderService;
    private LoggerInterface $logger;
    private ITimeFactory $clock;
    private ?NoticeReminderService $noticeReminderService;

    public function __construct(
        ITimeFactory $time,
        ReminderService $reminderService,
        RecertReminderService $recertReminderService,
        LoggerInterface $logger,
        ?NoticeReminderService $noticeReminderService = null
    ) {
        parent::__construct($time);
        $this->setInterval(3600);
        $this->reminderService = $reminderService;
        $this->recertReminderService = $recertReminderService;
        $this->logger = $logger;
        $this->clock = $time;
        $this->noticeReminderService = $noticeReminderService;
    }

    protected function run($argument): void {
        // The hourly TimedJob drifts: NC runs it once time() - lastRun > interval and stores the
        // start time, so with 5-minute cron ticks a run can jump from 08:58 to 10:03 and skip an
        // hour completely. The daily windows therefore open at 09:00 / 20:00 and stay open for the
        // rest of the day; ReminderService's per-user day guards (last_due_reminder,
        // last_streak_warning) and UNIQUE(cert_id, threshold_days) keep the later runs idempotent.
        $hour = (int)$this->clock->getDateTime('now')->format('G');
        $dueSent = 0;
        $streakSent = 0;
        $examSent = 0;
        $recertSent = 0;
        $noticeSent = 0;

        // Notices: every run, outside the hour windows. Their thresholds are absolute moments
        // (09:00 in the notice's timezone, NoticeDeadline::reminderAt()), so the job's UTC hour
        // does not matter; the claimed slots keep the hourly runs idempotent.
        if ($this->noticeReminderService !== null) {
            try {
                $noticeSent = $this->noticeReminderService->sendDue();
            } catch (\Throwable $e) {
                $this->logger->warning('SendRemindersJob: notice reminders failed: {error}', [
                    'error' => $e->getMessage(),
                    'app' => 'learning',
                ]);
            }
        }

        try {
            $examSent = $this->reminderService->sendExamReminders();
        } catch (\Throwable $e) {
            $this->logger->warning('SendRemindersJob: exam reminders failed: {error}', [
                'error' => $e->getMessage(),
                'app' => 'learning',
            ]);
        }

        if ($hour >= 9) {
            try {
                $dueSent = $this->reminderService->sendDueCardReminders();
            } catch (\Throwable $e) {
                $this->logger->warning('SendRemindersJob: due reminders failed: {error}', [
                    'error' => $e->getMessage(),
                    'app' => 'learning',
                ]);
            }

            // RECERT-06: T-30/T-7 cert-expiry reminders — daily alongside the due reminders.
            // Idempotent via UNIQUE(cert_id, threshold_days), so re-runs/crash-retries are safe.
            try {
                $recertSent = $this->recertReminderService->sendRecertReminders();
            } catch (\Throwable $e) {
                $this->logger->warning('SendRemindersJob: recert reminders failed: {error}', [
                    'error' => $e->getMessage(),
                    'app' => 'learning',
                ]);
            }
        }

        if ($hour >= 20) {
            try {
                $streakSent = $this->reminderService->sendStreakWarnings();
            } catch (\Throwable $e) {
                $this->logger->warning('SendRemindersJob: streak reminders failed: {error}', [
                    'error' => $e->getMessage(),
                    'app' => 'learning',
                ]);
            }
        }

        $this->logger->info('SendRemindersJob: hour={hour} due={due} streak={streak} exam={exam} recert={recert} notice={notice}', [
            'hour' => $hour,
            'due' => $dueSent,
            'streak' => $streakSent,
            'exam' => $examSent,
            'recert' => $recertSent,
            'notice' => $noticeSent,
            'app' => 'learning',
        ]);
    }
}
