<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeDueMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\ComplianceEventTypes;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\RetentionService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Independent consistency check of one notice (occ learning:notices:verify), for an auditor
 * who wants to know whether the report can be trusted. It does not use the report code. Three
 * checks, each a FAILURE when it does not hold:
 *
 *   1. CHAIN EVENTS  every assignment period of the ledger (the current one and the earlier ones
 *                    its rounds name) has a notice.assigned event, every closed period a
 *                    notice.unassigned event, every confirmation (learning_doc_confirms) a
 *                    course.video.completed event with the same content and document version,
 *                    every version a notice.version.published/detected event with the same
 *                    sha256, and a published notice its notice.published event. A
 *                    confirmation names an existing version of its document (notice_version_no).
 *   2. ROUNDS        every round's start is recomputed from the period, the version and the
 *                    notice's publication (a later start holds only when it is the moment the round
 *                    was created: access that could not be set up before), and its due date from its own snapshot (deadline days
 *                    and timezone of the round, never the notice's current values).
 *   3. VERSIONS      the sha256 of every version is recomputed from its write-once evidence copy
 *                    in the app data; the latest version of each document also from the file in
 *                    Files when that copy is missing.
 *
 * Events are matched by the user_id column and counted, not by time: the ledger takes its time
 * from ITimeFactory, the chain from time(). Whether the chain itself is intact (hashes,
 * signatures) is learning:audit:verify's job; this command trusts the rows it finds.
 *
 * Retention: the nightly retention job removes the user_id from every audit event older than
 * retention_years (RetentionService::cutoff()), also while the person is still assigned and
 * their confirmation still stands. Such an event can no longer be matched to a person. A period
 * or confirmation older than the cutoff whose own event is missing may therefore be covered by
 * an event of the same kind (and, for confirmations, the same content and document version)
 * that has no user_id and is itself older than the cutoff. Each such event covers one period or
 * confirmation only; when the pool runs out it is a failure again, and a period or confirmation
 * inside the retention period is never covered (its event must still carry the user id).
 * Covering is a WARNING, so the auditor sees that the match is by count only.
 *
 * WARNINGS do not change the result: a file in Files whose bytes differ from the latest version
 * (an edit the sync job registers within 15 minutes), a file that cannot be read (the report
 * marks it unavailable) while its evidence copy is intact.
 *
 * collect() reads, check() decides; check() is pure so every rule is tested on its own.
 */
class NoticeVerifier {
    public const EVENT_KEYS = [
        ComplianceEventTypes::NOTICE_PUBLISHED,
        ComplianceEventTypes::NOTICE_ASSIGNED,
        ComplianceEventTypes::NOTICE_UNASSIGNED,
        ComplianceEventTypes::NOTICE_VERSION_PUBLISHED,
        ComplianceEventTypes::NOTICE_VERSION_DETECTED,
        ComplianceEventTypes::VIDEO_COMPLETED,
    ];

    /**
     * Slack between the ledger's clock and the chain's (ITimeFactory against time(), and the
     * retention job's run against now): a period or event this close to the cutoff counts as old.
     */
    public const RETENTION_SLACK = 86400;

    public function __construct(
        private IDBConnection $db,
        private CourseMapper $courseMapper,
        private NoticeMapper $noticeMapper,
        private NoticeAssignmentMapper $assignmentMapper,
        private NoticeDueMapper $dueMapper,
        private NoticeVersionMapper $versionMapper,
        private NoticeEvidenceStore $evidence,
        private DocumentService $documentService,
        private RetentionService $retention,
    ) {
    }

    /**
     * @return array{failures: list<string>, warnings: list<string>, counts: array<string, int>}
     * @throws NoticeException not_found (404) no such course, not_a_notice (400) a normal course
     */
    public function verify(int $courseId): array {
        return self::check($this->collect($courseId));
    }

    /**
     * Everything check() needs, as plain arrays: the ledger, the rounds, the confirmations, the
     * chain events of the course and the recomputed sha256 of every version.
     *
     * @return array<string, mixed>
     * @throws NoticeException
     */
    public function collect(int $courseId): array {
        try {
            $course = $this->courseMapper->findById($courseId);
        } catch (DoesNotExistException $e) {
            throw new NoticeException('not_found', 404);
        }
        if ($course->getCourseType() !== NoticePolicy::COURSE_TYPE_NOTICE) {
            throw new NoticeException('not_a_notice', 400);
        }
        try {
            $notice = $this->noticeMapper->findByCourse($courseId);
        } catch (DoesNotExistException $e) {
            throw new NoticeException('not_found', 404);
        }

        $assignments = [];
        foreach ($this->assignmentMapper->findByCourse($courseId) as $row) {
            $assignments[] = [
                'user_id' => (string)$row->getUserId(),
                'assigned_at' => (int)$row->getAssignedAt(),
                'left_at' => $row->getLeftAt() === null ? null : (int)$row->getLeftAt(),
            ];
        }
        $dues = [];
        foreach ($this->dueMapper->findByCourse($courseId) as $due) {
            $dues[] = [
                'id' => (int)$due->getId(),
                'user_id' => (string)$due->getUserId(),
                'document_id' => (int)$due->getDocumentId(),
                'version_no' => (int)$due->getVersionNo(),
                'period_start' => (int)$due->getPeriodStart(),
                'starts_at' => (int)$due->getStartsAt(),
                'due_at' => (int)$due->getDueAt(),
                'created_at' => (int)$due->getCreatedAt(),
                'deadline_days' => (int)$due->getDeadlineDays(),
                'timezone' => (string)$due->getTimezone(),
            ];
        }

        $versions = [];
        $latest = [];
        foreach ($this->versionMapper->findByCourse($courseId) as $version) {
            $documentId = (int)$version->getDocumentId();
            $row = [
                'document_id' => $documentId,
                'version_no' => (int)$version->getVersionNo(),
                'content_sha256' => (string)$version->getContentSha256(),
                'blob_ref' => $version->getBlobRef(),
                'published_at' => (int)$version->getPublishedAt(),
                'evidence_sha256' => null,
                'file_sha256' => null,
                'file_state' => 'not_checked',
            ];
            $blobRef = $version->getBlobRef();
            if ($blobRef !== null && $blobRef !== '') {
                $row['evidence_sha256'] = $this->evidenceSha($courseId, (string)$blobRef);
            }
            $versions[] = $row;
            $index = count($versions) - 1;
            if (!isset($latest[$documentId]) || $row['version_no'] > $versions[$latest[$documentId]]['version_no']) {
                $latest[$documentId] = $index;
            }
        }
        foreach ($latest as $documentId => $index) {
            [$versions[$index]['file_state'], $versions[$index]['file_sha256']] = $this->fileSha($course, (int)$documentId);
        }

        return [
            'course_id' => $courseId,
            'published_at' => $notice->getPublishedAt() === null ? null : (int)$notice->getPublishedAt(),
            'retention_cutoff' => $this->retention->cutoff(),
            'assignments' => $assignments,
            'dues' => $dues,
            'versions' => $versions,
            'confirms' => $this->confirms($courseId),
            'events' => $this->events($courseId),
        ];
    }

    /**
     * The decision, without any I/O.
     *
     * @param array<string, mixed> $data what collect() returns
     * @return array{failures: list<string>, warnings: list<string>, counts: array<string, int>}
     */
    public static function check(array $data): array {
        $failures = [];
        $warnings = [];
        /** @var list<array<string, mixed>> $assignments */
        $assignments = $data['assignments'];
        /** @var list<array<string, mixed>> $dues */
        $dues = $data['dues'];
        /** @var list<array<string, mixed>> $versions */
        $versions = $data['versions'];
        /** @var list<array<string, mixed>> $confirms */
        $confirms = $data['confirms'];
        /** @var list<array{event_key: string, user_id: ?string, created_at?: ?int, context: array<string, mixed>}> $events */
        $events = $data['events'];
        $publishedAt = $data['published_at'];
        $cutoff = isset($data['retention_cutoff']) ? (int)$data['retention_cutoff'] : null;
        // a period, confirmation or event before this moment may have lost its user id
        $oldBefore = $cutoff === null ? null : $cutoff + self::RETENTION_SLACK;
        $isOld = static fn (?int $at): bool => $oldBefore !== null && $at !== null && $at < $oldBefore;

        // events counted per key; events whose user id the retention job removed go into pools
        $assigned = [];
        $unassigned = [];
        $completed = [];
        $poolAssigned = 0;
        $poolUnassigned = 0;
        $poolCompleted = [];
        $versionEvents = [];
        $publishedEvents = 0;
        foreach ($events as $event) {
            $anonymous = ($event['user_id'] ?? null) === null || $event['user_id'] === '';
            // an event without user id that is not older than the cutoff lost it with the account:
            // its ledger rows are gone too, it covers nothing (no slack here, the retention job
            // only touches events before the cutoff)
            $pooled = $anonymous && $cutoff !== null && isset($event['created_at']) && (int)$event['created_at'] < $cutoff;
            $uid = (string)($event['user_id'] ?? '');
            $ctx = $event['context'];
            switch ($event['event_key']) {
                case ComplianceEventTypes::NOTICE_ASSIGNED:
                    if ($pooled) {
                        $poolAssigned++;
                    } elseif (!$anonymous) {
                        $assigned[$uid] = ($assigned[$uid] ?? 0) + 1;
                    }
                    break;
                case ComplianceEventTypes::NOTICE_UNASSIGNED:
                    if ($pooled) {
                        $poolUnassigned++;
                    } elseif (!$anonymous) {
                        $unassigned[$uid] = ($unassigned[$uid] ?? 0) + 1;
                    }
                    break;
                case ComplianceEventTypes::VIDEO_COMPLETED:
                    $context = self::contextKey((int)($ctx['content_id'] ?? 0), isset($ctx['document_version']) ? (string)$ctx['document_version'] : null);
                    if ($pooled) {
                        $poolCompleted[$context] = ($poolCompleted[$context] ?? 0) + 1;
                    } elseif (!$anonymous) {
                        $key = $uid . "\0" . $context;
                        $completed[$key] = ($completed[$key] ?? 0) + 1;
                    }
                    break;
                case ComplianceEventTypes::NOTICE_VERSION_PUBLISHED:
                case ComplianceEventTypes::NOTICE_VERSION_DETECTED:
                    $key = self::versionKey((int)($ctx['document_id'] ?? 0), (int)($ctx['version_no'] ?? 0));
                    $versionEvents[$key][] = (string)($ctx['content_sha256'] ?? '');
                    break;
                case ComplianceEventTypes::NOTICE_PUBLISHED:
                    $publishedEvents++;
                    break;
            }
        }

        // 1a. the notice's publication
        if ($publishedAt !== null && $publishedEvents === 0) {
            $failures[] = 'The notice is published, but the audit chain has no notice.published event';
        }

        // 1b. assignment periods: the current one of the ledger and the earlier ones its rounds name
        $periodStarts = [];
        foreach ($dues as $due) {
            $periodStarts[(string)$due['user_id']][(int)$due['period_start']] = true;
        }
        $periods = 0;
        foreach ($assignments as $row) {
            $uid = (string)$row['user_id'];
            $current = (int)$row['assigned_at'];
            $starts = $periodStarts[$uid] ?? [];
            $starts[$current] = true;
            $count = count($starts);
            $closed = $count - ($row['left_at'] === null ? 1 : 0);
            $periods += $count;
            // periods that began (closed periods: that ended) before the cutoff; an earlier
            // period's end is not in the ledger, its start bounds it
            $oldStarts = 0;
            $oldEnds = 0;
            foreach (array_keys($starts) as $start) {
                if ($isOld((int)$start)) {
                    $oldStarts++;
                    if ((int)$start !== $current) {
                        $oldEnds++;
                    }
                }
            }
            if ($row['left_at'] !== null && $isOld((int)$row['left_at'])) {
                $oldEnds++;
            }

            $have = $assigned[$uid] ?? 0;
            $covered = self::cover($count - $have, $oldStarts, $poolAssigned);
            if ($have + $covered < $count) {
                $failures[] = sprintf(
                    'Person %s: %d assignment period(s) in the ledger, but %d notice.assigned event(s) in the audit chain',
                    self::ref($uid), $count, $have + $covered,
                );
            } elseif ($covered > 0) {
                $warnings[] = sprintf(
                    'Person %s: %d assignment period(s) older than the retention period matched by count against notice.assigned event(s) whose user id was removed after the retention period',
                    self::ref($uid), $covered,
                );
            }

            $have = $unassigned[$uid] ?? 0;
            $covered = self::cover($closed - $have, $oldEnds, $poolUnassigned);
            if ($have + $covered < $closed) {
                $failures[] = sprintf(
                    'Person %s: %d closed assignment period(s), but %d notice.unassigned event(s) in the audit chain',
                    self::ref($uid), $closed, $have + $covered,
                );
            } elseif ($covered > 0) {
                $warnings[] = sprintf(
                    'Person %s: %d closed assignment period(s) older than the retention period matched by count against notice.unassigned event(s) whose user id was removed after the retention period',
                    self::ref($uid), $covered,
                );
            }
        }

        // 1c. confirmations
        $rowsPerKey = [];
        $oldPerKey = [];
        foreach ($confirms as $confirm) {
            $key = (string)$confirm['user_id'] . "\0" . self::contextKey((int)$confirm['content_id'], $confirm['doc_version'] === null ? null : (string)$confirm['doc_version']);
            $rowsPerKey[$key] = ($rowsPerKey[$key] ?? 0) + 1;
            if ($isOld(isset($confirm['confirmed_at']) ? (int)$confirm['confirmed_at'] : null)) {
                $oldPerKey[$key] = ($oldPerKey[$key] ?? 0) + 1;
            }
        }
        foreach ($rowsPerKey as $key => $rows) {
            [$uid, $contentId, $docVersion] = explode("\0", $key);
            $context = self::contextKey((int)$contentId, $docVersion === '' ? null : $docVersion);
            $pool = $poolCompleted[$context] ?? 0;
            $have = $completed[$key] ?? 0;
            $covered = self::cover($rows - $have, $oldPerKey[$key] ?? 0, $pool);
            $poolCompleted[$context] = $pool;
            if ($have + $covered < $rows) {
                $failures[] = sprintf(
                    'Person %s, content %d: %d confirmation(s), but %d course.video.completed event(s) with this document version in the audit chain',
                    self::ref($uid), (int)$contentId, $rows, $have + $covered,
                );
            } elseif ($covered > 0) {
                $warnings[] = sprintf(
                    'Person %s, content %d: %d confirmation(s) older than the retention period matched by count against course.video.completed event(s) whose user id was removed after the retention period',
                    self::ref($uid), (int)$contentId, $covered,
                );
            }
        }

        // 1d + 3. versions: their chain event and their bytes
        $versionAt = [];
        foreach ($versions as $version) {
            $documentId = (int)$version['document_id'];
            $versionNo = (int)$version['version_no'];
            $sha = (string)$version['content_sha256'];
            $label = sprintf('Document %d version %d', $documentId, $versionNo);
            $versionAt[self::versionKey($documentId, $versionNo)] = (int)$version['published_at'];

            $chained = $versionEvents[self::versionKey($documentId, $versionNo)] ?? [];
            if ($chained === []) {
                $failures[] = $label . ': no notice.version.published or notice.version.detected event in the audit chain';
            } elseif (!in_array($sha, $chained, true)) {
                $failures[] = $label . ': the sha256 in the database differs from the one in the audit chain';
            }

            $isLatest = $version['file_state'] !== 'not_checked';
            $evidence = $version['evidence_sha256'];
            $evidenceOk = false;
            if ($evidence !== null) {
                if (!hash_equals($sha, (string)$evidence)) {
                    $failures[] = $label . ': the evidence copy does not have the recorded sha256';
                } else {
                    $evidenceOk = true;
                }
            }
            $fileOk = $isLatest && $version['file_state'] === 'ok' && hash_equals($sha, (string)$version['file_sha256']);
            if (!$evidenceOk && $evidence === null) {
                if ($fileOk) {
                    $warnings[] = $label . ': no evidence copy; the file in Files has the recorded sha256';
                } else {
                    $failures[] = $label . ': no evidence copy, and no file in Files with the recorded sha256';
                }
            }
            if ($isLatest && $evidenceOk) {
                if ($version['file_state'] === 'missing') {
                    $warnings[] = $label . ': the file cannot be read in Files (the report marks it unavailable); its evidence copy is intact';
                } elseif ($version['file_state'] === 'ok' && !$fileOk) {
                    $warnings[] = $label . ': the file in Files was changed after this version; the sync job registers it as a new version within 15 minutes';
                }
            }
        }

        // 1e. a confirmation names an existing version of its document (the version it counts for)
        foreach ($confirms as $confirm) {
            if (!isset($confirm['notice_version_no'], $confirm['document_id'])) {
                continue;
            }
            if (!isset($versionAt[self::versionKey((int)$confirm['document_id'], (int)$confirm['notice_version_no'])])) {
                $failures[] = sprintf(
                    'Person %s, content %d: a confirmation names version %d of document %d, which does not exist',
                    self::ref((string)$confirm['user_id']), (int)$confirm['content_id'], (int)$confirm['notice_version_no'], (int)$confirm['document_id'],
                );
            }
        }

        // 2. rounds
        foreach ($dues as $due) {
            $label = sprintf('Round %d (person %s, document %d, version %d)', (int)$due['id'], self::ref((string)$due['user_id']), (int)$due['document_id'], (int)$due['version_no']);
            $timezone = (string)$due['timezone'];
            if (NoticeDeadline::timezone($timezone) !== $timezone) {
                $failures[] = $label . ': the timezone snapshot "' . $timezone . '" is no timezone identifier';
            }
            $days = (int)$due['deadline_days'];
            if ($days < 1 || $days > 365) {
                $failures[] = $label . ': the deadline snapshot ' . $days . ' is outside 1..365 days';
            }
            $versionPublishedAt = $versionAt[self::versionKey((int)$due['document_id'], (int)$due['version_no'])] ?? null;
            if ($versionPublishedAt === null) {
                $failures[] = $label . ': the version it names does not exist';
            } elseif ($publishedAt === null) {
                $failures[] = $label . ': the notice is a draft, it cannot have rounds';
            } else {
                $startsAt = NoticeDueService::startsAt((int)$due['period_start'], $versionPublishedAt, (int)$publishedAt);
                // later than that only for access set up afterwards: then the round starts as it is created
                $withAccess = (int)$due['starts_at'] > $startsAt && isset($due['created_at']) && (int)$due['starts_at'] === (int)$due['created_at'];
                if ($startsAt !== (int)$due['starts_at'] && !$withAccess) {
                    $failures[] = sprintf('%s: starts at %d, recomputed %d', $label, (int)$due['starts_at'], $startsAt);
                }
            }
            $dueAt = NoticeDeadline::dueAt((int)$due['starts_at'], $days, $timezone);
            if ($dueAt !== (int)$due['due_at']) {
                $failures[] = sprintf('%s: due at %d, recomputed from its snapshot %d', $label, (int)$due['due_at'], $dueAt);
            }
        }

        return [
            'failures' => $failures,
            'warnings' => $warnings,
            'counts' => [
                'periods' => $periods,
                'rounds' => count($dues),
                'confirmations' => count($confirms),
                'versions' => count($versions),
                'events' => count($events),
            ],
        ];
    }

    /** A person in the output: their user id, as the admin running occ sees it in the report too. */
    private static function ref(string $uid): string {
        return '"' . $uid . '"';
    }

    /** content and document version of a confirmation (without the person) */
    private static function contextKey(int $contentId, ?string $docVersion): string {
        return $contentId . "\0" . ($docVersion ?? '');
    }

    /**
     * How many of a person's missing events are covered by events whose user id the retention
     * job removed: at most the missing ones, at most the person's old periods or confirmations,
     * at most what is left in the pool (which this takes from).
     */
    private static function cover(int $missing, int $old, int &$pool): int {
        $covered = max(0, min($missing, $old, $pool));
        $pool -= $covered;
        return $covered;
    }

    private static function versionKey(int $documentId, int $versionNo): string {
        return $documentId . ':' . $versionNo;
    }

    /** sha256 of the evidence copy, null when there is none. */
    private function evidenceSha(int $courseId, string $blobRef): ?string {
        try {
            $stream = $this->evidence->read($courseId, $blobRef);
        } catch (\Throwable $e) {
            return null;
        }
        return self::hashStream($stream);
    }

    /**
     * The latest version's file in Files: ['ok', sha256] or ['missing', null] when it cannot be
     * found or read.
     *
     * @return array{0: string, 1: ?string}
     */
    private function fileSha(\OCA\Learning\Db\Course $course, int $documentId): array {
        try {
            [, $file] = $this->documentService->resolveMaterialFile($course, $documentId);
            $stream = $file->fopen('r');
        } catch (\Throwable $e) {
            return ['missing', null];
        }
        if (!is_resource($stream)) {
            return ['missing', null];
        }
        $sha = self::hashStream($stream);
        return $sha === null ? ['missing', null] : ['ok', $sha];
    }

    /** @param resource $stream closed afterwards */
    private static function hashStream($stream): ?string {
        try {
            $context = hash_init('sha256');
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    return null;
                }
                hash_update($context, $chunk);
            }
            return hash_final($context);
        } finally {
            fclose($stream);
        }
    }

    /** @return list<array{user_id: string, content_id: int, document_id: ?int, doc_version: ?string, confirmed_at: int, notice_version_no: ?int}> */
    private function confirms(int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id', 'content_id', 'document_id', 'doc_version', 'confirmed_at', 'notice_version_no')
            ->from('learning_doc_confirms')
            ->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        $result = $qb->executeQuery();
        $out = [];
        while (($row = $result->fetch()) !== false) {
            $out[] = [
                'user_id' => (string)$row['user_id'],
                'content_id' => (int)$row['content_id'],
                'document_id' => $row['document_id'] === null ? null : (int)$row['document_id'],
                'doc_version' => $row['doc_version'] === null ? null : (string)$row['doc_version'],
                'confirmed_at' => (int)$row['confirmed_at'],
                'notice_version_no' => $row['notice_version_no'] === null ? null : (int)$row['notice_version_no'],
            ];
        }
        $result->closeCursor();
        return $out;
    }

    /**
     * The chain events of this course: prefiltered on the course id in the stored JSON, then
     * compared exactly after decoding.
     *
     * @return list<array{event_key: string, user_id: ?string, created_at: int, context: array<string, mixed>}>
     */
    private function events(int $courseId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('event_key', 'user_id', 'context_json', 'created_at')
            ->from('learning_audit_events')
            ->where($qb->expr()->isNotNull('seq_num'))
            ->andWhere($qb->expr()->in('event_key', $qb->createNamedParameter(self::EVENT_KEYS, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->like('context_json', $qb->createNamedParameter('%"course_id":' . $courseId . ',%')),
                $qb->expr()->like('context_json', $qb->createNamedParameter('%"course_id":' . $courseId . '}%')),
            ))
            ->orderBy('seq_num', 'ASC');
        $result = $qb->executeQuery();
        $out = [];
        while (($row = $result->fetch()) !== false) {
            $context = json_decode((string)$row['context_json'], true);
            if (!is_array($context) || !isset($context['course_id']) || (int)$context['course_id'] !== $courseId) {
                continue;
            }
            $out[] = [
                'event_key' => (string)$row['event_key'],
                'user_id' => $row['user_id'] === null ? null : (string)$row['user_id'],
                'created_at' => (int)$row['created_at'],
                'context' => $context,
            ];
        }
        $result->closeCursor();
        return $out;
    }
}
