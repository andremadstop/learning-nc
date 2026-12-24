<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Controller\DocumentController;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDeadline;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeEvidenceStore;
use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCA\Learning\Service\Notice\NoticeService;
use OCA\Learning\Service\Notice\NoticeSyncService;
use OCA\Learning\Service\Notice\NoticeUpload;
use OCA\Learning\Service\Notice\NoticeVerifier;
use OCA\Learning\Service\ReportPerson;
use OCA\Learning\Service\RequiredDocumentService;
use OCA\Learning\Service\RoleService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\JSONResponse;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Course type "notice", WP3, against a real Nextcloud: the path the first users take. The
 * instructor assigns a person to a draft (no access yet), publishes (access and a round with a
 * due date), the person sees the notice, opens the document, confirms, and the report says
 * "on time". A new version starts a new round in which the old confirmation no longer counts.
 * Removing the person keeps the row as "left" and takes the access away.
 */
final class NoticeAssignmentFlowTest extends TestCase {
    private const OWNER = 'iwp3-owner';
    private const LEARNER = 'iwp3-learner';

    private ?int $courseId = null;
    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void {
        $this->cleanUsers();
        $users = Server::get(IUserManager::class);
        foreach ([self::OWNER, self::LEARNER] as $uid) {
            $this->assertNotFalse($users->createUser($uid, 'Iwp3-' . bin2hex(random_bytes(8)) . '!Aa'));
        }
        $admins = Server::get(IGroupManager::class)->get('admin');
        $this->assertNotNull($admins);
        $owner = $users->get(self::OWNER);
        $this->assertNotNull($owner);
        $admins->addUser($owner); // an instructor

        $course = Server::get(CourseService::class)->create('Hausordnung WP3', null, null, self::OWNER, CourseService::PROFILE_NOTICE, 10);
        $this->courseId = (int)$course->getId();
    }

    protected function tearDown(): void {
        if ($this->courseId !== null) {
            try {
                Server::get(CourseService::class)->delete($this->courseId, self::OWNER);
            } catch (\Throwable $e) {
                // already deleted
            }
            $db = Server::get(IDBConnection::class);
            foreach (['learning_doc_opens', 'learning_doc_confirms', 'learning_notice_dues', 'learning_notice_assign'] as $table) {
                try {
                    $qb = $db->getQueryBuilder();
                    $qb->delete($table)->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId)))->executeStatement();
                } catch (\Throwable $e) {
                    // a table without course_id or already cleaned by the delete
                }
            }
            Server::get(NoticeEvidenceStore::class)->sweepOrphans(0);
        }
        foreach ($this->tmpFiles as $path) {
            @unlink($path);
        }
        $this->cleanUsers();
    }

    public function testAssignPublishOpenConfirmReport(): void {
        $assignments = Server::get(NoticeAssignmentService::class);
        $reports = Server::get(NoticeReportService::class);

        $created = Server::get(NoticeDocumentService::class)->upload($this->courseId, self::OWNER, $this->upload('hausordnung.md', "# Hausordnung\n\nRuhezeit ab 22 Uhr.\n"), 'Hausordnung');
        $docId = (int)$created['document_id'];

        // a draft: the ledger row, but neither access nor a round
        $result = $assignments->addAssignees($this->courseId, [self::LEARNER, self::OWNER, 'iwp3-nobody'], self::OWNER);
        $this->assertSame([ReportPerson::memberRef(self::LEARNER)], array_column($result['added'], 'member_ref'));
        $this->assertSame([ReportPerson::memberRef(self::OWNER)], array_column($result['instructors'], 'member_ref'));
        $this->assertSame(['iwp3-nobody'], $result['not_found']);
        $this->assertFalse($this->hasAccess(), 'a draft stays invisible');
        $this->assertNotFound(fn () => $reports->forLearner($this->courseId, self::LEARNER));

        Server::get(NoticeService::class)->publish($this->courseId, self::OWNER);
        $this->assertTrue($this->hasAccess(), 'publishing gives access');

        // publishing could not finish this person (it logs and goes on): open period, but
        // neither the access row nor the round. Assigning them again repairs it.
        $this->breakThePeriod();
        $this->assertFalse($this->hasAccess());
        $again = $assignments->addAssignees($this->courseId, [self::LEARNER], self::OWNER);
        $this->assertSame([ReportPerson::memberRef(self::LEARNER)], array_column($again['already'], 'member_ref'));
        $this->assertTrue($this->hasAccess(), 'assigning again gives the access row back');
        $this->assertNotNull($reports->forLearner($this->courseId, self::LEARNER)['due_at'], 'and the round');

        $me = $reports->forLearner($this->courseId, self::LEARNER);
        $this->assertCount(1, $me['documents']);
        $this->assertSame('open', $me['documents'][0]['status']);
        $this->assertFalse($me['documents'][0]['opened']);
        $this->assertGreaterThan(time(), (int)$me['due_at']);
        $contentId = (int)$me['documents'][0]['content_id'];
        $video = Server::get(CourseVideoMapper::class)->findById($contentId);

        // open, then confirm (the course asks for the open first)
        $this->assertSame(200, $this->download(self::LEARNER, $docId));
        $this->assertTrue($reports->forLearner($this->courseId, self::LEARNER)['documents'][0]['opened']);
        $state = Server::get(RequiredDocumentService::class)->confirm($video, self::LEARNER);
        $this->assertTrue($state['confirmed']);
        Server::get(NoticeService::class)->afterConfirm($this->courseId, self::LEARNER);

        $report = $reports->build($this->courseId, self::OWNER);
        $this->assertSame(['assigned' => 1, 'on_time' => 1, 'late' => 0, 'open' => 0, 'overdue' => 0, 'disabled' => 0, 'left' => 0], $report['documents'][0]['counts']);
        $this->assertSame('on_time', $report['rows'][0]['documents'][0]['status']);
        $this->assertSame(1, $report['rows'][0]['documents'][0]['confirmed_version_no']);
        $this->assertSame(['notice_state' => 'confirmed', 'next_due_at' => null, 'timezone' => $me['timezone']], $reports->learnerSummaries(self::LEARNER, [$this->courseId])[$this->courseId]);

        // a new version: a new round, the old confirmation stops counting
        sleep(1); // one confirmation per person, document row and second (unique index)
        Server::get(NoticeDocumentService::class)->publishVersion($this->courseId, $docId, self::OWNER, $this->upload('hausordnung.md', "# Hausordnung\n\nRuhezeit ab 21 Uhr.\n"), 'Ruhezeit früher');
        $cell = $reports->build($this->courseId, self::OWNER)['rows'][0]['documents'][0];
        $this->assertSame('open', $cell['status']);
        $this->assertNull($cell['confirmed_version_no']);
        $this->assertSame(1, $cell['last_confirmed_version_no']);
        $chip = $reports->learnerSummaries(self::LEARNER, [$this->courseId])[$this->courseId];
        $view = $reports->forLearner($this->courseId, self::LEARNER);
        $this->assertSame(['open', $view['due_at']], [$chip['notice_state'], $chip['next_due_at']], 'the chip says what the notice says');

        // confirming the new version: the chip, which reads no file, agrees with the notice
        $this->assertSame(200, $this->download(self::LEARNER, $docId));
        $this->assertTrue(Server::get(RequiredDocumentService::class)->confirm($video, self::LEARNER)['confirmed']);
        Server::get(NoticeService::class)->afterConfirm($this->courseId, self::LEARNER);
        $this->assertSame('on_time', $reports->forLearner($this->courseId, self::LEARNER)['overall']);
        $this->assertSame('confirmed', $reports->learnerSummaries(self::LEARNER, [$this->courseId])[$this->courseId]['notice_state']);

        // removed: kept as "left", no access, the notice is gone for them
        $ref = $report['rows'][0]['member_ref'];
        $assignments->removeAssignee($this->courseId, $ref, self::OWNER);
        $this->assertFalse($this->hasAccess());
        $this->assertNotFound(fn () => $reports->forLearner($this->courseId, self::LEARNER));
        $after = $reports->build($this->courseId, self::OWNER);
        $this->assertSame(1, $after['documents'][0]['counts']['left']);
        $this->assertSame(0, $after['documents'][0]['counts']['assigned']);
        $this->assertNotNull($after['rows'][0]['left_at']);
    }

    /**
     * Assigned in the draft, published five days ago, but the access could not be set up: they
     * wait visibly, a new version starts nothing for them, and the sync that gives the access
     * starts the deadline then. Losing only the access row later restarts nothing.
     */
    public function testTheDeadlineStartsWithTheAccessNotWithThePublication(): void {
        $documents = Server::get(NoticeDocumentService::class);
        $assignments = Server::get(NoticeAssignmentService::class);
        $notices = Server::get(NoticeService::class);
        $courseId = (int)$this->courseId;
        $docId = (int)$documents->upload($courseId, self::OWNER, $this->upload('hausordnung.md', "# Eins\n"), 'Hausordnung')['document_id'];
        $assignments->addAssignees($courseId, [self::LEARNER], self::OWNER);
        $this->assertSame(0, $notices->managerView($courseId, self::OWNER)['pending_access'], 'a draft waits for nobody');
        $this->assertSame(0, $notices->publish($courseId, self::OWNER)['pending_access']);

        $this->breakThePeriod();
        $ago = time() - 5 * 86400;
        $this->setTime('learning_notices', 'published_at', $ago);
        $this->setTime('learning_notice_versions', 'published_at', $ago);
        $this->setTime('learning_notice_assign', 'assigned_at', $ago);
        $view = $notices->managerView($courseId, self::OWNER);
        $this->assertSame([1, 1], [$view['active_assignees'], $view['pending_access']]);
        $this->assertSame([true], array_column($assignments->listAssignees($courseId, self::OWNER)['assignees'], 'access_pending'));

        // a new version meanwhile: no round while they cannot read it
        $documents->publishVersion($courseId, $docId, self::OWNER, $this->upload('hausordnung.md', "# Zwei\n"), null);
        $this->assertSame([], $this->rounds());
        $this->setTime('learning_notice_versions', 'published_at', $ago);

        $before = time();
        Server::get(NoticeSyncService::class)->syncNow($courseId, self::OWNER);
        $this->assertTrue($this->hasAccess());
        $rounds = $this->rounds();
        $this->assertCount(1, $rounds);
        $this->assertSame(2, (int)$rounds[0]['version_no']);
        $this->assertGreaterThanOrEqual($before, (int)$rounds[0]['starts_at'], 'the five days without access do not count');
        $this->assertSame(NoticeDeadline::dueAt((int)$rounds[0]['starts_at'], 10, (string)$rounds[0]['timezone']), (int)$rounds[0]['due_at']);
        $this->assertSame(0, $notices->managerView($courseId, self::OWNER)['pending_access']);
        $this->assertSame([], Server::get(NoticeVerifier::class)->verify($courseId)['failures'], 'the later start holds');

        // only the access row is lost: given back, the running deadline stays
        $this->breakThePeriod(['learning_course_members']);
        sleep(1);
        Server::get(NoticeSyncService::class)->syncNow($courseId, self::OWNER);
        $this->assertTrue($this->hasAccess());
        $this->assertSame($rounds, $this->rounds());
    }

    private function setTime(string $table, string $column, int $at): void {
        $qb = Server::get(IDBConnection::class)->getQueryBuilder();
        $qb->update($table)->set($column, $qb->createNamedParameter($at, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter((int)$this->courseId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }

    /** @return list<array<string, mixed>> the learner's rounds */
    private function rounds(): array {
        $qb = Server::get(IDBConnection::class)->getQueryBuilder();
        $qb->select('*')->from('learning_notice_dues')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter((int)$this->courseId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter(self::LEARNER)))
            ->orderBy('id', 'ASC');
        $result = $qb->executeQuery();
        $rows = $result->fetchAll();
        $result->closeCursor();
        return $rows;
    }

    /**
     * Takes the learner's access row and rounds away, as a publish that skipped them leaves it.
     *
     * @param list<string> $tables
     */
    private function breakThePeriod(array $tables = ['learning_course_members', 'learning_notice_dues']): void {
        $db = Server::get(IDBConnection::class);
        foreach ($tables as $table) {
            $qb = $db->getQueryBuilder();
            $qb->delete($table)
                ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($this->courseId)))
                ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter(self::LEARNER)))
                ->executeStatement();
        }
    }

    private function hasAccess(): bool {
        try {
            Server::get(CourseMemberMapper::class)->findByCourseAndUser((int)$this->courseId, self::LEARNER);
            return true;
        } catch (DoesNotExistException $e) {
            return false;
        }
    }

    private function assertNotFound(callable $call): void {
        try {
            $call();
            $this->fail('expected 404');
        } catch (NoticeException $e) {
            $this->assertSame([404, 'not_found'], [$e->status(), $e->errorCode()]);
        }
    }

    private function upload(string $name, string $content): NoticeUpload {
        $path = tempnam(sys_get_temp_dir(), 'iwp3');
        $this->assertNotFalse($path);
        file_put_contents($path, $content);
        $this->tmpFiles[] = $path;
        return new NoticeUpload($name, $path);
    }

    /** The real download route as that user; returns the status. */
    private function download(string $uid, int $docId): int {
        $controller = new DocumentController('learning', Server::get(IRequest::class), Server::get(DocumentService::class),
            Server::get(CourseService::class), Server::get(RoleService::class), Server::get(LoggerInterface::class),
            $uid, Server::get(RequiredDocumentService::class), Server::get(NoticeVersionMapper::class), Server::get(NoticeEvidenceStore::class));
        $response = $controller->download($this->courseId, $docId);
        if ($response instanceof JSONResponse) {
            $this->fail('download answered ' . $response->getStatus() . ': ' . json_encode($response->getData()));
        }
        return $response->getStatus();
    }

    private function cleanUsers(): void {
        $users = Server::get(IUserManager::class);
        foreach ([self::OWNER, self::LEARNER] as $uid) {
            $users->get($uid)?->delete();
        }
    }
}
