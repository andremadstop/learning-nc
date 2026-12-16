<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Db;

use OCA\Learning\Db\CourseDocumentMapper;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\DocConfirmMapper;
use OCA\Learning\Db\NoticeDueMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\DB\QueryBuilder\IQueryBuilder;
use PHPUnit\Framework\TestCase;

class NoticeBatchMappersTest extends TestCase {
    public function testAllBatchReadersBoundParametersDeduplicateAndSkipEmptyInput(): void {
        $readers = [
            [static fn ($db, $ids): array => (new NoticeMapper($db))->findByCourses($ids), 2],
            [static fn ($db, $ids): array => (new CourseDocumentMapper($db))->findByCourseIds($ids), 2],
            [static fn ($db, $ids): array => (new NoticeVersionMapper($db))->latestByCourses($ids), 2],
            [static fn ($db, $ids): array => (new CourseVideoMapper($db))->findDocumentRowsByCourses($ids), 4],
            [static fn ($db, $ids): array => (new NoticeDueMapper($db))->findByCoursesAndUser($ids, 'lea'), 2],
            [static fn ($db, $ids): array => (new DocConfirmMapper($db))->latestNoticeByCoursesForUser('lea', array_fill_keys($ids, [70 => 7])), 2],
        ];
        foreach ($readers as [$read, $expectedQueries]) {
            $db = new FakeDbConnection();
            $this->assertSame([], $read($db, []));
            $this->assertCount(0, $db->issuedBuilders);
            $read($db, array_merge(range(1, 1001), [1, 1001]));
            $this->assertCount($expectedQueries, $db->issuedBuilders);
            $seen = [];
            foreach ($db->issuedBuilders as $qb) {
                $parameterCount = 0;
                $ids = $qb->whereCalls[0]['right'];
                $this->assertSame('course_id', $qb->whereCalls[0]['left']);
                $this->assertSame('in', $qb->whereCalls[0]['type']);
                $this->assertSame(IQueryBuilder::PARAM_INT_ARRAY, $ids['type']);
                $seen = array_merge($seen, $ids['value']);
                foreach ($qb->namedParameters as $parameter) {
                    $parameterCount += is_array($parameter['value']) ? count($parameter['value']) : 1;
                }
                $this->assertLessThanOrEqual(1000, $parameterCount);
            }
            $this->assertSame(range(1, 1001), array_values(array_unique($seen)), 'no course is lost at a chunk boundary');
        }
    }

    public function testConfirmationBatchMatchesVersionPriorityAndKeepsCoursesSeparate(): void {
        $rows = [
            ['course_id' => 1, 'document_id' => 7, 'confirmed_at' => 3000, 'doc_version' => 'v2', 'notice_version_no' => 2],
            ['course_id' => 1, 'document_id' => 7, 'confirmed_at' => 3500, 'doc_version' => 'v2b', 'notice_version_no' => 2],
            ['course_id' => 1, 'document_id' => 7, 'confirmed_at' => 5000, 'doc_version' => 'v1', 'notice_version_no' => 1],
            ['course_id' => 2, 'document_id' => 7, 'confirmed_at' => 2500, 'doc_version' => null, 'notice_version_no' => null],
            ['course_id' => 1, 'document_id' => null, 'confirmed_at' => 6000, 'doc_version' => 'legacy', 'notice_version_no' => 8],
            ['course_id' => 1, 'document_id' => 8, 'confirmed_at' => 6000, 'doc_version' => 'unrequested', 'notice_version_no' => 8],
        ];
        $qb = new FakeQueryBuilder(new FakeResult($rows));
        $mapper = new DocConfirmMapper(new FakeDbConnection([$qb]));
        $this->assertSame([
            1 => [70 => ['confirmed_at' => 3500, 'doc_version' => 'v2b', 'notice_version_no' => 2]],
            2 => [80 => ['confirmed_at' => 2500, 'doc_version' => null, 'notice_version_no' => null]],
        ], $mapper->latestNoticeByCoursesForUser('lea', [1 => [70 => 7], 2 => [80 => 7]]));
        $this->assertSame('user_id', $qb->andWhereCalls[0]['left']);
        $this->assertSame('lea', $qb->andWhereCalls[0]['right']['value']);
    }

    public function testManyDocumentsDoNotCreateAnUnboundedConfirmationInList(): void {
        $db = new FakeDbConnection();
        $documents = array_combine(range(10001, 12001), range(1, 2001));
        (new DocConfirmMapper($db))->latestNoticeByCoursesForUser('lea', [42 => $documents]);
        $this->assertCount(1, $db->issuedBuilders);
        $this->assertSame([[42], 'lea'], array_column($db->issuedBuilders[0]->namedParameters, 'value'));
    }
}
