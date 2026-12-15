<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Activity\ActivityPublisher;
use OCA\Learning\Activity\CourseFeedSetting;
use OCA\Learning\Activity\NoticeSetting;
use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeDue;
use OCA\Learning\Db\NoticeDueMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeVersion;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeDueService;
use OCA\Learning\Service\Notice\NoticeLock;
use OCA\Learning\Service\Notice\NoticeNotificationQueue;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCA\Learning\Service\Notice\NoticeService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCP\Activity\IEvent;
use OCP\Activity\IManager as IActivityManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\Lock\ILockingProvider;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * WP5: who gets a "please read and confirm" bell and activity, with what, and when.
 *  - bell and activity carry ids and numbers only: no text, no uid (the keys are asserted);
 *  - one bell and one activity per person, the activity per person (toUser), never in bulk;
 *  - what is sent is read back from the database: a round that was rolled back, a period that
 *    closed again or a draft sends nothing;
 *  - it is sent after the notice's lock is released, and a failing notification backend neither
 *    escapes nor undoes the publication that caused it.
 */
#[AllowMockObjectsWithoutExpectations]
final class NoticeNotificationQueueTest extends TestCase {
    private const NOW = 1_765_000_000;
    private const COURSE = 42;

    private Notice $notice;
    /** @var array<string, NoticeAssignment> */
    private array $ledger = [];
    /** @var list<NoticeDue> */
    private array $rounds = [];
    /** @var array<int, NoticeVersion> */
    private array $current = [];
    /** @var list<array{string, mixed}> notification calls in order: ['notify'|'markProcessed', INotification fields] */
    private array $bells = [];
    /** @var list<array<string, mixed>> */
    private array $activities = [];
    /** @var list<string> */
    private array $order = [];
    /** @var list<string> */
    private array $warnings = [];
    private bool $notifyFails = false;
    /** @var list<string> people whose rounds are all confirmed (NoticeReportService::openDues() leaves them out) */
    private array $confirmed = [];
    /** the report service cannot be fetched or fails */
    private bool $reportsFail = false;

    protected function setUp(): void {
        $this->notice = new Notice();
        $this->notice->setId(1);
        $this->notice->setCourseId(self::COURSE);
        $this->notice->setPublishedAt(self::NOW - 100);
        $this->notice->setTimezone('Europe/Berlin');
        $this->notice->setBodyMd('Geheimer Text, der nie in einer Benachrichtigung steht');
        $this->ledger = [];
        $this->rounds = [];
        $this->current = [7 => $this->version(7, 1), 8 => $this->version(8, 2)];
        $this->bells = [];
        $this->activities = [];
        $this->order = [];
        $this->warnings = [];
        $this->notifyFails = false;
        $this->confirmed = [];
        $this->reportsFail = false;
        $this->fields = [];
    }

    private function version(int $documentId, int $no): NoticeVersion {
        return NoticeVersion::fromRow(['id' => $documentId * 10 + $no, 'course_id' => self::COURSE, 'document_id' => $documentId, 'version_no' => $no, 'published_at' => self::NOW - 50]);
    }

    private function assign(string $uid, ?int $leftAt = null, int $assignedAt = self::NOW - 10): void {
        $row = new NoticeAssignment();
        $row->setCourseId(self::COURSE);
        $row->setUserId($uid);
        $row->setAssignedAt($assignedAt);
        $row->setLeftAt($leftAt);
        $this->ledger[$uid] = $row;
    }

    private function round(string $uid, int $documentId, int $versionNo, int $dueAt, int $periodStart = self::NOW - 10): void {
        $this->rounds[] = NoticeDue::fromRow([
            'id' => 900 + count($this->rounds), 'course_id' => self::COURSE, 'user_id' => $uid, 'document_id' => $documentId,
            'version_no' => $versionNo, 'period_start' => $periodStart, 'due_at' => $dueAt,
        ]);
    }

    private function queue(): NoticeNotificationQueue {
        $notices = $this->createMock(NoticeMapper::class);
        $notices->method('findByCourse')->willReturnCallback(fn (int $id): Notice => $id === self::COURSE ? $this->notice : throw new DoesNotExistException('none'));
        $assignments = $this->createMock(NoticeAssignmentMapper::class);
        $assignments->method('findByCourse')->willReturnCallback(fn (): array => array_values($this->ledger));
        $dues = $this->createMock(NoticeDueMapper::class);
        $dues->method('findByCourseAndUsers')->willReturnCallback(fn (int $c, array $uids): array => array_values(array_filter(
            $this->rounds,
            static fn (NoticeDue $d): bool => in_array($d->getUserId(), $uids, true),
        )));
        $dueService = $this->createMock(NoticeDueService::class);
        $dueService->method('currentVersions')->willReturnCallback(fn (): array => $this->current);

        $manager = $this->createMock(INotificationManager::class);
        $manager->method('createNotification')->willReturnCallback(fn (): INotification => $this->recordingNotification());
        $manager->method('notify')->willReturnCallback(function (INotification $n): void {
            $this->order[] = 'notify';
            if ($this->notifyFails) {
                throw new \RuntimeException('push proxy down');
            }
            $this->bells[] = ['notify', $this->fields[spl_object_id($n)]];
        });
        $manager->method('markProcessed')->willReturnCallback(function (INotification $n): void {
            $this->bells[] = ['markProcessed', $this->fields[spl_object_id($n)]];
        });

        $activity = $this->createMock(IActivityManager::class);
        $activity->method('generateEvent')->willReturnCallback(fn (): IEvent => $this->recordingEvent());
        $activity->method('publish')->willReturnCallback(function (IEvent $event): void {
            $this->activities[] = ['bulk' => false] + $this->fields[spl_object_id($event)];
        });
        $activity->method('bulkPublish')->willReturnCallback(function (IEvent $event): void {
            $this->activities[] = ['bulk' => true] + $this->fields[spl_object_id($event)];
        });
        $courses = $this->createMock(CourseMapper::class);
        $course = new Course();
        $course->setTitle('Hausordnung');
        $courses->method('findById')->willReturn($course);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnArgument(0);
        $publisher = new ActivityPublisher($activity, $courses, $this->createMock(CourseMemberMapper::class), new CourseFeedSetting($l10n), $time, $this->createMock(LoggerInterface::class));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(function (string $message): void {
            $this->warnings[] = $message;
        });
        $reports = $this->createMock(NoticeReportService::class);
        $reports->method('openDues')->willReturnCallback(fn (int $courseId, array $rows): array => $this->reportsFail
            ? throw new \RuntimeException('report down')
            : $this->openDues($rows));
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(fn (string $id): object => $id === NoticeReportService::class ? $reports : throw new \LogicException($id));
        return new NoticeNotificationQueue($notices, $assignments, $dues, $dueService, $manager, $publisher, $time, $logger, $container);
    }

    /**
     * What NoticeReportService::openDues() answers here: the rounds of the current period and
     * versions, minus the people in $confirmed (the confirmation logic itself is the report's,
     * NoticeReportServiceTest).
     *
     * @param list<NoticeAssignment> $rows
     * @return array<string, array{due_at: int, document_ids: list<int>}>
     */
    private function openDues(array $rows): array {
        $out = [];
        foreach ($rows as $row) {
            $uid = (string)$row->getUserId();
            if (in_array($uid, $this->confirmed, true)) {
                continue;
            }
            foreach ($this->rounds as $due) {
                $current = $this->current[(int)$due->getDocumentId()] ?? null;
                if ($due->getUserId() !== $uid || (int)$due->getPeriodStart() !== (int)$row->getAssignedAt()
                    || $current === null || (int)$current->getVersionNo() !== (int)$due->getVersionNo()) {
                    continue;
                }
                $out[$uid]['due_at'] = min($out[$uid]['due_at'] ?? PHP_INT_MAX, (int)$due->getDueAt());
                $out[$uid]['document_ids'][] = (int)$due->getDocumentId();
            }
        }
        return $out;
    }

    /** @var array<int, array<string, mixed>> values set on each notification/event, by spl_object_id */
    private array $fields = [];

    /** @param array<string, string> $setters method => key */
    private function recording(string $interface, array $setters): object {
        $mock = $this->createMock($interface);
        $id = spl_object_id($mock);
        $this->fields[$id] = [];
        foreach ($setters as $method => $key) {
            $mock->method($method)->willReturnCallback(function (...$args) use ($mock, $id, $key) {
                $this->fields[$id][$key] = count($args) === 1 ? $args[0] : $args;
                return $mock;
            });
        }
        return $mock;
    }

    private function recordingNotification(): INotification {
        /** @var INotification */
        return $this->recording(INotification::class, ['setApp' => 'app', 'setUser' => 'user', 'setDateTime' => 'datetime', 'setObject' => 'object', 'setSubject' => 'subject']);
    }

    private function recordingEvent(): IEvent {
        /** @var IEvent */
        return $this->recording(IEvent::class, ['setApp' => 'app', 'setType' => 'type', 'setAffectedUser' => 'affected', 'setAuthor' => 'author',
            'setTimestamp' => 'timestamp', 'setSubject' => 'subject', 'setObject' => 'object']);
    }

    /** @return list<array<string, mixed>> the bells sent (notify only) */
    private function sent(): array {
        return array_values(array_map(static fn (array $b): array => $b[1], array_filter($this->bells, static fn (array $b): bool => $b[0] === 'notify')));
    }

    public function testAnAssignedPersonGetsOneBellAndOneActivityWithIdsAndTheEarliestDueDateOnly(): void {
        $this->assign('anna');
        $this->round('anna', 7, 1, self::NOW + 900);
        $this->round('anna', 8, 2, self::NOW + 500);
        $this->round('anna', 8, 1, self::NOW + 100); // an older version: not the current round
        $queue = $this->queue();

        $queue->assigned(self::COURSE, 'anna');
        $this->assertSame(1, $queue->flush());

        $bells = $this->sent();
        $this->assertCount(1, $bells);
        $this->assertSame('learning', $bells[0]['app']);
        $this->assertSame('anna', $bells[0]['user']);
        $this->assertSame(['notice', '42'], $bells[0]['object']);
        [$subject, $params] = $bells[0]['subject'];
        $this->assertSame('notice_assigned', $subject);
        $this->assertSame(['course_id', 'due_at'], array_keys($params), 'ids and the date only: no text, no uid');
        $this->assertSame(self::NOW + 500, $params['due_at']);

        $this->assertCount(1, $this->activities);
        $activity = $this->activities[0];
        $this->assertFalse($activity['bulk'], 'per person: the bulk path ignores the email default');
        $this->assertSame('anna', $activity['affected']);
        $this->assertSame(NoticeSetting::ID, $activity['type']);
        $this->assertSame(ActivityPublisher::AUTHOR, $activity['author'], 'never the instructor, never the recipient');
        [$aSubject, $aParams] = $activity['subject'];
        $this->assertSame('notice_assigned', $aSubject);
        $this->assertSame(['course_id', 'course_title', 'due_at'], array_keys($aParams));
        foreach ([$params, $aParams] as $values) {
            foreach ($values as $value) {
                $this->assertStringNotContainsString('Geheimer Text', (string)$value);
                $this->assertNotSame('anna', $value);
            }
        }
    }

    public function testTheAssignedBellReplacesThePersonsEarlierBellsOfTheNotice(): void {
        $this->assign('anna');
        $this->round('anna', 7, 1, self::NOW + 900);
        $queue = $this->queue();
        $queue->assigned(self::COURSE, 'anna');
        $queue->flush();

        $this->assertSame(['markProcessed', 'notify'], array_column($this->bells, 0));
        $this->assertSame(['notice', '42'], $this->bells[0][1]['object']);
        $this->assertSame('anna', $this->bells[0][1]['user']);
    }

    public function testANewVersionNamesTheDocumentAndGoesToEveryoneWithARoundOfIt(): void {
        $this->assign('anna');
        $this->assign('ben');
        $this->assign('cleo', self::NOW - 5); // left: no bell
        $this->round('anna', 8, 2, self::NOW + 700);
        $this->round('ben', 8, 2, self::NOW + 800);
        $this->round('cleo', 8, 2, self::NOW + 800);
        $queue = $this->queue();

        $queue->versionPublished(self::COURSE, 8, 2);
        $this->assertSame(2, $queue->flush());

        $bells = $this->sent();
        $this->assertSame(['anna', 'ben'], array_column($bells, 'user'));
        $this->assertSame(['notice_version_published', ['course_id' => 42, 'document_id' => 8, 'version_no' => 2, 'due_at' => self::NOW + 700]], $bells[0]['subject']);
        $this->assertSame(['markProcessed', 'notify', 'markProcessed', 'notify'], array_column($this->bells, 0), 'each bell replaces the person\'s earlier ones');
        $this->assertSame(['course_id', 'course_title', 'document_id', 'version_no', 'due_at'], array_keys($this->activities[0]['subject'][1]));
    }

    public function testSeveralNewVersionsAtOnceAreOneBellWithoutADocument(): void {
        $this->assign('anna');
        $this->round('anna', 7, 1, self::NOW + 900);
        $this->round('anna', 8, 2, self::NOW + 400);
        $queue = $this->queue();
        $queue->versionPublished(self::COURSE, 7, 1);
        $queue->versionPublished(self::COURSE, 8, 2);
        $queue->flush();

        $this->assertSame([['notice_version_published', ['course_id' => 42, 'due_at' => self::NOW + 400]]], array_column($this->sent(), 'subject'));
        $this->assertCount(1, $this->activities);
    }

    public function testSomeoneAssignedAndGivenANewVersionInOneRunGetsOnlyTheAssignedBell(): void {
        $this->assign('anna');
        $this->round('anna', 8, 2, self::NOW + 400);
        $queue = $this->queue();
        $queue->versionPublished(self::COURSE, 8, 2);
        $queue->assigned(self::COURSE, 'anna');
        $queue->flush();

        $this->assertSame(['notice_assigned'], array_map(static fn (array $b): string => $b['subject'][0], $this->sent()));
        $this->assertCount(1, $this->activities);
    }

    public function testARoundThatWasRolledBackSendsNothing(): void {
        $this->assign('anna');
        // the transaction that noted it rolled back: no round in the database
        $queue = $this->queue();
        $queue->assigned(self::COURSE, 'anna');
        $queue->versionPublished(self::COURSE, 8, 2);

        $this->assertSame(0, $queue->flush());
        $this->assertSame([], $this->bells);
        $this->assertSame([], $this->activities);
    }

    public function testAPeriodThatClosedAgainADraftAndAnOldPeriodSendNothing(): void {
        $this->assign('anna', self::NOW - 1);
        $this->round('anna', 7, 1, self::NOW + 900);
        $this->assign('ben', null, self::NOW - 3);
        $this->round('ben', 7, 1, self::NOW + 900, self::NOW - 9000); // a round of an earlier period
        $queue = $this->queue();
        $queue->assigned(self::COURSE, 'anna');
        $queue->assigned(self::COURSE, 'ben');
        $this->assertSame(0, $queue->flush());

        $this->notice->setPublishedAt(null);
        $this->assign('cleo');
        $this->round('cleo', 7, 1, self::NOW + 900);
        $queue->assigned(self::COURSE, 'cleo');
        $this->assertSame(0, $queue->flush());
        $this->assertSame([], $this->activities);
    }

    public function testFlushForgetsWhatItSent(): void {
        $this->assign('anna');
        $this->round('anna', 7, 1, self::NOW + 900);
        $queue = $this->queue();
        $queue->assigned(self::COURSE, 'anna');
        $this->assertTrue($queue->hasPending());
        $queue->flush();
        $this->assertFalse($queue->hasPending());
        $this->assertSame(0, $queue->flush());
        $this->assertCount(1, $this->sent());
    }

    public function testAFailingNotificationBackendIsLoggedAndTheActivityStillGoesOut(): void {
        $this->assign('anna');
        $this->assign('ben');
        $this->round('anna', 7, 1, self::NOW + 900);
        $this->round('ben', 7, 1, self::NOW + 900);
        $this->notifyFails = true;
        $queue = $this->queue();
        $queue->assigned(self::COURSE, 'anna');
        $queue->assigned(self::COURSE, 'ben');

        $this->assertSame(0, $queue->flush());
        $this->assertSame(['notify', 'notify'], $this->order, 'one failing person does not stop the next');
        $this->assertCount(2, $this->warnings);
        $this->assertCount(2, $this->activities);
    }

    /**
     * A reminder whose bell fails stays pending and is tried again every hour: no activity (and
     * no activity email) per try. Delivered, it carries its activity like any bell.
     */
    public function testAReminderWithoutABellPublishesNoActivity(): void {
        $this->notifyFails = true;
        $this->assertFalse($this->queue()->remind(self::COURSE, 'anna', self::NOW + 900));
        $this->assertSame([], $this->activities, 'the bell failed: no activity');
        $this->assertCount(1, $this->warnings);

        $this->notifyFails = false;
        $this->assertTrue($this->queue()->remind(self::COURSE, 'anna', self::NOW + 900));
        $this->assertCount(1, $this->activities);
        $this->assertSame('notice_reminder', $this->activities[0]['subject'][0]);
    }

    /**
     * Back in a linked group with a valid confirmation: the period opens again, but nothing is
     * open, so no "please confirm" bell, no activity and no activity email.
     */
    public function testSomeoneWithNothingOpenGetsNoBellAndNoActivity(): void {
        $this->assign('lea');
        $this->assign('ben');
        $this->round('lea', 7, 1, self::NOW + 900);
        $this->round('ben', 7, 1, self::NOW + 900);
        $this->confirmed = ['lea'];
        $queue = $this->queue();
        $queue->assigned(self::COURSE, 'lea');
        $queue->assigned(self::COURSE, 'ben');

        $this->assertSame(1, $queue->flush());
        $this->assertSame(['ben'], array_column($this->sent(), 'user'));
        $this->assertSame(['ben'], array_column($this->activities, 'affected'));
        $this->assertNotContains('lea', array_column(array_column($this->bells, 1), 'user'), 'and her earlier bells are left as they are');
    }

    /**
     * Assigned first, then a new version of the only document: the new bell replaces the
     * "assigned" one (it would otherwise stay with the old date); the same for a bell that covers
     * several documents when one of them gets another version.
     */
    public function testALaterBellReplacesTheAssignedAndTheSeveralDocumentsBell(): void {
        $this->assign('anna');
        $this->current = [7 => $this->version(7, 1)];
        $this->round('anna', 7, 1, self::NOW + 100);
        $queue = $this->queue();
        $queue->assigned(self::COURSE, 'anna');
        $queue->flush();

        $this->current = [7 => $this->version(7, 2)];
        $this->round('anna', 7, 2, self::NOW + 900);
        $this->bells = [];
        $queue->versionPublished(self::COURSE, 7, 2);
        $queue->flush();
        $this->assertSame(['markProcessed', 'notify'], array_column($this->bells, 0));
        $this->assertSame(['notice', '42'], $this->bells[0][1]['object'], 'every bell of the notice for her');
        $this->assertSame(['notice_version_published', ['course_id' => 42, 'document_id' => 7, 'version_no' => 2, 'due_at' => self::NOW + 900]], $this->sent()[0]['subject']);

        $this->current = [7 => $this->version(7, 3), 8 => $this->version(8, 2)];
        $this->round('anna', 7, 3, self::NOW + 950);
        $this->round('anna', 8, 2, self::NOW + 950);
        $this->bells = [];
        $queue->versionPublished(self::COURSE, 7, 3);
        $queue->versionPublished(self::COURSE, 8, 2);
        $queue->flush();
        $this->current = [7 => $this->version(7, 4), 8 => $this->version(8, 2)];
        $this->round('anna', 7, 4, self::NOW + 990);
        $this->bells = [];
        $queue->versionPublished(self::COURSE, 7, 4);
        $queue->flush();
        $this->assertSame(['markProcessed', 'notify'], array_column($this->bells, 0), 'the bell for both documents goes too');
    }

    /**
     * The bell that replaces the others names the person's earliest open date, and a document
     * only when nothing else is open (otherwise the bell stands for the whole notice).
     */
    public function testTheReplacingBellNamesTheEarliestOpenDate(): void {
        $this->assign('anna');
        $this->round('anna', 7, 1, self::NOW + 300); // still open from the assignment
        $this->round('anna', 8, 2, self::NOW + 800);
        $queue = $this->queue();
        $queue->versionPublished(self::COURSE, 8, 2);
        $queue->flush();

        $this->assertSame([['notice_version_published', ['course_id' => 42, 'due_at' => self::NOW + 300]]], array_column($this->sent(), 'subject'));
    }

    /** The first version of a document added to a published notice is no "new version". */
    public function testANewDocumentIsAnnouncedLikeAnAssignmentNotAsANewVersion(): void {
        $this->assign('anna');
        $this->current = [9 => $this->version(9, 1)];
        $this->round('anna', 9, 1, self::NOW + 900);
        $queue = $this->queue();
        $queue->versionPublished(self::COURSE, 9, 1);
        $queue->flush();

        $this->assertSame([['notice_assigned', ['course_id' => 42, 'document_id' => 9, 'version_no' => 1, 'due_at' => self::NOW + 900]]], array_column($this->sent(), 'subject'));
        $this->assertSame('notice_assigned', $this->activities[0]['subject'][0]);

        // a new document and a new version at once: that is a new version
        $this->current = [9 => $this->version(9, 1), 8 => $this->version(8, 2)];
        $this->round('anna', 8, 2, self::NOW + 900);
        $this->bells = [];
        $queue->versionPublished(self::COURSE, 9, 1);
        $queue->versionPublished(self::COURSE, 8, 2);
        $queue->flush();
        $this->assertSame('notice_version_published', $this->sent()[0]['subject'][0]);
    }

    /** The open state cannot be read: the bell still goes out, with the date of the rounds. */
    public function testWhenTheOpenStateCannotBeReadTheBellStillGoesOut(): void {
        $this->assign('anna');
        $this->round('anna', 7, 1, self::NOW + 900);
        $this->reportsFail = true;
        $queue = $this->queue();
        $queue->assigned(self::COURSE, 'anna');

        $this->assertSame(1, $queue->flush());
        $this->assertSame(self::NOW + 900, $this->sent()[0]['subject'][1]['due_at']);
        $this->assertCount(1, $this->warnings);
    }

    /** The lock is released before anything is sent, and a failed action still sends what it committed. */
    public function testTheLockSendsOnlyAfterItWasReleased(): void {
        $this->assign('anna');
        $this->round('anna', 7, 1, self::NOW + 900);
        $queue = $this->queue();
        $locking = $this->createMock(ILockingProvider::class);
        $locking->method('acquireLock')->willReturnCallback(function (): void {
            $this->order[] = 'acquire';
        });
        $locking->method('releaseLock')->willReturnCallback(function (): void {
            $this->order[] = 'release';
        });
        $lock = new NoticeLock($locking, $queue);

        $lock->run(self::COURSE, function () use ($queue): void {
            $queue->assigned(self::COURSE, 'anna');
            $this->order[] = 'committed';
        });
        $this->assertSame(['acquire', 'committed', 'release', 'notify'], $this->order);

        $this->order = [];
        $this->assertTrue($lock->tryRun(self::COURSE, function () use ($queue): void {
            $queue->assigned(self::COURSE, 'anna');
        }));
        $this->assertSame(['acquire', 'release', 'notify'], $this->order);

        $this->order = [];
        try {
            $lock->run(self::COURSE, function () use ($queue): void {
                $queue->assigned(self::COURSE, 'anna'); // committed before the failure
                throw new \RuntimeException('a later person failed');
            });
            $this->fail('the failure is not swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('a later person failed', $e->getMessage());
        }
        $this->assertSame(['acquire', 'release', 'notify'], $this->order);
    }

    /**
     * Publishing with a notification backend that fails: the publication is committed and stays,
     * the request answers normally, the failure is logged.
     */
    public function testAFailingNotificationBackendDoesNotUndoThePublication(): void {
        $this->notice->setPublishedAt(null);
        $this->assign('anna');
        $this->notifyFails = true;
        $queue = $this->queue();
        $lock = new NoticeLock($this->createMock(ILockingProvider::class), $queue);
        $db = new FakeDbConnection();

        $mapper = $this->createMock(NoticeMapper::class);
        $mapper->method('findByCourse')->willReturnCallback(fn (): Notice => $this->notice);
        $mapper->expects($this->once())->method('markPublished')->willReturnCallback(function (int $courseId, int $at): int {
            $this->notice->setPublishedAt($at);
            return 1;
        });
        $documents = $this->createMock(NoticeDocumentService::class);
        $documents->method('managedNotice')->willReturnCallback(static function (int $courseId): Course {
            $course = new Course();
            $course->setId($courseId);
            $course->setCourseType('notice');
            return $course;
        });
        $versions = $this->createMock(NoticeVersionMapper::class);
        $versions->method('latestByCourse')->willReturn([7 => $this->version(7, 1)]);
        $documentService = $this->createMock(DocumentService::class);
        $documentService->method('listDocuments')->willReturn([['id' => 7, 'file_name' => 'a.md', 'file_type' => 'md', 'file_size' => 1, 'downloadable' => true, 'unavailable_reason' => null]]);
        $assignmentService = $this->createMock(NoticeAssignmentService::class);
        $assignmentService->expects($this->once())->method('reconcileLocked')->willReturnCallback(function () use ($queue): array {
            // the person's period was completed and committed: a round and the note
            $this->round('anna', 7, 1, self::NOW + 900);
            $queue->assigned(self::COURSE, 'anna');
            return ['opened' => 0, 'closed' => 0];
        });
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $app = $this->createMock(IAppConfig::class);
        $app->method('getValueString')->willReturnCallback(static fn (string $a, string $k, string $default = '') => $default);
        $service = new NoticeService(
            $mapper, $app, $this->createMock(IConfig::class), $time, $documents, $versions,
            $this->createMock(NoticeAssignmentMapper::class), $this->createMock(CourseVideoMapper::class), $documentService,
            $this->createMock(AuditService::class), $db, $lock, $assignmentService,
            $this->createMock(INotificationManager::class), $this->createMock(LoggerInterface::class),
            $this->createMock(\OCA\Learning\Service\Notice\NoticeReportService::class),
        );

        $view = $service->publish(self::COURSE, 'owner');

        $this->assertSame(self::NOW, $view['published_at']);
        $this->assertSame(1, $db->commitCalls);
        $this->assertSame(0, $db->rollBackCalls);
        $this->assertSame(['notify'], $this->order, 'the bell was attempted');
        $this->assertCount(1, $this->warnings, 'and its failure logged');
        $this->assertCount(1, $this->activities, 'the activity still went out');
    }
}
