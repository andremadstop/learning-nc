<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseVideo;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeVersion;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\ComplianceEventTypes;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticeService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeLock;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Text, deadline, reminder days and publishing of a notice:
 *  - the text is at most 20000 characters; its change goes to the compliance chain as hashes,
 *    never as text; the same text again writes nothing;
 *  - the deadline stays 1..365, its change is recorded with the old and new value;
 *  - reminder days are normalised ("0, 3, 3" → "3,0") and bounded;
 *  - publishing needs a document, happens once, and is recorded.
 */
#[AllowMockObjectsWithoutExpectations]
class NoticeServiceEditTest extends TestCase {
    private const NOW = 1_765_000_000;

    private NoticeMapper&MockObject $mapper;
    private NoticeDocumentService&MockObject $documents;
    private NoticeVersionMapper&MockObject $versions;
    private DocumentService&MockObject $documentService;
    private AuditService&MockObject $audit;
    private NoticeAssignmentService&MockObject $assignmentService;
    /** @var list<string> what ran under the notice's lock, in order */
    private array $lockLog = [];
    private bool $locked = false;
    private Notice $notice;
    /** @var list<array{string, array<string, mixed>}> */
    private array $events = [];

    protected function setUp(): void {
        $this->assignmentService = $this->createMock(NoticeAssignmentService::class);
        $this->lockLog = [];
        $this->locked = false;
        $this->notice = new Notice();
        $this->notice->setId(1);
        $this->notice->setCourseId(42);
        $this->notice->setDeadlineDays(10);
        $this->notice->setTimezone('Europe/Berlin');
        $this->notice->setBodyMd('Alt');
        $this->notice->setBodySha256(hash('sha256', 'Alt'));

        $this->mapper = $this->createMock(NoticeMapper::class);
        $this->mapper->method('findByCourse')->willReturnCallback(fn (): Notice => $this->notice);
        $this->documents = $this->createMock(NoticeDocumentService::class);
        $this->documents->method('managedNotice')->willReturnCallback(static function (int $courseId, string $uid): Course {
            if ($uid !== 'owner') {
                throw new ForbiddenException('No permission');
            }
            $course = new Course();
            $course->setId($courseId);
            $course->setCourseType('notice');
            return $course;
        });
        $this->documents->method('uploadLimitMb')->willReturn(50);
        $this->documents->method('projectVersion')->willReturnCallback(static fn (NoticeVersion $v): array => ['version_no' => $v->getVersionNo()]);
        $this->versions = $this->createMock(NoticeVersionMapper::class);
        $this->versions->method('latestByCourse')->willReturn([]);
        $this->documentService = $this->createMock(DocumentService::class);
        $this->documentService->method('listDocuments')->willReturn([]);
        $this->audit = $this->createMock(AuditService::class);
        $this->audit->method('logComplianceEvent')->willReturnCallback(function (string $event, string $actor, array $context): void {
            $this->assertSame('owner', $actor);
            $this->events[] = [$event, $context];
        });
    }

    private function service(): NoticeService {
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $app = $this->createMock(IAppConfig::class);
        $app->method('getValueString')->willReturnCallback(static fn (string $a, string $key, string $default = '') => $default);
        $assignments = $this->createMock(NoticeAssignmentMapper::class);
        $assignments->method('countActive')->willReturn(12);
        $videos = $this->createMock(CourseVideoMapper::class);
        $video = new CourseVideo();
        $video->setId(70);
        $video->setTitle('Hausordnung');
        $videos->method('findDocumentRowsByCourse')->willReturn([7 => $video]);
        return new NoticeService(
            $this->mapper, $app, $this->createMock(IConfig::class), $time, $this->documents, $this->versions,
            $assignments, $videos, $this->documentService, $this->audit, $this->createMock(IDBConnection::class),
            $this->lock(), $this->assignmentService, $this->createMock(INotificationManager::class), $this->createMock(LoggerInterface::class),
            $this->createMock(\OCA\Learning\Service\Notice\NoticeReportService::class),
        );
    }

    /** A lock that runs the action and refuses to be taken twice (NoticeLock is not re-entrant). */
    private function lock(): NoticeLock {
        $lock = $this->createMock(NoticeLock::class);
        $lock->method('run')->willReturnCallback(function (int $courseId, callable $action): mixed {
            $this->assertSame(42, $courseId);
            $this->assertFalse($this->locked, 'the lock is not taken twice');
            $this->locked = true;
            $this->lockLog[] = 'acquire';
            try {
                return $action();
            } finally {
                $this->locked = false;
                $this->lockLog[] = 'release';
            }
        });
        return $lock;
    }

    private function assertRefused(string $code, callable $action, int $status = 400): void {
        try {
            $action();
            $this->fail('expected ' . $code);
        } catch (NoticeException $e) {
            $this->assertSame([$code, $status], [$e->errorCode(), $e->status()]);
        }
    }

    /** The upload form checks against the limit that applies, PHP's included (not only the app value). */
    public function testTheManagerViewNamesTheEffectiveUploadLimit(): void {
        $this->documents = $this->createMock(NoticeDocumentService::class);
        $course = new Course();
        $course->setId(42);
        $course->setCourseType('notice');
        $this->documents->method('managedNotice')->willReturn($course);
        $this->documents->method('maxUploadMb')->willReturn(50);
        $this->documents->expects($this->once())->method('uploadLimitMb')->willReturn(8);
        $this->assertSame(8, $this->service()->managerView(42, 'owner')['max_upload_mb']);
    }

    /** Assigned, but publishing could not give them access: counted apart from the assigned. */
    public function testTheManagerViewCountsWhoStillHasNoAccess(): void {
        $this->assignmentService->method('pendingAccess')->willReturn(['lea', 'tom']);
        $view = $this->service()->managerView(42, 'owner');
        $this->assertSame([12, 2], [$view['active_assignees'], $view['pending_access']]);
    }

    /** A failed read is an error, never "nobody is waiting". */
    public function testAFailedReadOfWhoHasNoAccessIsNotZero(): void {
        $this->assignmentService->method('pendingAccess')->willThrowException(new \RuntimeException('db down'));
        $this->expectExceptionMessage('db down');
        $this->service()->managerView(42, 'owner');
    }

    public function testATextChangeIsRecordedAsHashesOnly(): void {
        $this->mapper->expects($this->once())->method('update')->with($this->notice);
        $this->service()->update(42, 'owner', ['body_md' => 'Neu: **bitte lesen**']);

        $this->assertSame('Neu: **bitte lesen**', $this->notice->getBodyMd());
        $this->assertSame([[ComplianceEventTypes::NOTICE_TEXT_CHANGED, [
            'course_id' => 42,
            'body_sha256' => hash('sha256', 'Neu: **bitte lesen**'),
            'previous_sha256' => hash('sha256', 'Alt'),
        ]]], $this->events);
    }

    public function testTheSameTextAgainWritesNoEvent(): void {
        $this->service()->update(42, 'owner', ['body_md' => 'Alt']);
        $this->assertSame([], $this->events);
    }

    public function testAnEmptyTextIsNone(): void {
        $this->service()->update(42, 'owner', ['body_md' => "  \n "]);
        $this->assertNull($this->notice->getBodyMd());
        $this->assertNull($this->notice->getBodySha256());
        $this->assertNull($this->events[0][1]['body_sha256']);
    }

    public function testTheTextHasALimit(): void {
        $this->service()->update(42, 'owner', ['body_md' => str_repeat('ä', NoticeService::MAX_BODY_LENGTH)]);
        $this->assertRefused('body_too_long', fn () => $this->service()->update(42, 'owner', ['body_md' => str_repeat('ä', NoticeService::MAX_BODY_LENGTH + 1)]));
        $this->assertRefused('invalid_body', fn () => $this->service()->update(42, 'owner', ['body_md' => ['x']]));
    }

    public function testADeadlineChangeIsRecordedWithOldAndNew(): void {
        $this->service()->update(42, 'owner', ['deadline_days' => '14']);
        $this->assertSame(14, $this->notice->getDeadlineDays());
        $this->assertSame([[ComplianceEventTypes::NOTICE_DEADLINE_CHANGED, ['course_id' => 42, 'old' => 10, 'new' => 14]]], $this->events);

        $this->events = [];
        $this->service()->update(42, 'owner', ['deadline_days' => 14]);
        $this->assertSame([], $this->events, 'unchanged: no event');
    }

    /** @return array<string, array{mixed}> */
    public static function badDeadlines(): array {
        return ['zero' => [0], 'too long' => [366], 'text' => ['zehn'], 'null' => [null], 'float' => [10.5]];
    }

    #[DataProvider('badDeadlines')]
    public function testTheDeadlineStaysWithinOneToThreeHundredSixtyFiveDays(mixed $days): void {
        $this->assertRefused('invalid_deadline', fn () => $this->service()->update(42, 'owner', ['deadline_days' => $days]));
        $this->assertSame(10, $this->notice->getDeadlineDays());
    }

    public function testReminderDaysAreNormalised(): void {
        $this->service()->update(42, 'owner', ['reminder_offsets' => '0, 3, 3,7']);
        $this->assertSame('7,3,0', $this->notice->getReminderOffsets());
        $this->service()->update(42, 'owner', ['reminder_offsets' => [1, '2']]);
        $this->assertSame('2,1', $this->notice->getReminderOffsets());
        $this->service()->update(42, 'owner', ['reminder_offsets' => '']);
        $this->assertNull($this->notice->getReminderOffsets(), 'empty = the default');
        $this->assertSame([3, 0], $this->service()->effectiveReminderOffsets($this->notice));
        foreach (['61', '-1', 'a', '1,2,3,4,5,6', [3.5]] as $bad) {
            $this->assertRefused('invalid_reminder_offsets', fn () => $this->service()->update(42, 'owner', ['reminder_offsets' => $bad]));
        }
    }

    public function testOnlyTheInstructorsEdit(): void {
        $this->expectException(ForbiddenException::class);
        $this->service()->update(42, 'learner', ['body_md' => 'x']);
    }

    public function testPublishingNeedsADocument(): void {
        $this->mapper->expects($this->never())->method('markPublished');
        $this->assertRefused('no_document', fn () => $this->service()->publish(42, 'owner'));
        $this->assertSame([], $this->events);
    }

    private function withDocument(): void {
        $version = new NoticeVersion();
        $version->setDocumentId(7);
        $version->setVersionNo(1);
        $this->versions = $this->createMock(NoticeVersionMapper::class);
        $this->versions->method('latestByCourse')->willReturn([7 => $version]);
        $this->documentService = $this->createMock(DocumentService::class);
        $this->documentService->method('listDocuments')->willReturn([[
            'id' => 7, 'file_name' => 'a.pdf', 'file_type' => 'pdf', 'file_size' => 10, 'downloadable' => true, 'unavailable_reason' => null,
        ]]);
    }

    public function testPublishingIsRecordedOnce(): void {
        $this->withDocument();
        $this->mapper->expects($this->once())->method('markPublished')->with(42, self::NOW, 'owner')->willReturnCallback(function (): int {
            $this->notice->setPublishedAt(self::NOW);
            return 1;
        });
        // everyone assigned in the draft gets access and rounds, inside the same lock
        $this->assignmentService->expects($this->once())->method('reconcileLocked')
            ->willReturnCallback(function (Course $course, Notice $notice): array {
                $this->assertTrue($this->locked, 'reconciled under the lock publish took');
                $this->assertSame(self::NOW, $notice->getPublishedAt(), 'reconciled as published');
                $this->assertSame([[ComplianceEventTypes::NOTICE_PUBLISHED, ['course_id' => 42, 'document_count' => 1]]], $this->events, 'after the publication was recorded');
                return ['opened' => 1, 'closed' => 0];
            });
        $this->assignmentService->expects($this->never())->method('reconcile');
        $view = $this->service()->publish(42, 'owner');

        $this->assertSame(['acquire', 'release'], $this->lockLog);
        $this->assertSame([[ComplianceEventTypes::NOTICE_PUBLISHED, ['course_id' => 42, 'document_count' => 1]]], $this->events);
        $this->assertSame(self::NOW, $view['published_at']);
        $this->assertSame(12, $view['active_assignees']);
        $this->assertSame([['document_id' => 7, 'content_id' => 70, 'title' => 'Hausordnung', 'file_name' => 'a.pdf',
            'file_type' => 'pdf', 'file_size' => 10, 'downloadable' => true, 'unavailable_reason' => null,
            'version' => ['version_no' => 1]]], $view['documents']);

        $this->assertRefused('already_published', fn () => $this->service()->publish(42, 'owner'), 409);
    }

    public function testAConcurrentPublishLosesWithoutAnEvent(): void {
        $this->withDocument();
        $this->mapper->method('markPublished')->willReturn(0);
        $this->assertRefused('already_published', fn () => $this->service()->publish(42, 'owner'), 409);
        $this->assertSame([], $this->events);
    }

    public function testARemovedDocumentDoesNotCount(): void {
        $this->withDocument();
        $this->documentService = $this->createMock(DocumentService::class);
        $this->documentService->method('listDocuments')->willReturn([]);
        $this->assertRefused('no_document', fn () => $this->service()->publish(42, 'owner'));
    }
}
