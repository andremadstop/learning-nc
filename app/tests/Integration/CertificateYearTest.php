<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Activity\ActivityPublisher;
use OCA\Learning\Db\Certificate;
use OCA\Learning\Db\CertificateMapper;
use OCA\Learning\Notification\Notifier;
use OCA\Learning\Service\AssignmentService;
use OCA\Learning\Service\KeyService;
use OCA\Learning\Service\PassCriteriaService;
use OCA\Learning\Service\RecertReminderService;
use OCA\Learning\Service\RetentionService;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The life of a 12-month certificate in fast motion, day by day, against a real Nextcloud and
 * database (run with ENGINE=pgsql and ENGINE=mysql). Nobody can wait eleven months to see the
 * reminder, so the test lets time pass: dayWith() moves every stored moment of the learner (exams,
 * certificates, periods, reminders) into the past, which for the app is the same as waiting.
 *
 * Each day runs what cron runs: the reminder sweep, then the job that closes expired periods. The
 * days end in half a day ("30.5 days left"), so no assertion sits on the second of a boundary.
 */
final class CertificateYearTest extends TestCase {
    private const USER = 'year-learner';
    private const TEACHER = 'year-teacher';
    private const DAY = 86400;
    private const CONFIG_KEYS = ['recert_reminder_thresholds', 'recert_grace_days'];
    /** Every stored moment of the learner: table => [column of the user id, time columns]. */
    private const MOMENTS = [
        'learning_sessions' => ['user_id', ['started_at', 'completed_at']],
        'learning_certificates' => ['user_id', ['issued_at', 'expires_at']],
        'learning_assignments' => ['subject_id', ['assigned_at']],
    ];

    private IDBConnection $db;
    private int $courseId = 0;
    private int $poolId = 0;
    /** @var array<string, string> */
    private array $configBefore = [];

    protected function setUp(): void {
        $this->db = Server::get(IDBConnection::class);
        $keys = Server::get(KeyService::class);
        if (!$keys->hasActiveKey()) {
            $keys->init();
        }
        // the shipped defaults: reminders 30 and 7 days before, 14 days of grace
        $config = Server::get(IConfig::class);
        foreach (self::CONFIG_KEYS as $key) {
            $this->configBefore[$key] = $config->getAppValue('learning', $key, '');
            $config->deleteAppValue('learning', $key);
        }
        // The bell and the activity are stored by these apps; a test process loads them itself.
        $apps = Server::get(IAppManager::class);
        foreach (['notifications', 'activity'] as $app) {
            $this->assertTrue($apps->isEnabledForAnyone($app), $app . ' ships enabled with Nextcloud');
            $apps->loadApp($app);
        }
        $this->cleanUpUser();
        $this->assertNotFalse(Server::get(IUserManager::class)->createUser(self::USER, 'Year-' . bin2hex(random_bytes(8)) . '!Aa'));

        $now = time();
        $this->courseId = $this->insert('learning_courses', [
            'title' => 'Year course', 'instructor_id' => self::TEACHER, 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
            'cert_enabled' => true, 'cert_pass_percent' => 80, 'cert_validity_months' => 12,
        ]);
        $this->poolId = $this->insert('learning_pools', [
            'user_id' => self::TEACHER, 'name' => 'year pool', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->insert('learning_course_members', [
            'course_id' => $this->courseId, 'user_id' => self::USER, 'role' => 'student', 'enrolled_at' => $now,
        ]);
    }

    protected function tearDown(): void {
        foreach ($this->certificates() as $cert) {
            $this->deleteWhere('learning_recert_reminders', 'cert_id', (int)$cert->getId());
        }
        foreach (self::MOMENTS as $table => [$userColumn]) {
            $this->deleteWhere($table, $userColumn, self::USER);
        }
        $this->deleteWhere('learning_course_members', 'user_id', self::USER);
        $this->deleteWhere('learning_pools', 'id', $this->poolId);
        $this->deleteWhere('learning_courses', 'id', $this->courseId);
        $this->cleanUpUser();
        $config = Server::get(IConfig::class);
        foreach ($this->configBefore as $key => $value) {
            if ($value === '') {
                $config->deleteAppValue('learning', $key);
            } else {
                $config->setAppValue('learning', $key, $value);
            }
        }
    }

    public function testNobodyRenews(): void {
        $cert = $this->passFirstExam();

        $bells = [];
        $expired = [];
        $closed = [];
        for ($day = 40; $day >= -20; $day--) {
            $bellsBefore = count($this->bells());
            $expiredBefore = $this->activities(ActivityPublisher::SUBJECT_CERT_EXPIRED);
            $this->dayWith($cert, $day + 0.5);
            $this->cron();
            $this->cron(); // the job runs every hour: the second run of a day adds nothing
            if (count($this->bells()) > $bellsBefore) {
                $bells[$day] = array_map(static fn (array $p): int => $p['days_left'], array_slice($this->bells(), $bellsBefore));
            }
            if ($this->activities(ActivityPublisher::SUBJECT_CERT_EXPIRED) > $expiredBefore) {
                $expired[] = $day;
            }
            if ($closed === [] && $this->reload($cert)->getActiveIdemKey() === null) {
                $closed[] = $day;
            }
        }

        $this->assertSame([29 => [30], 6 => [7]], $bells, 'one bell 30 days and one bell 7 days before the expiry, no other day');
        $this->assertSame(2, $this->activities(ActivityPublisher::SUBJECT_CERT_EXPIRING), 'the same two as activities');
        $this->assertSame([-1], $expired, 'the expiry is announced once, on the day it happens');
        $this->assertSame(1, $this->activities(ActivityPublisher::SUBJECT_CERT_EXPIRED));
        $this->assertSame([-15], $closed, 'after 14 days of grace the next period opens');

        // The new period asks for a new exam: last year's pass issues nothing.
        $pass = Server::get(PassCriteriaService::class);
        $this->assertFalse($pass->evaluate(self::USER, $this->courseId)->toArray()['passed']);
        $this->assertCount(1, $this->certificates());
        $this->insertExam();
        $this->assertTrue($pass->evaluate(self::USER, $this->courseId)->toArray()['certificate_issued']);
        $this->assertCount(2, $this->certificates());
        $new = Server::get(CertificateMapper::class)->findByUserAndCourse(self::USER, $this->courseId);
        $this->assertNotNull($new);
        $this->assertNotSame((int)$cert->getId(), (int)$new->getId());
        $this->assertEqualsWithDelta(time() + 365 * self::DAY, (int)$new->getExpiresAt(), 2 * self::DAY, 'valid for twelve months from the exam');
    }

    public function testTheReminderIsFollowed(): void {
        $pass = Server::get(PassCriteriaService::class);
        $cert = $this->passFirstExam();

        // Before the first reminder an exam renews nothing, also not later when renewal is open.
        $this->dayWith($cert, 30.5);
        $this->cron();
        $this->assertSame([], $this->bells());
        $this->insertExam();
        $pass->evaluate(self::USER, $this->courseId);
        $this->assertCount(1, $this->certificates(), 'too early: renewal is not open yet');

        $this->dayWith($cert, 29.5);
        $this->cron();
        $this->assertCount(1, $this->bells());
        [$subject, $message] = $this->renderBell($this->bells()[0]);
        $this->assertSame('Your certificate "Year course" expires in 30 days', $subject);
        $this->assertStringContainsString(date('Y-m-d', (int)$this->reload($cert)->getExpiresAt()), $message, 'the bell names the day of the expiry');
        $pass->evaluate(self::USER, $this->courseId);
        $this->assertCount(1, $this->certificates(), 'the exam from before the reminder does not count');

        // The learner follows the reminder.
        $this->insertExam();
        $this->assertTrue($pass->evaluate(self::USER, $this->courseId)->toArray()['certificate_issued']);
        $this->assertCount(2, $this->certificates());
        $new = Server::get(CertificateMapper::class)->findByUserAndCourse(self::USER, $this->courseId);
        $this->assertNotNull($new);
        $oldExpiry = (int)$this->reload($cert)->getExpiresAt();
        $this->assertEqualsWithDelta($oldExpiry + 365 * self::DAY, (int)$new->getExpiresAt(), 2 * self::DAY, 'renewing early costs no days');

        // The rest of the old term is silent: no second reminder, no "expired".
        for ($day = 28; $day >= -20; $day--) {
            $this->dayWith($cert, $day + 0.5);
            $this->cron();
        }
        $this->assertCount(1, $this->bells(), 'no 7-day reminder for a renewed certificate');
        $this->assertSame(0, $this->activities(ActivityPublisher::SUBJECT_CERT_EXPIRED));
        $this->assertNotNull($this->reload($new)->getActiveIdemKey(), 'the new certificate is the current one');

        // A year later the new certificate has its own reminders.
        $this->dayWith($new, 29.5);
        $this->cron();
        $this->assertCount(2, $this->bells());
    }

    /** @return array<string, array{bool}> */
    public static function retakes(): array {
        return ['only the exam of the certificate' => [false], 'and a retake two months later' => [true]];
    }

    /** Retention takes the name off an old certificate; the exams it covered earn no second one. */
    #[DataProvider('retakes')]
    public function testAnAnonymisedCertificateIsNotIssuedAgain(bool $retake): void {
        $cert = $this->passFirstExam();
        if ($retake) {
            $this->dayWith($cert, 305);
            $this->insertExam();
            $this->evaluate();
            $this->assertCount(1, $this->certificates(), 'the certificate is still valid, the retake issues none');
        }
        $this->dayWith($cert, -15.5);
        $this->cron();
        // Issued three years and 30 days ago: past the retention period, the retake is not.
        $this->dayWith($cert, -760);
        $this->assertSame(1, Server::get(RetentionService::class)->anonymizeExpired(), 'setup: the certificate has aged out');
        $this->assertCount(0, $this->certificates());

        $result = $this->evaluate();
        $this->assertFalse($result['passed'], 'the old exams do not count for the open period');
        $this->assertCount(0, $this->certificates());

        $this->insertExam();
        $this->assertTrue($this->evaluate()['certificate_issued'], 'a new exam does');
    }

    /** @return array<string, mixed> */
    private function evaluate(): array {
        return Server::get(PassCriteriaService::class)->evaluate(self::USER, $this->courseId)->toArray();
    }

    private function passFirstExam(): Certificate {
        $this->insertExam();
        $result = Server::get(PassCriteriaService::class)->evaluate(self::USER, $this->courseId)->toArray();
        $this->assertTrue($result['certificate_issued'], 'setup: the first certificate');
        $cert = Server::get(CertificateMapper::class)->findByUserAndCourse(self::USER, $this->courseId);
        $this->assertNotNull($cert);
        $this->assertEqualsWithDelta(time() + 365 * self::DAY, (int)$cert->getExpiresAt(), 2 * self::DAY, 'setup: a 12-month certificate');
        return $cert;
    }

    private function cron(): void {
        Server::get(RecertReminderService::class)->sendRecertReminders();
        Server::get(AssignmentService::class)->closeExpiredPeriods(time());
    }

    /** Lets time pass until the certificate has this many days left. */
    private function dayWith(Certificate $cert, float $daysLeft): void {
        $elapsed = (int)$this->reload($cert)->getExpiresAt() - (time() + (int)($daysLeft * self::DAY));
        $this->assertGreaterThan(0, $elapsed, 'time only passes forwards');
        foreach (self::MOMENTS as $table => [$userColumn, $columns]) {
            $qb = $this->db->getQueryBuilder();
            $qb->update($table)->where($qb->expr()->eq($userColumn, $qb->createNamedParameter(self::USER)));
            foreach ($columns as $column) {
                $qb->set($column, $qb->func()->subtract($column, $qb->createNamedParameter($elapsed, IQueryBuilder::PARAM_INT)));
            }
            $qb->executeStatement();
        }
        foreach ($this->certificates() as $row) {
            foreach (['sent_at', 'delivered_at'] as $column) {
                $qb = $this->db->getQueryBuilder();
                $qb->update('learning_recert_reminders')
                    ->set($column, $qb->func()->subtract($column, $qb->createNamedParameter($elapsed, IQueryBuilder::PARAM_INT)))
                    ->where($qb->expr()->eq('cert_id', $qb->createNamedParameter((int)$row->getId(), IQueryBuilder::PARAM_INT)))
                    ->executeStatement();
            }
        }
    }

    /** @return list<array<string, mixed>> the parameters of the learner's expiry reminders, oldest first */
    private function bells(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('subject_parameters')->from('notifications')
            ->where($qb->expr()->eq('user', $qb->createNamedParameter(self::USER)))
            ->andWhere($qb->expr()->eq('app', $qb->createNamedParameter('learning')))
            ->andWhere($qb->expr()->eq('subject', $qb->createNamedParameter('recert_reminder')))
            ->orderBy('notification_id');
        return array_map(static fn (array $r): array => json_decode((string)$r['subject_parameters'], true), $qb->executeQuery()->fetchAll());
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array{string, string} subject and message as an English reader sees them
     */
    private function renderBell(array $parameters): array {
        $notification = Server::get(IManager::class)->createNotification();
        $notification->setApp('learning')->setUser(self::USER)->setDateTime(new \DateTime())
            ->setObject('recert_reminder', 'render')->setSubject('recert_reminder', $parameters);
        $parsed = Server::get(Notifier::class)->prepare($notification, 'en');
        return [$parsed->getParsedSubject(), $parsed->getParsedMessage()];
    }

    private function activities(string $subject): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))->from('activity')
            ->where($qb->expr()->eq('affecteduser', $qb->createNamedParameter(self::USER)))
            ->andWhere($qb->expr()->eq('app', $qb->createNamedParameter('learning')))
            ->andWhere($qb->expr()->eq('subject', $qb->createNamedParameter($subject)));
        return (int)$qb->executeQuery()->fetchOne();
    }

    private function insertExam(): void {
        $now = time();
        $this->insert('learning_sessions', [
            'pool_id' => $this->poolId, 'course_id' => $this->courseId, 'user_id' => self::USER,
            'started_at' => $now, 'completed_at' => $now, 'total_questions' => 1, 'correct_answers' => 1, 'mode' => 'exam',
        ]);
    }

    private function reload(Certificate $cert): Certificate {
        return Server::get(CertificateMapper::class)->findByVerificationId((string)$cert->getVerificationId());
    }

    /** @return list<Certificate> */
    private function certificates(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('verification_id')->from('learning_certificates')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::USER)));
        $ids = $qb->executeQuery()->fetchAll();
        return array_map(static fn (array $r): Certificate => Server::get(CertificateMapper::class)->findByVerificationId((string)$r['verification_id']), $ids);
    }

    /** @param array<string, string|int|bool> $values */
    private function insert(string $table, array $values): int {
        $qb = $this->db->getQueryBuilder();
        $qb->insert($table);
        foreach ($values as $column => $value) {
            $type = is_bool($value) ? IQueryBuilder::PARAM_BOOL : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
            $qb->setValue($column, $qb->createNamedParameter($value, $type));
        }
        $qb->executeStatement();
        return $qb->getLastInsertId();
    }

    private function deleteWhere(string $table, string $column, string|int $value): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($table)
            ->where($qb->expr()->eq($column, $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR)))
            ->executeStatement();
    }

    private function cleanUpUser(): void {
        foreach (['activity' => 'affecteduser', 'activity_mq' => 'amq_affecteduser', 'notifications' => 'user'] as $table => $column) {
            $this->deleteWhere($table, $column, self::USER);
        }
        Server::get(IUserManager::class)->get(self::USER)?->delete();
    }
}
