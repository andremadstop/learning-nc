<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Activity\ActivityPublisher;
use OCA\Learning\Db\NoticeDueMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeReminderMapper;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDeadline;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeEvidenceStore;
use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticeReminderService;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCA\Learning\Service\Notice\NoticeService;
use OCA\Learning\Service\Notice\NoticeUpload;
use OCA\Learning\Service\ReportPerson;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Course type "notice", WP6, against a real Nextcloud and database (run with ENGINE=pgsql and
 * ENGINE=mysql):
 *  - UNIQUE(due_id, slot) holds: a slot is claimed once, a second claim is refused by the index;
 *    a claim never delivered is taken over by exactly one compare-and-set, a delivered one never;
 *  - the automatic reminder of the job path reaches the person once (the rerun claims nothing);
 *  - the manual reminder reaches a person who switched Learning's notifications off (the opt-out
 *    does not apply), skips a disabled account, answers 429 within the cooldown, writes
 *    notice.reminded, and the report shows the time of the last reminder;
 *  - the default reminder days written by the admin page (IConfig) are what the notice reads (IAppConfig).
 */
final class NoticeReminderFlowTest extends TestCase {
    private const OWNER = 'iwp6-owner';
    private const LEARNER = 'iwp6-learner';
    private const DISABLED = 'iwp6-off';

    private ?int $courseId = null;
    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void {
        $this->cleanUp();
        $users = Server::get(IUserManager::class);
        foreach ([self::OWNER, self::LEARNER, self::DISABLED] as $uid) {
            $this->assertNotFalse($users->createUser($uid, 'Iwp6-' . bin2hex(random_bytes(8)) . '!Aa'));
            Server::get(IConfig::class)->setUserValue($uid, 'core', 'lang', 'de');
        }
        $owner = $users->get(self::OWNER);
        $this->assertNotNull($owner);
        Server::get(IGroupManager::class)->get('admin')?->addUser($owner);
        // the bell and the activity are stored by these apps; a test process loads them itself.
        // Fail, never skip: without them the bells below prove nothing.
        $apps = Server::get(IAppManager::class);
        foreach (['notifications', 'activity'] as $app) {
            $this->assertTrue($apps->isEnabledForAnyone($app), $app . ' ships enabled with Nextcloud');
            $apps->loadApp($app);
        }

        $course = Server::get(CourseService::class)->create('Hausordnung WP6', null, null, self::OWNER, CourseService::PROFILE_NOTICE, 10);
        $this->courseId = (int)$course->getId();
        Server::get(NoticeDocumentService::class)->upload($this->courseId, self::OWNER, $this->upload('hausordnung.md', "# Hausordnung\n"), 'Hausordnung');
        Server::get(NoticeAssignmentService::class)->addAssignees($this->courseId, [self::LEARNER, self::DISABLED], self::OWNER);
        Server::get(NoticeService::class)->publish($this->courseId, self::OWNER);
        $this->clearNotifications();
    }

    protected function tearDown(): void {
        Server::get(IConfig::class)->deleteAppValue('learning', 'notice_reminder_offsets');
        if ($this->courseId !== null) {
            try {
                Server::get(CourseService::class)->delete($this->courseId, self::OWNER);
            } catch (\Throwable $e) {
                // already deleted
            }
            Server::get(NoticeEvidenceStore::class)->sweepOrphans(0);
        }
        foreach ($this->tmpFiles as $path) {
            @unlink($path);
        }
        $this->cleanUp();
    }

    public function testASlotIsClaimedOnceAndAStaleClaimTakenOverOnce(): void {
        $due = $this->learnerDue();
        $mapper = Server::get(NoticeReminderMapper::class);
        $dueId = (int)$due->getId();

        $this->assertTrue($mapper->insertOnce($dueId, $this->courseId, self::LEARNER, 'auto:3', 1000));
        $this->assertFalse($mapper->insertOnce($dueId, $this->courseId, self::LEARNER, 'auto:3', 2000), 'the UNIQUE index refuses the second claim');
        $this->assertTrue($mapper->insertOnce($dueId, $this->courseId, self::LEARNER, 'auto:0', 2000), 'another slot of the same round');

        $this->assertFalse($mapper->reclaimStale($dueId, 'auto:3', 5000, 999), 'not stale yet');
        $this->assertTrue($mapper->reclaimStale($dueId, 'auto:3', 5000, 1000), 'stale: taken over');
        $this->assertFalse($mapper->reclaimStale($dueId, 'auto:3', 5001, 1000), 'the takeover moved sent_at: a second runner loses');
        $mapper->markDelivered($dueId, 'auto:3', 6000);
        $mapper->markDelivered($dueId, 'auto:3', 7000);
        $this->assertFalse($mapper->reclaimStale($dueId, 'auto:3', 99999, 99999), 'a delivered claim is never taken over');

        $rows = $mapper->findByDueIds([$dueId]);
        $this->assertCount(2, $rows);
        $this->assertSame([self::LEARNER => 6000], $mapper->lastDeliveredByUser($this->courseId), 'the first delivery time stays');
    }

    public function testTheAutomaticReminderReachesThePersonOnce(): void {
        $due = $this->learnerDue();
        $this->assertContains((int)$due->getId(), array_map(
            static fn ($d): int => (int)$d->getId(),
            Server::get(NoticeDueMapper::class)->findDueBetween((int)$due->getDueAt() - 1, (int)$due->getDueAt() + 1),
        ), 'the window query finds the round');
        $fireAt = NoticeDeadline::reminderAt((int)$due->getDueAt(), 0, (string)$due->getTimezone());
        Server::get(IUserManager::class)->get(self::DISABLED)?->setEnabled(false);
        $service = Server::get(NoticeReminderService::class);

        $this->assertSame(1, $service->sendDue($fireAt), 'the disabled account is skipped');
        $this->assertSame([ActivityPublisher::SUBJECT_NOTICE_REMINDER], $this->subjects('notifications', 'user', 'subject'));
        $this->assertSame(0, $service->sendDue($fireAt + 3600), 'a rerun claims nothing');
        $slots = array_map(static fn ($r): string => $r->getSlot() . ($r->getDeliveredAt() !== null ? ' delivered' : ''), Server::get(NoticeReminderMapper::class)->findByDueIds([(int)$due->getId()]));
        sort($slots);
        $this->assertSame(['auto:0 delivered', 'auto:3 delivered'], $slots, 'both thresholds had passed: both claimed, one reminder');
    }

    /** The whole deadline in fast motion, hour by hour as cron runs it, from the publication on. */
    public function testFromThePublicationToTheDayAfterTheDueDate(): void {
        $due = $this->learnerDue();
        Server::get(IUserManager::class)->get(self::DISABLED)?->setEnabled(false);
        $service = Server::get(NoticeReminderService::class);
        $dueAt = (int)$due->getDueAt();
        $timezone = new \DateTimeZone((string)$due->getTimezone());

        $sent = [];
        for ($now = (int)$due->getStartsAt(); $now < $dueAt + 3 * 86400; $now += 3600) {
            if ($service->sendDue($now) > 0) {
                $sent[] = (new \DateTimeImmutable('@' . $now))->setTimezone($timezone)->format('Y-m-d H');
            }
        }

        $dueDay = (new \DateTimeImmutable('@' . $dueAt))->setTimezone($timezone);
        $this->assertSame([
            $dueDay->modify('-3 days')->format('Y-m-d') . ' 09',
            $dueDay->format('Y-m-d') . ' 09',
        ], $sent, 'three days before and on the due day, in the hour after 09:00, and never again');
    }

    public function testTheManualReminderIgnoresTheOptOutAndHasACooldown(): void {
        Server::get(IConfig::class)->setUserValue(self::LEARNER, 'learning', 'notifications_enabled', 'no');
        Server::get(IUserManager::class)->get(self::DISABLED)?->setEnabled(false);

        $result = Server::get(NoticeReminderService::class)->remindManually($this->courseId, self::OWNER);

        $this->assertSame([1, 0, 0, 1], [$result['sent'], $result['failed'], $result['skipped_confirmed'], $result['skipped_disabled']]);
        $this->assertGreaterThan(time(), (int)$result['next_possible_at']);
        $this->assertSame([ActivityPublisher::SUBJECT_NOTICE_REMINDER], $this->subjects('notifications', 'user', 'subject'), 'a bell despite notifications_enabled=no');
        $this->assertContains(ActivityPublisher::SUBJECT_NOTICE_REMINDER, $this->subjects('activity', 'affecteduser', 'subject'));

        try {
            Server::get(NoticeReminderService::class)->remindManually($this->courseId, self::OWNER);
            $this->fail('the cooldown');
        } catch (NoticeException $e) {
            $this->assertSame([429, 'cooldown'], [$e->status(), $e->errorCode()]);
            $this->assertSame($result['next_possible_at'], $e->details()['next_possible_at']);
        }
        $this->assertCount(1, $this->subjects('notifications', 'user', 'subject'), 'nobody reminded twice');

        $qb = Server::get(IDBConnection::class)->getQueryBuilder();
        $qb->select('context_json')->from('learning_audit_events')
            ->where($qb->expr()->eq('event_key', $qb->createNamedParameter('notice.reminded')))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter(self::OWNER)));
        $contexts = array_map(static fn (array $r): array => json_decode((string)$r['context_json'], true), $qb->executeQuery()->fetchAll());
        $this->assertContains(['course_id' => $this->courseId, 'count' => 1], $contexts);

        $report = Server::get(NoticeReportService::class)->build($this->courseId, self::OWNER);
        $last = array_column($report['rows'], 'last_reminded_at', 'member_ref');
        $this->assertNotNull($last[ReportPerson::memberRef(self::LEARNER)]);
        $this->assertNull($last[ReportPerson::memberRef(self::DISABLED)]);
        $this->assertSame($result['next_possible_at'], $report['remind']['next_possible_at']);
    }

    public function testTheAdminDefaultIsWhatTheNoticeReads(): void {
        Server::get(IConfig::class)->setAppValue('learning', 'notice_reminder_offsets', '5,1');
        $notice = Server::get(NoticeMapper::class)->findByCourse($this->courseId);
        $this->assertSame([5, 1], Server::get(NoticeService::class)->effectiveReminderOffsets($notice));
    }

    private function learnerDue(): \OCA\Learning\Db\NoticeDue {
        foreach (Server::get(NoticeDueMapper::class)->findByCourse($this->courseId) as $due) {
            if ($due->getUserId() === self::LEARNER) {
                return $due;
            }
        }
        $this->fail('publishing created the learner\'s round');
    }

    /** @return list<string> the learner's Learning rows of this course */
    private function subjects(string $table, string $column, string $subject): array {
        $qb = Server::get(IDBConnection::class)->getQueryBuilder();
        $qb->select('*')->from($table)
            ->where($qb->expr()->eq($column, $qb->createNamedParameter(self::LEARNER)))
            ->andWhere($qb->expr()->eq('app', $qb->createNamedParameter('learning')));
        $rows = $qb->executeQuery()->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $params = (string)($row['subject_parameters'] ?? $row['subjectparams'] ?? '');
            if (str_contains($params, '"course_id":' . $this->courseId) && $row[$subject] === ActivityPublisher::SUBJECT_NOTICE_REMINDER) {
                $out[] = (string)$row[$subject];
            }
        }
        return $out;
    }

    private function clearNotifications(): void {
        $db = Server::get(IDBConnection::class);
        foreach (['activity' => 'affecteduser', 'activity_mq' => 'amq_affecteduser', 'notifications' => 'user'] as $table => $column) {
            $qb = $db->getQueryBuilder();
            $qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter([self::OWNER, self::LEARNER, self::DISABLED], IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement();
        }
    }

    private function upload(string $name, string $content): NoticeUpload {
        $path = tempnam(sys_get_temp_dir(), 'iwp6');
        $this->assertNotFalse($path);
        file_put_contents($path, $content);
        $this->tmpFiles[] = $path;
        return new NoticeUpload($name, $path);
    }

    private function cleanUp(): void {
        $this->clearNotifications();
        $users = Server::get(IUserManager::class);
        foreach ([self::OWNER, self::LEARNER, self::DISABLED] as $uid) {
            $users->get($uid)?->delete();
        }
    }
}
