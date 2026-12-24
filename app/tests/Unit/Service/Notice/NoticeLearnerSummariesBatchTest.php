<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Db\CourseDocumentMapper;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\DocConfirmMapper;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeDueMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDueService;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCA\Learning\Service\RequiredDocumentService;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Real mappers over the unit-test query builder: count executed reads, not service mocks. */
#[AllowMockObjectsWithoutExpectations]
class NoticeLearnerSummariesBatchTest extends TestCase {
    private const NOW = 5000;
    private array $tables = [];
    /** @var list<FakeQueryBuilder> */
    private array $queries = [];
    private ?string $failBatchTable = null;
    private ?int $brokenCourse = null;

    private function fixture(int $count): void {
        $this->tables = [];
        $this->queries = [];
        $this->failBatchTable = null;
        $this->brokenCourse = null;
        foreach (range(1, $count) as $courseId) {
            $this->tables['learning_notices'][] = ['id' => $courseId, 'course_id' => $courseId, 'published_at' => 1000, 'timezone' => 'Europe/Berlin'];
            $this->tables['learning_notice_assign'][] = ['id' => $courseId, 'course_id' => $courseId, 'user_id' => 'lea', 'assigned_at' => 1000, 'left_at' => null];
            // Two documents and two versions each, with registry rows in deliberately reversed order.
            foreach ([2, 1] as $n) {
                $documentId = $courseId * 10 + $n;
                $this->tables['learning_course_documents'][] = ['id' => $documentId, 'course_id' => $courseId, 'file_name' => 'Regeln.pdf', 'created_at' => 1000, 'removed_at' => null];
                $this->tables['learning_course_videos'][] = ['id' => $documentId * 10, 'course_id' => $courseId, 'source_type' => 'document', 'document_id' => $documentId, 'title' => '', 'sort_order' => $n];
                foreach ([1, 2] as $version) {
                    $this->tables['learning_notice_versions'][] = ['id' => $documentId * 10 + $version, 'course_id' => $courseId, 'document_id' => $documentId, 'version_no' => $version, 'published_at' => $version * 1000];
                }
                $this->tables['learning_notice_dues'][] = ['id' => $documentId, 'course_id' => $courseId, 'user_id' => 'lea', 'document_id' => $documentId, 'version_no' => 2, 'period_start' => 1000, 'due_at' => 4000 + $n * 2000];
            }
        }
    }

    private function confirm(int $courseId, int $documentId, int $version, int $at, string $uid = 'lea'): void {
        $this->tables['learning_doc_confirms'][] = [
            'course_id' => $courseId, 'user_id' => $uid, 'document_id' => $documentId,
            // A removed registry row: document identity must win over content_id.
            'content_id' => 99999, 'notice_version_no' => $version, 'confirmed_at' => $at, 'doc_version' => 'old-file-token',
        ];
    }

    private function service(): NoticeReportService {
        $db = $this->createMock(IDBConnection::class);
        $db->method('getQueryBuilder')->willReturnCallback(function (): FakeQueryBuilder {
            return new LearnerSummaryQueryBuilder(function (FakeQueryBuilder $qb): FakeResult {
                $this->queries[] = $qb;
                $table = $qb->from['table'];
                $where = $qb->whereCalls[0];
                if ($table === $this->failBatchTable && $where['type'] === 'in') {
                    throw new \RuntimeException('batch read unavailable');
                }
                if ($this->brokenCourse !== null && $table === 'learning_notice_versions'
                    && ($where['right']['value'] === $this->brokenCourse
                        || (is_array($where['right']['value']) && in_array($this->brokenCourse, $where['right']['value'], true)))) {
                    throw new \RuntimeException('one broken course');
                }
                $rows = array_values(array_filter($this->tables[$table] ?? [], static function (array $row) use ($qb): bool {
                    foreach (array_merge($qb->whereCalls, $qb->andWhereCalls) as $condition) {
                        if (!self::rowMatches($row, $condition)) {
                            return false;
                        }
                    }
                    return true;
                }));
                usort($rows, static function (array $a, array $b) use ($qb): int {
                    foreach ($qb->orderBys as $order) {
                        $comparison = ($a[$order['field']] ?? null) <=> ($b[$order['field']] ?? null);
                        if ($comparison !== 0) {
                            return $order['direction'] === 'DESC' ? -$comparison : $comparison;
                        }
                    }
                    return 0;
                });
                // In particular, removedDocumentIds() reads the first selected column with fetchOne().
                if ($qb->selects !== ['*']) {
                    $rows = array_map(static function (array $row) use ($qb): array {
                        $selected = [];
                        foreach ($qb->selects as $column) {
                            $selected[$column] = $row[$column] ?? null;
                        }
                        return $selected;
                    }, $rows);
                }
                return new FakeResult($rows);
            });
        });
        $notices = new NoticeMapper($db);
        $assignments = new NoticeAssignmentMapper($db);
        $dues = new NoticeDueMapper($db);
        $documents = new CourseDocumentMapper($db);
        $versions = new NoticeVersionMapper($db);
        $files = $this->createMock(DocumentService::class);
        $files->expects($this->never())->method('currentFileInfo');
        $required = $this->createMock(RequiredDocumentService::class);
        $required->expects($this->never())->method('openedForUser');
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        return new NoticeReportService(
            $this->createMock(CourseService::class), $notices, $assignments, $dues,
            new NoticeDueService($dues, $assignments, $versions, $documents, $notices, new \OCA\Learning\Db\CourseMemberMapper($db)),
            new CourseVideoMapper($db), $documents, new DocConfirmMapper($db), $files, $required,
            $this->createMock(IUserManager::class), $time, $this->createMock(LoggerInterface::class),
            $this->createMock(NoticeAssignmentService::class),
        );
    }

    /** Only the expressions used by these read-only mappers; unknown SQL fails the test. */
    private static function rowMatches(array $row, array $condition): bool {
        return match ($condition['type']) {
            'eq' => ($row[$condition['left']] ?? null) === $condition['right']['value'],
            'in' => in_array($row[$condition['left']] ?? null, $condition['right']['value'], true),
            'isNull' => ($row[$condition['field']] ?? null) === null,
            'isNotNull' => ($row[$condition['field']] ?? null) !== null,
            'orX' => in_array(true, array_map(static fn (array $c): bool => self::rowMatches($row, $c), $condition['conditions']), true),
            'andX' => !in_array(false, array_map(static fn (array $c): bool => self::rowMatches($row, $c), $condition['conditions']), true),
            default => throw new \LogicException('Unexpected expression: ' . $condition['type']),
        };
    }

    public function testBatchIsIdenticalToTheOriginalPerCourseReader(): void {
        $this->fixture(9);
        $this->tables['learning_notices'][3]['published_at'] = null; // draft
        unset($this->tables['learning_notices'][4]); // missing notice
        $this->tables['learning_notices'][1]['timezone'] = 'America/New_York';
        $this->tables['learning_notices'][2]['timezone'] = 'UTC';
        $this->tables['learning_notice_assign'][6]['left_at'] = 3000;
        $this->tables['learning_notice_assign'][7]['user_id'] = 'another-learner';
        // A rejoin: old-period dues must not make the new assignment overdue.
        $this->tables['learning_notice_assign'][8]['assigned_at'] = 4500;
        $this->confirm(9, 91, 2, 3000); // current-version confirmation before the rejoin still counts
        // Course 1: an overdue document, one confirmed document. Another user's confirmation
        // and a different course's confirmation of the same document id must not leak in.
        $this->tables['learning_notice_dues'][1]['due_at'] = 4000;
        $this->confirm(1, 12, 2, 9000); // late is still confirmed
        $this->confirm(1, 11, 1, 4500); // old version is insufficient
        $this->confirm(1, 11, 2, 4500, 'other-user');
        $this->confirm(2, 11, 2, 4500);
        // Course 2: open, exact due-time boundary, and a null due for a missing round.
        $this->tables['learning_notice_dues'][3]['due_at'] = self::NOW;
        unset($this->tables['learning_notice_dues'][2]);
        // Course 3: both confirmed; delayed older versions cannot displace v2.
        foreach ([31, 32] as $documentId) {
            $this->confirm(3, $documentId, 2, 3000);
            $this->confirm(3, $documentId, 2, 3500);
            $this->confirm(3, $documentId, 1, 9000);
        }
        // Course 6: no current document versions => confirmed, no due date.
        $this->tables['learning_notice_versions'] = array_values(array_filter(
            $this->tables['learning_notice_versions'], static fn (array $v): bool => $v['course_id'] !== 6,
        ));
        $ids = [3, 5, 1, 4, 2, 6, 7, 8, 9, 3];
        $batch = $this->service()->learnerSummaries('lea', $ids);
        $this->failBatchTable = 'learning_notices'; // exercise the retained original path
        $individual = $this->service()->learnerSummaries('lea', $ids);
        $this->assertSame($individual, $batch);
        $this->assertSame([
            3 => ['notice_state' => 'confirmed', 'next_due_at' => null, 'timezone' => 'UTC'],
            1 => ['notice_state' => 'overdue', 'next_due_at' => 4000, 'timezone' => 'Europe/Berlin'],
            2 => ['notice_state' => 'open', 'next_due_at' => self::NOW, 'timezone' => 'America/New_York'],
            6 => ['notice_state' => 'confirmed', 'next_due_at' => null, 'timezone' => 'Europe/Berlin'],
            9 => ['notice_state' => 'open', 'next_due_at' => null, 'timezone' => 'Europe/Berlin'],
        ], $batch);
    }

    public function testExecutedQueryCountStaysConstantFromOneToFiveCourses(): void {
        $counts = [];
        $individualCounts = [];
        foreach ([1, 5] as $count) {
            $this->fixture($count);
            $ids = range(1, $count);
            $this->assertCount($count, $this->service()->learnerSummaries('lea', $ids));
            $counts[] = count($this->queries);
            $this->queries = [];
            $this->failBatchTable = 'learning_notices';
            $this->assertCount($count, $this->service()->learnerSummaries('lea', $ids));
            // Subtract the deliberately failed batch read, leaving the original reader's cost.
            $individualCounts[] = count($this->queries) - 1;
        }
        $this->assertSame([9, 9], $counts);
        $this->assertSame([9, 41], $individualCounts, 'the negative control still grows per course');
    }

    public function testEveryBatchFailureFallsBackWithoutHidingOtherCourses(): void {
        foreach (['learning_notices', 'learning_course_documents', 'learning_notice_versions', 'learning_course_videos', 'learning_doc_confirms', 'learning_notice_dues'] as $table) {
            $this->fixture(5);
            $expected = $this->service()->learnerSummaries('lea', [1, 2, 3, 4, 5]);
            $this->failBatchTable = $table;
            $this->assertSame($expected, $this->service()->learnerSummaries('lea', [1, 2, 3, 4, 5]), $table . ': batch failure alone');
            $this->brokenCourse = 3;
            unset($expected[3]);
            $this->assertSame($expected, $this->service()->learnerSummaries('lea', [1, 2, 3, 4, 5]), $table);
        }
    }

    public function testSummariesSurviveCourseChunkBoundaries(): void {
        $this->fixture(1001);
        $summaries = $this->service()->learnerSummaries('lea', range(1, 1001));
        $this->assertSame(range(1, 1001), array_keys($summaries));
        $this->assertSame($summaries[1], $summaries[1001]);
        $this->assertSame(['notice_state' => 'open', 'next_due_at' => 6000, 'timezone' => 'Europe/Berlin'], $summaries[1001]);
        $this->assertCount(17, $this->queries, 'one assignment read plus two chunks for each of the eight other reads');
    }

    public function testDormantLegacyAndMissingRegistryDocumentsMatchTheOriginal(): void {
        $this->fixture(2);
        // A legacy registry row identifies its document via video_ref.
        $this->tables['learning_course_videos'][1]['document_id'] = null;
        $this->tables['learning_course_videos'][1]['video_ref'] = '11';
        $this->confirm(1, 11, 2, 3000);
        // Removed documents still have versions/dues but no active registry row/confirmation.
        $this->tables['learning_course_documents'][0]['removed_at'] = 3000;
        $this->confirm(1, 12, 2, 3000);
        unset($this->tables['learning_course_videos'][2]); // document 22 has no registry row
        $this->confirm(2, 22, 2, 3000);
        // Deleted document: ignore its versions entirely.
        unset($this->tables['learning_course_documents'][3]);
        $batch = $this->service()->learnerSummaries('lea', [1, 2]);
        $this->failBatchTable = 'learning_notices';
        $this->assertSame($this->service()->learnerSummaries('lea', [1, 2]), $batch);
        $this->assertSame('open', $batch[1]['notice_state']);
        $this->assertSame(8000, $batch[1]['next_due_at']);
        $this->assertSame('open', $batch[2]['notice_state']);
        $this->assertSame(8000, $batch[2]['next_due_at']);
    }

    public function testEmptyAndUnassignedInputsDoNotReadNoticeData(): void {
        $this->fixture(1);
        $service = $this->service();
        $this->assertSame([], $service->learnerSummaries('lea', []));
        $this->assertCount(0, $this->queries);
        $this->assertSame([], $service->learnerSummaries('stranger', [1]));
        $this->assertCount(1, $this->queries);
    }
}

/** Evaluate the recorded expressions against a fixture when a real mapper executes its query. */
class LearnerSummaryQueryBuilder extends FakeQueryBuilder {
    public function __construct(private \Closure $read) {
        parent::__construct();
    }

    public function executeQuery(): FakeResult {
        return ($this->read)($this);
    }
}
