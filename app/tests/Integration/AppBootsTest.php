<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/** Smoke test: the app is installed and enabled in a real Nextcloud and its DI container boots. */
final class AppBootsTest extends TestCase {
	public function testAppEnabled(): void {
		$appManager = Server::get(IAppManager::class);

		$this->assertTrue($appManager->isEnabledForAnyone(Application::APP_ID), 'learning is not enabled');

		// simplexml_load_file() is blocked by Nextcloud's external entity loader; read the file first.
		$info = simplexml_load_string((string)file_get_contents(__DIR__ . '/../../appinfo/info.xml'));
		$this->assertNotFalse($info);
		$this->assertSame((string)$info->version, $appManager->getAppVersion(Application::APP_ID, false));

		$this->assertInstanceOf(Application::class, Server::get(Application::class));
	}

	/**
	 * Audit #206: boot() no longer registers the timed jobs on every request. Nextcloud must have
	 * registered every job of <background-jobs> when it installed the app, or the reminders, the
	 * audit checkpoints and the retention job would silently never run.
	 */
	public function testEveryDeclaredBackgroundJobIsRegistered(): void {
		$info = simplexml_load_string((string)file_get_contents(__DIR__ . '/../../appinfo/info.xml'));
		$this->assertNotFalse($info);
		$jobs = Server::get(IJobList::class);
		$declared = 0;
		foreach ($info->{'background-jobs'}->job as $job) {
			$class = trim((string)$job);
			$declared++;
			$this->assertTrue($jobs->has($class, null), "$class is not in the job list");
		}
		$this->assertGreaterThan(1, $declared);
	}

	/**
	 * Every <command> of info.xml resolves to a console command, so occ lists it; among them
	 * learning:notices:verify (a command missing there exists only for tests).
	 */
	public function testEveryDeclaredCommandResolves(): void {
		$info = simplexml_load_string((string)file_get_contents(__DIR__ . '/../../appinfo/info.xml'));
		$this->assertNotFalse($info);
		$names = [];
		foreach ($info->commands->command as $command) {
			$instance = Server::get(trim((string)$command));
			$this->assertInstanceOf(\Symfony\Component\Console\Command\Command::class, $instance);
			$names[] = $instance->getName();
		}
		$this->assertContains('learning:notices:verify', $names);
		$this->assertContains('learning:audit:verify', $names);
	}
}
