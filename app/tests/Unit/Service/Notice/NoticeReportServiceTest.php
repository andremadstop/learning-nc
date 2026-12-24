<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseDocument;
use OCA\Learning\Db\CourseDocumentMapper;
use OCA\Learning\Db\CourseVideo;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\DocConfirmMapper;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeDue;
use OCA\Learning\Db\NoticeDueMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeReminderMapper;
use OCA\Learning\Db\NoticeVersion;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\CsvExportL10n;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDueService;
use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticeReportCsv;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCA\Learning\Service\ReportPerson;
use OCA\Learning\Service\RequiredDocumentService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The report and the learner's view of a notice read the confirmations through the exam gate's
 * rule (latestByUsers + evaluate()) — the real DocConfirmMapper over a fake connection here, so
 * the "newest row per person" reduction is the production one:
 *  - two confirmations of one person count once;
 *  - a confirmation of an older version (before confirm_after) does not count;
 *  - a file that cannot be read gives the marker, not an exception, and not another state;
 *  - someone who left stays in the report with their state and the flag, outside the counts;
 *  - a draft has no states; the learner's view is 404 for a draft, a stranger, someone who
 *    left and an instructor.
 */
#[AllowMockObjectsWithoutExpectations]
class NoticeReportServiceTest extends TestCase {
    private const DUE = 1_772_900_000;
    /** after the due date */
    private const NOW = 1_773_000_000;

    private Notice $notice;
    /** @var list<NoticeAssignment> */
    private array $ledger = [];
    /** @var list<NoticeDue> */
    private array $dues = [];
    /** @var list<array<string, mixed>> rows of learning_doc_confirms the fake connection returns */
    private array $confirmRows = [];
    /** @var array<int, array{version: string, mtime: int}|null> */
    private array $files = [];
    private ?int $confirmAfter = null;
    private bool $ledgerTableMissing = false;
    /** the course list chip: reading a file or the opens fails the test */
    private bool $noFiles = false;
    /** @var array{0: list<array<string, mixed>>, 1: array<string, list<string>>}|null what linkedGroups() returns; null = it throws */
    private ?array $linked = [[], []];
    /** @var array<string, int>|null what the reminder outbox says was delivered last; null = no mapper */
    private ?array $lastReminded = null;
    /** @var list<string> people whose account is disabled */
    private array $disabled = [];
    /** @var list<string> people whose account cannot be found (a directory that does not answer) */
    private array $missing = [];
    /** @var list<string> people whose directory throws */
    private array $unreachable = [];
    private string $courseStatus = 'active';

    protected function setUp(): void {
        $this->notice = Notice::fromRow(['id' => 1, 'course_id' => 42, 'deadline_days' => 10, 'timezone' => 'Europe/Berlin', 'published_at' => 1000]);
        $this->ledger = [];
        $this->dues = [];
        $this->confirmRows = [];
        $this->files = [7 => ['version' => 'v2', 'mtime' => 0]];
        $this->confirmAfter = null;
        $this->ledgerTableMissing = false;
        $this->noFiles = false;
        $this->linked = [[], []];
        $this->lastReminded = null;
        $this->disabled = [];
        $this->missing = [];
        $this->unreachable = [];
        $this->courseStatus = 'active';
    }

    private function service(?string $enrolledAs = 'lea'): NoticeReportService {
        $course = Course::fromRow(['id' => 42, 'instructor_id' => 'owner', 'course_type' => 'notice', 'open_before_confirm' => true, 'status' => $this->courseStatus]);
        $courses = $this->createMock(CourseService::class);
        $courses->method('assertInstructorOfCourse')->willReturnCallback(static function (int $id, string $uid) use ($course): Course {
            if ($uid !== 'owner') {
                throw new ForbiddenException('No permission');
            }
            return $course;
        });
        $courses->method('assertEnrolledInCourse')->willReturnCallback(static function (int $id, string $uid) use ($course, $enrolledAs): Course {
            if ($uid !== 'owner' && $uid !== $enrolledAs) {
                throw new ForbiddenException('Not enrolled');
            }
            return $course;
        });
        $notices = $this->createMock(NoticeMapper::class);
        $notices->method('findByCourse')->willReturnCallback(fn (): Notice => $this->notice);
        $notices->method('findByCourses')->willReturnCallback(fn (): array => [$this->notice]);
        $ledger = $this->createMock(NoticeAssignmentMapper::class);
        $ledger->method('findByCourse')->willReturnCallback(function (): array {
            if ($this->ledgerTableMissing) {
                throw new \OCP\DB\Exception(0, 'relation "oc_learning_notice_assign" does not exist');
            }
            return $this->ledger;
        });
        $ledger->method('findByCourseAndUser')->willReturnCallback(function (int $c, string $uid): NoticeAssignment {
            foreach ($this->ledger as $row) {
                if ($row->getUserId() === $uid) {
                    return $row;
                }
            }
            throw new DoesNotExistException('none');
        });
        $ledger->method('findActiveByUser')->willReturnCallback(fn (string $uid): array => array_values(array_filter(
            $this->ledger,
            static fn (NoticeAssignment $row): bool => $row->getUserId() === $uid && $row->getLeftAt() === null,
        )));
        $dueMapper = $this->createMock(NoticeDueMapper::class);
        $dueMapper->method('findByCourseAndUsers')->willReturnCallback(fn (): array => $this->dues);
        $dueMapper->method('findByCoursesAndUser')->willReturnCallback(fn (): array => $this->dues);
        $v2 = NoticeVersion::fromRow(['id' => 72, 'document_id' => 7, 'version_no' => 2, 'published_at' => 2000, 'content_sha256' => str_repeat('b', 64), 'change_note' => 'Neu: Abschnitt 3']);
        $dueService = $this->createMock(NoticeDueService::class);
        $dueService->method('currentVersions')->willReturn([7 => $v2]);
        $dueService->method('currentVersionsByCourses')->willReturn([42 => [7 => $v2]]);
        $video = CourseVideo::fromRow(['id' => 70, 'course_id' => 42, 'source_type' => 'document', 'document_id' => 7, 'title' => 'Hausordnung']);
        $videos = $this->createMock(CourseVideoMapper::class);
        $videos->method('findDocumentRowsByCourse')->willReturn([7 => $video]);
        $videos->method('findDocumentRowsByCourses')->willReturn([42 => [7 => $video]]);
        $docs = $this->createMock(CourseDocumentMapper::class);
        $docs->method('findByCourseId')->willReturn([CourseDocument::fromRow(['id' => 7, 'file_name' => 'hausordnung.pdf'])]);
        $docs->method('findByCourseIds')->willReturn([CourseDocument::fromRow(['id' => 7, 'course_id' => 42, 'file_name' => 'hausordnung.pdf'])]);
        $docs->method('confirmAfterByIds')->willReturnCallback(fn (): array => $this->confirmAfter === null ? [] : [7 => $this->confirmAfter]);
        $documentService = $this->createMock(DocumentService::class);
        $required = $this->createMock(RequiredDocumentService::class);
        if ($this->noFiles) {
            $documentService->expects($this->never())->method('currentFileInfo');
            $required->expects($this->never())->method('openedForUser');
        } else {
            $documentService->method('currentFileInfo')->willReturnCallback(fn (Course $c, int $documentId): ?array => $this->files[$documentId] ?? null);
            $required->method('openedForUser')->willReturn([70 => true]);
        }
        $users = $this->createMock(IUserManager::class);
        $users->method('get')->willReturnCallback(function (string $uid): ?IUser {
            if (in_array($uid, $this->unreachable, true)) {
                throw new \RuntimeException('directory down');
            }
            if (in_array($uid, $this->missing, true)) {
                return null;
            }
            $user = $this->createMock(NoticeReportTestUser::class);
            $user->method('getDisplayName')->willReturn(ucfirst($uid) . ' Muster');
            $user->method('isEnabled')->willReturn(!in_array($uid, $this->disabled, true));
            return $user;
        });
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        // one query per read of the confirmations (the report reads them for its rows and again
        // for the remind count)
        $confirms = new DocConfirmMapper(new FakeDbConnection(array_map(
            fn (): FakeQueryBuilder => new FakeQueryBuilder(new FakeResult($this->confirmRows)),
            range(1, 4),
        )));

        $assignments = $this->createMock(NoticeAssignmentService::class);
        $assignments->method('linkedGroups')->willReturnCallback(function (int $courseId): array {
            $this->assertSame(42, $courseId);
            if ($this->linked === null) {
                throw new \RuntimeException('directory down');
            }
            return $this->linked;
        });

        $reminderMapper = null;
        $appConfig = null;
        if ($this->lastReminded !== null) {
            $reminderMapper = $this->createMock(NoticeReminderMapper::class);
            $reminderMapper->method('lastDeliveredByUser')->willReturnCallback(fn (int $courseId): array => $courseId === 42 ? $this->lastReminded : []);
            $appConfig = $this->createMock(IAppConfig::class);
            $appConfig->method('getValueString')->willReturnCallback(static fn (string $app, string $key, string $default): string => $default);
        }

        return new NoticeReportService(
            $courses, $notices, $ledger, $dueMapper, $dueService, $videos, $docs, $confirms,
            $documentService, $required, $users, $time, $this->createMock(LoggerInterface::class), $assignments,
            $reminderMapper, $appConfig,
        );
    }

    private function assign(string $uid, ?int $leftAt = null): void {
        $this->ledger[] = NoticeAssignment::fromRow([
            'id' => count($this->ledger) + 1, 'course_id' => 42, 'user_id' => $uid, 'direct' => true,
            'first_assigned_at' => 1000, 'assigned_at' => 1000, 'left_at' => $leftAt, 'left_reason' => $leftAt === null ? null : 'removed',
        ]);
        $this->dues[] = NoticeDue::fromRow(['id' => count($this->dues) + 1, 'course_id' => 42, 'user_id' => $uid, 'document_id' => 7, 'version_no' => 2, 'period_start' => 1000, 'due_at' => self::DUE]);
    }

    /** A confirmation of notice version $versionNo; $token is the file token it was given with (judged by nobody). */
    private function confirmed(string $uid, int $at, ?int $versionNo = 2, string $token = 'v2'): void {
        $this->confirmRows[] = ['course_id' => 42, 'user_id' => $uid, 'content_id' => 70, 'document_id' => 7, 'confirmed_at' => $at, 'doc_version' => $token, 'notice_version_no' => $versionNo];
    }

    /** @return array<string, string|null> member_ref => status of document 7 */
    private static function statuses(array $report): array {
        $out = [];
        foreach ($report['rows'] as $row) {
            $out[$row['member_ref']] = $row['documents'][0]['status'];
        }
        return $out;
    }

    public function testTwoConfirmationsOfOnePersonCountOnce(): void {
        $this->assign('lea');
        $this->confirmed('lea', 2100);
        $this->confirmed('lea', 2200);
        $report = $this->service()->build(42, 'owner');

        $doc = $report['documents'][0];
        $this->assertSame(['assigned' => 1, 'on_time' => 1, 'late' => 0, 'open' => 0, 'overdue' => 0, 'disabled' => 0, 'left' => 0], $doc['counts']);
        $this->assertSame([7, 70, 'Hausordnung', 2, 2000, 'bbbbbbbbbbbb', false], [$doc['document_id'], $doc['content_id'], $doc['title'], $doc['version_no'], $doc['version_published_at'], $doc['content_sha256_short'], $doc['unavailable']]);
        $cell = $report['rows'][0]['documents'][0];
        $this->assertSame([2200, 2, 2], [$cell['confirmed_at'], $cell['confirmed_version_no'], $cell['last_confirmed_version_no']], 'the newest confirmation');
    }

    public function testEachPersonNamesTheLinkedGroupsTheyAreAssignedThrough(): void {
        $this->assign('lea');
        $this->assign('tom', 1500);
        $this->linked = [
            [['group_id' => 'staff', 'display_name' => 'Team', 'available' => true, 'member_count' => 2, 'too_large' => false, 'linked_at' => 900, 'missing_since' => null]],
            ['lea' => ['staff'], 'tom' => ['staff']],
        ];
        $report = $this->service()->build(42, 'owner');

        $via = array_column($report['rows'], 'via', 'member_ref');
        $this->assertSame(['direct' => true, 'groups' => ['staff']], $via[ReportPerson::memberRef('lea')]);
        $this->assertSame(['direct' => true, 'groups' => []], $via[ReportPerson::memberRef('tom')], 'who left is assigned through nothing now');
        $this->assertSame([['group_id' => 'staff', 'display_name' => 'Team']], $report['groups'], 'names only, no counts');
    }

    public function testAGroupDirectoryThatFailsCostsTheGroupNamesNotTheReport(): void {
        $this->assign('lea');
        $this->linked = null;
        $report = $this->service()->build(42, 'owner');

        $this->assertSame(['direct' => true, 'groups' => []], $report['rows'][0]['via']);
        $this->assertSame([], $report['groups']);
        $this->assertCount(1, $report['rows'][0]['documents'], 'the states are still there');
        $this->assertSame(1, $report['documents'][0]['counts']['assigned']);
    }

    public function testAConfirmationOfAnOlderVersionDoesNotCount(): void {
        $this->confirmAfter = 2000; // v2 moved confirm_after
        $this->assign('lea');
        $this->confirmed('lea', 600, 1, 'v2'); // same token as now (a storage without checksums)
        $report = $this->service()->build(42, 'owner');

        $cell = $report['rows'][0]['documents'][0];
        $this->assertSame(['overdue', null, null, 1], [$cell['status'], $cell['confirmed_at'], $cell['confirmed_version_no'], $cell['last_confirmed_version_no']], 'v1 was confirmed, v2 is still open');
        $this->assertSame('overdue', $report['rows'][0]['overall']);
    }

    /**
     * Version binding: a confirmation of v1 given after confirm_after with the token of the file
     * now (the file swapped in Files and back) does not count; the time and the token decided it
     * before. Report, chip and bells agree.
     */
    public function testAConfirmationOfAnOlderVersionDoesNotCountWhateverItsTimeAndToken(): void {
        $this->confirmAfter = 2000;
        $this->assign('lea');
        $this->confirmed('lea', 2100, 1, 'v2');
        $cell = $this->service()->build(42, 'owner')['rows'][0]['documents'][0];
        $this->assertSame(['overdue', null, null, 1], [$cell['status'], $cell['confirmed_at'], $cell['confirmed_version_no'], $cell['last_confirmed_version_no']]);
        $this->assertSame('overdue', $this->service()->learnerSummaries('lea', [42])[42]['notice_state'], 'the chip');
        $this->assertSame(['lea'], array_keys($this->service()->openDues(42, $this->ledger)), 'the bells');
    }

    /**
     * Version binding: a confirmation of v2 counts in the very second v2 was published (and
     * confirm_after moved), with any file token: a file changed in Files and not synced yet is no
     * version (rule 4). Before, the second and the token both turned it into "not confirmed".
     */
    public function testAConfirmationOfTheLatestVersionCountsWhateverItsTimeAndToken(): void {
        $this->confirmAfter = 2000;
        $this->assign('lea');
        $this->confirmed('lea', 2000, 2, 'v1');
        $this->files = [7 => ['version' => 'edited-in-files', 'mtime' => 2200]];
        $cell = $this->service()->build(42, 'owner')['rows'][0]['documents'][0];
        $this->assertSame(['on_time', 2000, 2, 2], [$cell['status'], $cell['confirmed_at'], $cell['confirmed_version_no'], $cell['last_confirmed_version_no']], 'the report');
        $this->assertSame('confirmed', $this->service()->learnerSummaries('lea', [42])[42]['notice_state'], 'the chip');
        $this->assertSame([], $this->service()->openDues(42, $this->ledger), 'the bells');
        $this->assertSame('on_time', $this->service()->forLearner(42, 'lea')['documents'][0]['status'], 'the learner view');
    }

    /**
     * Someone who left before the current version keeps the state of the version of their round:
     * the number their confirmation names decides, also in the second that version was published.
     */
    public function testSomeoneWhoLeftBeforeTheCurrentVersionIsJudgedByTheVersionOfTheirRound(): void {
        $this->ledger[] = NoticeAssignment::fromRow([
            'id' => 1, 'course_id' => 42, 'user_id' => 'tom', 'direct' => true,
            'first_assigned_at' => 400, 'assigned_at' => 400, 'left_at' => 1500, 'left_reason' => 'removed',
        ]);
        $this->dues[] = NoticeDue::fromRow(['id' => 1, 'user_id' => 'tom', 'document_id' => 7, 'version_no' => 1, 'period_start' => 400, 'due_at' => self::DUE]);
        $this->confirmed('tom', 500, 1, 'v1'); // the second v1 was published
        $cell = $this->service()->build(42, 'owner')['rows'][0]['documents'][0];
        $this->assertSame(['on_time', 500, 1, 1], [$cell['status'], $cell['confirmed_at'], $cell['confirmed_version_no'], $cell['last_confirmed_version_no']]);

        $this->confirmRows = [];
        $cell = $this->service()->build(42, 'owner')['rows'][0]['documents'][0];
        $this->assertSame(['open', null, null], [$cell['status'], $cell['confirmed_version_no'], $cell['last_confirmed_version_no']], 'nothing confirmed before leaving (measured at left_at, before the due date)');
    }

    public function testAnUnreadableFileIsAMarkerNotAnError(): void {
        $this->files = [7 => null];
        $this->assign('lea');
        $this->assign('tom');
        $this->confirmed('lea', 2100);
        $report = $this->service()->build(42, 'owner');

        $this->assertTrue($report['documents'][0]['unavailable']);
        $this->assertSame([ReportPerson::memberRef('lea') => 'on_time', ReportPerson::memberRef('tom') => 'overdue'], self::statuses($report));
        $this->assertTrue($report['rows'][0]['documents'][0]['unavailable']);
    }

    public function testSomeoneWhoLeftStaysWithTheirStateOutsideTheCounts(): void {
        $this->assign('lea');
        $this->assign('tom', 2500);
        $this->confirmed('tom', 2100);
        $report = $this->service()->build(42, 'owner');

        $this->assertSame(['assigned' => 1, 'on_time' => 0, 'late' => 0, 'open' => 0, 'overdue' => 1, 'disabled' => 0, 'left' => 1], $report['documents'][0]['counts']);
        $tom = $report['rows'][1];
        $this->assertSame([2500, 'removed', 'on_time'], [$tom['left_at'], $tom['left_reason'], $tom['documents'][0]['status']]);
        $this->assertSame('Tom Muster', $tom['display_name']);
    }

    public function testTheFiltersSelectPeopleAndDocuments(): void {
        $this->assign('lea');
        $this->assign('tom');
        $this->assign('ina', 2500);
        $this->confirmed('tom', self::DUE + 10);
        // a fresh service per call: the fake connection answers one query

        $this->assertSame([ReportPerson::memberRef('tom')], array_column($this->service()->build(42, 'owner', 'late')['rows'], 'member_ref'));
        $this->assertSame([ReportPerson::memberRef('lea')], array_column($this->service()->build(42, 'owner', 'overdue')['rows'], 'member_ref'), 'who left is not overdue in the list');
        $this->assertSame([ReportPerson::memberRef('ina')], array_column($this->service()->build(42, 'owner', 'left')['rows'], 'member_ref'));
        $this->assertSame(1, $this->service()->build(42, 'owner', 'late')['rows'][0]['documents'][0]['days_late']);
        $this->assertSame([], $this->service()->build(42, 'owner', null, 99)['documents'], 'an unknown document: none');
        $this->assertCount(3, $this->service()->build(42, 'owner', null, 7)['rows']);
        try {
            $this->service()->build(42, 'owner', 'everything');
            $this->fail('expected invalid_status');
        } catch (NoticeException $e) {
            $this->assertSame(['invalid_status', 400], [$e->errorCode(), $e->status()]);
        }
    }

    /**
     * The CSV is built from the same build() call: counted back from its lines (someone with a
     * "left on" day is left, everyone else counts under their state), it gives build()'s numbers,
     * and it has one line per person and document of the report, also with a filter.
     */
    public function testTheCsvHoldsTheNumbersOfTheReport(): void {
        $this->assign('lea');
        $this->assign('tom');
        $this->assign('kai');
        $this->assign('ina', 2500);
        $this->confirmed('lea', 2100);
        $this->confirmed('kai', self::DUE + 90_000);
        $this->confirmed('ina', 2200);
        $this->lastReminded = ['tom' => 1_772_950_000];
        $report = $this->service()->build(42, 'owner');
        $csv = (new NoticeReportCsv(new CsvExportL10n()))->body($report);
        $lines = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\n", $csv));
        array_shift($lines);

        $codes = ['Rechtzeitig bestätigt' => 'on_time', 'Verspätet bestätigt' => 'late', 'Offen' => 'open', 'Überfällig' => 'overdue'];
        $counted = [];
        foreach ($report['documents'] as $doc) {
            $counts = ['assigned' => 0, 'on_time' => 0, 'late' => 0, 'open' => 0, 'overdue' => 0, 'disabled' => 0, 'left' => 0];
            foreach ($lines as $line) {
                if ($line[5] !== $doc['title']) {
                    continue;
                }
                if ($line[3] !== '') {
                    $counts['left']++;
                    continue;
                }
                $counts['assigned']++;
                $counts[$codes[$line[9]]]++;
            }
            $counted[] = $counts;
        }
        $this->assertSame(array_column($report['documents'], 'counts'), $counted);
        $this->assertSame(['assigned' => 3, 'on_time' => 1, 'late' => 1, 'open' => 0, 'overdue' => 1, 'disabled' => 0, 'left' => 1], $counted[0], 'every state is in it');
        $this->assertCount(count($report['rows']) * count($report['documents']), $lines);

        $byName = array_column($lines, null, 0);
        $this->assertSame(['entfernt', 'Rechtzeitig bestätigt'], [$byName['Ina Muster'][4], $byName['Ina Muster'][9]], 'who left is in it with the reason');
        $this->assertSame(['2', '2'], [$byName['Kai Muster'][12], $byName['Kai Muster'][11]], 'days late and the version confirmed');
        $this->assertSame((string)1_772_950_000, $byName['Tom Muster'][18], 'the last reminder of build()');
    }

    /**
     * Assigned with a disabled account: still assigned, but counted apart whatever the state, so
     * the numbers of the others say how many of the people who can confirm have done so.
     */
    public function testDisabledAccountsAreCountedApartAndComeLast(): void {
        $this->disabled = ['dan', 'eva', 'ina'];
        $this->assign('dan');
        $this->assign('eva');
        $this->assign('ina', 2500);
        $this->assign('lea');
        $this->assign('tom');
        $this->confirmed('eva', 2100);
        $this->confirmed('lea', 2100);
        $report = $this->service()->build(42, 'owner');

        $this->assertSame(['assigned' => 2, 'on_time' => 1, 'late' => 0, 'open' => 0, 'overdue' => 1, 'disabled' => 2, 'left' => 1], $report['documents'][0]['counts'], 'who left is left, also with a disabled account');
        $this->assertSame(['Ina Muster', 'Lea Muster', 'Tom Muster', 'Dan Muster', 'Eva Muster'], array_column($report['rows'], 'display_name'), 'disabled last, otherwise the order of the ledger');
        $this->assertSame([false, false, false, true, true], array_column($report['rows'], 'account_disabled'));
        $this->assertSame(['overdue', 'on_time'], [$report['rows'][3]['documents'][0]['status'], $report['rows'][4]['documents'][0]['status']], 'the state stays as evidence');
        $this->assertSame(self::DUE, $report['rows'][3]['documents'][0]['due_at']);

        // enabled again: back in the numbers, with the same due date
        $this->disabled = [];
        $report = $this->service()->build(42, 'owner');
        $this->assertSame(['assigned' => 4, 'on_time' => 2, 'late' => 0, 'open' => 0, 'overdue' => 2, 'disabled' => 0, 'left' => 1], $report['documents'][0]['counts']);
        $this->assertSame(['Dan Muster', self::DUE], [$report['rows'][0]['display_name'], $report['rows'][0]['documents'][0]['due_at']]);
    }

    /** Every filter lists exactly the people its number counts. */
    public function testEachFilterListsAsManyPeopleAsItsNumberWithDisabledAccounts(): void {
        $this->disabled = ['dan', 'eva', 'kai'];
        foreach (['dan', 'eva', 'kai', 'lea', 'tom', 'uwe'] as $uid) {
            $this->assign($uid);
        }
        $this->assign('ina', 2500);
        $this->confirmed('eva', 2100);
        $this->confirmed('kai', self::DUE + 10);
        $this->confirmed('lea', 2100);
        $this->confirmed('uwe', self::DUE + 10);
        $counts = $this->service()->build(42, 'owner')['documents'][0]['counts'];
        $this->assertSame(['assigned' => 3, 'on_time' => 1, 'late' => 1, 'open' => 0, 'overdue' => 1, 'disabled' => 3, 'left' => 1], $counts);
        foreach (NoticeReportService::FILTERS as $filter) {
            $this->assertCount($counts[$filter], $this->service()->build(42, 'owner', $filter)['rows'], $filter);
        }
        // several: the sum of their numbers, so nobody is lost or listed twice
        foreach ([['on_time', 'late'], ['overdue', 'disabled'], ['late', 'open', 'overdue', 'left']] as $filters) {
            $this->assertCount(array_sum(array_intersect_key($counts, array_flip($filters))), $this->service()->build(42, 'owner', implode(',', $filters))['rows'], implode(',', $filters));
        }
        $everyone = array_column($this->service()->build(42, 'owner')['rows'], 'member_ref');
        $this->assertSame($everyone, array_column($this->service()->build(42, 'owner', implode(',', NoticeReportService::FILTERS))['rows'], 'member_ref'));
    }

    public function testTheStatusFilterIsAListInTheOrderOfTheReport(): void {
        $this->assertNull(NoticeReportService::statuses(null));
        $this->assertNull(NoticeReportService::statuses(''));
        $this->assertNull(NoticeReportService::statuses('left,disabled,overdue,open,late,on_time'), 'every state = no filter');
        $this->assertSame(['late'], NoticeReportService::statuses('late'), 'one state, as before');
        $this->assertSame(['open', 'overdue'], NoticeReportService::statuses('overdue,open,overdue'));
        foreach (['late,everything', 'late,', ',', 'late, open'] as $bad) {
            try {
                NoticeReportService::statuses($bad);
                $this->fail('expected invalid_status for "' . $bad . '"');
            } catch (NoticeException $e) {
                $this->assertSame(['invalid_status', 400], [$e->errorCode(), $e->status()]);
            }
        }
    }

    /** All states ticked also lists people without a state yet: a draft has none. */
    public function testEveryStateNamedAlsoListsPeopleWithoutAState(): void {
        $this->notice->setPublishedAt(null);
        $this->assign('lea');
        $this->assertCount(1, $this->service()->build(42, 'owner', implode(',', NoticeReportService::FILTERS))['rows']);
        $this->assertSame([], $this->service()->build(42, 'owner', 'open,overdue')['rows']);
    }

    public function testAnAccountThatCannotBeFoundIsNotDisabled(): void {
        $this->missing = ['lea'];
        $this->assign('lea');
        $report = $this->service()->build(42, 'owner');
        $this->assertSame([1, 0], [$report['documents'][0]['counts']['assigned'], $report['documents'][0]['counts']['disabled']]);
        $this->assertFalse($report['rows'][0]['account_disabled']);
    }

    public function testADirectoryThatThrowsCostsTheNoteNotTheReport(): void {
        $this->disabled = ['dan'];
        $this->unreachable = ['lea'];
        foreach (['dan', 'lea', 'tom'] as $uid) {
            $this->assign($uid);
        }
        // the ledger keeps the name of everyone assigned; without it the row would ask the directory
        foreach ($this->ledger as $row) {
            $row->setDisplayName(ucfirst((string)$row->getUserId()) . ' Muster');
        }
        $report = $this->service()->build(42, 'owner');
        $this->assertSame([2, 1], [$report['documents'][0]['counts']['assigned'], $report['documents'][0]['counts']['disabled']]);
        $this->assertSame(['Lea Muster', 'Tom Muster', 'Dan Muster'], array_column($report['rows'], 'display_name'));
    }

    public function testAFilteredCsvHasTheLinesOfTheFilteredReport(): void {
        $this->assign('lea');
        $this->assign('tom');
        $this->assign('ina', 2500);
        $this->confirmed('lea', 2100);
        $report = $this->service()->build(42, 'owner', 'overdue');
        $lines = explode("\n", (new NoticeReportCsv(new CsvExportL10n()))->body($report));

        $this->assertCount(1 + count($report['rows']) * count($report['documents']), $lines);
        $this->assertSame(1, count($report['rows']), 'only Tom is overdue');
        $this->assertStringStartsWith('"Tom Muster",', $lines[1]);
    }

    public function testADraftHasNoStates(): void {
        $this->notice->setPublishedAt(null);
        $this->assign('lea');
        $report = $this->service()->build(42, 'owner');
        $this->assertFalse($report['published']);
        $this->assertNull($report['rows'][0]['documents'][0]['status']);
        $this->assertNull($report['rows'][0]['overall']);
        $this->assertSame(0, $report['documents'][0]['counts']['open']);
    }

    /** An empty report says "nobody assigned yet", also in the exported evidence file. */
    public function testAFailedReadIsAnErrorNotAnEmptyReport(): void {
        $this->ledgerTableMissing = true;
        $this->expectException(\OCP\DB\Exception::class);
        $this->service()->build(42, 'owner');
    }

    public function testOnlyTheInstructorsSeeTheReport(): void {
        $this->expectException(ForbiddenException::class);
        $this->service()->build(42, 'lea');
    }

    public function testTheLearnerSeesTheirDueDateVersionAndOpenState(): void {
        $this->assign('lea');
        $view = $this->service()->forLearner(42, 'lea');

        $this->assertSame(['overdue', self::DUE], [$view['overall'], $view['due_at']]);
        $doc = $view['documents'][0];
        $this->assertSame([7, 70, 'Hausordnung', 2, 2000, 'Neu: Abschnitt 3', 'overdue', self::DUE, true, false],
            [$doc['document_id'], $doc['content_id'], $doc['title'], $doc['version_no'], $doc['version_published_at'], $doc['change_note'], $doc['status'], $doc['due_at'], $doc['opened'], $doc['unavailable']]);
        $this->assertArrayNotHasKey('rows', $view, 'nothing about other people');
    }

    public function testTheLearnerViewIs404ForADraftAStrangerSomeoneWhoLeftAndAnInstructor(): void {
        $this->assign('lea');
        $this->assign('tom', 2500);
        $cases = [
            'stranger' => fn () => $this->service()->forLearner(42, 'eve'),
            'left' => fn () => $this->service('tom')->forLearner(42, 'tom'),
            'instructor' => fn () => $this->service()->forLearner(42, 'owner'),
        ];
        foreach ($cases as $name => $call) {
            try {
                $call();
                $this->fail($name . ' must not see the notice');
            } catch (NoticeException $e) {
                $this->assertSame(['not_found', 404], [$e->errorCode(), $e->status()], $name);
            }
        }
        $this->notice->setPublishedAt(null);
        try {
            $this->service()->forLearner(42, 'lea');
            $this->fail('a draft must stay invisible');
        } catch (NoticeException $e) {
            $this->assertSame(404, $e->status());
        }
    }

    public function testTheCourseListChipSummarisesTheLearnersState(): void {
        $this->assign('lea');
        $this->confirmed('lea', 2100);
        $this->assertSame([42 => ['notice_state' => 'confirmed', 'next_due_at' => null, 'timezone' => 'Europe/Berlin']], $this->service()->learnerSummaries('lea', [42]));
        $this->assertSame([], $this->service()->learnerSummaries('eve', [42]), 'not assigned: no chip');
    }

    /** @return array{0: string, 1: int|null} what the chip says, the way the learner view says it */
    private function viewAsChip(string $uid): array {
        $view = $this->service()->forLearner(42, $uid);
        $overall = $view['overall'];
        return [in_array($overall, ['overdue', 'open'], true) ? $overall : 'confirmed', $view['due_at']];
    }

    public function testTheChipReadsNoFileAndSaysWhatTheLearnerViewSays(): void {
        $cases = [
            'not confirmed, due date passed' => [fn () => null, ['overdue', self::DUE]],
            'not confirmed, due date ahead' => [function (): void {
                $this->dues[0]->setDueAt(self::NOW + 5000);
            }, ['open', self::NOW + 5000]],
            'confirmed on time' => [fn () => $this->confirmed('lea', 2100), ['confirmed', null]],
            'confirmed late' => [fn () => $this->confirmed('lea', self::DUE + 10), ['confirmed', null]],
            'confirmed before the new version' => [function (): void {
                $this->confirmAfter = 2000;
                $this->confirmed('lea', 600, 1);
            }, ['overdue', self::DUE]],
        ];
        foreach ($cases as $name => [$arrange, $expected]) {
            $this->setUp();
            $this->assign('lea');
            $arrange();
            $this->assertSame($expected, $this->viewAsChip('lea'), $name . ': the learner view');

            $this->noFiles = true;
            $chip = $this->service()->learnerSummaries('lea', [42])[42] ?? null;
            $this->noFiles = false;
            $this->assertNotNull($chip, $name);
            $this->assertSame($expected, [$chip['notice_state'], $chip['next_due_at']], $name . ': the chip says the same');
        }
    }

    /**
     * The bells ask the same question for everyone at once (NoticeNotificationQueue): who still has
     * something open, by when. Same answer as the chip, without reading a file.
     */
    public function testOpenDuesSayWhatTheChipSaysForEveryoneAtOnce(): void {
        $this->assign('lea');
        $this->assign('max');
        $this->assign('ida');
        $this->dues[1]->setDueAt(self::NOW + 5000);
        $this->confirmed('ida', 2100);
        $this->noFiles = true;
        $service = $this->service();
        $rows = array_values(array_filter($this->ledger, static fn (NoticeAssignment $a): bool => $a->getLeftAt() === null));

        $this->assertSame([
            'lea' => ['due_at' => self::DUE, 'document_ids' => [7]],
            'max' => ['due_at' => self::NOW + 5000, 'document_ids' => [7]],
        ], $service->openDues(42, $rows), 'ida confirmed: nothing open, left out');

        $this->notice->setPublishedAt(null);
        $this->assertSame([], $this->service()->openDues(42, $rows), 'a draft: nothing');
        $this->assertSame([], $this->service()->openDues(42, []));
    }

    /**
     * Back in a linked group: a new period, and a confirmation of the current version from before
     * it still counts (WP3), so nothing is open and no "please confirm" bell goes out. Someone in
     * the same new period without a confirmation is open.
     */
    public function testOpenDuesLeaveOutSomeoneWhoRejoinedWithAValidConfirmation(): void {
        foreach (['lea', 'max'] as $uid) {
            $this->ledger[] = NoticeAssignment::fromRow([
                'id' => count($this->ledger) + 1, 'course_id' => 42, 'user_id' => $uid, 'direct' => false,
                'first_assigned_at' => 1000, 'assigned_at' => 3000, 'left_at' => null, 'left_reason' => null,
            ]);
            $this->dues[] = NoticeDue::fromRow(['id' => count($this->dues) + 1, 'course_id' => 42, 'user_id' => $uid, 'document_id' => 7, 'version_no' => 2, 'period_start' => 3000, 'due_at' => self::NOW + 5000]);
        }
        $this->confirmAfter = 2000;
        $this->confirmed('lea', 2100); // v2, before she left and came back
        $this->noFiles = true;

        $this->assertSame(['max' => ['due_at' => self::NOW + 5000, 'document_ids' => [7]]], $this->service()->openDues(42, $this->ledger));
    }

    public function testTheChipLeavesOutDraftsAndPeopleWhoLeft(): void {
        $this->assign('tom', 2500);
        $this->noFiles = true;
        $this->assertSame([], $this->service()->learnerSummaries('tom', [42]), 'left: no chip');
        $this->assign('lea');
        $this->notice->setPublishedAt(null);
        $this->assertSame([], $this->service()->learnerSummaries('lea', [42]), 'a draft: no chip');
        $this->assertSame([], $this->service()->learnerSummaries('lea', [43]), 'a course not asked for: no chip');
    }

    public function testTheReminderButtonCountsEveryoneOpenWhateverTheFilter(): void {
        $this->assign('lea');                 // overdue
        $this->assign('max');
        $this->confirmed('max', 2100);        // on time
        $this->assign('ida', self::NOW - 10); // left, not counted
        $this->assign('ben');                 // overdue
        $this->lastReminded = ['lea' => self::NOW - 7200];
        $this->notice->setLastManualRemindAt(self::NOW - 600);

        $report = $this->service()->build(42, 'owner', 'on_time');

        $this->assertSame(['open' => 2, 'next_possible_at' => self::NOW - 600 + 3601, 'archived' => false], $report['remind'], 'filtered to on_time, the button still counts lea and ben');
        $this->assertCount(1, $report['rows']);
        $all = $this->service()->build(42, 'owner');
        $last = array_column($all['rows'], 'last_reminded_at', 'member_ref');
        $this->assertSame(self::NOW - 7200, $last[\OCA\Learning\Service\ReportPerson::memberRef('lea')]);
        $this->assertNull($last[\OCA\Learning\Service\ReportPerson::memberRef('max')]);
    }

    public function testWithoutAReminderBeforeTheButtonIsFree(): void {
        $this->assign('lea');
        $this->lastReminded = [];
        $this->assertSame(['open' => 1, 'next_possible_at' => null, 'archived' => false], $this->service()->build(42, 'owner')['remind']);
    }

    /**
     * The button counts with the recipients' rule (remindTargets()): a disabled account gets no
     * reminder, so it is not counted; whether a confirmation counts is judged by the version
     * number alone, as the reminder judges it, so the number the instructor confirms is the
     * number reminded.
     */
    public function testTheReminderButtonCountsOnlyWhomAReminderReaches(): void {
        $this->assign('lea');                 // overdue
        $this->assign('off');                 // overdue, account disabled
        $this->disabled = ['off'];
        $this->assign('max');
        $this->confirmed('max', 2100, 2, 'v1'); // v2, under a token the file in Files no longer has
        $this->lastReminded = [];

        $report = $this->service()->build(42, 'owner');

        $this->assertSame('on_time', self::statuses($report)[ReportPerson::memberRef('max')], 'the report judges by the version, not the file');
        $this->assertSame(1, $report['remind']['open'], 'only lea: off is disabled, max has confirmed v2');
        $targets = $this->service()->remindTargets(42, array_values(array_filter($this->ledger, static fn (NoticeAssignment $a): bool => $a->getLeftAt() === null)));
        $this->assertSame(['lea'], array_keys($targets['recipients']));
        $this->assertSame([1, 1], [$targets['skipped_confirmed'], $targets['skipped_disabled']]);
    }

    /** An archived notice reminds nobody: the button gets 0 and the reason, not "nobody open". */
    public function testAnArchivedNoticeOffersNoReminder(): void {
        $this->assign('lea');                 // overdue
        $this->lastReminded = [];
        $this->courseStatus = 'archived';

        $this->assertSame(['open' => 0, 'next_possible_at' => null, 'archived' => true], $this->service()->build(42, 'owner')['remind']);
    }
}

/**
 * The minimal IUser stub of the unit tests (tests/Support/PhpUnitStubs.php) has no isEnabled();
 * on a real Nextcloud IUser has it.
 */
interface NoticeReportTestUser extends IUser {
    public function isEnabled();
}
