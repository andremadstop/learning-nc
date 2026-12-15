<?php
/**
 * Child process for NoticeGroupSyncTest: boots Nextcloud (with the app's event listeners, as any
 * request or occ call does), reports READY, blocks until the test writes GO to its stdin, then
 * does one thing and prints "OK <detail>":
 *
 *   php notice_group_worker.php job                  one run of the notice sync job
 *   php notice_group_worker.php adduser <gid> <uid>  add a person to a group (the group event)
 *
 * Every way out after GO prints exactly one line (exit 0), or FAILED <class>: <message> (exit 1);
 * a process that ends without one prints NO-RESULT from the shutdown function.
 */
declare(strict_types=1);

$reported = false;
register_shutdown_function(static function () use (&$reported): void {
	if ($reported) {
		return;
	}
	$last = error_get_last();
	fwrite(STDOUT, 'NO-RESULT ' . ($last === null
		? 'no PHP error recorded'
		: $last['message'] . ' in ' . $last['file'] . ':' . $last['line']) . "\n");
	fflush(STDOUT);
});
$report = static function (string $line) use (&$reported): void {
	$reported = true;
	fwrite(STDOUT, $line . "\n");
	fflush(STDOUT);
};

require_once '/var/www/html/lib/base.php';

use OCA\Learning\Service\Notice\NoticeSyncService;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;

$mode = $argv[1] ?? '';
Server::get(\OCP\App\IAppManager::class)->loadApp('learning');

fwrite(STDOUT, "READY\n");
fflush(STDOUT);
if (trim((string)fgets(STDIN)) !== 'GO') {
	$report('NO-GO');
	exit(2);
}

try {
	if ($mode === 'job') {
		$stats = Server::get(NoticeSyncService::class)->runBatch();
		$report('OK ' . json_encode($stats));
	} elseif ($mode === 'adduser') {
		$group = Server::get(IGroupManager::class)->get((string)($argv[2] ?? ''));
		$user = Server::get(IUserManager::class)->get((string)($argv[3] ?? ''));
		if ($group === null || $user === null) {
			throw new \RuntimeException('no such group or user');
		}
		$group->addUser($user);
		$report('OK added');
	} else {
		throw new \InvalidArgumentException('unknown mode ' . $mode);
	}
} catch (\Throwable $e) {
	$report('FAILED ' . get_class($e) . ': ' . $e->getMessage());
	exit(1);
}
exit(0);
