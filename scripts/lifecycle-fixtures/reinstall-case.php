<?php
/**
 * Certificates kept over `learning:uninstall --execute --keep-certificates` and a reinstall must never count
 * for a course created afterwards. Used by scripts/lifecycle-probe.sh; run it only in a throwaway
 * container, as the web server user:
 *
 *   docker exec -u www-data <nc> php /tmp/reinstall-case.php seed    # before the uninstall
 *   docker exec -u www-data <nc> php /tmp/reinstall-case.php check   # after the reinstall
 *
 * seed creates the first course, enrolls lc-user1 and issues a certificate without expiry there.
 * check creates two courses (without the fix the first one gets the old number 1; that number is
 * also the edge case of a PostgreSQL sequence nobody has used yet), enrolls the same person in each
 * and asks the coverage report, the issuance and the verification. Everything goes through the app's services. Each check prints
 * `CHECK <name>=ok|fail`, the last line is `CHECK result=ok|fail`; exit 0 only if every check
 * passed.
 */
declare(strict_types=1);

require_once '/var/www/html/lib/base.php';

use OCA\Learning\Db\CertificateMapper;
use OCA\Learning\Service\CertificateReportService;
use OCA\Learning\Service\CertificateVerifyService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\IssuanceService;
use OCA\Learning\Service\KeyService;
use OCA\Learning\Service\PassResult;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;

const STATE_FILE = '/tmp/reinstall-case.json';
const OWNER = 'admin';
const LEARNER = 'lc-user1';

/** @return list<int> ids of the new courses, LEARNER enrolled in each */
function createCourses(string $title, int $count): array {
	$db = Server::get(IDBConnection::class);
	$ids = [];
	for ($i = 1; $i <= $count; $i++) {
		$id = (int)Server::get(CourseService::class)->create("$title $i", null, null, OWNER)->getId();
		$qb = $db->getQueryBuilder();
		$qb->update('learning_courses')
			->set('cert_enabled', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$qb = $db->getQueryBuilder();
		$qb->insert('learning_course_members')->values([
			'course_id' => $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT),
			'user_id' => $qb->createNamedParameter(LEARNER),
			'role' => $qb->createNamedParameter('student'),
			'enrolled_at' => $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$ids[] = $id;
	}
	return $ids;
}

$mode = $argv[1] ?? '';

// Nextcloud's error handler can turn an uncaught exception into exit code 0,
// so everything runs inside this try and a failure exits 1 explicitly.
try {
	Server::get(\OCP\App\IAppManager::class)->loadApp('learning');
	$issuance = Server::get(IssuanceService::class);
	$verifier = Server::get(CertificateVerifyService::class);

	if ($mode === 'seed') {
		$keys = Server::get(KeyService::class);
		if (!$keys->hasActiveKey()) {
			$keys->init();
		}
		[$courseId] = createCourses('Before the uninstall', 1);
		$issued = $issuance->issueIfPassedResult(LEARNER, $courseId, new PassResult(true, 90, 80, true, time()));
		$vid = $issued === null ? '' : (string)$issued->certificate->getVerificationId();
		$status = $verifier->verifyByVerificationId($vid)['status'];
		if (file_put_contents(STATE_FILE, json_encode(['course' => $courseId, 'vid' => $vid])) === false) {
			throw new \RuntimeException('cannot write ' . STATE_FILE);
		}
		echo "SEED certificate=$status course=$courseId\n";
		exit($status === 'valid' ? 0 : 1);
	}
	if ($mode !== 'check') {
		fwrite(STDERR, "usage: reinstall-case.php seed|check\n");
		exit(2);
	}

	$raw = file_get_contents(STATE_FILE);
	$state = $raw === false ? null : json_decode($raw, true);
	if (!is_array($state)) {
		throw new \RuntimeException(STATE_FILE . ' missing: seed did not run in this container');
	}
	$failed = false;
	$check = static function (string $name, bool $ok, string $detail) use (&$failed): void {
		echo "CHECK $name=" . ($ok ? 'ok' : 'fail') . " ($detail)\n";
		$failed = $failed || !$ok;
	};

	$kept = Server::get(CertificateMapper::class)->findByVerificationId((string)$state['vid']);
	$check('certificate_kept', (int)$kept->getCourseId() === (int)$state['course'], 'course ' . $kept->getCourseId());

	$ids = createCourses('After the reinstall', 2);
	$check('course_number_not_reused', !in_array((int)$state['course'], $ids, true),
		'old ' . $state['course'] . ', new ' . implode(', ', $ids));

	$reports = Server::get(CertificateReportService::class);
	foreach ($ids as $i => $id) {
		$n = $i + 1;
		$rows = $reports->getCoverageReport($id, OWNER, null)['rows'];
		$check("coverage_$n", count($rows) === 1 && $rows[0]['status'] === 'never_passed', $rows[0]['status'] ?? 'no row');
		$issued = $issuance->issueIfPassedResult(LEARNER, $id, new PassResult(true, 90, 80, true, time()));
		$check("own_certificate_$n", $issued !== null && $issued->wasCreated, 'a pass in the new course issues a certificate of its own');
	}

	$status = $verifier->verifyByVerificationId((string)$state['vid'])['status'];
	$check('kept_certificate_verifies', $status === 'valid', $status);

	echo 'CHECK result=' . ($failed ? 'fail' : 'ok') . "\n";
	exit($failed ? 1 : 0);
} catch (\Throwable $e) {
	echo 'ERROR ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n";
	exit(1);
}
