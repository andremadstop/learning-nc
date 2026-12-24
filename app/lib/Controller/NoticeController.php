<?php
declare(strict_types=1);

namespace OCA\Learning\Controller;

use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\CsvExportL10n;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticeReminderService;
use OCA\Learning\Service\Notice\NoticeReportCsv;
use OCA\Learning\Service\Notice\NoticeReportPdf;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCA\Learning\Service\Notice\NoticeService;
use OCA\Learning\Service\Notice\NoticeSyncService;
use OCA\Learning\Service\Notice\NoticeUpload;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Course type "notice": the instructors' side of a notice — its text, deadline and reminder
 * days, publishing, and its documents with their versions.
 *
 * Every route but me() answers for the instructors of the course only (owner or co-instructor):
 * 401 without a session, 404 for an unknown course or a normal course, 403 for anybody else.
 * me() is the learner's view: 404 for anybody not assigned to the published notice now. Errors
 * carry a stable code ({error: code}), never a translated text. Opening and confirming a
 * document use the existing routes (document#download, videoProgress#documentRead).
 */
#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
class NoticeController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private ?string $userId,
        private NoticeService $notices,
        private NoticeDocumentService $documents,
        private LoggerInterface $logger,
        private NoticeAssignmentService $assignments,
        private NoticeReportService $reports,
        private NoticeSyncService $sync,
        private NoticeReminderService $reminders,
        private AuditService $audit,
        private ITimeFactory $timeFactory,
        private NoticeReportPdf $pdf,
        private ?IL10N $l10n = null,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * The notice as its instructors edit it: text, deadline and reminder days, state, the
     * documents with their current version, the number of people assigned.
     *
     * @param int $courseId the notice course
     * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 200: the manager view, with pdf_available (the server can write the report as PDF)
     */
    #[NoAdminRequired]
    public function show(int $courseId): DataResponse {
        return $this->run(fn (string $uid): array => $this->notices->managerView($courseId, $uid) + ['pdf_available' => $this->pdf->isAvailable()], 'show');
    }

    /**
     * Changes the text (Markdown, at most 20000 characters; empty = none), the deadline in days
     * (1..365; applies to rounds that start afterwards) and the reminder days before the due day
     * (0..60 each, comma-separated or a list; empty = the default). Only the keys sent change.
     *
     * @param int $courseId the notice course
     * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 200: the manager view afterwards
     * 400: body_too_long, invalid_body, invalid_deadline, invalid_reminder_offsets
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function update(int $courseId): DataResponse {
        $params = $this->request->getParams();
        // A key that is absent stays as it is; a key sent as null clears it (body_md, reminder_offsets).
        $changes = [];
        if (array_key_exists('body_md', $params)) {
            $changes['body_md'] = $params['body_md'];
        }
        if (array_key_exists('deadline_days', $params)) {
            $changes['deadline_days'] = $params['deadline_days'];
        }
        if (array_key_exists('reminder_offsets', $params)) {
            $changes['reminder_offsets'] = $params['reminder_offsets'];
        }
        return $this->run(fn (string $uid): array => $this->notices->update($courseId, $uid, $changes), 'update');
    }

    /**
     * Publishes the draft notice. It needs at least one document.
     *
     * @param int $courseId the notice course
     * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 200: the manager view afterwards
     * 400: no_document
     * 409: already_published
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function publish(int $courseId): DataResponse {
        return $this->run(fn (string $uid): array => $this->notices->publish($courseId, $uid), 'publish');
    }

    /**
     * Uploads a new document (multipart: `file`, PDF or Markdown; `title` optional). It becomes
     * version 1 and is required for everyone assigned. A file of the same name is refused: use
     * a new version of that document instead.
     *
     * @param int $courseId the notice course
     * @param string $title the title shown to learners; empty = the file name
     * @return DataResponse<Http::STATUS_CREATED, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_REQUEST_ENTITY_TOO_LARGE|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 201: the document with its first version
     * 400: no_file, upload_failed, invalid_name, invalid_type, invalid_pdf, empty_file, title_too_long
     * 409: exists_use_new_version, busy (another change of this notice is running)
     * 413: too_large (with max_mb)
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function uploadDocument(int $courseId, string $title = ''): DataResponse {
        return $this->run(function (string $uid) use ($courseId, $title): array {
            $upload = $this->uploadedFile();
            if ($upload === null) {
                throw new NoticeException('no_file');
            }
            return $this->documents->upload($courseId, $uid, $upload, $title !== '' ? $title : null);
        }, 'uploadDocument', Http::STATUS_CREATED);
    }

    /**
     * A new version of a document. reason=new_file (default) with a multipart `file` of the same
     * type replaces the content; reason=reconfirm keeps the content and asks everyone to confirm
     * again. `note` (optional, at most 2000 characters) says what changed. Earlier confirmations
     * of the document stop counting either way.
     *
     * @param int $courseId the notice course
     * @param int $documentId the document of the notice
     * @param string $note what changed (optional, at most 2000 characters)
     * @param string $reason new_file (default) or reconfirm
     * @return DataResponse<Http::STATUS_CREATED, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_REQUEST_ENTITY_TOO_LARGE|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 201: the document with its new version
     * 400: invalid_reason, note_too_long, no_file, upload_failed, type_mismatch, invalid_pdf, empty_file
     * 404: not_found (also a document of another course)
     * 409: identical (same bytes as the current version: offer reason=reconfirm), files_edit_registered (the document was edited in Files: nothing uploaded, the edit is now version_no; send again to replace it), file_changed (reconfirm while the file holds other bytes than the latest version), file_missing, version_conflict, busy
     * 413: too_large (with max_mb)
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function publishVersion(int $courseId, int $documentId, string $note = '', string $reason = NoticeDocumentService::REASON_NEW_FILE): DataResponse {
        return $this->run(function (string $uid) use ($courseId, $documentId, $note, $reason): array {
            $reason = $reason !== '' ? $reason : NoticeDocumentService::REASON_NEW_FILE;
            $upload = $reason === NoticeDocumentService::REASON_NEW_FILE ? $this->uploadedFile() : null;
            return $this->documents->publishVersion($courseId, $documentId, $uid, $upload, $note !== '' ? $note : null, $reason);
        }, 'publishVersion', Http::STATUS_CREATED);
    }

    /**
     * The version history of a document, newest first.
     *
     * @param int $courseId the notice course
     * @param int $documentId the document of the notice
     * @return DataResponse<Http::STATUS_OK, list<array<string, mixed>>, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 200: the versions
     */
    #[NoAdminRequired]
    public function versions(int $courseId, int $documentId): DataResponse {
        return $this->run(fn (string $uid): array => $this->documents->listVersions($courseId, $documentId, $uid), 'versions');
    }

    /**
     * The notice as the person assigned to it sees it: the text, and per document the current
     * version (with what changed), the due date, the state and whether it was opened.
     *
     * @param int $courseId the notice course
     * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 200: the learner's view
     * 404: not_found (no such notice, a draft, or not assigned to it now; also for its instructors)
     */
    #[NoAdminRequired]
    public function me(int $courseId): DataResponse {
        return $this->run(fn (string $uid): array => $this->reports->forLearner($courseId, $uid), 'me');
    }

    /**
     * The people of the notice (open and closed assignment periods), how they are assigned and
     * the state of the group sync.
     *
     * @param int $courseId the notice course
     * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 200: the people
     */
    #[NoAdminRequired]
    public function assignees(int $courseId): DataResponse {
        return $this->run(fn (string $uid): array => $this->assignments->listAssignees($courseId, $uid), 'assignees');
    }

    /**
     * Assigns people directly (`userIds`, at most 200 account ids) and links groups (`groupIds`,
     * at most 20). Accounts the caller could not share with are reported as not found, groups
     * the caller may not use as unavailable; the instructors of the notice are not assigned. A
     * linked group is followed from then on: who joins it is assigned, who leaves it leaves the
     * notice. In a published notice the people get access and their due dates at once.
     *
     * @param int $courseId the notice course
     * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 200: {result: {added, already, instructors, not_found, groups_linked, groups_already, groups_unavailable, group_members_added, sync_error}, assignees: the people afterwards}
     * 400: invalid_user_ids, invalid_group_ids, too_many (with max), too_many_groups (with max)
     * 409: busy
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function addAssignees(int $courseId): DataResponse {
        $params = $this->request->getParams();
        return $this->run(function (string $uid) use ($courseId, $params): array {
            $userIds = $params['userIds'] ?? [];
            $groupIds = $params['groupIds'] ?? [];
            if (!is_array($userIds)) {
                throw new NoticeException('invalid_user_ids');
            }
            if (!is_array($groupIds)) {
                throw new NoticeException('invalid_group_ids');
            }
            $result = $this->assignments->addAssignees($courseId, array_values($userIds), $uid, array_values($groupIds));
            return ['result' => $result, 'assignees' => $this->assignments->listAssignees($courseId, $uid)];
        }, 'addAssignees');
    }

    /**
     * Unlinks a group: its members leave the notice, unless they are assigned directly or
     * through another linked group. Their opens and confirmations stay as evidence. While another
     * linked group does not answer or is too large the link stays, marked (unlink_pending in the
     * groups), and the next run that can close people removes it.
     *
     * @param int $courseId the notice course
     * @param string $groupId the linked group
     * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 200: the people afterwards
     * 404: not_found (the group is not linked)
     * 409: busy
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function unlinkGroup(int $courseId, string $groupId): DataResponse {
        return $this->run(function (string $uid) use ($courseId, $groupId): array {
            $this->assignments->unlinkGroup($courseId, $groupId, $uid);
            return $this->assignments->listAssignees($courseId, $uid);
        }, 'unlinkGroup');
    }

    /**
     * Syncs the notice now: the linked groups' members and changes made to its documents in
     * Files. The sync job does the same every 15 minutes.
     *
     * @param int $courseId the notice course
     * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 200: {result: {opened, closed, versions}, assignees: the people afterwards}
     * 409: busy, archived
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function sync(int $courseId): DataResponse {
        return $this->run(function (string $uid) use ($courseId): array {
            $result = $this->sync->syncNow($courseId, $uid);
            return ['result' => $result, 'assignees' => $this->assignments->listAssignees($courseId, $uid)];
        }, 'sync');
    }

    /**
     * Ends the direct assignment of a person (named by member_ref from the list or the report).
     * Their opens and confirmations stay as evidence.
     *
     * @param int $courseId the notice course
     * @param string $memberRef the person's handle from the list or the report
     * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 200: the people afterwards
     * 404: not_found
     * 409: assigned_via_group (with groups: the linked groups the person is in), busy
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function removeAssignee(int $courseId, string $memberRef): DataResponse {
        return $this->run(function (string $uid) use ($courseId, $memberRef): array {
            $this->assignments->removeAssignee($courseId, $memberRef, $uid);
            return $this->assignments->listAssignees($courseId, $uid);
        }, 'removeAssignee');
    }

    /**
     * The report: per document the current version and the counts (assigned, on time, late,
     * open, overdue; apart from them disabled = assigned with a disabled account, and left), per
     * person the state of every document.
     *
     * @param int $courseId the notice course
     * @param string $status only people with a document in one of these states, comma separated: on_time, late, open, overdue, disabled (assigned, account disabled), left; empty = all
     * @param int $document_id only this document; 0 = all
     * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 200: the report, with pdf_available (the server can write it as PDF) and pdf_max_rows (most lines of the PDF, 413 above)
     * 400: invalid_status
     */
    #[NoAdminRequired]
    public function report(int $courseId, string $status = '', int $document_id = 0): DataResponse {
        return $this->run(
            fn (string $uid): array => $this->reports->build($courseId, $uid, $status !== '' ? $status : null, $document_id > 0 ? $document_id : null)
                + ['pdf_available' => $this->pdf->isAvailable(), 'pdf_max_rows' => NoticeReportPdf::MAX_ROWS],
            'report',
        );
    }

    /**
     * The report as CSV (UTF-8 with BOM, in the caller's language): one line per person and
     * document, with the same filters and numbers as report(). People who left are in it with the
     * day and the reason. A download by navigation, so without a request token (CSRF-exempt);
     * read-only, the instructor gate and the rate limit stay. Each export is written to the audit
     * log (notice.report.exported, format csv).
     *
     * @param int $courseId the notice course
     * @param string $status only people with a document in one of these states, comma separated: on_time, late, open, overdue, disabled (assigned, account disabled), left; empty = all
     * @param int $document_id only this document; 0 = all
     * @return DataDownloadResponse<Http::STATUS_OK, 'text/csv; charset=utf-8', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 200: the CSV file learning-notice-<courseId>-<yyyymmdd>.csv
     * 400: invalid_status
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function exportReportCsv(int $courseId, string $status = '', int $document_id = 0): DataDownloadResponse|DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'not_authenticated'], Http::STATUS_UNAUTHORIZED);
        }
        try {
            $report = $this->reports->build($courseId, $this->userId, $status !== '' ? $status : null, $document_id > 0 ? $document_id : null);
            $csv = new NoticeReportCsv(new CsvExportL10n($this->l10n));
            $lines = $csv->lines($report);
            $fileName = NoticeReportCsv::fileName($courseId, $this->timeFactory->getTime(), (string)($report['timezone'] ?? ''));
        } catch (\Throwable $e) {
            return $this->failure($e, 'exportReportCsv');
        }
        $this->audit->logEvent(NoticeReportCsv::AUDIT_EVENT, $this->userId, ['course_id' => $courseId, 'format' => 'csv', 'rows' => count($lines) - 1]);
        return new DataDownloadResponse(CsvExportL10n::BOM . implode("\n", $lines), $fileName, CsvExportL10n::CONTENT_TYPE);
    }

    /**
     * The report as PDF (A4 landscape, in the caller's language, right to left for Arabic): per
     * document the version list, a summary bar and one line per person, with the same filters and
     * numbers as report() and the CSV. Every page's footer names the sha256 of the CSV of the same
     * moment and the head of the audit chain. Same access as the CSV (instructors of the notice;
     * CSRF-exempt download, rate limited); each export is written to the audit log
     * (notice.report.exported, format pdf).
     *
     * @param int $courseId the notice course
     * @param string $status only people with a document in one of these states, comma separated: on_time, late, open, overdue, disabled (assigned, account disabled), left; empty = all
     * @param int $document_id only this document; 0 = all
     * @return DataDownloadResponse<Http::STATUS_OK, 'application/pdf', array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_REQUEST_ENTITY_TOO_LARGE|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_SERVICE_UNAVAILABLE, array<string, mixed>, array{}>
     *
     * 200: the PDF file learning-notice-<courseId>-<yyyymmdd>.pdf
     * 400: invalid_status
     * 413: too_many_rows (with max_rows and rows): filter the report first
     * 503: pdf_unavailable: this installation has no PDF library; use the CSV
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function exportReportPdf(int $courseId, string $status = '', int $document_id = 0): DataDownloadResponse|DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'not_authenticated'], Http::STATUS_UNAUTHORIZED);
        }
        $statusFilter = $status !== '' ? $status : null;
        $documentFilter = $document_id > 0 ? $document_id : null;
        try {
            // build() first: it is the access check, so a learner hears 403 and never 503
            $report = $this->reports->build($courseId, $this->userId, $statusFilter, $documentFilter);
            if (!$this->pdf->isAvailable()) {
                return new DataResponse(['error' => 'pdf_unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
            }
            $now = $this->timeFactory->getTime();
            $export = $this->pdf->export($courseId, $this->userId, $report, $statusFilter, $documentFilter, $now);
            $fileName = NoticeReportPdf::fileName($courseId, $now, (string)($report['timezone'] ?? ''));
        } catch (\Throwable $e) {
            return $this->failure($e, 'exportReportPdf');
        }
        $this->audit->logEvent(NoticeReportCsv::AUDIT_EVENT, $this->userId, ['course_id' => $courseId, 'format' => 'pdf', 'rows' => $export['rows']]);
        $response = new DataDownloadResponse($export['pdf'], $fileName, 'application/pdf');
        $response->addHeader('X-Content-Type-Options', 'nosniff');
        $response->addHeader('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * Reminds everyone assigned now who has a document open or overdue and an enabled account:
     * a new bell and activity per person, with the notice's text as the explanation (the sender
     * adds none). Once per cooldown (default 60 minutes) per notice; nobody to remind uses no
     * cooldown.
     *
     * @param int $courseId the notice course
     * @return DataResponse<Http::STATUS_OK, array{sent: int, failed: int, skipped_confirmed: int, skipped_disabled: int, next_possible_at: int|null}, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_TOO_MANY_REQUESTS|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     *
     * 200: {sent, failed, skipped_confirmed, skipped_disabled, next_possible_at}
     * 409: not_published, archived
     * 429: cooldown (with next_possible_at, epoch seconds)
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 5, period: 3600)]
    public function remind(int $courseId): DataResponse {
        return $this->run(fn (string $uid): array => $this->reminders->remindManually($courseId, $uid), 'remind');
    }

    /**
     * The multipart `file`, or null when none was sent.
     *
     * A request above PHP's post_max_size arrives with no body at all; that is too_large, not
     * "no file", so the instructor learns the limit.
     *
     * @throws NoticeException too_large (413) above the server's upload limit, upload_failed
     */
    private function uploadedFile(): ?NoticeUpload {
        $file = $this->request->getUploadedFile('file');
        $error = is_array($file) && isset($file['error']) ? (int)$file['error'] : UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE) {
            $postMax = $this->documents->postMaxBytes();
            $length = $this->request->getHeader('Content-Length');
            if ($postMax > 0 && ctype_digit($length) && (int)$length > $postMax) {
                throw $this->tooLarge();
            }
            return null;
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw $this->tooLarge();
        }
        if ($error !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_string($file['name'] ?? null)) {
            throw new NoticeException('upload_failed');
        }
        return new NoticeUpload($file['name'], $file['tmp_name']);
    }

    private function tooLarge(): NoticeException {
        return new NoticeException('too_large', Http::STATUS_REQUEST_ENTITY_TOO_LARGE, ['max_mb' => $this->documents->uploadLimitMb()]);
    }

    /**
     * Runs an action for the logged-in user and maps the outcome to the response.
     *
     * @param callable(string): array<mixed> $action
     * @param Http::STATUS_OK|Http::STATUS_CREATED $okStatus
     */
    private function run(callable $action, string $what, int $okStatus = Http::STATUS_OK): DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'not_authenticated'], Http::STATUS_UNAUTHORIZED);
        }
        try {
            return new DataResponse($action($this->userId), $okStatus);
        } catch (\Throwable $e) {
            return $this->failure($e, $what);
        }
    }

    /** The response of a failed action: the service's code and status, 404, 403, or 500 without details. */
    private function failure(\Throwable $e, string $what): DataResponse {
        if ($e instanceof NoticeException) {
            return new DataResponse(['error' => $e->errorCode()] + $e->details(), $e->status());
        }
        if ($e instanceof DoesNotExistException) {
            return new DataResponse(['error' => 'not_found'], Http::STATUS_NOT_FOUND);
        }
        if ($e instanceof ForbiddenException) {
            return new DataResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
        }
        $this->logger->error('NoticeController::' . $what . ' failed: ' . $e->getMessage(), ['app' => 'learning']);
        return new DataResponse(['error' => 'internal_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
    }
}
