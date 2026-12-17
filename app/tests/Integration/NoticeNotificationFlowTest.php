<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Activity\ActivityPublisher;
use OCA\Learning\Activity\NoticeSetting;
use OCA\Learning\Activity\Provider;
use OCA\Learning\Notification\Notifier;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeEvidenceStore;
use OCA\Learning\Service\Notice\NoticeNotificationContent;
use OCA\Learning\Service\Notice\NoticeService;
use OCA\Learning\Service\Notice\NoticeUpload;
use OCP\Activity\IManager as IActivityManager;
use OCP\App\IAppManager;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\IManager as INotificationManager;
use OCP\RichObjectStrings\IValidator;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Course type "notice", WP5, against a real Nextcloud with the real activity app: the
 * explanatory text reaches the people assigned, as an excerpt.
 *  - Publishing gives the person one activity (type learning_notice, email on by default, so it
 *    is queued for the email) with ids, the title and the due date only, never the text;
 *  - the stream renders "<title>: please read and confirm by <date>" with the excerpt as its
 *    message (tags and addresses gone);
 *  - the activity email of NC 33/35 shows the subject only (MailQueueHandler), so the subject
 *    alone names the notice and the date;
 *  - the bell, prepared by the app's Notifier, has the same subject and the excerpt;
 *  - a new version gives a second activity naming the document; the bell of an older version is
 *    done once a newer one exists.
 */
final class NoticeNotificationFlowTest extends TestCase {
    private const OWNER = 'iwp5-owner';
    private const LEARNER = 'iwp5-learner';
    private const TEXT = "# Ruhezeiten\n\nAb sofort gilt **22 Uhr**. Details im [Plan](https://intranet.example/plan) <script>steal()</script>und am Brett.";
    private const EXCERPT = 'Ruhezeiten Ab sofort gilt 22 Uhr. Details im Plan und am Brett.';

    private ?int $courseId = null;
    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void {
        $this->cleanUp();
        $users = Server::get(IUserManager::class);
        foreach ([self::OWNER, self::LEARNER] as $uid) {
            $this->assertNotFalse($users->createUser($uid, 'Iwp5-' . bin2hex(random_bytes(8)) . '!Aa'));
            Server::get(IConfig::class)->setUserValue($uid, 'core', 'lang', 'de');
        }
        $owner = $users->get(self::OWNER);
        $this->assertNotNull($owner);
        Server::get(IGroupManager::class)->get('admin')?->addUser($owner); // an instructor

        $apps = Server::get(IAppManager::class);
        // Fail, never skip: without the activity app this test proves nothing.
        $this->assertTrue($apps->isEnabledForAnyone('activity'), 'the activity app ships enabled with Nextcloud');
        $apps->loadApp('activity');

        $course = Server::get(CourseService::class)->create('Hausordnung WP5', null, null, self::OWNER, CourseService::PROFILE_NOTICE, 10);
        $this->courseId = (int)$course->getId();
    }

    protected function tearDown(): void {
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

    public function testTheTextReachesThePersonAsAnExcerptInStreamAndBell(): void {
        $this->assertSame(NoticeSetting::ID, Server::get(IActivityManager::class)->getSettingById(NoticeSetting::ID)->getIdentifier(), 'the settings row exists');

        $created = Server::get(NoticeDocumentService::class)->upload($this->courseId, self::OWNER, $this->upload('hausordnung.md', "# Hausordnung\n"), 'Hausordnung');
        $docId = (int)$created['document_id'];
        Server::get(NoticeService::class)->update($this->courseId, self::OWNER, ['body_md' => self::TEXT]);
        Server::get(NoticeAssignmentService::class)->addAssignees($this->courseId, [self::LEARNER], self::OWNER);
        $this->assertSame([], $this->rows('activity', 'affecteduser'), 'a draft tells nobody');

        Server::get(NoticeService::class)->publish($this->courseId, self::OWNER);

        $rows = $this->rows('activity', 'affecteduser');
        $this->assertCount(1, $rows, 'one activity for the person');
        $row = $rows[0];
        $this->assertSame([NoticeSetting::ID, ActivityPublisher::SUBJECT_NOTICE_ASSIGNED, ActivityPublisher::AUTHOR], [$row['type'], $row['subject'], $row['user']]);
        $params = json_decode((string)$row['subjectparams'], true);
        $this->assertSame(['course_id', 'course_title', 'due_at'], array_keys($params));
        $this->assertStringNotContainsString('Ruhezeiten', (string)$row['subjectparams'], 'the text is never stored in the activity');
        $this->assertStringNotContainsString(self::LEARNER, (string)$row['subjectparams']);
        $dueAt = (int)$params['due_at'];
        $this->assertGreaterThan(time() + 9 * 86400, $dueAt);
        $this->assertCount(1, $this->rows('activity_mq', 'amq_affecteduser'), 'email on by default: queued');

        // the queue reads who has something open through the report service, fetched from the
        // app's container when it sends (injecting it would be a cycle); a broken lookup would
        // fall back silently, so the lookup itself is checked here
        $queue = Server::get(\OCA\Learning\Service\Notice\NoticeNotificationQueue::class);
        $open = (new \ReflectionMethod($queue, 'openDues'))->invoke(
            $queue, $this->courseId, Server::get(\OCA\Learning\Db\NoticeAssignmentMapper::class)->findByCourse($this->courseId),
        );
        $this->assertIsArray($open, 'the report service was found in the container');
        $this->assertSame($dueAt, $open[self::LEARNER]['due_at'] ?? null, 'and the bell names the open date it reports');

        // the stream, as the activity app builds it
        $entries = $this->streamEntries(self::LEARNER);
        $this->assertCount(1, $entries);
        $this->assertStringStartsWith('Hausordnung WP5: Bitte bis ', (string)$entries[0]['subject']);
        // the subject ends in a short excerpt of the text, because the email shows the subject only
        $this->assertStringEndsWith(' lesen und bestätigen – „' . self::EXCERPT . '“', (string)$entries[0]['subject']);
        $this->assertSame(self::EXCERPT, $entries[0]['message']);

        // the email: the activity app puts the subject only into it, and the subject carries
        // the title and the date
        $digest = $this->digestItems();
        $this->assertCount(1, $digest);
        $this->assertStringContainsString('Hausordnung WP5', $digest[0]);
        $this->assertStringContainsString('lesen und bestätigen', $digest[0]);
        $this->assertStringContainsString(self::EXCERPT, $digest[0], 'the email carries the text');
        $this->assertStringNotContainsString('<script', $digest[0]);

        // the bell, as the Notifier prepares it for the person
        $bell = $this->bell('notice_assigned', ['course_id' => $this->courseId, 'due_at' => $dueAt], true);
        $this->assertStringStartsWith($bell->getParsedSubject(), (string)$entries[0]['subject'], 'bell and stream say the same; the bell shows the text as its message');
        $this->assertSame(self::EXCERPT, $bell->getParsedMessage());

        // a new version: a second activity naming the document; the older version's bell is done
        sleep(1);
        Server::get(NoticeDocumentService::class)->publishVersion($this->courseId, $docId, self::OWNER, $this->upload('hausordnung.md', "# Hausordnung neu\n"), null);
        $versions = array_values(array_filter($this->rows('activity', 'affecteduser'), static fn (array $r): bool => $r['subject'] === ActivityPublisher::SUBJECT_NOTICE_VERSION));
        $this->assertCount(1, $versions);
        $vParams = json_decode((string)$versions[0]['subjectparams'], true);
        $this->assertSame(['course_id', 'course_title', 'document_id', 'version_no', 'due_at'], array_keys($vParams));
        $this->assertSame([$docId, 2], [$vParams['document_id'], $vParams['version_no']]);
        $this->assertNotNull($this->bell('notice_version_published', ['course_id' => $this->courseId, 'document_id' => $docId, 'version_no' => 2, 'due_at' => (int)$vParams['due_at']])->getParsedMessage());
        sleep(1);
        Server::get(NoticeDocumentService::class)->publishVersion($this->courseId, $docId, self::OWNER, null, null, NoticeDocumentService::REASON_RECONFIRM);
        $this->expectException(AlreadyProcessedException::class);
        $this->bell('notice_version_published', ['course_id' => $this->courseId, 'document_id' => $docId, 'version_no' => 2, 'due_at' => (int)$vParams['due_at']]);
    }

    /** @param array<string, int> $params */
    private function bell(string $subject, array $params, bool $fromContainer = false): \OCP\Notification\INotification {
        $n = Server::get(INotificationManager::class)->createNotification();
        $n->setApp('learning')->setUser(self::LEARNER)->setDateTime(new \DateTime())->setObject('notice', (string)$this->courseId)->setSubject($subject, $params);
        if ($fromContainer) {
            // the Notifier as Nextcloud builds it: its notice content must be wired, or every
            // notice bell would be dropped as unknown
            return Server::get(Notifier::class)->prepare($n, 'de');
        }
        // a new Notifier with its own content cache for each bell, as each request has one
        $notifier = new Notifier(
            Server::get(IFactory::class), Server::get(\OCP\IURLGenerator::class), null, null, null,
            new NoticeNotificationContent(
                Server::get(\OCA\Learning\Db\NoticeMapper::class), Server::get(\OCA\Learning\Db\NoticeAssignmentMapper::class),
                Server::get(\OCA\Learning\Db\NoticeVersionMapper::class), Server::get(\OCA\Learning\Db\CourseMapper::class),
                Server::get(\OCA\Learning\Service\Notice\NoticeReportService::class), Server::get(\OCP\IDateTimeFormatter::class),
                Server::get(LoggerInterface::class),
            ),
        );
        return $notifier->prepare($n, 'de');
    }

    /** @return list<array<string, mixed>> this course's Learning rows of the learner */
    private function rows(string $table, string $column): array {
        $qb = Server::get(IDBConnection::class)->getQueryBuilder();
        $qb->select('*')->from($table)
            ->where($qb->expr()->eq($column, $qb->createNamedParameter(self::LEARNER)))
            ->andWhere($qb->expr()->eq($table === 'activity' ? 'app' : 'amq_appid', $qb->createNamedParameter('learning')))
            ->orderBy($table === 'activity' ? 'activity_id' : 'mail_id', 'ASC');
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        return array_values(array_filter($rows, fn (array $r): bool => str_contains((string)($r['subjectparams'] ?? $r['amq_subjectparams']), '"course_id":' . $this->courseId)));
    }

    /** @return list<array<string, mixed>> the user's Learning stream entries, as the activity app builds them */
    private function streamEntries(string $uid): array {
        $l = Server::get(IFactory::class)->get('activity', 'de');
        $groupHelper = new \OCA\Activity\GroupHelper($l, Server::get(IActivityManager::class), Server::get(IValidator::class), Server::get(LoggerInterface::class));
        $data = Server::get(\OCA\Activity\Data::class)->get($groupHelper, Server::get(\OCA\Activity\UserSettings::class), $uid, 0, 50, 'desc', 'all');
        return array_values(array_filter($data['data'], static fn (array $activity): bool => $activity['app'] === 'learning'));
    }

    /**
     * The HTML of each item of the learner's next activity email, built from the mail queue the
     * way MailQueueHandler::sendEmailToUser() does (ExamAttemptsActivity87Test::digestItems()).
     *
     * @return list<string>
     */
    private function digestItems(): array {
        $provider = Server::get(Provider::class);
        $handler = (new \ReflectionClass(\OCA\Activity\MailQueueHandler::class))->newInstanceWithoutConstructor();
        $toHtml = new \ReflectionMethod(\OCA\Activity\MailQueueHandler::class, 'getHTMLSubject');
        $items = [];
        foreach ($this->rows('activity_mq', 'amq_affecteduser') as $row) {
            $event = Server::get(IActivityManager::class)->generateEvent();
            $event->setApp((string)$row['amq_appid'])
                ->setType((string)$row['amq_type'])
                ->setAffectedUser((string)$row['amq_affecteduser'])
                ->setTimestamp((int)$row['amq_timestamp'])
                ->setSubject((string)$row['amq_subject'], (array)json_decode((string)$row['amq_subjectparams'], true))
                ->setObject((string)$row['object_type'], (int)$row['object_id']);
            $provider->parse('de', $event);
            $this->assertTrue($event->isValidParsed(), 'valid for the activity app: ' . $row['amq_subject']);
            $items[] = (string)$toHtml->invoke($handler, $event);
        }
        return $items;
    }

    private function upload(string $name, string $content): NoticeUpload {
        $path = tempnam(sys_get_temp_dir(), 'iwp5');
        $this->assertNotFalse($path);
        file_put_contents($path, $content);
        $this->tmpFiles[] = $path;
        return new NoticeUpload($name, $path);
    }

    private function cleanUp(): void {
        $db = Server::get(IDBConnection::class);
        foreach (['activity' => 'affecteduser', 'activity_mq' => 'amq_affecteduser', 'notifications' => 'user'] as $table => $column) {
            $qb = $db->getQueryBuilder();
            $qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter([self::OWNER, self::LEARNER], IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement();
        }
        $users = Server::get(IUserManager::class);
        foreach ([self::OWNER, self::LEARNER] as $uid) {
            $users->get($uid)?->delete();
        }
    }
}
