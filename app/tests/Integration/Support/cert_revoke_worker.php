<?php
/**
 * Child process for CertificateRevokeRaceTest: boots Nextcloud, loads the certificate (still
 * open), reports READY, blocks until the test writes GO to its stdin, then withdraws it on its own
 * database connection and prints "FIRST" or "REPEAT".
 *
 * Usage: php cert_revoke_worker.php <verification_id> <service|occ> <actor>
 *   service  CertificateRevocationService with the certificate loaded before GO, as a request does
 *   occ      the learning:cert:revoke command
 *
 * An error prints FAILED <class>: <message> (exit 1). A process that ends without a line is
 * caught by the test: it expects exactly one FIRST and REPEAT from everybody else.
 */
declare(strict_types=1);

require_once '/var/www/html/lib/base.php';

use OCA\Learning\Command\RevokeCertificateCommand;
use OCA\Learning\Db\CertificateMapper;
use OCA\Learning\Service\CertificateRevocationService;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

[$_, $vid, $path, $actor] = $argv;
// A CLI process loads neither app by itself; without the notifications app no bell is stored.
foreach (['notifications', 'learning'] as $app) {
	\OCP\Server::get(\OCP\App\IAppManager::class)->loadApp($app);
}
$certificate = \OCP\Server::get(CertificateMapper::class)->findByVerificationId($vid);
$revocations = \OCP\Server::get(CertificateRevocationService::class);
$command = \OCP\Server::get(RevokeCertificateCommand::class);

fwrite(STDOUT, ($certificate->getRevokedAt() === null ? 'READY' : 'ALREADY REVOKED') . "\n");
fflush(STDOUT);
if (trim((string)fgets(STDIN)) !== 'GO') {
	fwrite(STDOUT, "NO-GO\n");
	exit(2);
}

try {
	if ($path === 'occ') {
		$output = new BufferedOutput();
		$code = $command->run(new ArrayInput(['certificateId' => $vid]), $output);
		$text = trim($output->fetch());
		if ($code !== 0) {
			throw new \RuntimeException("occ exit $code: $text");
		}
		$first = !str_contains($text, 'already withdrawn');
	} else {
		$first = $revocations->revoke($certificate, $actor);
	}
	fwrite(STDOUT, ($first ? 'FIRST' : 'REPEAT') . "\n");
} catch (\Throwable $e) {
	fwrite(STDOUT, 'FAILED ' . get_class($e) . ': ' . $e->getMessage() . "\n");
	exit(1);
}
exit(0);
