<?php
declare(strict_types=1);
namespace OCA\Learning\Tests\Unit\Controller;

use OCA\Learning\Controller\SettingsController;
use OCA\Learning\Service\AuditCheckpointService;
use OCA\Learning\Service\KeyService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

/**
 * GitHub #104: the admin switches the assistant (VirtuProf) and the introduction off for
 * everyone.
 *
 * - saveAdmin() stores both, and a client that does not send them (one from before #104) changes
 *   neither: a String default of 'yes' would turn the assistant back on with every save of an
 *   unrelated setting ([[feedback_request_payload_contracts]]).
 * - getPersonal() hands both to every user, read-only, next to the user's own choice.
 * - savePersonal() keeps the user's own assistant choice while the admin has it off: the page
 *   cannot show that choice then, so what it sends back is not a decision.
 */
#[AllowMockObjectsWithoutExpectations]
class SettingsAdminSwitches104Test extends TestCase {

    /** @var array<string, string> app values the controller reads */
    private array $appValues = [];
    /** @var array<string, string> app values written */
    private array $appWritten = [];
    /** @var array<string, string> user values written */
    private array $userWritten = [];

    private function makeController(): SettingsController {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(
            fn(string $app, string $key, string $default = ''): string => $this->appValues[$key] ?? $default
        );
        $config->method('getUserValue')->willReturnCallback(
            fn(string $uid, string $app, string $key, string $default = ''): string => $default
        );
        $config->method('setAppValue')->willReturnCallback(function (string $app, string $key, string $value): void {
            $this->appWritten[$key] = $value;
        });
        $config->method('setUserValue')->willReturnCallback(function (string $uid, string $app, string $key, string $value): void {
            $this->userWritten[$key] = $value;
        });

        return new SettingsController(
            'learning',
            $this->createMock(IRequest::class),
            $config,
            $this->createMock(IDBConnection::class),
            $this->createMock(KeyService::class),
            $this->createMock(AuditCheckpointService::class),
            $this->createMock(\OCA\Learning\Service\Llm\ConnectionStore::class),
            $this->createMock(\OCA\Learning\Service\Llm\ApiKeyStore::class),
            $this->createMock(\OCA\Learning\Service\RoleService::class),
            'alice'
        );
    }

    public function testSaveAdminStoresBothSwitches(): void {
        $response = $this->makeController()->saveAdmin(
            'yes', 'de', 2, 'yes',
            virtuprof_available: 'no',
            onboarding_enabled: 'no',
        );

        $this->assertSame(200, $response->getStatus());
        $this->assertSame('no', $this->appWritten['virtuprof_available'] ?? null);
        $this->assertSame('no', $this->appWritten['onboarding_enabled'] ?? null);
    }

    public function testSaveAdminWithoutTheSwitchesLeavesThemAlone(): void {
        $this->makeController()->saveAdmin('yes', 'de', 2, 'yes');

        $this->assertArrayNotHasKey('virtuprof_available', $this->appWritten);
        $this->assertArrayNotHasKey('onboarding_enabled', $this->appWritten);
    }

    public function testAnythingButNoCountsAsOn(): void {
        $this->makeController()->saveAdmin('yes', 'de', 2, 'yes', virtuprof_available: 'maybe', onboarding_enabled: 'yes');

        $this->assertSame('yes', $this->appWritten['virtuprof_available']);
        $this->assertSame('yes', $this->appWritten['onboarding_enabled']);
    }

    public function testPersonalSettingsCarryTheAdminSwitches(): void {
        $this->appValues = ['virtuprof_available' => 'no', 'onboarding_enabled' => 'no'];
        $data = $this->makeController()->getPersonal()->getData();

        $this->assertFalse($data['virtuprof_available']);
        $this->assertFalse($data['onboarding_enabled']);
        // the user's own choice is still reported as it is stored
        $this->assertSame('yes', $data['virtuprof_enabled']);
    }

    public function testPersonalSettingsCountMissingSwitchesAsOn(): void {
        $data = $this->makeController()->getPersonal()->getData();

        $this->assertTrue($data['virtuprof_available']);
        $this->assertTrue($data['onboarding_enabled']);
    }

    public function testSavingPersonalSettingsKeepsTheOwnChoiceWhileTheAdminHasTheAssistantOff(): void {
        $this->appValues = ['virtuprof_available' => 'no'];
        $this->makeController()->savePersonal('yes', 'yes', '', 'no');

        $this->assertArrayNotHasKey('virtuprof_enabled', $this->userWritten);
        $this->assertSame('yes', $this->userWritten['notifications_enabled'] ?? null);
    }

    public function testSavingPersonalSettingsStoresTheOwnChoiceWhileTheAssistantIsAvailable(): void {
        $this->makeController()->savePersonal('yes', 'yes', '', 'no');

        $this->assertSame('no', $this->userWritten['virtuprof_enabled'] ?? null);
    }
}
