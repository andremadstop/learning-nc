<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Service\ComplianceEventTypes;
use OCA\Learning\Service\Notice\NoticeDeadline;
use OCA\Learning\Service\Notice\NoticeVerifier;
use PHPUnit\Framework\TestCase;

/**
 * occ learning:notices:verify, the rules (NoticeVerifier::check, no I/O). A consistent notice
 * passes without warnings; every single fault an auditor must see turns it into a failure:
 * a period, a closed period or a confirmation without its chain event, a round whose due date or
 * start does not follow from its own snapshot, a version whose sha256 is not the one in the chain
 * or in its evidence copy. Changes in Files that the sync job has not registered yet, and an
 * unreadable file with an intact evidence copy, are warnings only. So is a period or confirmation
 * older than the retention period that is matched by count against events whose user id the
 * retention job removed.
 */
class NoticeVerifierTest extends TestCase {
    private const T0 = 1765000000; // the notice's publication
    private const SHA_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const SHA_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const TZ = 'Europe/Berlin';

    /**
     * One document in version 1; "alice" assigned and confirmed; "bob" assigned before the
     * publication, left, came back and left again (two closed periods).
     *
     * @return array<string, mixed>
     */
    private function consistent(): array {
        $round = static function (int $id, string $uid, int $periodStart, int $versionPublishedAt, int $days = 10): array {
            $startsAt = max($periodStart, $versionPublishedAt, self::T0);
            return [
                'id' => $id, 'user_id' => $uid, 'document_id' => 11, 'version_no' => 1,
                'period_start' => $periodStart, 'starts_at' => $startsAt,
                'due_at' => NoticeDeadline::dueAt($startsAt, $days, self::TZ),
                'deadline_days' => $days, 'timezone' => self::TZ,
            ];
        };
        return [
            'course_id' => 7,
            'published_at' => self::T0,
            'assignments' => [
                ['user_id' => 'alice', 'assigned_at' => self::T0 + 50, 'left_at' => null],
                ['user_id' => 'bob', 'assigned_at' => self::T0 + 2000, 'left_at' => self::T0 + 3000],
            ],
            'dues' => [
                $round(1, 'bob', self::T0 - 500, self::T0 - 100),
                $round(2, 'alice', self::T0 + 50, self::T0 - 100),
                $round(3, 'bob', self::T0 + 2000, self::T0 - 100),
            ],
            'versions' => [
                $this->version(1, self::SHA_A, self::T0 - 100, self::SHA_A, 'ok', self::SHA_A),
            ],
            'confirms' => [
                ['user_id' => 'alice', 'content_id' => 21, 'doc_version' => 'dv1'],
            ],
            'events' => [
                $this->event(ComplianceEventTypes::NOTICE_VERSION_PUBLISHED, 'owner', ['document_id' => 11, 'version_no' => 1, 'content_sha256' => self::SHA_A]),
                $this->event(ComplianceEventTypes::NOTICE_ASSIGNED, 'bob'),
                $this->event(ComplianceEventTypes::NOTICE_PUBLISHED, 'owner', ['document_count' => 1]),
                $this->event(ComplianceEventTypes::NOTICE_ASSIGNED, 'alice'),
                $this->event(ComplianceEventTypes::NOTICE_UNASSIGNED, 'bob'),
                $this->event(ComplianceEventTypes::NOTICE_ASSIGNED, 'bob'),
                $this->event(ComplianceEventTypes::VIDEO_COMPLETED, 'alice', ['content_id' => 21, 'document_id' => 11, 'document_version' => 'dv1']),
                $this->event(ComplianceEventTypes::NOTICE_UNASSIGNED, 'bob'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function version(int $no, string $sha, int $publishedAt, ?string $evidence, string $fileState, ?string $fileSha): array {
        return [
            'document_id' => 11, 'version_no' => $no, 'content_sha256' => $sha, 'blob_ref' => $sha,
            'published_at' => $publishedAt, 'evidence_sha256' => $evidence,
            'file_state' => $fileState, 'file_sha256' => $fileSha,
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @return array{event_key: string, user_id: ?string, created_at: int, context: array<string, mixed>}
     */
    private function event(string $key, ?string $uid, array $context = [], int $createdAt = self::T0): array {
        return ['event_key' => $key, 'user_id' => $uid, 'created_at' => $createdAt, 'context' => ['course_id' => 7] + $context];
    }

    /**
     * The consistent notice four years later with a 3-year retention: alice's assignment and
     * confirmation are older than the cutoff, and the retention job removed the user id from
     * their events (RetentionService step 2), while alice is still assigned and her
     * confirmation still stands.
     *
     * @return array<string, mixed>
     */
    private function afterRetention(): array {
        $data = $this->consistent();
        $data['retention_cutoff'] = self::T0 + 365 * 86400; // the notice and alice are older
        $data['confirms'][0]['confirmed_at'] = self::T0 + 100;
        foreach ($data['events'] as $i => $event) {
            if ($event['user_id'] === 'alice') {
                $data['events'][$i]['user_id'] = null;
            }
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array{event_key: string, user_id: ?string, created_at: int, context: array<string, mixed>}>
     */
    private static function withoutEvent(array $data, string $key, ?string $uid): array {
        $events = $data['events'];
        foreach ($events as $i => $event) {
            if ($event['event_key'] === $key && $event['user_id'] === $uid) {
                unset($events[$i]);
                return array_values($events);
            }
        }
        self::fail('fixture has no ' . $key . ' event of ' . $uid);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{failures: list<string>, warnings: list<string>, counts: array<string, int>}
     */
    private static function failsOnce(array $data, string $needle): array {
        $result = NoticeVerifier::check($data);
        self::assertCount(1, $result['failures'], implode("\n", $result['failures']));
        self::assertStringContainsString($needle, $result['failures'][0]);
        return $result;
    }

    public function testAConsistentNoticePassesWithoutWarnings(): void {
        $result = NoticeVerifier::check($this->consistent());
        $this->assertSame([], $result['failures']);
        $this->assertSame([], $result['warnings']);
        $this->assertSame(['periods' => 3, 'rounds' => 3, 'confirmations' => 1, 'versions' => 1, 'events' => 8], $result['counts']);
    }

    public function testAnEarlierPeriodWithoutItsAssignedEventFails(): void {
        $data = $this->consistent();
        $data['events'] = self::withoutEvent($data, ComplianceEventTypes::NOTICE_ASSIGNED, 'bob');
        self::failsOnce($data, 'Person "bob": 2 assignment period(s) in the ledger, but 1 notice.assigned');
    }

    public function testTheCurrentPeriodWithoutItsAssignedEventFails(): void {
        $data = $this->consistent();
        $data['events'] = self::withoutEvent($data, ComplianceEventTypes::NOTICE_ASSIGNED, 'alice');
        self::failsOnce($data, 'Person "alice": 1 assignment period(s) in the ledger, but 0 notice.assigned');
    }

    public function testAPeriodBeforeThePublicationCountsToo(): void {
        // assigned while a draft: no round names the period, the ledger row alone does
        $data = $this->consistent();
        $data['dues'] = [];
        $data['events'] = self::withoutEvent($data, ComplianceEventTypes::NOTICE_ASSIGNED, 'alice');
        self::failsOnce($data, 'Person "alice"');
    }

    public function testAClosedPeriodWithoutItsUnassignedEventFails(): void {
        $data = $this->consistent();
        $data['events'] = self::withoutEvent($data, ComplianceEventTypes::NOTICE_UNASSIGNED, 'bob');
        self::failsOnce($data, 'Person "bob": 2 closed assignment period(s), but 1 notice.unassigned');
    }

    public function testAnotherPersonsEventDoesNotCount(): void {
        $data = $this->consistent();
        $data['events'] = self::withoutEvent($data, ComplianceEventTypes::NOTICE_ASSIGNED, 'alice');
        $data['events'][] = $this->event(ComplianceEventTypes::NOTICE_ASSIGNED, 'carol');
        self::failsOnce($data, 'Person "alice"');
    }

    public function testAConfirmationWithoutItsEventFails(): void {
        $data = $this->consistent();
        $data['events'] = self::withoutEvent($data, ComplianceEventTypes::VIDEO_COMPLETED, 'alice');
        self::failsOnce($data, 'Person "alice", content 21: 1 confirmation(s), but 0 course.video.completed');
    }

    public function testAConfirmationOfAnotherDocumentVersionThanItsEventFails(): void {
        $data = $this->consistent();
        $data['confirms'][0]['doc_version'] = 'dv2';
        self::failsOnce($data, 'content 21');
    }

    /** A confirmation counts for the version it names: that version must exist. */
    public function testAConfirmationOfAVersionThatDoesNotExistFails(): void {
        $data = $this->consistent();
        $data['confirms'][0] += ['document_id' => 11, 'notice_version_no' => 1];
        self::assertSame([], NoticeVerifier::check($data)['failures'], 'version 1 exists');
        $data['confirms'][0]['notice_version_no'] = 2;
        self::failsOnce($data, 'Person "alice", content 21: a confirmation names version 2 of document 11, which does not exist');
    }

    public function testTwoConfirmationsNeedTwoEvents(): void {
        $data = $this->consistent();
        $data['confirms'][] = ['user_id' => 'alice', 'content_id' => 21, 'doc_version' => 'dv1'];
        self::failsOnce($data, '2 confirmation(s), but 1 course.video.completed');
    }

    public function testADueDateThatDoesNotFollowFromTheSnapshotFails(): void {
        $data = $this->consistent();
        $data['dues'][1]['due_at']++;
        self::failsOnce($data, 'Round 2 (person "alice", document 11, version 1): due at');
    }

    public function testTheDueDateFollowsTheRoundsOwnSnapshotNotTheOthers(): void {
        // a round created after the deadline changed to 3 days: its own 3 days hold
        $data = $this->consistent();
        $startsAt = (int)$data['dues'][1]['starts_at'];
        $data['dues'][1]['deadline_days'] = 3;
        $data['dues'][1]['due_at'] = NoticeDeadline::dueAt($startsAt, 3, self::TZ);
        $this->assertSame([], NoticeVerifier::check($data)['failures']);
        // ... and the same round with the 10-day due date it did not snapshot fails
        $data['dues'][1]['due_at'] = NoticeDeadline::dueAt($startsAt, 10, self::TZ);
        self::failsOnce($data, 'recomputed from its snapshot');
    }

    public function testTheDueDateIsRecomputedInTheSnapshotsTimezone(): void {
        $data = $this->consistent();
        $data['dues'][1]['timezone'] = 'America/New_York'; // same days, another zone: another end of day
        self::failsOnce($data, 'due at');
    }

    public function testAStartThatDoesNotFollowFromPeriodVersionAndPublicationFails(): void {
        $data = $this->consistent();
        $data['dues'][1]['starts_at'] += 86400;
        $data['dues'][1]['due_at'] = NoticeDeadline::dueAt((int)$data['dues'][1]['starts_at'], 10, self::TZ);
        self::failsOnce($data, 'starts at');
    }

    /** Access that came after the publication: the round starts with it, in the moment it was created. */
    public function testARoundThatStartedWithALaterAccessHolds(): void {
        $data = $this->consistent();
        $access = (int)$data['dues'][1]['starts_at'] + 5 * 86400;
        $data['dues'][1]['starts_at'] = $access;
        $data['dues'][1]['created_at'] = $access;
        $data['dues'][1]['due_at'] = NoticeDeadline::dueAt($access, 10, self::TZ);
        $this->assertSame([], NoticeVerifier::check($data)['failures']);

        // a start later than expected at any other moment than the round's creation fails
        $data['dues'][1]['created_at'] = $access + 1;
        self::failsOnce($data, 'starts at');
    }

    /** Never earlier than the publication, also when the round was created then. */
    public function testARoundThatStartedTooEarlyFails(): void {
        $data = $this->consistent();
        $early = (int)$data['dues'][1]['starts_at'] - 5 * 86400;
        $data['dues'][1]['starts_at'] = $early;
        $data['dues'][1]['created_at'] = $early;
        $data['dues'][1]['due_at'] = NoticeDeadline::dueAt($early, 10, self::TZ);
        self::failsOnce($data, 'starts at');
    }

    public function testAnInvalidTimezoneSnapshotFails(): void {
        $data = $this->consistent();
        $data['dues'][1]['timezone'] = 'Mars/Olympus';
        $data['dues'][1]['due_at'] = NoticeDeadline::dueAt((int)$data['dues'][1]['starts_at'], 10, 'UTC');
        self::failsOnce($data, 'no timezone identifier');
    }

    public function testADeadlineSnapshotOutsideTheRangeFails(): void {
        $data = $this->consistent();
        $data['dues'][1]['deadline_days'] = 0;
        $data['dues'][1]['due_at'] = NoticeDeadline::dueAt((int)$data['dues'][1]['starts_at'], 0, self::TZ);
        self::failsOnce($data, 'outside 1..365');
    }

    public function testARoundOfAVersionThatDoesNotExistFails(): void {
        $data = $this->consistent();
        $data['dues'][1]['version_no'] = 9;
        self::failsOnce($data, 'the version it names does not exist');
    }

    public function testARoundOfADraftFails(): void {
        $data = $this->consistent();
        $data['published_at'] = null;
        $data['events'] = self::withoutEvent($data, ComplianceEventTypes::NOTICE_PUBLISHED, 'owner');
        $failures = NoticeVerifier::check($data)['failures'];
        $this->assertCount(3, $failures);
        foreach ($failures as $failure) {
            $this->assertStringContainsString('the notice is a draft', $failure);
        }
    }

    public function testAPublishedNoticeWithoutItsEventFails(): void {
        $data = $this->consistent();
        $data['events'] = self::withoutEvent($data, ComplianceEventTypes::NOTICE_PUBLISHED, 'owner');
        self::failsOnce($data, 'no notice.published event');
    }

    public function testAVersionWithoutItsEventFails(): void {
        $data = $this->consistent();
        $data['events'] = self::withoutEvent($data, ComplianceEventTypes::NOTICE_VERSION_PUBLISHED, 'owner');
        self::failsOnce($data, 'Document 11 version 1: no notice.version.published');
    }

    public function testADetectedVersionIsChainedByItsOwnEvent(): void {
        $data = $this->consistent();
        $data['versions'][0] = $this->version(1, self::SHA_A, self::T0 - 100, self::SHA_A, 'not_checked', null);
        $data['versions'][] = $this->version(2, self::SHA_B, self::T0 + 9000, self::SHA_B, 'ok', self::SHA_B);
        $data['events'][] = $this->event(ComplianceEventTypes::NOTICE_VERSION_DETECTED, 'system', ['document_id' => 11, 'version_no' => 2, 'content_sha256' => self::SHA_B]);
        $this->assertSame([], NoticeVerifier::check($data)['failures']);
    }

    public function testAVersionWhoseShaDiffersFromTheChainFails(): void {
        // the row was rewritten to other bytes, together with its evidence copy and the file
        $data = $this->consistent();
        $data['versions'][0] = $this->version(1, self::SHA_B, self::T0 - 100, self::SHA_B, 'ok', self::SHA_B);
        self::failsOnce($data, 'differs from the one in the audit chain');
    }

    public function testAnEvidenceCopyWithOtherBytesFails(): void {
        $data = $this->consistent();
        $data['versions'][0]['evidence_sha256'] = self::SHA_B;
        self::failsOnce($data, 'the evidence copy does not have the recorded sha256');
    }

    public function testAMissingEvidenceCopyOfTheLatestVersionIsAWarningWhenTheFileMatches(): void {
        $data = $this->consistent();
        $data['versions'][0]['evidence_sha256'] = null;
        $result = NoticeVerifier::check($data);
        $this->assertSame([], $result['failures']);
        $this->assertCount(1, $result['warnings']);
        $this->assertStringContainsString('no evidence copy; the file in Files has the recorded sha256', $result['warnings'][0]);
    }

    public function testAMissingEvidenceCopyAndAChangedFileFails(): void {
        $data = $this->consistent();
        $data['versions'][0]['evidence_sha256'] = null;
        $data['versions'][0]['file_sha256'] = self::SHA_B;
        self::failsOnce($data, 'no evidence copy, and no file in Files');
    }

    public function testAMissingEvidenceCopyAndAMissingFileFails(): void {
        $data = $this->consistent();
        $data['versions'][0]['evidence_sha256'] = null;
        $data['versions'][0]['file_state'] = 'missing';
        $data['versions'][0]['file_sha256'] = null;
        self::failsOnce($data, 'no evidence copy, and no file in Files');
    }

    public function testAnOlderVersionWithoutEvidenceCopyFails(): void {
        // its bytes were overwritten in Files: the evidence copy is all that is left
        $data = $this->consistent();
        $data['versions'][0] = $this->version(1, self::SHA_A, self::T0 - 100, null, 'not_checked', null);
        $data['versions'][] = $this->version(2, self::SHA_B, self::T0 + 9000, self::SHA_B, 'ok', self::SHA_B);
        $data['events'][] = $this->event(ComplianceEventTypes::NOTICE_VERSION_PUBLISHED, 'owner', ['document_id' => 11, 'version_no' => 2, 'content_sha256' => self::SHA_B]);
        self::failsOnce($data, 'Document 11 version 1: no evidence copy');
    }

    public function testAFileChangedInFilesButNotYetRegisteredIsAWarning(): void {
        $data = $this->consistent();
        $data['versions'][0]['file_sha256'] = self::SHA_B;
        $result = NoticeVerifier::check($data);
        $this->assertSame([], $result['failures']);
        $this->assertCount(1, $result['warnings']);
        $this->assertStringContainsString('was changed after this version', $result['warnings'][0]);
    }

    public function testAnUnreadableFileWithAnIntactEvidenceCopyIsAWarning(): void {
        $data = $this->consistent();
        $data['versions'][0]['file_state'] = 'missing';
        $data['versions'][0]['file_sha256'] = null;
        $result = NoticeVerifier::check($data);
        $this->assertSame([], $result['failures']);
        $this->assertCount(1, $result['warnings']);
        $this->assertStringContainsString('cannot be read in Files', $result['warnings'][0]);
    }

    public function testEventsWhoseUserIdRetentionRemovedCoverOldPeriodsAndConfirmations(): void {
        $result = NoticeVerifier::check($this->afterRetention());
        $this->assertSame([], $result['failures']);
        $this->assertCount(2, $result['warnings'], implode("\n", $result['warnings']));
        $this->assertStringContainsString('Person "alice": 1 assignment period(s) older than the retention period matched by count', $result['warnings'][0]);
        $this->assertStringContainsString('Person "alice", content 21: 1 confirmation(s) older than the retention period', $result['warnings'][1]);
    }

    public function testAnEarlierPeriodOfAPersonWhoCameBackIsCoveredToo(): void {
        // bob's two closed periods are both old; all four of his events lost the user id
        $data = $this->afterRetention();
        foreach ($data['events'] as $i => $event) {
            if ($event['user_id'] === 'bob') {
                $data['events'][$i]['user_id'] = null;
            }
        }
        $result = NoticeVerifier::check($data);
        $this->assertSame([], $result['failures'], implode("\n", $result['failures']));
        $this->assertCount(4, $result['warnings']);
    }

    public function testEachAnonymousEventCoversOnePeriodOnly(): void {
        // bob's two periods and alice's one need three notice.assigned events: two are left
        $data = $this->afterRetention();
        $data['events'] = self::withoutEvent($data, ComplianceEventTypes::NOTICE_ASSIGNED, 'bob');
        $data['events'] = self::withoutEvent($data, ComplianceEventTypes::NOTICE_ASSIGNED, 'bob');
        $data['events'][] = $this->event(ComplianceEventTypes::NOTICE_ASSIGNED, null);
        self::failsOnce($data, 'Person "bob": 2 assignment period(s) in the ledger, but 1 notice.assigned');
    }

    public function testAMissingConfirmationEventIsNotCoveredByOneOfAnotherVersion(): void {
        $data = $this->afterRetention();
        $data['events'] = self::withoutEvent($data, ComplianceEventTypes::VIDEO_COMPLETED, null);
        $data['events'][] = $this->event(ComplianceEventTypes::VIDEO_COMPLETED, null, ['content_id' => 21, 'document_version' => 'dv2']);
        self::failsOnce($data, 'Person "alice", content 21: 1 confirmation(s), but 0 course.video.completed');
    }

    public function testAPeriodInsideTheRetentionPeriodIsNeverCovered(): void {
        // alice's event has no user id, but alice is younger than the cutoff: an id removed with
        // an account, or by hand, is no reason to trust the count
        $data = $this->afterRetention();
        $data['retention_cutoff'] = self::T0 - 365 * 86400;
        $failures = NoticeVerifier::check($data)['failures'];
        $this->assertCount(2, $failures, implode("\n", $failures));
        $this->assertStringContainsString('Person "alice": 1 assignment period(s) in the ledger, but 0 notice.assigned', $failures[0]);
        $this->assertStringContainsString('Person "alice", content 21: 1 confirmation(s), but 0', $failures[1]);
    }

    public function testAnOldAnonymousEventDoesNotCoverAYoungPeriod(): void {
        // old events without user id are in the pool, but alice's period and confirmation are
        // inside the retention period: their own events must still carry her id
        $data = $this->afterRetention();
        $young = (int)$data['retention_cutoff'] + 30 * 86400;
        $data['assignments'][0]['assigned_at'] = $young;
        $data['confirms'][0]['confirmed_at'] = $young + 100;
        unset($data['dues'][1]);
        $data['dues'] = array_values($data['dues']);
        $failures = NoticeVerifier::check($data)['failures'];
        $this->assertCount(2, $failures, implode("\n", $failures));
        $this->assertStringContainsString('Person "alice": 1 assignment period(s) in the ledger, but 0 notice.assigned', $failures[0]);
        $this->assertStringContainsString('Person "alice", content 21: 1 confirmation(s), but 0', $failures[1]);
    }

    public function testAnAnonymousEventInsideTheRetentionPeriodCoversNothing(): void {
        // the account of someone else was deleted yesterday: their events lost the user id
        // recently and must not fill alice's gap
        $data = $this->afterRetention();
        foreach ($data['events'] as $i => $event) {
            if ($event['user_id'] === null) {
                $data['events'][$i]['created_at'] = self::T0 + 2 * 365 * 86400;
            }
        }
        $failures = NoticeVerifier::check($data)['failures'];
        $this->assertCount(2, $failures, implode("\n", $failures));
    }

    public function testAnAnonymousEventJustAfterTheCutoffCoversNothing(): void {
        // the retention job only removes ids before the cutoff: an id gone an hour after it was
        // removed with an account, not by retention
        $data = $this->afterRetention();
        foreach ($data['events'] as $i => $event) {
            if ($event['user_id'] === null) {
                $data['events'][$i]['created_at'] = (int)$data['retention_cutoff'] + 3600;
            }
        }
        $this->assertCount(2, NoticeVerifier::check($data)['failures']);
    }

    public function testWithRetentionDisabledNothingIsCovered(): void {
        $data = $this->afterRetention();
        $data['retention_cutoff'] = null;
        $this->assertCount(2, NoticeVerifier::check($data)['failures']);
    }

    public function testExtraEventsAreNoMismatch(): void {
        // periods of people later removed by retention or account deletion leave their events behind
        $data = $this->consistent();
        $data['events'][] = $this->event(ComplianceEventTypes::NOTICE_ASSIGNED, 'gone');
        $data['events'][] = $this->event(ComplianceEventTypes::NOTICE_UNASSIGNED, 'gone');
        $data['events'][] = $this->event(ComplianceEventTypes::VIDEO_COMPLETED, 'gone', ['content_id' => 21, 'document_version' => 'dv1']);
        $this->assertSame([], NoticeVerifier::check($data)['failures']);
    }
}
