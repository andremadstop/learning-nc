<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\BackgroundJob\ConsistencyCheckJob;
use OCA\Learning\Controller\DataExportController;
use OCA\Learning\Migration\Version012500Date20261224090000;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DataExportService;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeEvidenceStore;
use OCA\Learning\Service\Notice\NoticeService;
use OCA\Learning\Service\Notice\NoticeUpload;
use OCA\Learning\Service\PoolService;
use OCA\Learning\Service\ReportPerson;
use OCA\Learning\Service\RetentionService;
use OCP\AppFramework\App;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * The own-data export against the real schema (PostgreSQL and MariaDB): every assignment period of
 * a notice with its start, end and reason, retention per period, a failed read that aborts the
 * export instead of leaving a gap, and XP, streak and badges whatever the gamification switch says.
 */
final class PersonalExportTest extends TestCase {
    private const OWNER = 'iexp-owner';
    private const LEARNER = 'iexp-learner';
    private const DAY = 86400;

    private IDBConnection $db;
    private int $courseId;
    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void {
        $this->db = Server::get(IDBConnection::class);
        $this->cleanUsers();
        $users = Server::get(IUserManager::class);
        foreach ([self::OWNER, self::LEARNER] as $uid) {
            $this->assertNotFalse($users->createUser($uid, 'Iexp-' . bin2hex(random_bytes(8)) . '!Aa'));
        }
        $owner = $users->get(self::OWNER);
        $this->assertNotNull($owner);
        Server::get(IGroupManager::class)->get('admin')?->addUser($owner); // an instructor
        $this->courseId = (int)Server::get(CourseService::class)->create('Export', null, null, self::OWNER, CourseService::PROFILE_NOTICE, 10)->getId();
    }

    protected function tearDown(): void {
        Server::get(CourseService::class)->delete($this->courseId, self::OWNER);
        Server::get(NoticeEvidenceStore::class)->sweepOrphans(0);
        $qb = $this->db->getQueryBuilder();
        $qb->delete('learning_pools')->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::OWNER)))->executeStatement();
        foreach ($this->tmpFiles as $path) {
            @unlink($path);
        }
        $this->cleanUsers();
    }

    public function testAnEarlierPeriodKeepsItsEndAndReasonAfterARejoin(): void {
        $now = time();
        $this->assign();
        $this->backdateLedger($now - 90 * self::DAY, $now - 90 * self::DAY, null);
        $this->remove();
        $this->backdateLedger($now - 90 * self::DAY, $now - 90 * self::DAY, $now - 60 * self::DAY);
        $this->assign();

        $periods = $this->periods();
        $this->assertCount(2, $periods);
        $this->assertSame('open', $periods[0]['status']);
        $this->assertNull($periods[0]['ended_at']);
        $this->assertGreaterThanOrEqual($now, $periods[0]['started_at']);
        $this->assertSame([
            'course_id' => $this->courseId,
            'started_at' => $now - 90 * self::DAY,
            'ended_at' => $now - 60 * self::DAY,
            'reason' => NoticeAssignmentService::LEFT_REMOVED,
            'status' => 'closed',
        ], $periods[1]);

        // left again: both periods are closed, neither is there twice
        $this->remove();
        $this->assertSame(['closed', 'closed'], array_column($this->periods(), 'status'));
    }

    /** Retention goes by the end of each period, also while the person is assigned again. */
    public function testAnAgedPeriodGoesWithItsRoundsWhileTheCurrentOneStays(): void {
        $now = time();
        $path = (string)tempnam(sys_get_temp_dir(), 'iexp');
        $this->tmpFiles[] = $path;
        file_put_contents($path, "# Export\n\nText.\n");
        Server::get(NoticeDocumentService::class)->upload($this->courseId, self::OWNER, new NoticeUpload('text.md', $path), 'Text');
        $this->assign();
        Server::get(NoticeService::class)->publish($this->courseId, self::OWNER);

        // three periods: ended 5 years ago, ended 1 year ago (began before the cutoff), open
        $first = [$now - 2000 * self::DAY, $now - 1800 * self::DAY];
        $second = [$now - 1700 * self::DAY, $now - 365 * self::DAY];
        $this->moveRounds($first[0]);
        $this->remove();
        $this->backdateLedger($first[0], $first[0], $first[1]);
        $this->assign();
        $this->moveRounds($second[0], $first[0]);
        $this->remove();
        $this->backdateLedger($first[0], $second[0], $second[1]);
        // the rejoin below happens now, the first one happened at the start of the second period
        $this->setNextStart($first[0], $second[0]);
        $this->assign();
        $this->assertCount(3, $this->periods());
        $this->assertCount(3, $this->export()['notice_deadlines']);

        $retention = Server::get(RetentionService::class);
        $retention->anonymizeExpired();
        $retention->anonymizeExpired(); // a second run changes nothing

        $export = $this->export();
        $this->assertSame(['open', 'closed'], array_column($export['notice_periods'], 'status'));
        $this->assertSame($second, [$export['notice_periods'][1]['started_at'], $export['notice_periods'][1]['ended_at']]);
        $starts = array_column($export['notice_deadlines'], 'period_start');
        $this->assertCount(2, $starts);
        $this->assertNotContains($first[0], $starts, 'the rounds of the aged period are gone');
        $this->assertContains($second[0], $starts, 'a period that ended within the retention time keeps its rounds');
        $this->assertSame($second[0], $export['notice_assignments'][0]['first_assigned_at'], 'the start of the aged period is not kept either');
    }

    public function testTheLastPeriodAgesOutWithAllEarlierOnes(): void {
        $now = time();
        $this->assign();
        $this->remove();
        $this->backdateLedger($now - 2000 * self::DAY, $now - 2000 * self::DAY, $now - 1900 * self::DAY);
        $this->assign();
        $this->remove();
        $this->backdateLedger($now - 2000 * self::DAY, $now - 1800 * self::DAY, $now - 1700 * self::DAY);

        Server::get(RetentionService::class)->anonymizeExpired();

        $this->assertSame([], $this->periods());
        $this->assertSame(0, $this->archived());
    }

    public function testTheEarlierPeriodsGoWithTheAccount(): void {
        $this->assign();
        $this->remove();
        $this->assign();
        $this->assertSame(1, $this->archived());

        Server::get(IUserManager::class)->get(self::LEARNER)?->delete();
        $this->assertSame(0, $this->archived());
    }

    /**
     * Data from before the periods were kept: the ledger row was overwritten by the rejoin. Ends
     * come from the audit events; a start whose events are gone gets no end.
     */
    public function testTheUpgradeTakesOverEarlierPeriodsAndNamesAnUnknownEnd(): void {
        $now = time();
        $this->assign();
        $this->remove();
        $this->assign();
        $this->remove();
        $this->assign();
        $this->clearArchive(); // as before the upgrade
        $t = static fn (int $days): int => $now - $days * self::DAY;
        $this->backdateEvents([$t(50), $t(40), $t(30) + 1, $t(20), $t(10)]);
        $this->backdateLedger($t(50), $t(10), null);

        $this->assertSame(2, Version012500Date20261224090000::takeOverEarlierPeriods($this->db));
        $this->assertSame(0, Version012500Date20261224090000::takeOverEarlierPeriods($this->db), 'a second run adds nothing');
        $this->assertSame([
            [$t(10), null, null, 'open'],
            [$t(30) + 1, $t(20), 'removed', 'closed'],
            [$t(50), $t(40), 'removed', 'closed'],
        ], $this->periodTuples());

        // the retention job took the person off the events of the first period
        $this->clearArchive();
        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_audit_events')->set('user_id', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::LEARNER)))
            ->andWhere($qb->expr()->lt('created_at', $qb->createNamedParameter($t(45), IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        Version012500Date20261224090000::takeOverEarlierPeriods($this->db);
        $this->assertSame([
            [$t(10), null, null, 'open'],
            [$t(30) + 1, $t(20), 'removed', 'closed'],
            [$t(50), null, null, 'end_unknown'],
        ], $this->periodTuples());
    }

    public function testAFailedReadAbortsTheExportAndAMissingTableDoesNot(): void {
        $controller = (new App('learning'))->getContainer()->get(DataExportController::class);
        $prop = new \ReflectionProperty($controller, 'userId');
        $prop->setValue($controller, self::LEARNER);
        $this->assertInstanceOf(DataDownloadResponse::class, $controller->myData());

        $table = '*PREFIX*learning_notice_dues';
        $this->db->executeStatement('ALTER TABLE ' . $table . ' RENAME COLUMN due_at TO due_at_x');
        try {
            $response = $controller->myData();
        } finally {
            $this->db->executeStatement('ALTER TABLE ' . $table . ' RENAME COLUMN due_at_x TO due_at');
        }
        $this->assertNotInstanceOf(DataDownloadResponse::class, $response, 'no partial file');
        $this->assertSame(500, $response->getStatus());
        $html = (string)$response->render();
        $this->assertInstanceOf(TemplateResponse::class, $response);
        $this->assertStringContainsString(htmlspecialchars($response->getParams()['errors'][0]['error'], ENT_QUOTES), $html);
        $this->assertStringContainsString(htmlspecialchars($response->getParams()['errors'][0]['hint'], ENT_QUOTES), $html);
        $this->assertStringNotContainsString('due_at', $html, 'no database details');

        $this->db->executeStatement('ALTER TABLE ' . $table . ' RENAME TO ' . $table . '_x');
        try {
            $export = $this->export();
        } finally {
            $this->db->executeStatement('ALTER TABLE ' . $table . '_x RENAME TO ' . $table);
        }
        $this->assertSame([], $export['notice_deadlines'], 'an old schema without the table has no rows to export');
    }

    /** The nightly job runs too: with the switch off it writes a streak of 0 into the stats row. */
    public function testXpStreakAndBadgesAreExportedWithGamificationSwitchedOff(): void {
        $now = time();
        $insert = function (string $table, array $values): void {
            $qb = $this->db->getQueryBuilder();
            $qb->insert($table)->values(array_map(static fn ($v) => $qb->createNamedParameter($v), $values))->executeStatement();
        };
        $poolId = (int)Server::get(PoolService::class)->create('Export pool', '', self::OWNER)->getId();
        $insert('learning_user_stats', ['user_id' => self::LEARNER, 'total_xp' => 300, 'current_level' => 3, 'current_streak' => 2,
            'longest_streak' => 2, 'total_sessions' => 2, 'total_mastered' => 0, 'updated_at' => 1]);
        $insert('learning_user_badges', ['user_id' => self::LEARNER, 'badge_id' => 'pioneer', 'earned_at' => $now - 5]);
        foreach ([$now, $now - self::DAY] as $at) {
            $insert('learning_sessions', ['pool_id' => $poolId, 'user_id' => self::LEARNER, 'mode' => 'training', 'started_at' => $at - 60,
                'completed_at' => $at, 'total_questions' => 4, 'correct_answers' => 0]);
        }
        $config = Server::get(IConfig::class);
        $before = $config->getAppValue('learning', 'gamification_enabled', 'yes');
        try {
            $config->setAppValue('learning', 'gamification_enabled', 'yes');
            $on = $this->export();
            $config->setAppValue('learning', 'gamification_enabled', 'no');
            $job = Server::get(ConsistencyCheckJob::class);
            (new \ReflectionMethod($job, 'run'))->invoke($job, null);
            $off = $this->export();
        } finally {
            $config->setAppValue('learning', 'gamification_enabled', $before);
        }

        foreach (['on' => $on, 'off' => $off] as $switch => $export) {
            $this->assertSame([300, 3, 2], [$export['user_stats']['xp'], $export['user_stats']['level'], $export['user_stats']['streak']], $switch);
            $this->assertSame(['pioneer'], array_column($export['badges'], 'badge_id'), $switch);
        }
        $this->assertSame(1, $on['user_stats']['stored_at']);
        $this->assertGreaterThanOrEqual($now, $off['user_stats']['stored_at']);
    }

    /** @return array<string, mixed> */
    private function export(): array {
        return Server::get(DataExportService::class)->exportForUser(self::LEARNER);
    }

    /** @return list<array<string, mixed>> */
    private function periods(): array {
        return $this->export()['notice_periods'] ?? [];
    }

    /** @return list<array{int, ?int, ?string, string}> */
    private function periodTuples(): array {
        return array_map(static fn (array $p): array => [$p['started_at'], $p['ended_at'], $p['reason'], $p['status']], $this->periods());
    }

    private function assign(): void {
        $result = Server::get(NoticeAssignmentService::class)->addAssignees($this->courseId, [self::LEARNER], self::OWNER);
        $this->assertCount(1, $result['added']);
    }

    private function remove(): void {
        Server::get(NoticeAssignmentService::class)->removeAssignee($this->courseId, ReportPerson::memberRef(self::LEARNER), self::OWNER);
    }

    private function backdateLedger(int $first, int $assigned, ?int $left): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_notice_assign')
            ->set('first_assigned_at', $qb->createNamedParameter($first, IQueryBuilder::PARAM_INT))
            ->set('assigned_at', $qb->createNamedParameter($assigned, IQueryBuilder::PARAM_INT))
            ->set('left_at', $qb->createNamedParameter($left, $left === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId, IQueryBuilder::PARAM_INT)));
        $this->assertSame(1, $qb->executeStatement());
    }

    /** Moves the learner's rounds, except those of the period that began at $except, to $start. */
    private function moveRounds(int $start, int $except = 0): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_notice_dues')
            ->set('period_start', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT))
            ->set('created_at', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->neq('period_start', $qb->createNamedParameter($except, IQueryBuilder::PARAM_INT)));
        $this->assertSame(1, $qb->executeStatement());
    }

    private function setNextStart(int $start, int $next): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update('learning_notice_periods')
            ->set('next_start_at', $qb->createNamedParameter($next, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('started_at', $qb->createNamedParameter($start, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId, IQueryBuilder::PARAM_INT)));
        $this->assertSame(1, $qb->executeStatement());
    }

    /** @param list<int> $times created_at of the learner's assignment events, oldest first */
    private function backdateEvents(array $times): void {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('learning_audit_events')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter(self::LEARNER)))
            ->andWhere($qb->expr()->in('event_key', $qb->createNamedParameter(['notice.assigned', 'notice.unassigned'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy('seq_num', 'ASC');
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        $this->assertCount(count($times), $rows);
        foreach ($rows as $i => $row) {
            $up = $this->db->getQueryBuilder();
            $up->update('learning_audit_events')
                ->set('created_at', $up->createNamedParameter($times[$i], IQueryBuilder::PARAM_INT))
                ->where($up->expr()->eq('id', $up->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
                ->executeStatement();
        }
    }

    private function archived(): int {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('*', 'n'))->from('learning_notice_periods')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId, IQueryBuilder::PARAM_INT)));
        $result = $qb->executeQuery();
        $n = (int)$result->fetchOne();
        $result->closeCursor();
        return $n;
    }

    private function clearArchive(): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete('learning_notice_periods')->executeStatement();
    }

    private function cleanUsers(): void {
        $users = Server::get(IUserManager::class);
        foreach ([self::OWNER, self::LEARNER] as $uid) {
            $users->get($uid)?->delete();
        }
    }
}
