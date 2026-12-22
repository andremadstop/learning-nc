<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeEvidenceStore;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCA\Learning\Service\Notice\NoticeService;
use OCA\Learning\Service\Notice\NoticeUpload;
use OCA\Learning\Service\ReportPerson;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Course type "notice", WP4, against a real Nextcloud: a linked group is followed.
 *  - through the group events: `occ group:adduser` / `group:removeuser` (a separate process with
 *    the app's listeners, as an administrator would do it) assign and release the person at once;
 *  - through the sync job: a membership written straight into the group table (a backend that
 *    sends no event, as a directory does) is found by the next job run;
 *  - `occ group:delete`: the people of the deleted group leave at once, the link goes;
 *  - the event and the job at the same moment leave exactly one ledger row.
 */
final class NoticeGroupSyncTest extends TestCase {
    private const OWNER = 'iwp4-owner';
    private const PEOPLE = ['iwp4-lea', 'iwp4-tom', 'iwp4-ida', 'iwp4-max'];
    private const GROUP = 'iwp4-staff';

    private ?int $courseId = null;
    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void {
        $this->cleanUp();
        $users = Server::get(IUserManager::class);
        foreach (array_merge([self::OWNER], self::PEOPLE) as $uid) {
            $this->assertNotFalse($users->createUser($uid, 'Iwp4-' . bin2hex(random_bytes(8)) . '!Aa'));
        }
        $groups = Server::get(IGroupManager::class);
        $owner = $users->get(self::OWNER);
        $this->assertNotNull($owner);
        $groups->get('admin')?->addUser($owner); // an instructor
        $staff = $groups->createGroup(self::GROUP);
        $this->assertNotNull($staff);
        $lea = $users->get('iwp4-lea');
        $this->assertNotNull($lea);
        $staff->addUser($lea);

        $course = Server::get(CourseService::class)->create('Aushang WP4', null, null, self::OWNER, CourseService::PROFILE_NOTICE, 10);
        $this->courseId = (int)$course->getId();
        $path = tempnam(sys_get_temp_dir(), 'iwp4');
        $this->assertNotFalse($path);
        file_put_contents($path, "# Regeln\n\nBitte lesen.\n");
        $this->tmpFiles[] = $path;
        Server::get(NoticeDocumentService::class)->upload($this->courseId, self::OWNER, new NoticeUpload('regeln.md', $path), 'Regeln');
        Server::get(NoticeService::class)->publish($this->courseId, self::OWNER);
    }

    protected function tearDown(): void {
        foreach ($this->tmpFiles as $path) {
            @unlink($path);
        }
        $this->cleanUp();
    }

    public function testEventsAndTheJobFollowTheGroup(): void {
        $assignments = Server::get(NoticeAssignmentService::class);
        $result = $assignments->addAssignees($this->courseId, [], self::OWNER, [self::GROUP]);
        $this->assertSame([self::GROUP], array_column($result['groups_linked'], 'group_id'));
        $this->assertSame(1, $result['group_members_added']);
        $this->assertSame([null, 'action'], $this->period('iwp4-lea'));
        $this->assertTrue($this->hasAccess('iwp4-lea'));
        $this->assertSame(1, $this->rounds('iwp4-lea'));
        // the report (built by the container, as the controller gets it) names the group
        $report = Server::get(NoticeReportService::class)->build($this->courseId, self::OWNER);
        $via = array_column($report['rows'], 'via', 'member_ref');
        $this->assertSame(['direct' => false, 'groups' => [self::GROUP]], $via[ReportPerson::memberRef('iwp4-lea')]);
        $this->assertSame([self::GROUP], array_column($report['groups'], 'group_id'));

        // the event: occ in its own process, with the app's listeners
        $this->occ('group:adduser', self::GROUP, 'iwp4-tom');
        $this->assertSame([null, 'event'], $this->period('iwp4-tom'), 'assigned at once through the event');
        $this->assertTrue($this->hasAccess('iwp4-tom'));
        $this->assertSame(1, $this->rounds('iwp4-tom'), 'with a round of the current version');

        $this->occ('group:removeuser', self::GROUP, 'iwp4-lea');
        $this->assertSame(['group_left', 'event'], $this->period('iwp4-lea'));
        $this->assertFalse($this->hasAccess('iwp4-lea'), 'only the access row goes');
        $this->assertSame(1, $this->rounds('iwp4-lea'), 'the round stays as evidence');

        // the job: a membership written without any event (a directory backend)
        $this->writeMembership('iwp4-ida', true);
        $this->writeMembership('iwp4-tom', false);
        $this->assertNull($this->period('iwp4-ida'), 'no event, nobody knows yet');
        $this->assertStringStartsWith('OK ', $this->runWorkers([['job']])[0]);
        $this->assertSame([null, 'job'], $this->period('iwp4-ida'));
        $this->assertTrue($this->hasAccess('iwp4-ida'));
        $this->assertSame(['group_left', 'job'], $this->period('iwp4-tom'));
        $this->assertFalse($this->hasAccess('iwp4-tom'));

        // the group deleted: its people leave at once, the link goes
        $this->occ('group:delete', self::GROUP);
        $this->assertSame(['group_deleted', 'event'], $this->period('iwp4-ida'));
        $this->assertFalse($this->hasAccess('iwp4-ida'));
        $this->assertSame([], Server::get(NoticeAssignmentService::class)->listAssignees($this->courseId, self::OWNER)['groups']);
    }

    /** A disabled account stays assigned through its group, but the report counts it apart. */
    public function testADisabledMemberStaysAssignedAndIsCountedApart(): void {
        $users = Server::get(IUserManager::class);
        $tom = $users->get('iwp4-tom');
        $this->assertNotNull($tom);
        Server::get(IGroupManager::class)->get(self::GROUP)?->addUser($tom);
        $tom->setEnabled(false);
        $result = Server::get(NoticeAssignmentService::class)->addAssignees($this->courseId, [], self::OWNER, [self::GROUP]);
        $this->assertSame(2, $result['group_members_added'], 'the disabled member is assigned as well');

        $reports = Server::get(NoticeReportService::class);
        $report = $reports->build($this->courseId, self::OWNER);
        $counts = $report['documents'][0]['counts'];
        $this->assertSame([1, 1, 1], [$counts['assigned'], $counts['open'], $counts['disabled']]);
        $this->assertSame([ReportPerson::memberRef('iwp4-lea'), ReportPerson::memberRef('iwp4-tom')], array_column($report['rows'], 'member_ref'));
        $due = $report['rows'][1]['documents'][0]['due_at'];
        $this->assertNotNull($due);

        $tom->setEnabled(true);
        $report = $reports->build($this->courseId, self::OWNER);
        $counts = $report['documents'][0]['counts'];
        $this->assertSame([2, 2, 0], [$counts['assigned'], $counts['open'], $counts['disabled']]);
        $byRef = array_column($report['rows'], null, 'member_ref');
        $this->assertSame($due, $byRef[ReportPerson::memberRef('iwp4-tom')]['documents'][0]['due_at'], 'the original due date');
    }

    public function testTheEventAndTheJobAtOnceLeaveOneRow(): void {
        Server::get(NoticeAssignmentService::class)->addAssignees($this->courseId, [], self::OWNER, [self::GROUP]);

        $outcomes = $this->runWorkers([['adduser', self::GROUP, 'iwp4-max'], ['job']]);
        foreach ($outcomes as $line) {
            $this->assertStringStartsWith('OK ', $line);
        }
        $this->assertLessThanOrEqual(1, $this->ledgerRows('iwp4-max'), 'never two rows');
        // whichever lost the lock left it to the next run of the job
        $this->runWorkers([['job']]);
        $this->assertSame(1, $this->ledgerRows('iwp4-max'));
        $period = $this->period('iwp4-max');
        $this->assertNotNull($period);
        $this->assertNull($period[0], 'assigned, not left');
        $this->assertTrue($this->hasAccess('iwp4-max'));
        $this->assertSame(1, $this->rounds('iwp4-max'), 'one round, not two');
    }

    /** @return array{0: ?string, 1: ?string}|null left_reason, detected_by of the person's row */
    private function period(string $uid): ?array {
        $qb = Server::get(IDBConnection::class)->getQueryBuilder();
        $qb->select('left_reason', 'detected_by', 'left_at')->from('learning_notice_assign')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();
        if ($row === false) {
            return null;
        }
        $this->assertSame($row['left_reason'] === null, $row['left_at'] === null, 'a reason exactly when the period is closed');
        return [$row['left_reason'], $row['detected_by']];
    }

    private function ledgerRows(string $uid): int {
        return $this->rowCount('learning_notice_assign', $uid);
    }

    private function rounds(string $uid): int {
        return $this->rowCount('learning_notice_dues', $uid);
    }

    private function hasAccess(string $uid): bool {
        return $this->rowCount('learning_course_members', $uid) === 1;
    }

    private function rowCount(string $table, string $uid): int {
        $qb = Server::get(IDBConnection::class)->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))->from($table)
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
        $result = $qb->executeQuery();
        $n = (int)$result->fetchOne();
        $result->closeCursor();
        return $n;
    }

    /** Group membership written straight into the table: no event, as with a directory backend. */
    private function writeMembership(string $uid, bool $member): void {
        $qb = Server::get(IDBConnection::class)->getQueryBuilder();
        if ($member) {
            $qb->insert('group_user')->values(['gid' => $qb->createNamedParameter(self::GROUP), 'uid' => $qb->createNamedParameter($uid)]);
        } else {
            $qb->delete('group_user')
                ->where($qb->expr()->eq('gid', $qb->createNamedParameter(self::GROUP)))
                ->andWhere($qb->expr()->eq('uid', $qb->createNamedParameter($uid)));
        }
        $this->assertSame(1, $qb->executeStatement());
    }

    private function occ(string ...$args): void {
        $cmd = array_merge([PHP_BINARY, '/var/www/html/occ', '--no-interaction'], $args);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($proc), 'occ ' . implode(' ', $args) . ': ' . $out . $err);
    }

    /**
     * Starts one process per command, waits until all report READY, then writes GO to all of
     * them at once.
     *
     * @param list<list<string>> $commands
     * @return list<string> one result line per process
     */
    private function runWorkers(array $commands): array {
        $script = __DIR__ . '/Support/notice_group_worker.php';
        $procs = [];
        $pipes = [];
        try {
            foreach ($commands as $i => $args) {
                $proc = proc_open(array_merge([PHP_BINARY, $script], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $p);
                $this->assertIsResource($proc, "worker {$i} did not start");
                $procs[$i] = $proc;
                $pipes[$i] = $p;
            }
            foreach ($pipes as $i => $p) {
                $line = trim((string)fgets($p[1]));
                if ($line !== 'READY') {
                    $this->fail("worker {$i}: {$line} " . stream_get_contents($p[2]));
                }
            }
            foreach ($pipes as $p) {
                fwrite($p[0], "GO\n");
                fclose($p[0]);
            }
            $outcomes = [];
            foreach ($pipes as $i => $p) {
                $out = trim((string)stream_get_contents($p[1]));
                $err = trim((string)stream_get_contents($p[2]));
                fclose($p[1]);
                fclose($p[2]);
                $code = proc_close($procs[$i]);
                unset($procs[$i]);
                $this->assertSame(0, $code, "worker {$i} exit {$code}: {$out} {$err}");
                $outcomes[] = $out;
            }
            return $outcomes;
        } finally {
            foreach ($procs as $proc) {
                proc_terminate($proc);
            }
        }
    }

    private function cleanUp(): void {
        if ($this->courseId !== null) {
            try {
                Server::get(CourseService::class)->delete($this->courseId, self::OWNER);
            } catch (\Throwable $e) {
                // already gone
            }
            $db = Server::get(IDBConnection::class);
            foreach (['learning_doc_opens', 'learning_doc_confirms', 'learning_notice_dues', 'learning_notice_assign', 'learning_notice_groups'] as $table) {
                try {
                    $qb = $db->getQueryBuilder();
                    $qb->delete($table)->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId)))->executeStatement();
                } catch (\Throwable $e) {
                    // a table without course_id or already cleaned by the delete
                }
            }
            Server::get(NoticeEvidenceStore::class)->sweepOrphans(0);
            $this->courseId = null;
        }
        Server::get(IGroupManager::class)->get(self::GROUP)?->delete();
        $users = Server::get(IUserManager::class);
        foreach (array_merge([self::OWNER], self::PEOPLE) as $uid) {
            $users->get($uid)?->delete();
        }
    }
}
