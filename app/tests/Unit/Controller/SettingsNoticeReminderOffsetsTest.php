<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Controller;

use OCA\Learning\Controller\SettingsController;
use OCA\Learning\Service\AuditCheckpointService;
use OCA\Learning\Service\KeyService;
use OCA\Learning\Service\Llm\ApiKeyStore;
use OCA\Learning\Service\Llm\ConnectionStore;
use OCA\Learning\Service\RoleService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Notices (WP6): the admin page sets the default reminder days of notices without their own
 * (app value notice_reminder_offsets, read by NoticeService::effectiveReminderOffsets()).
 *  - a valid list is stored normalised (unique, largest first);
 *  - empty means back to 3 and 0; not sent means unchanged;
 *  - an invalid list answers 400 and writes nothing at all (also none of the other settings).
 */
#[AllowMockObjectsWithoutExpectations]
final class SettingsNoticeReminderOffsetsTest extends TestCase {
    /** @var array<string, string> app values written */
    private array $written = [];
    /** @var array<string, string> app values stored */
    private array $stored = [];

    private function controller(): SettingsController {
        $config = $this->createMock(IConfig::class);
        $config->method('setAppValue')->willReturnCallback(function (string $app, string $key, string $value): void {
            $this->written[$key] = $value;
        });
        $config->method('getAppValue')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->stored[$key] ?? $default);
        return new SettingsController(
            'learning', $this->createMock(IRequest::class), $config, $this->createMock(IDBConnection::class),
            $this->createMock(KeyService::class), $this->createMock(AuditCheckpointService::class),
            $this->createMock(ConnectionStore::class), $this->createMock(ApiKeyStore::class),
            $this->createMock(RoleService::class), 'admin',
        );
    }

    private function save(?string $offsets): int {
        $this->written = [];
        return $this->controller()->saveAdmin('yes', 'de', 2, 'yes', null, 'no', 5, 10, null, 'ollama', 'http://localhost:11434', 'llama3', 'no', 'no', '', $offsets)->getStatus(); // '' = gemini_model (voice tutor), then the reminder days
    }

    public function testAValidListIsStoredNormalised(): void {
        $this->assertSame(200, $this->save(' 0, 7,3,7 '));
        $this->assertSame('7,3,0', $this->written['notice_reminder_offsets']);
    }

    public function testEmptyMeansTheDefaultAndNotSentMeansUnchanged(): void {
        $this->assertSame(200, $this->save(''));
        $this->assertSame('3,0', $this->written['notice_reminder_offsets']);
        $this->assertSame(200, $this->save(null));
        $this->assertArrayNotHasKey('notice_reminder_offsets', $this->written);
    }

    public function testAnInvalidListWritesNothing(): void {
        foreach (['61', '3,x', '-1', '1,2,3,4,5,6'] as $invalid) {
            $this->assertSame(400, $this->save($invalid), $invalid);
            $this->assertSame([], $this->written, 'nothing written for ' . $invalid);
        }
    }

    public function testTheAdminPageReadsTheStoredValue(): void {
        // getAdmin() returns noticeReminderOffsets() as notice_reminder_offsets
        $read = new \ReflectionMethod(SettingsController::class, 'noticeReminderOffsets');
        $this->stored = ['notice_reminder_offsets' => '5,1'];
        $this->assertSame('5,1', $read->invoke($this->controller()));
        $this->stored = ['notice_reminder_offsets' => 'garbage'];
        $this->assertSame('3,0', $read->invoke($this->controller()), 'an unreadable value shows the default');
    }
}
