<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Controller;

use OCA\Learning\Controller\NoticeController;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\CsvExportL10n;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeReportPdf;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticeReminderService;
use OCA\Learning\Service\Notice\NoticeService;
use OCA\Learning\Service\Notice\NoticeSyncService;
use OCA\Learning\Service\Notice\NoticeUpload;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The notice routes answer with explicit statuses and stable codes: 401 without a session, 404
 * for an unknown course, 403 for a stranger, the service's own code and status for a refused
 * action (with numbers such as max_mb), 500 without details for anything else. The multipart
 * field is `file`; a file above PHP's upload limit is 413, not an empty upload.
 */
#[AllowMockObjectsWithoutExpectations]
class NoticeControllerTest extends TestCase {
    private IRequest&MockObject $request;
    private NoticeService&MockObject $notices;
    private NoticeDocumentService&MockObject $documents;
    private NoticeAssignmentService&MockObject $assignments;
    private NoticeReportService&MockObject $reports;
    private NoticeSyncService&MockObject $sync;
    private NoticeReminderService&MockObject $reminders;
    private AuditService&MockObject $audit;
    private ITimeFactory&MockObject $time;
    private NoticeReportPdf&MockObject $pdf;

    protected function setUp(): void {
        $this->request = $this->createMock(IRequest::class);
        $this->notices = $this->createMock(NoticeService::class);
        $this->documents = $this->createMock(NoticeDocumentService::class);
        $this->assignments = $this->createMock(NoticeAssignmentService::class);
        $this->reports = $this->createMock(NoticeReportService::class);
        $this->sync = $this->createMock(NoticeSyncService::class);
        $this->reminders = $this->createMock(NoticeReminderService::class);
        $this->audit = $this->createMock(AuditService::class);
        $this->time = $this->createMock(ITimeFactory::class);
        $this->pdf = $this->createMock(NoticeReportPdf::class);
        // 2026-12-31 23:30 UTC: already 1 January in Berlin
        $this->time->method('getTime')->willReturn(1_798_759_800);
        $this->documents->method('maxUploadMb')->willReturn(50);
        $this->documents->method('uploadLimitMb')->willReturn(50);
    }

    private function controller(?string $uid = 'owner'): NoticeController {
        return new NoticeController('learning', $this->request, $uid, $this->notices, $this->documents, $this->createMock(LoggerInterface::class), $this->assignments, $this->reports, $this->sync, $this->reminders, $this->audit, $this->time, $this->pdf);
    }

    public function testWithoutASessionNothingRuns(): void {
        $this->notices->expects($this->never())->method('managerView');
        $response = $this->controller(null)->show(42);
        $this->assertSame([401, ['error' => 'not_authenticated']], [$response->getStatus(), $response->getData()]);
    }

    public function testStatusesOfTheFailures(): void {
        $failures = [
            new DoesNotExistException('x'),
            new ForbiddenException('x'),
            new NoticeException('not_a_notice', 404),
            new \RuntimeException('secret detail'),
        ];
        $this->notices->method('managerView')->willReturnCallback(static function () use (&$failures): array {
            throw array_shift($failures);
        });
        $expected = [[404, 'not_found'], [403, 'forbidden'], [404, 'not_a_notice'], [500, 'internal_error']];
        foreach ($expected as [$status, $code]) {
            $response = $this->controller()->show(42);
            $this->assertSame([$status, ['error' => $code]], [$response->getStatus(), $response->getData()]);
        }
    }

    public function testUpdatePassesOnlyTheKeysSent(): void {
        $this->request->method('getParams')->willReturn(['courseId' => '42', 'deadline_days' => 14, 'body_md' => null, 'other' => 'x']);
        $this->notices->expects($this->once())->method('update')->with(42, 'owner', ['body_md' => null, 'deadline_days' => 14])->willReturn(['ok' => true]);
        $this->assertSame(200, $this->controller()->update(42)->getStatus());
    }

    public function testUploadReadsTheMultipartFileAndTitle(): void {
        $this->request->expects($this->once())->method('getUploadedFile')->with('file')->willReturn(['name' => 'a.pdf', 'tmp_name' => '/tmp/phpX', 'error' => UPLOAD_ERR_OK, 'size' => 3]);
        $this->documents->expects($this->once())->method('upload')
            ->with(42, 'owner', $this->callback(static fn (NoticeUpload $u): bool => $u->name === 'a.pdf' && $u->tmpPath === '/tmp/phpX'), 'Hausordnung')
            ->willReturn(['document_id' => 7]);
        $response = $this->controller()->uploadDocument(42, 'Hausordnung');
        $this->assertSame([201, ['document_id' => 7]], [$response->getStatus(), $response->getData()]);
    }

    public function testAnUploadAboveThePhpLimitIs413(): void {
        $this->request->method('getUploadedFile')->willReturn(['name' => 'a.pdf', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE]);
        $this->documents->expects($this->never())->method('upload');
        $response = $this->controller()->uploadDocument(42);
        $this->assertSame([413, ['error' => 'too_large', 'max_mb' => 50]], [$response->getStatus(), $response->getData()]);
    }

    /**
     * Above post_max_size PHP drops the whole body: no file, no fields. That is too_large with
     * the limit that applies (the lower of the notice's and PHP's), not "you sent no file".
     */
    public function testARequestAbovePostMaxSizeIs413NotNoFile(): void {
        $this->request->method('getUploadedFile')->willReturn(null);
        $this->request->method('getHeader')->willReturnCallback(static fn (string $name): string => $name === 'Content-Length' ? '9000001' : '');
        $this->documents = $this->createMock(NoticeDocumentService::class);
        $this->documents->method('postMaxBytes')->willReturn(8 * 1024 * 1024);
        $this->documents->method('uploadLimitMb')->willReturn(8);
        $this->documents->expects($this->never())->method('upload');
        $this->documents->expects($this->never())->method('publishVersion');

        $response = $this->controller()->uploadDocument(42);
        $this->assertSame([413, ['error' => 'too_large', 'max_mb' => 8]], [$response->getStatus(), $response->getData()]);
        $response = $this->controller()->publishVersion(42, 7);
        $this->assertSame([413, ['error' => 'too_large', 'max_mb' => 8]], [$response->getStatus(), $response->getData()]);
    }

    public function testABodyWithinPostMaxSizeWithoutAFileIsStillNoFile(): void {
        $this->request->method('getUploadedFile')->willReturn(null);
        $this->request->method('getHeader')->willReturn('120');
        $this->documents->method('postMaxBytes')->willReturn(8 * 1024 * 1024);
        $response = $this->controller()->uploadDocument(42);
        $this->assertSame([400, ['error' => 'no_file']], [$response->getStatus(), $response->getData()]);
    }

    public function testAnEmptyTitleMeansTheFileName(): void {
        $this->request->method('getUploadedFile')->willReturn(['name' => 'a.pdf', 'tmp_name' => '/tmp/phpX', 'error' => UPLOAD_ERR_OK]);
        $this->documents->expects($this->once())->method('upload')->with(42, 'owner', $this->anything(), null)->willReturn(['document_id' => 7]);
        $this->assertSame(201, $this->controller()->uploadDocument(42)->getStatus());
    }

    public function testNoFileIsABadRequest(): void {
        $this->request->method('getUploadedFile')->willReturn(null);
        $response = $this->controller()->uploadDocument(42);
        $this->assertSame([400, ['error' => 'no_file']], [$response->getStatus(), $response->getData()]);
    }

    public function testIdenticalBytesAnswer409WithTheVersion(): void {
        $this->request->method('getUploadedFile')->willReturn(['name' => 'a.pdf', 'tmp_name' => '/tmp/phpX', 'error' => UPLOAD_ERR_OK]);
        $this->documents->method('publishVersion')->willThrowException(new NoticeException('identical', 409, ['version_no' => 2]));
        $response = $this->controller()->publishVersion(42, 7, 'neu', 'new_file');
        $this->assertSame([409, ['error' => 'identical', 'version_no' => 2]], [$response->getStatus(), $response->getData()]);
    }

    public function testReconfirmSendsNoFile(): void {
        $this->request->expects($this->never())->method('getUploadedFile');
        $this->documents->expects($this->once())->method('publishVersion')->with(42, 7, 'owner', null, null, 'reconfirm')->willReturn(['document_id' => 7]);
        $this->assertSame(201, $this->controller()->publishVersion(42, 7, '', 'reconfirm')->getStatus());
    }
    public function testTheLearnersViewAnswers404ForAnybodyNotAssigned(): void {
        $this->reports->expects($this->once())->method('forLearner')->with(42, 'lea')->willThrowException(new NoticeException('not_found', 404));
        $response = $this->controller('lea')->me(42);
        $this->assertSame([404, ['error' => 'not_found']], [$response->getStatus(), $response->getData()]);
    }

    public function testTheLearnersViewIsTheirOwn(): void {
        $this->reports->expects($this->once())->method('forLearner')->with(42, 'lea')->willReturn(['course_id' => 42]);
        $response = $this->controller('lea')->me(42);
        $this->assertSame([200, ['course_id' => 42]], [$response->getStatus(), $response->getData()]);
    }

    public function testALearnerGets403OnTheReportAndThePeople(): void {
        $this->reports->method('build')->willThrowException(new ForbiddenException('No permission'));
        $this->assignments->method('listAssignees')->willThrowException(new ForbiddenException('No permission'));
        $this->assignments->method('addAssignees')->willThrowException(new ForbiddenException('No permission'));
        $this->assignments->method('removeAssignee')->willThrowException(new ForbiddenException('No permission'));
        $this->assignments->method('unlinkGroup')->willThrowException(new ForbiddenException('No permission'));
        $this->sync->method('syncNow')->willThrowException(new ForbiddenException('No permission'));
        $this->request->method('getParams')->willReturn(['userIds' => ['tom']]);
        foreach ([
            'report' => fn () => $this->controller('lea')->report(42),
            'assignees' => fn () => $this->controller('lea')->assignees(42),
            'add' => fn () => $this->controller('lea')->addAssignees(42),
            'remove' => fn () => $this->controller('lea')->removeAssignee(42, 'abc'),
            'unlink' => fn () => $this->controller('lea')->unlinkGroup(42, 'staff'),
            'sync' => fn () => $this->controller('lea')->sync(42),
        ] as $name => $call) {
            $response = $call();
            $this->assertSame([403, ['error' => 'forbidden']], [$response->getStatus(), $response->getData()], $name);
        }
    }

    public function testTheReportPassesItsFilters(): void {
        $this->reports->expects($this->exactly(2))->method('build')
            ->willReturnCallback(static fn (int $c, string $u, ?string $status, ?int $documentId): array => ['args' => [$c, $u, $status, $documentId]]);
        $this->assertSame(['args' => [42, 'owner', 'late', 7], 'pdf_available' => false, 'pdf_max_rows' => NoticeReportPdf::MAX_ROWS], $this->controller()->report(42, 'late', 7)->getData());
        $this->assertSame(['args' => [42, 'owner', null, null], 'pdf_available' => false, 'pdf_max_rows' => NoticeReportPdf::MAX_ROWS], $this->controller()->report(42)->getData());
    }

    public function testTheReportAndTheManagerViewSayWhetherThePdfExists(): void {
        $this->reports->method('build')->willReturn(['rows' => []]);
        $this->notices->method('managerView')->willReturn(['course_id' => 42]);
        $this->pdf->method('isAvailable')->willReturn(true);
        $this->assertTrue($this->controller()->report(42)->getData()['pdf_available']);
        $this->assertSame(['course_id' => 42, 'pdf_available' => true], $this->controller()->show(42)->getData());
    }

    public function testAssigningReadsUserIdsAndAnswersWithThePeople(): void {
        $this->request->method('getParams')->willReturn(['courseId' => '42', 'userIds' => ['lea', 'tom']]);
        $this->assignments->expects($this->once())->method('addAssignees')->with(42, ['lea', 'tom'], 'owner', [])->willReturn(['added' => []]);
        $this->assignments->method('listAssignees')->willReturn(['assignees' => []]);
        $response = $this->controller()->addAssignees(42);
        $this->assertSame([200, ['result' => ['added' => []], 'assignees' => ['assignees' => []]]], [$response->getStatus(), $response->getData()]);
    }

    public function testGroupsArePassedOn(): void {
        $this->request->method('getParams')->willReturn(['userIds' => ['lea'], 'groupIds' => ['staff', 'board']]);
        $this->assignments->expects($this->once())->method('addAssignees')->with(42, ['lea'], 'owner', ['staff', 'board'])->willReturn(['groups_linked' => []]);
        $this->assertSame(200, $this->controller()->addAssignees(42)->getStatus());
    }

    public function testGroupIdsMustBeAList(): void {
        $this->request->method('getParams')->willReturn(['groupIds' => 'staff']);
        $this->assignments->expects($this->never())->method('addAssignees');
        $response = $this->controller()->addAssignees(42);
        $this->assertSame([400, ['error' => 'invalid_group_ids']], [$response->getStatus(), $response->getData()]);
    }

    public function testSomeoneAssignedThroughAGroupNamesTheGroups(): void {
        $this->assignments->method('removeAssignee')->willThrowException(new NoticeException('assigned_via_group', 409, ['groups' => ['staff']]));
        $response = $this->controller()->removeAssignee(42, 'ref');
        $this->assertSame([409, ['error' => 'assigned_via_group', 'groups' => ['staff']]], [$response->getStatus(), $response->getData()]);
    }

    public function testUnlinkingAGroupAnswersWithThePeopleAfterwards(): void {
        $this->assignments->expects($this->once())->method('unlinkGroup')->with(42, 'staff/a', 'owner')->willReturn(['opened' => 0, 'closed' => 1, 'pending' => false]);
        $this->assignments->method('listAssignees')->willReturn(['assignees' => []]);
        $response = $this->controller()->unlinkGroup(42, 'staff/a');
        $this->assertSame([200, ['assignees' => []]], [$response->getStatus(), $response->getData()]);
    }

    public function testSyncNowAnswersWithWhatChanged(): void {
        $this->sync->expects($this->once())->method('syncNow')->with(42, 'owner')->willReturn(['opened' => 2, 'closed' => 1, 'versions' => 0]);
        $this->assignments->method('listAssignees')->willReturn(['assignees' => []]);
        $response = $this->controller()->sync(42);
        $this->assertSame([200, ['result' => ['opened' => 2, 'closed' => 1, 'versions' => 0], 'assignees' => ['assignees' => []]]], [$response->getStatus(), $response->getData()]);
    }

    public function testABusyNoticeIs409(): void {
        $this->sync->method('syncNow')->willThrowException(new NoticeException('busy', 409));
        $this->assertSame([409, ['error' => 'busy']], [$this->controller()->sync(42)->getStatus(), $this->controller()->sync(42)->getData()]);
    }

    public function testUserIdsMustBeAList(): void {
        $this->request->method('getParams')->willReturn(['userIds' => 'lea']);
        $this->assignments->expects($this->never())->method('addAssignees');
        $this->assertSame([400, ['error' => 'invalid_user_ids']], [$this->controller()->addAssignees(42)->getStatus(), $this->controller()->addAssignees(42)->getData()]);
    }

    public function testRemovingAPersonAnswersWithThePeopleAfterwards(): void {
        $this->assignments->expects($this->once())->method('removeAssignee')->with(42, 'ref123', 'owner');
        $this->assignments->method('listAssignees')->willReturn(['assignees' => []]);
        $this->assertSame(200, $this->controller()->removeAssignee(42, 'ref123')->getStatus());
    }

    public function testRemindAnswersWithTheServersNumbers(): void {
        $numbers = ['sent' => 3, 'failed' => 0, 'skipped_confirmed' => 2, 'skipped_disabled' => 1, 'next_possible_at' => 1_765_003_601];
        $this->reminders->expects($this->once())->method('remindManually')->with(42, 'owner')->willReturn($numbers);
        $response = $this->controller()->remind(42);
        $this->assertSame([200, $numbers], [$response->getStatus(), $response->getData()]);
    }

    public function testRemindDuringTheCooldownIs429WithTheNextPossibleTime(): void {
        $this->reminders->method('remindManually')->willThrowException(new NoticeException('cooldown', 429, ['next_possible_at' => 1_765_003_601]));
        $response = $this->controller()->remind(42);
        $this->assertSame([429, ['error' => 'cooldown', 'next_possible_at' => 1_765_003_601]], [$response->getStatus(), $response->getData()]);
    }

    public function testALearnerCannotRemind(): void {
        $this->reminders->method('remindManually')->willThrowException(new ForbiddenException('x'));
        $this->assertSame(403, $this->controller('lea')->remind(42)->getStatus());
    }

    /** A report as NoticeReportService::build() returns it: one person, one document. */
    private static function report(): array {
        return [
            'documents' => [['document_id' => 7, 'title' => 'Hausordnung', 'version_no' => 2, 'content_sha256_short' => 'bbbbbbbbbbbb', 'counts' => []]],
            'rows' => [[
                'member_ref' => 'r1', 'display_name' => 'Lea Muster', 'via' => ['direct' => true, 'groups' => []],
                'assigned_at' => 1_772_000_000, 'left_at' => null, 'left_reason' => null, 'last_reminded_at' => null,
                'documents' => [['document_id' => 7, 'status' => 'on_time', 'due_at' => 1_772_900_000, 'confirmed_at' => 1_772_100_000, 'confirmed_version_no' => 2, 'days_late' => null]],
            ]],
            'groups' => [],
            'timezone' => 'Europe/Berlin',
        ];
    }

    public function testTheCsvIsTheReportWithItsFiltersAsADownload(): void {
        $this->reports->expects($this->once())->method('build')->with(42, 'owner', 'late', 7)->willReturn(self::report());
        $this->audit->expects($this->once())->method('logEvent')
            ->with('notice.report.exported', 'owner', ['course_id' => 42, 'format' => 'csv', 'rows' => 1]);
        $response = $this->controller()->exportReportCsv(42, 'late', 7);

        $this->assertInstanceOf(DataDownloadResponse::class, $response);
        $this->assertSame(200, $response->getStatus());
        $body = $response->render();
        $this->assertStringStartsWith(CsvExportL10n::BOM, $body);
        $lines = explode("\n", substr($body, strlen(CsvExportL10n::BOM)));
        $this->assertCount(2, $lines, 'the header and one line');
        $this->assertStringStartsWith('"Lea Muster",', $lines[1]);
        $headers = $response->getHeaders();
        $this->assertSame(CsvExportL10n::CONTENT_TYPE, $headers['Content-Type']);
        $this->assertStringContainsString('learning-notice-42-20270101.csv', $headers['Content-Disposition'], 'the day in the notice\'s timezone');
    }

    public function testTheCsvWithoutFiltersAsksForEverything(): void {
        $this->reports->expects($this->once())->method('build')->with(42, 'owner', null, null)->willReturn(self::report());
        $this->assertSame(200, $this->controller()->exportReportCsv(42)->getStatus());
    }

    public function testNoCsvWithoutASessionAndNoExportIsLogged(): void {
        $this->reports->expects($this->never())->method('build');
        $this->audit->expects($this->never())->method('logEvent');
        $response = $this->controller(null)->exportReportCsv(42);
        $this->assertSame([401, ['error' => 'not_authenticated']], [$response->getStatus(), $response->getData()]);
    }

    public function testALearnerGetsNoCsvAndNoExportIsLogged(): void {
        $this->reports->method('build')->willThrowException(new ForbiddenException('No permission'));
        $this->audit->expects($this->never())->method('logEvent');
        $response = $this->controller('lea')->exportReportCsv(42);
        $this->assertSame([403, ['error' => 'forbidden']], [$response->getStatus(), $response->getData()]);
    }

    public function testAWrongFilterOrAnUnknownCourseIsNoCsv(): void {
        $failures = [new NoticeException('invalid_status'), new DoesNotExistException('x'), new \RuntimeException('secret detail')];
        $this->reports->method('build')->willReturnCallback(static function () use (&$failures): array {
            throw array_shift($failures);
        });
        $this->audit->expects($this->never())->method('logEvent');
        foreach ([[400, 'invalid_status'], [404, 'not_found'], [500, 'internal_error']] as [$status, $code]) {
            $response = $this->controller()->exportReportCsv(42, 'everything');
            $this->assertSame([$status, ['error' => $code]], [$response->getStatus(), $response->getData()]);
        }
    }

    public function testThePdfIsTheReportWithItsFiltersAsADownload(): void {
        $this->reports->expects($this->once())->method('build')->with(42, 'owner', 'late', 7)->willReturn(self::report());
        $this->pdf->method('isAvailable')->willReturn(true);
        $this->pdf->expects($this->once())->method('export')
            ->with(42, 'owner', self::report(), 'late', 7, 1_798_759_800)
            ->willReturn(['pdf' => "%PDF-1.7\n%%EOF", 'rows' => 1, 'csv_sha256' => str_repeat('a', 64)]);
        $this->audit->expects($this->once())->method('logEvent')
            ->with('notice.report.exported', 'owner', ['course_id' => 42, 'format' => 'pdf', 'rows' => 1]);
        $response = $this->controller()->exportReportPdf(42, 'late', 7);

        $this->assertInstanceOf(DataDownloadResponse::class, $response);
        $this->assertSame(200, $response->getStatus());
        $this->assertSame("%PDF-1.7\n%%EOF", $response->render());
        $headers = $response->getHeaders();
        $this->assertSame('application/pdf', $headers['Content-Type']);
        $this->assertStringContainsString('attachment', $headers['Content-Disposition']);
        $this->assertStringContainsString('learning-notice-42-20270101.pdf', $headers['Content-Disposition'], 'the day in the notice\'s timezone');
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame('no-store', $headers['Cache-Control']);
    }

    public function testWithoutTheLibraryThePdfIs503AndNothingIsLogged(): void {
        $this->reports->expects($this->once())->method('build')->willReturn(self::report());
        $this->pdf->method('isAvailable')->willReturn(false);
        $this->pdf->expects($this->never())->method('export');
        $this->audit->expects($this->never())->method('logEvent');
        $response = $this->controller()->exportReportPdf(42);
        $this->assertSame([503, ['error' => 'pdf_unavailable']], [$response->getStatus(), $response->getData()]);
    }

    public function testTooManyLinesAre413WithTheLimitAndNothingIsLogged(): void {
        $this->reports->method('build')->willReturn(self::report());
        $this->pdf->method('isAvailable')->willReturn(true);
        $this->pdf->method('export')->willThrowException(new NoticeException('too_many_rows', 413, ['max_rows' => 20000, 'rows' => 20001]));
        $this->audit->expects($this->never())->method('logEvent');
        $response = $this->controller()->exportReportPdf(42);
        $this->assertSame([413, ['error' => 'too_many_rows', 'max_rows' => 20000, 'rows' => 20001]], [$response->getStatus(), $response->getData()]);
    }

    /**
     * The PDF answers exactly like the CSV for everybody who may not have it — with and without the
     * library, so a learner never learns from a 503 that the notice exists.
     */
    public function testThePdfHasTheSameAccessAsTheCsv(): void {
        $cases = [
            'no session' => [null, null],
            'learner' => ['lea', new ForbiddenException('No permission')],
            'wrong filter' => ['owner', new NoticeException('invalid_status')],
            'unknown course' => ['owner', new DoesNotExistException('x')],
            'a normal course' => ['owner', new NoticeException('not_a_notice', 404)],
            'failure' => ['owner', new \RuntimeException('secret detail')],
        ];
        foreach ([false, true] as $available) {
            foreach ($cases as $name => [$uid, $failure]) {
                $this->setUp();
                $this->pdf->method('isAvailable')->willReturn($available);
                $this->pdf->expects($this->never())->method('export');
                $this->audit->expects($this->never())->method('logEvent');
                if ($failure !== null) {
                    $this->reports->method('build')->willThrowException($failure);
                }
                $csv = $this->controller($uid)->exportReportCsv(42, 'x');
                $pdf = $this->controller($uid)->exportReportPdf(42, 'x');
                $this->assertNotSame(200, $csv->getStatus(), $name);
                $this->assertSame([$csv->getStatus(), $csv->getData()], [$pdf->getStatus(), $pdf->getData()], $name . ($available ? ' (library there)' : ' (no library)'));
            }
        }
    }

    public function testThePdfAndTheCsvRoutesAreRateLimitedAlike(): void {
        $limit = static function (string $method): array {
            $attributes = (new \ReflectionMethod(NoticeController::class, $method))->getAttributes();
            return array_map(static fn (\ReflectionAttribute $a): array => [$a->getName(), $a->getArguments()], $attributes);
        };
        $this->assertSame($limit('exportReportCsv'), $limit('exportReportPdf'));
    }
}
