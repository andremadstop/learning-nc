<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Db\Course;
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
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\ReportPerson;
use OCA\Learning\Service\RequiredDocumentService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Who has confirmed what, and by when: the one source of the instructors' report (and of the
 * later CSV, PDF and reminders) and of the learner's own view of a notice.
 *
 * Whether a confirmation counts comes from RequiredDocumentService::evaluate() with the inputs of
 * the exam gate (the newest confirmation by DocConfirmMapper::latestByUsers(), the document's
 * confirm_after, the version of the file now) — there is no second rule. NoticeStatus puts that
 * next to the frozen due date of the person's current round. A file that cannot be read now
 * is a marker, never a state; a missing table gives an empty report and a log entry, not an error.
 *
 * @phpstan-type Doc array{document_id: int, content_id: int|null, title: string, version: NoticeVersion, versions: list<NoticeVersion>, file: array{version: string, mtime: int}|null, judge_file: array{version: string, mtime: int}|null, valid_from: int, video: CourseVideo|null}
 */
class NoticeReportService {
    /** Allowed values of the status filter. */
    public const FILTERS = [NoticeStatus::ON_TIME, NoticeStatus::LATE, NoticeStatus::OPEN, NoticeStatus::OVERDUE, NoticeStatus::LEFT];

    public function __construct(
        private CourseService $courseService,
        private NoticeMapper $noticeMapper,
        private NoticeAssignmentMapper $assignmentMapper,
        private NoticeDueMapper $dueMapper,
        private NoticeVersionMapper $versionMapper,
        private NoticeDueService $dues,
        private CourseVideoMapper $videoMapper,
        private CourseDocumentMapper $documentMapper,
        private DocConfirmMapper $confirmMapper,
        private DocumentService $documentService,
        private RequiredDocumentService $requiredDocuments,
        private IUserManager $userManager,
        private ITimeFactory $timeFactory,
        private LoggerInterface $logger,
        private NoticeAssignmentService $assignments,
        private ?NoticeReminderMapper $reminderMapper = null,
        private ?IAppConfig $appConfig = null,
    ) {
    }

    /**
     * The report of a notice for its instructors: per document the current version and the
     * counts, per person (open and closed periods) the state of every document.
     *
     * @param string|null $status only people with a document in this state (FILTERS; 'left' = people who left)
     * @param int|null $documentId only this document
     * remind: for the instructors' reminder button, independent of the filters: how many people
     * a manual reminder would reach now (remindTargets(): assigned now, something open or
     * overdue, account enabled; 0 for an archived notice, which reminds nobody), when the next
     * manual reminder is possible (null = now) and whether the notice is archived.
     *
     * @return array{documents: list<array<string, mixed>>, rows: list<array<string, mixed>>, groups?: list<array{group_id: mixed, display_name: mixed}>, sync_error: string|null, timezone: string, published: bool, remind: array{open: int, next_possible_at: int|null, archived: bool}}
     * @throws NoticeException invalid_status (400), not_a_notice (404)
     */
    public function build(int $courseId, string $actor, ?string $status = null, ?int $documentId = null): array {
        $course = $this->courseService->assertInstructorOfCourse($courseId, $actor);
        if (!NoticePolicy::isNotice($course)) {
            throw new NoticeException('not_a_notice', 404);
        }
        if ($status !== null && !in_array($status, self::FILTERS, true)) {
            throw new NoticeException('invalid_status');
        }
        $empty = ['documents' => [], 'rows' => [], 'sync_error' => null, 'timezone' => NoticeDeadline::FALLBACK_TIMEZONE, 'published' => false, 'remind' => ['open' => 0, 'next_possible_at' => null, 'archived' => false]];
        try {
            $notice = $this->noticeOf($courseId);
            $empty = [
                'documents' => [],
                'rows' => [],
                'sync_error' => $notice->getSyncError(),
                'timezone' => (string)$notice->getTimezone(),
                'published' => $notice->getPublishedAt() !== null,
                'remind' => ['open' => 0, 'next_possible_at' => $this->nextManualRemind($notice), 'archived' => false],
            ];
            $docs = $this->documents($courseId, $course);
            $assignments = $this->assignmentMapper->findByCourse($courseId);
            $states = $this->states($courseId, $notice, $docs, $assignments);
        } catch (\OCP\DB\Exception $e) {
            $this->logger->error('Notice report could not be read: {msg}', ['app' => 'learning', 'msg' => $e->getMessage(), 'course_id' => $courseId]);
            return $empty;
        }
        // the reminder button counts everyone a reminder would reach now, whatever the filters
        // show: the recipients' own rule (remindTargets()), nobody for an archived notice
        if ($course->getStatus() === 'archived') {
            $empty['remind']['archived'] = true;
        } else {
            try {
                $active = array_values(array_filter($assignments, static fn (NoticeAssignment $a): bool => $a->getLeftAt() === null));
                $empty['remind']['open'] = count($this->remindTargets($courseId, $active)['recipients']);
            } catch (\Throwable $e) {
                $this->logger->warning('Notice report: who a reminder would reach could not be read: {msg}', ['app' => 'learning', 'msg' => $e->getMessage(), 'course_id' => $courseId]);
            }
        }
        if ($documentId !== null) {
            $docs = array_values(array_filter($docs, static fn (array $d): bool => $d['document_id'] === $documentId));
        }
        $lastReminded = [];
        try {
            $lastReminded = $this->reminderMapper?->lastDeliveredByUser($courseId) ?? [];
        } catch (\Throwable $e) {
            $this->logger->warning('Notice report: the reminders could not be read: {msg}', ['app' => 'learning', 'msg' => $e->getMessage(), 'course_id' => $courseId]);
        }

        $documents = [];
        foreach ($docs as $doc) {
            $counts = ['assigned' => 0, NoticeStatus::ON_TIME => 0, NoticeStatus::LATE => 0, NoticeStatus::OPEN => 0, NoticeStatus::OVERDUE => 0, NoticeStatus::LEFT => 0];
            foreach ($assignments as $assignment) {
                $cell = $states[(string)$assignment->getUserId()][$doc['document_id']] ?? null;
                if ($assignment->getLeftAt() !== null) {
                    $counts[NoticeStatus::LEFT]++;
                    continue;
                }
                $counts['assigned']++;
                if ($cell !== null && $cell['status'] !== null) {
                    $counts[$cell['status']]++;
                }
            }
            $documents[] = [
                'document_id' => $doc['document_id'],
                'content_id' => $doc['content_id'],
                'title' => $doc['title'],
                'version_no' => (int)$doc['version']->getVersionNo(),
                'version_published_at' => (int)$doc['version']->getPublishedAt(),
                'content_sha256_short' => substr((string)$doc['version']->getContentSha256(), 0, 12),
                'unavailable' => $doc['file'] === null,
                'counts' => $counts,
            ];
        }

        // through which linked groups each person is assigned now (read live; best effort)
        $groups = [];
        $byUser = [];
        try {
            [$groups, $byUser] = $this->assignments->linkedGroups($courseId);
        } catch (\Throwable $e) {
            $this->logger->warning('Notice report: the linked groups could not be read: {msg}', ['app' => 'learning', 'msg' => $e->getMessage(), 'course_id' => $courseId]);
        }

        $rows = [];
        foreach ($assignments as $assignment) {
            $uid = (string)$assignment->getUserId();
            $cells = [];
            foreach ($docs as $doc) {
                $cells[] = $states[$uid][$doc['document_id']];
            }
            $left = $assignment->getLeftAt() !== null;
            $overall = NoticeStatus::overall(array_column($cells, 'status'));
            if ($status === NoticeStatus::LEFT && !$left) {
                continue;
            }
            if ($status !== null && $status !== NoticeStatus::LEFT && ($left || !in_array($status, array_column($cells, 'status'), true))) {
                continue;
            }
            $rows[] = [
                'member_ref' => ReportPerson::memberRef($uid),
                'display_name' => ReportPerson::safeDisplayName($assignment->getDisplayName() ?? $this->userManager->get($uid)?->getDisplayName(), $uid),
                'via' => ['direct' => $assignment->getDirect() === true, 'groups' => $left ? [] : ($byUser[$uid] ?? [])],
                'first_assigned_at' => $assignment->getFirstAssignedAt(),
                'assigned_at' => $assignment->getAssignedAt(),
                'left_at' => $assignment->getLeftAt(),
                'left_reason' => $assignment->getLeftReason(),
                'overall' => $overall,
                'last_reminded_at' => $lastReminded[$uid] ?? null,
                'documents' => $cells,
            ];
        }
        return ['documents' => $documents, 'rows' => $rows, 'groups' => array_map(
            static fn (array $g): array => ['group_id' => $g['group_id'], 'display_name' => $g['display_name']],
            $groups,
        )] + $empty;
    }

    /**
     * The notice as a person assigned to it sees it: its text, and per document the current
     * version, the due date and the state. 404 for a draft, a normal course, an instructor and
     * anybody not assigned now (also someone who left), so a draft stays invisible.
     *
     * @return array<string, mixed>
     * @throws NoticeException not_found (404)
     */
    public function forLearner(int $courseId, string $uid): array {
        try {
            $course = $this->courseService->assertEnrolledInCourse($courseId, $uid);
        } catch (DoesNotExistException|ForbiddenException $e) {
            throw new NoticeException('not_found', 404);
        }
        if (!NoticePolicy::isNotice($course)) {
            throw new NoticeException('not_found', 404);
        }
        try {
            $notice = $this->noticeMapper->findByCourse($courseId);
            $assignment = $this->assignmentMapper->findByCourseAndUser($courseId, $uid);
        } catch (DoesNotExistException $e) {
            throw new NoticeException('not_found', 404);
        }
        if ($notice->getPublishedAt() === null || $assignment->getLeftAt() !== null) {
            throw new NoticeException('not_found', 404);
        }

        $docs = $this->documents($courseId, $course);
        $states = $this->states($courseId, $notice, $docs, [$assignment])[$uid] ?? [];
        $videos = array_values(array_filter(array_map(static fn (array $d): ?CourseVideo => $d['video'], $docs)));
        $opened = $this->requiredDocuments->openedForUser($course, $videos, $uid);

        $documents = [];
        foreach ($docs as $doc) {
            $cell = $states[$doc['document_id']];
            $version = $doc['version'];
            $documents[] = [
                'document_id' => $doc['document_id'],
                'content_id' => $doc['content_id'],
                'title' => $doc['title'],
                'version_no' => (int)$version->getVersionNo(),
                'version_published_at' => (int)$version->getPublishedAt(),
                'change_note' => $version->getChangeNote(),
                'status' => $cell['status'],
                'due_at' => $cell['due_at'],
                'confirmed_at' => $cell['confirmed_at'],
                'days_late' => $cell['days_late'],
                'opened' => $doc['content_id'] !== null && ($opened[$doc['content_id']] ?? false) === true,
                'unavailable' => $cell['unavailable'],
            ];
        }
        return [
            'course_id' => $courseId,
            'body_md' => $notice->getBodyMd(),
            'timezone' => (string)$notice->getTimezone(),
            'published_at' => $notice->getPublishedAt(),
            'assigned_at' => $assignment->getAssignedAt(),
            'overall' => NoticeStatus::overall(array_column($documents, 'status')),
            'due_at' => self::nextDue($documents),
            'documents' => $documents,
        ];
    }

    /**
     * The chip of each notice on the learner's course list: 'overdue', 'open' or 'confirmed', the
     * next due date of what is still open and the notice's timezone (the date is shown in it).
     * Courses the person is not assigned to now (or drafts) are left out; a course that cannot be
     * read is left out and logged.
     *
     * Same states as forLearner() (states() and NoticeStatus), but cheaper, because it runs on
     * every load of the course list: the open periods of the person come from one query for all
     * courses, the caller has already checked the access rows, and no file is read — neither the
     * current file of a document nor the opens. Without the file, evaluate() checks a
     * confirmation by time alone (confirm_after, which every new version moves); only an edit of
     * the file outside the app is not seen here, the notice itself still shows it.
     *
     * @param list<int> $courseIds notice courses the person is a learner of
     * @return array<int, array{notice_state: string, next_due_at: int|null, timezone: string}>
     */
    public function learnerSummaries(string $uid, array $courseIds): array {
        $wanted = [];
        foreach ($courseIds as $courseId) {
            $wanted[(int)$courseId] = true;
        }
        if ($wanted === []) {
            return [];
        }
        $open = [];
        try {
            foreach ($this->assignmentMapper->findActiveByUser($uid) as $assignment) {
                $courseId = (int)$assignment->getCourseId();
                if (isset($wanted[$courseId])) {
                    $open[$courseId] = $assignment;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Notice states for the course list failed: {msg}', ['app' => 'learning', 'msg' => $e->getMessage()]);
            return [];
        }
        $out = [];
        foreach (array_keys($wanted) as $courseId) {
            $assignment = $open[$courseId] ?? null;
            if ($assignment === null) {
                continue;
            }
            try {
                $notice = $this->noticeMapper->findByCourse($courseId);
                if ($notice->getPublishedAt() === null) {
                    continue;
                }
                $docs = $this->documents($courseId, null);
                $cells = array_values($this->states($courseId, $notice, $docs, [$assignment])[$uid] ?? []);
            } catch (DoesNotExistException $e) {
                continue;
            } catch (\Throwable $e) {
                $this->logger->warning('Notice state for the course list failed: {msg}', ['app' => 'learning', 'msg' => $e->getMessage(), 'course_id' => $courseId]);
                continue;
            }
            $overall = NoticeStatus::overall(array_column($cells, 'status'));
            $out[$courseId] = [
                'notice_state' => in_array($overall, [NoticeStatus::OVERDUE, NoticeStatus::OPEN], true) ? $overall : 'confirmed',
                'next_due_at' => self::nextDue($cells),
                'timezone' => (string)$notice->getTimezone(),
            ];
        }
        return $out;
    }

    /**
     * What each of $assignments still has to confirm in a published notice, for its bells
     * (NoticeNotificationQueue): the earliest due date of what is open or overdue and the
     * documents that are. Someone with nothing open is left out. The same states as
     * learnerSummaries() (no file read), for all of them at once.
     *
     * @param list<NoticeAssignment> $assignments open periods of the notice
     * @return array<string, array{due_at: int, document_ids: list<int>}> uid => what is open
     */
    public function openDues(int $courseId, array $assignments): array {
        if ($assignments === []) {
            return [];
        }
        try {
            $notice = $this->noticeMapper->findByCourse($courseId);
        } catch (DoesNotExistException $e) {
            return [];
        }
        if ($notice->getPublishedAt() === null) {
            return [];
        }
        $out = [];
        foreach ($this->states($courseId, $notice, $this->documents($courseId, null), $assignments) as $uid => $cells) {
            $cells = array_values($cells);
            $due = self::nextDue($cells);
            if ($due === null) {
                continue;
            }
            $open = array_filter($cells, static fn (array $cell): bool => in_array($cell['status'], [NoticeStatus::OPEN, NoticeStatus::OVERDUE], true));
            $out[(string)$uid] = ['due_at' => $due, 'document_ids' => array_values(array_map(static fn (array $cell): int => (int)$cell['document_id'], $open))];
        }
        return $out;
    }

    /**
     * Whom a manual reminder reaches now, and why the others are left out: the one rule for the
     * remind button's count (build()) and for the reminder itself
     * (NoticeReminderService::remindManually()), so the number the instructor confirms is the
     * number reminded. Recipients have something open or overdue (openDues(), no file read) and
     * an enabled account.
     *
     * @param list<NoticeAssignment> $active open periods of the notice
     * @return array{recipients: array<string, array{due_at: int, document_ids: list<int>}>, skipped_confirmed: int, skipped_disabled: int}
     */
    public function remindTargets(int $courseId, array $active): array {
        $open = $this->openDues($courseId, $active);
        $recipients = [];
        $skippedConfirmed = 0;
        $skippedDisabled = 0;
        foreach ($active as $assignment) {
            $uid = (string)$assignment->getUserId();
            if (!isset($open[$uid])) {
                $skippedConfirmed++;
            } elseif ($this->userManager->get($uid)?->isEnabled() !== true) {
                $skippedDisabled++;
            } else {
                $recipients[$uid] = $open[$uid];
            }
        }
        return ['recipients' => $recipients, 'skipped_confirmed' => $skippedConfirmed, 'skipped_disabled' => $skippedDisabled];
    }

    /**
     * The earliest due date of what is still open or overdue.
     *
     * @param list<array<string, mixed>> $cells
     */
    private static function nextDue(array $cells): ?int {
        $next = null;
        foreach ($cells as $cell) {
            if (in_array($cell['status'], [NoticeStatus::OPEN, NoticeStatus::OVERDUE], true) && $cell['due_at'] !== null) {
                $next = $next === null ? (int)$cell['due_at'] : min($next, (int)$cell['due_at']);
            }
        }
        return $next;
    }

    /**
     * The documents of the notice with their current version, every version (for the label by
     * time), the file as it is now (null = cannot be read: the 'unavailable' marker) and the
     * moment from which confirmations count.
     *
     * @param Course|null $readFilesOf the course whose files are read; null = read none (the file
     *        stays null, see learnerSummaries(), which shows no marker)
     * @return list<Doc>
     */
    private function documents(int $courseId, ?Course $readFilesOf): array {
        $current = $this->dues->currentVersions($courseId);
        if ($current === []) {
            return [];
        }
        $allVersions = [];
        foreach ($this->versionMapper->findByCourse($courseId) as $version) {
            $allVersions[(int)$version->getDocumentId()][] = $version;
        }
        $names = [];
        foreach ($this->documentMapper->findByCourseId($courseId) as $doc) {
            $names[(int)$doc->getId()] = (string)$doc->getFileName();
        }
        $videos = $this->videoMapper->findDocumentRowsByCourse($courseId);
        $confirmAfter = $this->documentMapper->confirmAfterByIds($courseId, array_keys($current));
        ksort($current);
        $docs = [];
        foreach ($current as $documentId => $version) {
            $video = $videos[$documentId] ?? null;
            $file = $readFilesOf !== null ? $this->documentService->currentFileInfo($readFilesOf, (int)$documentId) : null;
            $docs[] = [
                'document_id' => (int)$documentId,
                'content_id' => $video !== null ? (int)$video->getId() : null,
                'title' => $video !== null && $video->getTitle() !== null && $video->getTitle() !== '' ? (string)$video->getTitle() : ($names[$documentId] ?? ''),
                'version' => $version,
                'versions' => $allVersions[$documentId] ?? [$version],
                'file' => $file,
                'judge_file' => $file !== null && !$this->isLatestVersion($courseId, (int)$documentId, $version, $file) ? $file : null,
                'valid_from' => self::noticeValidFrom($confirmAfter[$documentId] ?? null),
                'video' => $video,
            ];
        }
        return $docs;
    }

    /**
     * A notice judges a confirmation by its registered versions: every change of the bytes becomes
     * a version (an upload, or the sync for a change in Files), and each moves confirm_after.
     * A confirmation in the very second confirm_after was set may have come before it and does
     * not count (Codex review): at worst the person confirms once more.
     */
    public static function noticeValidFrom(?int $confirmAfter): int {
        return RequiredDocumentService::validFrom($confirmAfter === null ? null : $confirmAfter + 1, null);
    }

    /**
     * Whether the file in Files now is the latest registered version: its file version is the
     * version's own, or the sync verified the same bytes under it (notice_seen_version). Then the
     * file token says nothing more and the confirmation is judged by time alone, as the chip and
     * the bells judge it; otherwise (a change the sync has not registered yet) the token decides.
     *
     * @param array{version: string, mtime: int} $file
     */
    private function isLatestVersion(int $courseId, int $documentId, NoticeVersion $latest, array $file): bool {
        if ($latest->getDocVersion() !== null && hash_equals((string)$latest->getDocVersion(), $file['version'])) {
            return true;
        }
        $seen = $this->documentMapper->noticeSeenVersion($courseId, $documentId);
        return $seen !== null && hash_equals($seen, NoticeDocumentService::seenMarker((string)$latest->getContentSha256(), $file['version']));
    }

    /**
     * The state of every person (of $assignments) for every document.
     *
     * @param list<Doc> $docs
     * @param list<NoticeAssignment> $assignments
     * @return array<string, array<int, array<string, mixed>>> uid => document id => cell
     */
    private function states(int $courseId, Notice $notice, array $docs, array $assignments): array {
        if ($docs === [] || $assignments === []) {
            return [];
        }
        $uids = array_map(static fn (NoticeAssignment $a): string => (string)$a->getUserId(), $assignments);
        $documentOf = [];
        foreach ($docs as $doc) {
            if ($doc['content_id'] !== null) {
                $documentOf[$doc['content_id']] = $doc['document_id'];
            }
        }
        $latest = $this->confirmMapper->latestByUsers($courseId, $uids, $documentOf);
        /** @var array<string, array<int, list<NoticeDue>>> $dues */
        $dues = [];
        foreach ($this->dueMapper->findByCourseAndUsers($courseId, $uids) as $due) {
            $dues[(string)$due->getUserId()][(int)$due->getDocumentId()][] = $due;
        }
        $published = $notice->getPublishedAt() !== null;
        $now = $this->timeFactory->getTime();

        $states = [];
        foreach ($assignments as $assignment) {
            $uid = (string)$assignment->getUserId();
            foreach ($docs as $doc) {
                $documentId = $doc['document_id'];
                $confirmation = $doc['content_id'] !== null ? ($latest[$uid][$doc['content_id']] ?? null) : null;
                $currentNo = (int)$doc['version']->getVersionNo();
                $round = NoticeDueService::currentRound($dues[$uid][$documentId] ?? [], $assignment, $currentNo);
                if ($round !== null && (int)$round->getVersionNo() < $currentNo) {
                    // someone who left before the current version: the version they had to confirm
                    $confirmedNo = NoticeStatus::versionAt($doc['versions'], $confirmation['confirmed_at'] ?? null);
                    $state = [
                        'confirmed' => $confirmedNo !== null && $confirmedNo >= (int)$round->getVersionNo(),
                        'confirmed_at' => $confirmation['confirmed_at'] ?? null,
                    ];
                } else {
                    $state = RequiredDocumentService::evaluate($confirmation, $doc['valid_from'], $doc['judge_file'], false);
                }
                $cell = NoticeStatus::compute($round, $state, $assignment, $now, $doc['file'] === null);
                if (!$published) {
                    $cell['status'] = null; // a draft has no state yet
                }
                $states[$uid][$documentId] = [
                    'document_id' => $documentId,
                    'status' => $cell['status'],
                    'due_at' => $cell['due_at'],
                    'confirmed_at' => $cell['confirmed_at'],
                    'confirmed_version_no' => NoticeStatus::versionAt($doc['versions'], $cell['confirmed_at']),
                    'last_confirmed_version_no' => NoticeStatus::versionAt($doc['versions'], $confirmation['confirmed_at'] ?? null),
                    'days_late' => $cell['days_late'],
                    'unavailable' => $cell['unavailable'],
                ];
            }
        }
        return $states;
    }

    /** When the next manual reminder is possible (null = now, or the cooldown cannot be read). */
    private function nextManualRemind(Notice $notice): ?int {
        if ($this->appConfig === null) {
            return null;
        }
        return NoticeReminderService::nextPossibleAt($notice->getLastManualRemindAt(), NoticeReminderService::cooldownSeconds($this->appConfig), $this->timeFactory->getTime());
    }

    private function noticeOf(int $courseId): Notice {
        try {
            return $this->noticeMapper->findByCourse($courseId);
        } catch (DoesNotExistException $e) {
            throw new NoticeException('not_a_notice', 404);
        }
    }
}
