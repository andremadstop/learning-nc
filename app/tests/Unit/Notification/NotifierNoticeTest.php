<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Notification;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeVersion;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Notification\Notifier;
use OCA\Learning\Service\Notice\NoticeNotificationContent;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * WP5: the notice bell as its recipient sees it. Title, due date and the excerpt of the
 * explanatory text are read when the bell is rendered, never stored in it:
 *  - an active assignee sees "<course>: please read and confirm by <date>" and the excerpt;
 *  - a notice without text (or whose text was deleted) shows the subject without a message;
 *  - someone who left keeps the subject but sees no text and no course link;
 *  - a bell of a superseded version, of a notice that is gone or of someone who confirmed
 *    everything is done (AlreadyProcessedException), so Nextcloud removes it.
 */
#[AllowMockObjectsWithoutExpectations]
final class NotifierNoticeTest extends TestCase {
    private const DUE = 1_766_000_000;

    private ?Notice $notice;
    private ?NoticeAssignment $assignment;
    private ?int $latestVersion = 2;
    private string $state = 'open';
    /** @var array<string, mixed> */
    private array $set = [];

    protected function setUp(): void {
        $this->notice = new Notice();
        $this->notice->setCourseId(42);
        $this->notice->setPublishedAt(1_765_000_000);
        $this->notice->setTimezone('Europe/Berlin');
        $this->notice->setBodyMd("# Neue Ruhezeiten\n\nBitte **lesen**: [Plan](https://intranet.example/plan) <script>alert(1)</script>ab sofort.");
        $this->assignment = new NoticeAssignment();
        $this->assignment->setLeftAt(null);
        $this->latestVersion = 2;
        $this->state = 'open';
        $this->set = [];
    }

    private function notifier(): Notifier {
        $l = $this->createMock(IL10N::class);
        $l->method('t')->willReturnCallback(static fn (string $text, array $params = []): string => vsprintf(str_replace(['%1$s', '%2$s'], ['%s', '%s'], $text), $params));
        $factory = $this->createMock(IFactory::class);
        $factory->method('get')->willReturn($l);
        $urls = $this->createMock(IURLGenerator::class);
        $urls->method('linkToRouteAbsolute')->willReturn('https://nc.example/apps/learning/');
        $urls->method('imagePath')->willReturn('/apps/learning/img/app-dark.svg');
        $urls->method('getAbsoluteURL')->willReturnArgument(0);
        return new Notifier($factory, $urls, null, null, null, $this->content());
    }

    private function content(): NoticeNotificationContent {
        $notices = $this->createMock(NoticeMapper::class);
        $notices->method('findByCourse')->willReturnCallback(fn (): Notice => $this->notice ?? throw new DoesNotExistException('gone'));
        $assignments = $this->createMock(NoticeAssignmentMapper::class);
        $assignments->method('findByCourseAndUser')->willReturnCallback(fn (): NoticeAssignment => $this->assignment ?? throw new DoesNotExistException('never'));
        $versions = $this->createMock(NoticeVersionMapper::class);
        $versions->method('findLatest')->willReturnCallback(fn (int $c, int $d): ?NoticeVersion => $this->latestVersion === null ? null
            : NoticeVersion::fromRow(['id' => 1, 'course_id' => 42, 'document_id' => $d, 'version_no' => $this->latestVersion]));
        $courses = $this->createMock(CourseMapper::class);
        $course = new Course();
        $course->setTitle('Hausordnung');
        $courses->method('findById')->willReturn($course);
        $reports = $this->createMock(NoticeReportService::class);
        $reports->method('learnerSummaries')->willReturnCallback(fn (string $uid, array $ids): array => [42 => ['notice_state' => $this->state, 'next_due_at' => null, 'timezone' => 'Europe/Berlin']]);
        $formatter = $this->createMock(IDateTimeFormatter::class);
        $formatter->method('formatDate')->willReturnCallback(static function (int $ts, string $format, \DateTimeZone $tz): string {
            return (new \DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('d.m.Y') . ' (' . $tz->getName() . ')';
        });
        return new NoticeNotificationContent($notices, $assignments, $versions, $courses, $reports, $formatter, $this->createMock(LoggerInterface::class));
    }

    /** @param array<string, int> $params */
    private function bell(string $subject, array $params): INotification {
        $n = $this->createMock(INotification::class);
        $n->method('getApp')->willReturn('learning');
        $n->method('getSubject')->willReturn($subject);
        $n->method('getSubjectParameters')->willReturn($params);
        $n->method('getUser')->willReturn('anna');
        $n->method('getObjectId')->willReturn('42');
        foreach (['setParsedSubject' => 'subject', 'setParsedMessage' => 'message', 'setLink' => 'link', 'setIcon' => 'icon'] as $method => $key) {
            $n->method($method)->willReturnCallback(function (string $value) use ($n, $key) {
                $this->set[$key] = $value;
                return $n;
            });
        }
        return $n;
    }

    /** @return array<string, array{string, array<string, int>, string}> */
    public static function subjects(): array {
        return [
            'assigned' => ['notice_assigned', ['course_id' => 42, 'due_at' => self::DUE], 'Hausordnung: Bitte bis %s lesen und bestätigen'],
            'version' => ['notice_version_published', ['course_id' => 42, 'document_id' => 8, 'version_no' => 2, 'due_at' => self::DUE], 'Hausordnung: Neue Version, bitte bis %s lesen und bestätigen'],
            'reminder' => ['notice_reminder', ['course_id' => 42, 'due_at' => self::DUE], 'Erinnerung – Hausordnung: Bitte bis %s lesen und bestätigen'],
        ];
    }

    /** @param array<string, int> $params */
    #[DataProvider('subjects')]
    public function testAnAssigneeSeesTitleDueDateInTheNoticeTimezoneAndTheExcerpt(string $subject, array $params, string $expected): void {
        $this->notifier()->prepare($this->bell($subject, $params), 'de');

        $date = (new \DateTimeImmutable('@' . self::DUE))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y') . ' (Europe/Berlin)';
        $this->assertSame(sprintf($expected, $date), $this->set['subject']);
        $this->assertSame('Neue Ruhezeiten Bitte lesen: Plan ab sofort.', $this->set['message']);
        $this->assertSame('https://nc.example/apps/learning/courses/42', $this->set['link']);
    }

    public function testWithoutTextTheBellHasNoMessage(): void {
        $this->notice->setBodyMd(null);
        $this->notifier()->prepare($this->bell('notice_assigned', ['course_id' => 42, 'due_at' => self::DUE]), 'de');
        $this->assertArrayHasKey('subject', $this->set);
        $this->assertArrayNotHasKey('message', $this->set);
    }

    public function testTheTextIsReadWhenRenderedSoAnEditShowsTheNewWording(): void {
        $this->notice->setBodyMd('Neue Fassung des Textes');
        $this->notifier()->prepare($this->bell('notice_assigned', ['course_id' => 42, 'due_at' => self::DUE]), 'de');
        $this->assertSame('Neue Fassung des Textes', $this->set['message']);
    }

    public function testSomeoneWhoLeftKeepsTheSubjectWithoutTheTextOrTheCourseLink(): void {
        $this->assignment->setLeftAt(1_765_500_000);
        $this->notifier()->prepare($this->bell('notice_assigned', ['course_id' => 42, 'due_at' => self::DUE]), 'de');
        $this->assertStringStartsWith('Hausordnung: Bitte bis', $this->set['subject']);
        $this->assertArrayNotHasKey('message', $this->set);
        $this->assertSame('https://nc.example/apps/learning/', $this->set['link']);
    }

    /** @return array<string, array{callable(self): void, string, array<string, int>}> */
    public static function done(): array {
        $version = ['course_id' => 42, 'document_id' => 8, 'version_no' => 2, 'due_at' => self::DUE];
        return [
            'newer version of the document' => [static function (self $t): void {
                $t->latestVersion = 3;
            }, 'notice_version_published', $version],
            'document removed' => [static function (self $t): void {
                $t->latestVersion = null;
            }, 'notice_version_published', $version],
            'everything confirmed' => [static function (self $t): void {
                $t->state = 'confirmed';
            }, 'notice_assigned', ['course_id' => 42, 'due_at' => self::DUE]],
            'notice deleted' => [static function (self $t): void {
                $t->notice = null;
            }, 'notice_assigned', ['course_id' => 42, 'due_at' => self::DUE]],
            'notice back to draft' => [static function (self $t): void {
                $t->notice->setPublishedAt(null);
            }, 'notice_reminder', ['course_id' => 42, 'due_at' => self::DUE]],
            'no due date' => [static function (self $t): void {
            }, 'notice_assigned', ['course_id' => 42]],
        ];
    }

    /**
     * @param callable(self): void $arrange
     * @param array<string, int> $params
     */
    #[DataProvider('done')]
    public function testABellThatNoLongerMattersIsDone(callable $arrange, string $subject, array $params): void {
        $arrange($this);
        $this->expectException(AlreadyProcessedException::class);
        $this->notifier()->prepare($this->bell($subject, $params), 'de');
    }

    /**
     * The activity stream shows the excerpt for a reader who reaches the course; a co-instructor
     * reaches it, so the text must already be withheld for anyone not assigned now.
     */
    public function testTheTextIsGivenOnlyToSomeoneAssignedNow(): void {
        $this->assertNotNull($this->content()->view(42, 'anna')['excerpt']);
        $this->assignment->setLeftAt(1_765_500_000);
        $this->assertSame(['state' => 'left', 'excerpt' => null], array_intersect_key($this->content()->view(42, 'anna'), ['state' => 1, 'excerpt' => 1]));
        $this->assignment = null;
        $this->assertNull($this->content()->view(42, 'anna')['excerpt']);
    }

    public function testTheCurrentVersionsBellStays(): void {
        $this->latestVersion = 2;
        $this->notifier()->prepare($this->bell('notice_version_published', ['course_id' => 42, 'document_id' => 8, 'version_no' => 2, 'due_at' => self::DUE]), 'de');
        $this->assertArrayHasKey('message', $this->set);
    }
}
