<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeDeadline;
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
use PHPUnit\Framework\TestCase;

/**
 * The notice row: deadline bounds and the timezone it counts in. The timezone comes from the app
 * setting, then the server's default_timezone, then UTC, and never from PHP's process default,
 * which differs between cron, web and occ.
 */
#[AllowMockObjectsWithoutExpectations]
class NoticeServiceTest extends TestCase {
    private string $phpDefault;

    protected function setUp(): void {
        $this->phpDefault = date_default_timezone_get();
    }

    protected function tearDown(): void {
        date_default_timezone_set($this->phpDefault);
    }

    private function service(string $appTz, string $systemTz, ?NoticeMapper $mapper = null): NoticeService {
        $app = $this->createMock(IAppConfig::class);
        $app->method('getValueString')->willReturnCallback(
            static fn (string $a, string $key, string $default = '') => $a === 'learning' && $key === 'notice_timezone' ? $appTz : $default,
        );
        $config = $this->createMock(IConfig::class);
        $config->method('getSystemValueString')->willReturnCallback(
            static fn (string $key, string $default = '') => $key === 'default_timezone' ? $systemTz : $default,
        );
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(1_765_000_000);
        return new NoticeService(
            $mapper ?? $this->createMock(NoticeMapper::class), $app, $config, $time,
            $this->createMock(NoticeDocumentService::class), $this->createMock(NoticeVersionMapper::class),
            $this->createMock(NoticeAssignmentMapper::class), $this->createMock(CourseVideoMapper::class),
            $this->createMock(DocumentService::class), $this->createMock(AuditService::class), $this->createMock(IDBConnection::class),
            $this->createMock(NoticeLock::class), $this->createMock(NoticeAssignmentService::class),
            $this->createMock(INotificationManager::class), $this->createMock(LoggerInterface::class),
            $this->createMock(\OCA\Learning\Service\Notice\NoticeReportService::class),
        );
    }

    public function testAppSettingComesFirst(): void {
        $this->assertSame('Europe/Berlin', $this->service('Europe/Berlin', 'America/New_York')->configuredTimezone());
    }

    public function testServerDefaultIsTheSecondChoice(): void {
        $this->assertSame('America/New_York', $this->service('', 'America/New_York')->configuredTimezone());
        // an unknown name in the app setting does not win over a valid server default
        $this->assertSame('America/New_York', $this->service('Mars/Olympus', 'America/New_York')->configuredTimezone());
    }

    public function testFallsBackToUtcAndIgnoresThePhpDefault(): void {
        date_default_timezone_set('Asia/Tokyo');
        $this->assertSame('UTC', $this->service('', '')->configuredTimezone());
        $this->assertSame('UTC', $this->service('nonsense', ' ')->configuredTimezone());
    }

    public function testTimezoneHelperTrimsAndSkipsEmptyCandidates(): void {
        $this->assertSame('Europe/Vienna', NoticeDeadline::timezone(null, '', ' Europe/Vienna '));
        $this->assertSame(NoticeDeadline::FALLBACK_TIMEZONE, NoticeDeadline::timezone());
    }

    /** @return array<string, array{?int, ?int}> */
    public static function deadlines(): array {
        return [
            'not given' => [null, 10],
            'lower bound' => [1, 1],
            'upper bound' => [365, 365],
            'zero' => [0, null],
            'negative' => [-5, null],
            'over a year' => [366, null],
        ];
    }

    #[DataProvider('deadlines')]
    public function testDeadlineBounds(?int $given, ?int $expected): void {
        if ($expected === null) {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('invalid_deadline');
        }
        $this->assertSame($expected, NoticeService::normalizeDeadlineDays($given));
    }

    public function testCreateForInsertsADraftWithDeadlineAndTimezone(): void {
        $mapper = $this->createMock(NoticeMapper::class);
        $mapper->expects($this->once())->method('insert')->willReturnCallback(static fn (Notice $n): Notice => $n);
        $course = new Course();
        $course->setId(42);

        $notice = $this->service('Europe/Berlin', '', $mapper)->createFor($course, 14);

        $this->assertSame(42, $notice->getCourseId());
        $this->assertSame(14, $notice->getDeadlineDays());
        $this->assertSame('Europe/Berlin', $notice->getTimezone());
        $this->assertNull($notice->getPublishedAt(), 'a new notice is a draft');
        $this->assertNull($notice->getBodyMd());
        $this->assertSame(1_765_000_000, $notice->getCreatedAt());
        $this->assertSame(1_765_000_000, $notice->getUpdatedAt());
    }

    public function testCreateForRefusesAnInvalidDeadline(): void {
        $mapper = $this->createMock(NoticeMapper::class);
        $mapper->expects($this->never())->method('insert');
        $course = new Course();
        $course->setId(42);
        $this->expectException(\InvalidArgumentException::class);
        $this->service('', '', $mapper)->createFor($course, 0);
    }
}
