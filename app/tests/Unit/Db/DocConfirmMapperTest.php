<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Db;

use OCA\Learning\Db\DocConfirmMapper;
use OCA\Learning\Db\DocOpenMapper;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * GitHub #75 (review M1): a confirmation row of a document without version counts like one taken
 * over from before 5.14.0 (RequiredDocumentService::evaluate()). Only the migration may write
 * such a row; the mapper refuses it before touching the database.
 */
class DocConfirmMapperTest extends TestCase {
    public function testADocumentConfirmationWithoutVersionIsRefused(): void {
        $db = $this->createMock(IDBConnection::class);
        $db->expects($this->never())->method('getQueryBuilder');

        $this->expectException(\InvalidArgumentException::class);
        (new DocConfirmMapper($db))->insert('anna', 31, 9, 5000, null, 12);
    }

    /**
     * Course type "notice": the version number is written only when given, so a regular course
     * never writes the column (Version012400), and it is read back with the newest row.
     */
    public function testTheNoticeVersionNumberIsWrittenOnlyWhenGiven(): void {
        $regular = new FakeQueryBuilder();
        (new DocConfirmMapper(new FakeDbConnection([$regular])))->insert('anna', 31, 9, 5000, 'v1', 12);
        $this->assertArrayNotHasKey('notice_version_no', $regular->insertValues);

        $notice = new FakeQueryBuilder();
        (new DocConfirmMapper(new FakeDbConnection([$notice])))->insert('anna', 31, 9, 5000, 'v1', 12, 2);
        $this->assertSame(2, $notice->insertValues['notice_version_no']['value']);

        $regularOpen = new FakeQueryBuilder(null, 1);
        (new DocOpenMapper(new FakeDbConnection([$regularOpen])))->record('anna', 9, 12, 'v1', 5000);
        $this->assertArrayNotHasKey('notice_version_no', $regularOpen->setCalls);
        $noticeOpen = new FakeQueryBuilder(null, 0);
        $noticeInsert = new FakeQueryBuilder();
        (new DocOpenMapper(new FakeDbConnection([$noticeOpen, $noticeInsert])))->record('anna', 9, 12, 'v1', 5000, 3);
        $this->assertSame(3, $noticeOpen->setCalls['notice_version_no']['value'], 'the update');
        $this->assertSame(3, $noticeInsert->insertValues['notice_version_no']['value'], 'the insert');
    }

    public function testTheNewestConfirmationCarriesItsVersionNumber(): void {
        $rows = [
            ['user_id' => 'anna', 'content_id' => 31, 'document_id' => 12, 'confirmed_at' => 4000, 'doc_version' => 'a', 'notice_version_no' => 1],
            ['user_id' => 'anna', 'content_id' => 31, 'document_id' => 12, 'confirmed_at' => 5000, 'doc_version' => 'c', 'notice_version_no' => 2],
            // the same second on an earlier registry row of the document: the higher version wins
            ['user_id' => 'anna', 'content_id' => 30, 'document_id' => 12, 'confirmed_at' => 5000, 'doc_version' => 'b', 'notice_version_no' => 3],
            ['user_id' => 'ben', 'content_id' => 31, 'document_id' => 12, 'confirmed_at' => 4000, 'doc_version' => 'd', 'notice_version_no' => null],
        ];
        $mapper = new DocConfirmMapper(new FakeDbConnection([new FakeQueryBuilder(new FakeResult($rows))]));
        $this->assertSame([
            'anna' => [31 => ['confirmed_at' => 5000, 'doc_version' => 'b', 'notice_version_no' => 3]],
            'ben' => [31 => ['confirmed_at' => 4000, 'doc_version' => 'd', 'notice_version_no' => null]],
        ], $mapper->latestByUsers(9, ['anna', 'ben'], [31 => 12], true));

        $opens = new DocOpenMapper(new FakeDbConnection([new FakeQueryBuilder(new FakeResult([
            ['document_id' => 12, 'doc_version' => 'b', 'opened_at' => 4500, 'notice_version_no' => 3],
            ['document_id' => 13, 'doc_version' => 'e', 'opened_at' => 4500, 'notice_version_no' => null],
        ]))]));
        $this->assertSame([
            12 => ['doc_version' => 'b', 'opened_at' => 4500, 'notice_version_no' => 3],
            13 => ['doc_version' => 'e', 'opened_at' => 4500, 'notice_version_no' => null],
        ], $opens->lastOpens(9, 'anna', [12, 13], true));
    }

    /**
     * Codex review: a confirmation of version 1 whose request was delayed is committed after one
     * of version 2. The version says what was confirmed: the later row of the older version does
     * not displace it; among rows of one version the newest is taken.
     */
    public function testADelayedConfirmationOfAnOlderVersionDoesNotDisplaceTheLatest(): void {
        $rows = [
            ['user_id' => 'anna', 'content_id' => 31, 'document_id' => 12, 'confirmed_at' => 4990, 'doc_version' => 'v2', 'notice_version_no' => 2],
            ['user_id' => 'anna', 'content_id' => 31, 'document_id' => 12, 'confirmed_at' => 5007, 'doc_version' => 'v2', 'notice_version_no' => 2],
            ['user_id' => 'anna', 'content_id' => 31, 'document_id' => 12, 'confirmed_at' => 5009, 'doc_version' => 'v1', 'notice_version_no' => 1], // the delayed one
        ];
        $mapper = new DocConfirmMapper(new FakeDbConnection([new FakeQueryBuilder(new FakeResult($rows))]));
        $this->assertSame(
            ['anna' => [31 => ['confirmed_at' => 5007, 'doc_version' => 'v2', 'notice_version_no' => 2]]],
            $mapper->latestByUsers(9, ['anna'], [31 => 12], true),
        );
    }

    /** Rule 5: a regular course never reads the column, and its rows keep their shape. */
    public function testARegularCourseDoesNotReadTheNoticeVersionNumber(): void {
        $confirms = new FakeQueryBuilder(new FakeResult([
            ['user_id' => 'anna', 'content_id' => 31, 'document_id' => 12, 'confirmed_at' => 4000, 'doc_version' => 'a'],
        ]));
        $this->assertSame(
            ['anna' => [31 => ['confirmed_at' => 4000, 'doc_version' => 'a']]],
            (new DocConfirmMapper(new FakeDbConnection([$confirms])))->latestByUsers(9, ['anna'], [31 => 12]),
        );
        $this->assertNotContains('notice_version_no', $confirms->selects);

        $opens = new FakeQueryBuilder(new FakeResult([['document_id' => 12, 'doc_version' => 'a', 'opened_at' => 4500]]));
        $this->assertSame(
            [12 => ['doc_version' => 'a', 'opened_at' => 4500]],
            (new DocOpenMapper(new FakeDbConnection([$opens])))->lastOpens(9, 'anna', [12]),
        );
        $this->assertNotContains('notice_version_no', $opens->selects);
    }
}
