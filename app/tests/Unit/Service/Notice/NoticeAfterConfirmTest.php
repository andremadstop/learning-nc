<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeLock;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCA\Learning\Service\Notice\NoticeService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * After a confirmation the person's bells of that notice are done (object 'notice', course id);
 * a normal course is left alone, and a failing notification backend is only logged.
 */
#[AllowMockObjectsWithoutExpectations]
class NoticeAfterConfirmTest extends TestCase {
    private function service(NoticeMapper $mapper, INotificationManager $notifications, ?NoticeReportService $report = null, ?NoticeAssignmentMapper $assignments = null): NoticeService {
        return new NoticeService(
            $mapper, $this->createMock(IAppConfig::class), $this->createMock(IConfig::class), $this->createMock(ITimeFactory::class),
            $this->createMock(NoticeDocumentService::class), $this->createMock(NoticeVersionMapper::class),
            $assignments ?? $this->createMock(NoticeAssignmentMapper::class), $this->createMock(CourseVideoMapper::class),
            $this->createMock(DocumentService::class), $this->createMock(AuditService::class), $this->createMock(IDBConnection::class),
            $this->createMock(NoticeLock::class), $this->createMock(NoticeAssignmentService::class), $notifications,
            $this->createMock(LoggerInterface::class), $report ?? $this->createMock(NoticeReportService::class),
        );
    }

    /**
     * Codex review: a notice with documents A and B. Confirming A must not take away the bell
     * that still reminds of B (its slot was delivered and would never ring again); confirming the
     * last open one does.
     */
    public function testTheBellStaysWhileAnotherDocumentIsOpen(): void {
        $mapper = $this->createMock(NoticeMapper::class);
        $mapper->method('findByCourse')->with(42)->willReturn(new Notice());
        $assignment = new NoticeAssignment();
        $assignments = $this->createMock(NoticeAssignmentMapper::class);
        $assignments->method('findByCourseAndUser')->with(42, 'lea')->willReturn($assignment);
        $report = $this->createMock(NoticeReportService::class);
        $report->method('openDues')->with(42, [$assignment])->willReturnOnConsecutiveCalls(
            ['lea' => ['due_at' => 1000, 'document_ids' => [8]]],
            [],
        );
        $notification = $this->createMock(INotification::class);
        $notification->method('setApp')->willReturnSelf();
        $notification->method('setUser')->willReturnSelf();
        $notification->method('setObject')->willReturnSelf();
        $notifications = $this->createMock(INotificationManager::class);
        $notifications->method('createNotification')->willReturn($notification);
        $notifications->expects($this->once())->method('markProcessed');

        $service = $this->service($mapper, $notifications, $report, $assignments);
        $service->afterConfirm(42, 'lea'); // A confirmed, B still open: the bell stays
        $service->afterConfirm(42, 'lea'); // B confirmed: nothing open, the bell is done
    }

    public function testTheBellsOfTheNoticeAreMarkedDone(): void {
        $mapper = $this->createMock(NoticeMapper::class);
        $mapper->method('findByCourse')->with(42)->willReturn(new Notice());
        $notification = $this->createMock(INotification::class);
        $notification->expects($this->once())->method('setApp')->with('learning')->willReturnSelf();
        $notification->expects($this->once())->method('setUser')->with('lea')->willReturnSelf();
        $notification->expects($this->once())->method('setObject')->with('notice', '42')->willReturnSelf();
        $notifications = $this->createMock(INotificationManager::class);
        $notifications->method('createNotification')->willReturn($notification);
        $notifications->expects($this->once())->method('markProcessed')->with($notification);

        $this->service($mapper, $notifications)->afterConfirm(42, 'lea');
    }

    public function testANormalCourseIsLeftAlone(): void {
        $mapper = $this->createMock(NoticeMapper::class);
        $mapper->method('findByCourse')->willThrowException(new DoesNotExistException('none'));
        $notifications = $this->createMock(INotificationManager::class);
        $notifications->expects($this->never())->method('markProcessed');

        $this->service($mapper, $notifications)->afterConfirm(42, 'lea');
    }

    public function testAFailingBackendIsOnlyLogged(): void {
        $mapper = $this->createMock(NoticeMapper::class);
        $mapper->method('findByCourse')->willReturn(new Notice());
        $notifications = $this->createMock(INotificationManager::class);
        $notifications->method('createNotification')->willThrowException(new \RuntimeException('down'));

        $this->service($mapper, $notifications)->afterConfirm(42, 'lea');
        $this->addToAssertionCount(1);
    }
}
