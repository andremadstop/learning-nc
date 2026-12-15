<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseDocumentMapper;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseVideo;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\DocConfirmMapper;
use OCA\Learning\Db\DocOpenMapper;
use OCA\Learning\Db\NoticeVersion;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\ComplianceEventTypes;
use OCA\Learning\Service\DocumentNotOpenedException;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\PassCriteriaService;
use OCA\Learning\Service\RequiredDocumentService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Course type "notice": an open and a confirmation are bound to the number of the notice version
 * (learning_notice_versions.version_no). A confirmation counts exactly when it names the latest
 * version of its document; neither its time, nor confirm_after, nor the file's version token
 * matters. A confirmation is accepted only after an open of the latest version and stores that
 * open's number. Every case below has a time and a token that the old rule (confirm_after and
 * DocumentService::fileVersion()) judged the other way.
 */
#[AllowMockObjectsWithoutExpectations]
class RequiredDocumentNoticeTest extends TestCase {
    private const TOKEN_NOW = 'token-of-the-file-in-files-now';
    private const TOKEN_OLD = 'token-of-an-earlier-file';
    private const SHA_V2 = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    /** v2 was published (and confirm_after moved) at this second */
    private const V2_AT = 2000;

    // ---- the rule --------------------------------------------------------------------------

    public function testOnlyAConfirmationOfTheLatestVersionCounts(): void {
        $v1 = ['confirmed_at' => 9000, 'doc_version' => self::TOKEN_NOW, 'notice_version_no' => 1];
        $v2 = ['confirmed_at' => 100, 'doc_version' => self::TOKEN_OLD, 'notice_version_no' => 2];

        $old = RequiredDocumentService::evaluateNotice($v1, 2);
        self::assertSame([false, true, false, 9000], [$old['confirmed'], $old['updated'], $old['again'], $old['confirmed_at']], 'v1, however late and with the token of now');
        self::assertTrue(RequiredDocumentService::evaluateNotice($v2, 2)['confirmed'], 'v2, however early and with another token');
        self::assertFalse(RequiredDocumentService::evaluateNotice(null, 2)['confirmed']);
        self::assertFalse(RequiredDocumentService::evaluateNotice(['confirmed_at' => 100, 'doc_version' => 'x', 'notice_version_no' => null], 2)['confirmed'], 'a row without a number never counts');
        self::assertFalse(RequiredDocumentService::evaluateNotice($v2, null)['confirmed'], 'no registered version: nothing counts');
    }

    public function testOnlyAnOpenOfTheLatestVersionCounts(): void {
        self::assertTrue(RequiredDocumentService::noticeOpenCounts(['doc_version' => self::TOKEN_OLD, 'opened_at' => 1, 'notice_version_no' => 2], 2));
        self::assertFalse(RequiredDocumentService::noticeOpenCounts(['doc_version' => self::TOKEN_NOW, 'opened_at' => 9000, 'notice_version_no' => 1], 2));
        self::assertFalse(RequiredDocumentService::noticeOpenCounts(['doc_version' => self::TOKEN_NOW, 'opened_at' => 9000, 'notice_version_no' => null], 2));
        self::assertFalse(RequiredDocumentService::noticeOpenCounts(null, 2));
        self::assertFalse(RequiredDocumentService::noticeOpenCounts(['doc_version' => self::TOKEN_NOW, 'opened_at' => 9000, 'notice_version_no' => 2], null));
    }

    // ---- the service ----------------------------------------------------------------------

    /**
     * A notice course (open_before_confirm, as every notice) whose document 12 has the versions
     * 1 and 2; confirm_after is the second v2 was published, the file in Files has TOKEN_NOW.
     *
     * @param array<string, array<int, array<string, mixed>>> $latest what latestByUsers() returns first
     * @param array<int, array<string, mixed>> $lastOpens document id => open
     */
    private function service(
        array $latest,
        array $lastOpens = [],
        ?DocConfirmMapper $confirms = null,
        ?AuditService $audit = null,
        ?DocOpenMapper $opens = null,
        bool $notice = true,
    ): RequiredDocumentService {
        $course = self::course($notice);
        $courseMapper = $this->createMock(CourseMapper::class);
        $courseMapper->method('findById')->willReturn($course);
        if ($confirms === null) {
            $confirms = $this->createMock(DocConfirmMapper::class);
            $confirms->method('latestByUsers')->willReturn($latest);
        }
        if ($opens === null) {
            $opens = $this->createMock(DocOpenMapper::class);
            $opens->method('lastOpens')->willReturn($lastOpens);
        }
        $documents = $this->createMock(DocumentService::class);
        $documents->method('currentFileInfo')->willReturn(['version' => self::TOKEN_NOW, 'mtime' => self::V2_AT]);
        $documentMapper = $this->createMock(CourseDocumentMapper::class);
        $documentMapper->method('confirmAfterByIds')->willReturn([12 => self::V2_AT]);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(5000);
        $videos = $this->createMock(CourseVideoMapper::class);
        $videos->method('findDocumentRowsByCourse')->willReturn([12 => self::document()]);
        $versions = $this->createMock(NoticeVersionMapper::class);
        $versions->method('latestByCourse')->willReturn([12 => NoticeVersion::fromRow([
            'id' => 72, 'course_id' => 9, 'document_id' => 12, 'version_no' => 2, 'published_at' => self::V2_AT, 'content_sha256' => self::SHA_V2,
        ])]);

        return new RequiredDocumentService(
            $confirms,
            $videos,
            $courseMapper,
            $documents,
            $this->createMock(PassCriteriaService::class),
            $audit ?? $this->createMock(AuditService::class),
            $time,
            new FakeDbConnection(),
            $documentMapper,
            $opens,
            $versions,
        );
    }

    private static function course(bool $notice = true): Course {
        $course = new Course();
        $course->setId(9);
        $course->setCourseType($notice ? 'notice' : 'course');
        $course->setReconfirmPerCycle(false);
        $course->setOpenBeforeConfirm(true);
        return $course;
    }

    private static function document(): CourseVideo {
        $video = new CourseVideo();
        $video->setId(31);
        $video->setCourseId(9);
        $video->setSourceType('document');
        $video->setVideoRef('12');
        $video->setDocumentId(12);
        return $video;
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private static function confirmation(int $at, string $token, ?int $versionNo): array {
        return ['anna' => [31 => ['confirmed_at' => $at, 'doc_version' => $token, 'notice_version_no' => $versionNo]]];
    }

    /**
     * R1 + R3: the material list, the exam gate and the coverage count. A confirmation of v1 made
     * after confirm_after with the token of the file now counted; one of v2 in the very second of
     * confirm_after with another token did not.
     */
    public function testTheStatesJudgeByTheVersionNumber(): void {
        $course = self::course();
        $old = self::confirmation(self::V2_AT + 100, self::TOKEN_NOW, 1);
        $new = self::confirmation(self::V2_AT, self::TOKEN_OLD, 2);

        $state = $this->service($old)->statesForUser($course, [self::document()], 'anna')[31];
        self::assertSame([false, true], [$state['confirmed'], $state['updated']], 'v1: "Updated since you confirmed it"');
        self::assertFalse($this->service($old)->isConfirmed($course, self::document(), 'anna'));
        self::assertSame([], $this->service($old)->countConfirmedByUsers($course, [self::document()], ['anna']));

        self::assertTrue($this->service($new)->statesForUser($course, [self::document()], 'anna')[31]['confirmed']);
        self::assertTrue($this->service($new)->isConfirmed($course, self::document(), 'anna'));
        self::assertSame(['anna' => 1], $this->service($new)->countConfirmedByUsers($course, [self::document()], ['anna']));
    }

    /** R2: the button is active after an open of the latest version, whatever token it saw. */
    public function testOpenedForUserJudgesByTheVersionNumber(): void {
        $course = self::course();
        $stale = [12 => ['doc_version' => self::TOKEN_NOW, 'opened_at' => self::V2_AT + 100, 'notice_version_no' => 1]];
        $fresh = [12 => ['doc_version' => self::SHA_V2, 'opened_at' => self::V2_AT, 'notice_version_no' => 2]];

        self::assertSame([31 => false], $this->service([], $stale)->openedForUser($course, [self::document()], 'anna'));
        self::assertSame([31 => true], $this->service([], $fresh)->openedForUser($course, [self::document()], 'anna'));
    }

    /** W2: an open of v1 (with the token of the file now) is no open of v2; nothing is stored. */
    public function testConfirmWithoutAnOpenOfTheLatestVersionIsRefused(): void {
        $confirms = $this->createMock(DocConfirmMapper::class);
        $confirms->method('latestByUsers')->willReturn([]);
        $confirms->expects($this->never())->method('insert');
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->never())->method('logComplianceEvent');

        $this->expectException(DocumentNotOpenedException::class);
        $this->service([], [12 => ['doc_version' => self::TOKEN_NOW, 'opened_at' => 4000, 'notice_version_no' => 1]], $confirms, $audit)
            ->confirm(self::document(), 'anna');
    }

    /** W2: the confirmation stores the open's number and bytes, and the chain names both. */
    public function testConfirmStoresTheVersionOfTheOpen(): void {
        $confirms = $this->createMock(DocConfirmMapper::class);
        $calls = 0;
        $confirms->method('latestByUsers')->willReturnCallback(function () use (&$calls): array {
            return $calls++ === 0 ? [] : self::confirmation(5000, self::SHA_V2, 2);
        });
        $confirms->expects($this->once())->method('insert')->with('anna', 31, 9, 5000, self::SHA_V2, 12, 2);
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->once())->method('logComplianceEvent')->with(
            ComplianceEventTypes::VIDEO_COMPLETED,
            'anna',
            ['course_id' => 9, 'content_id' => 31, 'document_id' => 12, 'document_version' => self::SHA_V2, 'notice_version_no' => 2],
        );

        $state = $this->service([], [12 => ['doc_version' => self::SHA_V2, 'opened_at' => 4000, 'notice_version_no' => 2]], $confirms, $audit)
            ->confirm(self::document(), 'anna');

        self::assertTrue($state['confirmed']);
    }

    /** W2: confirming the latest version a second time stores nothing and asks for no open. */
    public function testASecondConfirmationOfTheLatestVersionIsANoOp(): void {
        $confirms = $this->createMock(DocConfirmMapper::class);
        $confirms->method('latestByUsers')->willReturn(self::confirmation(4000, self::TOKEN_OLD, 2));
        $confirms->expects($this->never())->method('insert');
        $opens = $this->createMock(DocOpenMapper::class);
        $opens->expects($this->never())->method('lastOpens');
        $audit = $this->createMock(AuditService::class);
        $audit->expects($this->never())->method('logComplianceEvent');

        self::assertTrue($this->service([], [], $confirms, $audit, $opens)->confirm(self::document(), 'anna')['confirmed']);
    }

    /** W1: a notice open stores the number of the version served; a regular course never does. */
    public function testRecordOpenStoresTheVersionNumberOnlyForANotice(): void {
        $opens = $this->createMock(DocOpenMapper::class);
        $opens->expects($this->once())->method('record')->with('anna', 9, 12, self::SHA_V2, 5000, 2);
        self::assertTrue($this->service([], [], null, null, $opens)->recordOpen(self::course(), 12, self::SHA_V2, 'anna', 2));

        $opens = $this->createMock(DocOpenMapper::class);
        $opens->expects($this->never())->method('record');
        self::assertFalse($this->service([], [], null, null, $opens)->recordOpen(self::course(), 12, self::SHA_V2, 'anna'), 'a notice open without its version is not stored');

        $opens = $this->createMock(DocOpenMapper::class);
        $opens->expects($this->once())->method('record')->willReturnCallback(function (): void {
            self::assertNull(func_get_args()[5] ?? null, 'a regular course passes no version number');
        });
        self::assertTrue($this->service([], [], null, null, $opens, false)->recordOpen(self::course(false), 12, self::TOKEN_NOW, 'anna', 2));
    }

    /** Rule 5: a regular course keeps the token rule and writes no version number. */
    public function testARegularCourseKeepsItsRule(): void {
        $course = self::course(false);
        // the token of the file now and no number: counts, as before
        self::assertTrue($this->service(self::confirmation(4000, self::TOKEN_NOW, null), [], null, null, null, false)->isConfirmed($course, self::document(), 'anna'));

        $confirms = $this->createMock(DocConfirmMapper::class);
        $inserted = false;
        $confirms->method('latestByUsers')->willReturnCallback(function () use (&$inserted): array {
            return $inserted ? self::confirmation(5000, self::TOKEN_NOW, null) : [];
        });
        $confirms->expects($this->once())->method('insert')->willReturnCallback(function () use (&$inserted): void {
            self::assertNull(func_get_args()[6] ?? null, 'a regular course passes no version number');
            $inserted = true;
        });
        $state = $this->service([], [12 => ['doc_version' => self::TOKEN_NOW, 'opened_at' => self::V2_AT + 1, 'notice_version_no' => null]], $confirms, null, null, false)
            ->confirm(self::document(), 'anna');
        self::assertTrue($state['confirmed']);
    }
}
