<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Command\CleanSnapshotsCommand;
use OCA\Learning\Listener\UserDeletedListener;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\Server;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Deleting an account left its course summaries and its entries in course archives (name, results)
 * behind. Runs on PostgreSQL and MariaDB (scripts/nc-integration.sh).
 */
final class CourseSnapshotEraserTest extends TestCase {
    private const COURSE = 990110;
    /** '_' is a LIKE wildcard, the umlaut and the quote are escaped in JSON */
    private const GONE = 'snap_gone"ü';
    private const NEIGHBOUR = 'snapxgone"ü';

    private IDBConnection $db;

    protected function setUp(): void {
        $this->db = Server::get(IDBConnection::class);
        $this->cleanUp();
    }

    protected function tearDown(): void {
        $this->cleanUp();
    }

    public function testDeletingAnAccountRemovesItFromSummariesAndArchives(): void {
        $this->seed();
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn(self::GONE);

        (new UserDeletedListener($this->db))->handle(new UserDeletedEvent($user));

        $this->assertGone();
    }

    public function testTheCommandListsFirstAndRemovesOnlyWhenTold(): void {
        $this->seed();
        $before = $this->snapshots();
        $tester = new CommandTester(Server::get(CleanSnapshotsCommand::class));

        $this->assertSame(0, $tester->execute([]));
        $this->assertStringContainsString(self::GONE, $tester->getDisplay());
        $this->assertStringNotContainsString("admin\n", $tester->getDisplay(), 'an existing account is not listed');
        $this->assertSame($before, $this->snapshots(), 'the list changes nothing');

        $this->assertSame(0, $tester->execute(['--apply' => true]));
        foreach ($this->snapshots() as $row) {
            $this->assertStringNotContainsString('Anna Beispiel', $row['snapshot_data']);
        }
        $this->assertSame(0, $tester->execute([]));
        $this->assertStringContainsString('No deleted accounts', $tester->getDisplay());
    }

    private function assertGone(): void {
        $rows = $this->snapshots();
        $this->assertSame(['archive', 'summary'], array_column($rows, 'snapshot_kind'), 'the archive stays, the own summary goes');
        $this->assertSame(['', self::NEIGHBOUR], array_column($rows, 'user_id'));

        $archive = json_decode($rows[0]['snapshot_data']);
        $this->assertSame([self::NEIGHBOUR, 'admin'], array_column($archive->members, 'user_id'));
        $this->assertSame([self::NEIGHBOUR], array_keys(get_object_vars($archive->student_stats)));
        $this->assertNull($archive->course->instructor_id);
        $this->assertStringNotContainsString('Anna Beispiel', $rows[0]['snapshot_data']);
        $this->assertStringContainsString('"settings":{}', $rows[0]['snapshot_data'], 'an empty object stays one');
        $this->assertStringContainsString('"rate":80.0', $rows[0]['snapshot_data']);
    }

    private function seed(): void {
        $this->insert(self::GONE, 'archive', (string)json_encode([
            'course' => ['title' => 'Snap', 'instructor_id' => self::GONE, 'settings' => new \stdClass()],
            'members' => [
                ['user_id' => self::GONE, 'display_name' => 'Anna Beispiel'],
                ['user_id' => 'Snap_Gone"ü', 'display_name' => 'Anna Beispiel'],
                ['user_id' => self::NEIGHBOUR, 'display_name' => 'Nachbar'],
                ['user_id' => 'admin', 'display_name' => 'admin'],
            ],
            'student_stats' => [self::GONE => ['rate' => 20.0], self::NEIGHBOUR => ['rate' => 80.0]],
        ], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        $this->insert(self::GONE, 'summary', '{"narrative":"Anna Beispiel"}');
        $this->insert(self::NEIGHBOUR, 'summary', '{}');
    }

    private function insert(string $userId, string $kind, string $data): void {
        $qb = $this->db->getQueryBuilder();
        $qb->insert('learning_course_snapshots')->values([
            'course_id' => $qb->createNamedParameter(self::COURSE, IQueryBuilder::PARAM_INT),
            'user_id' => $qb->createNamedParameter($userId),
            'snapshot_kind' => $qb->createNamedParameter($kind),
            'snapshot_data' => $qb->createNamedParameter($data),
            'created_at' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
        ])->executeStatement();
    }

    /** @return list<array<string, string>> */
    private function snapshots(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id', 'snapshot_kind', 'snapshot_data')->from('learning_course_snapshots')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter(self::COURSE, IQueryBuilder::PARAM_INT)))
            ->orderBy('id');
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        return $rows;
    }

    private function cleanUp(): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete('learning_course_snapshots')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter(self::COURSE, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }
}
