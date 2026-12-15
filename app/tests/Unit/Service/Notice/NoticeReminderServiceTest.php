<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeAssignment;
use OCA\Learning\Db\NoticeAssignmentMapper;
use OCA\Learning\Db\NoticeDue;
use OCA\Learning\Db\NoticeDueMapper;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Db\NoticeReminder;
use OCA\Learning\Db\NoticeReminderMapper;
use OCA\Learning\Db\NoticeVersion;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\ComplianceEventTypes;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\Notice\NoticeDueService;
use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticeNotificationQueue;
use OCA\Learning\Service\Notice\NoticeReminderService;
use OCA\Learning\Service\Notice\NoticeReportService;
use OCA\Learning\Service\Notice\NoticeService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * WP6: reminders of notices, with a frozen clock.
 *
 * Automatic: a threshold n fires at 09:00 local time n days before the due day (also across a
 * daylight saving change); one before the round started is skipped; a second run sends nothing;
 * after a cron outage every passed threshold is claimed but one reminder goes out; a claim that
 * was never delivered is taken over after an hour, not before; a new version arms new slots;
 * confirmed, left and disabled people get nothing; one bell per person for several documents.
 *
 * Manual: the cooldown answers 429 with next_possible_at; the numbers are the claims; the
 * voluntary opt-out does not apply (nothing reads it); the audit event carries ids and numbers.
 */
#[AllowMockObjectsWithoutExpectations]
final class NoticeReminderServiceTest extends TestCase {
    private const COURSE = 42;
    private const TZ = 'Europe/Berlin';
    /** 2026-03-31 23:59:59 CEST: the due day comes three days after the switch to summer time (29 March). */
    private const DUE = 1774994399;
    /** 2026-03-28 09:00 CET (08:00 UTC): three days before the due day, still winter time. */
    private const FIRE_3 = 1774684800;
    /** 2026-03-31 09:00 CEST (07:00 UTC): the due day, summer time. */
    private const FIRE_0 = 1774940400;
    /** 2026-03-20 10:00 CET: when the rounds started. */
    private const START = 1773997200;

    private int $now = self::FIRE_3;
    private Notice $notice;
    private string $courseStatus = 'active';
    /** @var array<string, NoticeAssignment> */
    private array $ledger = [];
    /** @var list<NoticeDue> */
    private array $rounds = [];
    /** @var array<int, NoticeVersion> */
    private array $current = [];
    /** @var array<string, NoticeReminder> dueId\0slot => row (UNIQUE(due_id, slot)) */
    private array $outbox = [];
    /** @var list<array{int, string, int}> remind() calls: course, uid, due_at */
    private array $reminded = [];
    /** @var list<string> people whose documents are all confirmed */
    private array $confirmed = [];
    /** @var array<string, list<int>> uid => documents confirmed (the rest stay open) */
    private array $confirmedDocs = [];
    /** @var list<string> */
    private array $disabled = [];
    private bool $bellFails = false;
    /** @var list<array{string, string, array<string, mixed>}> */
    private array $events = [];
    private int $cooldownClaims = 0;
    /** the rounds cannot be read (a DB error after the targets were found) */
    private bool $roundsFail = false;
    /** @var list<string> people whose claim cannot be written */
    private array $insertFailsFor = [];
    /** @var list<string> people whose delivery cannot be recorded (the bell went out) */
    private array $markFailsFor = [];

    protected function setUp(): void {
        $this->notice = new Notice();
        $this->notice->setId(1);
        $this->notice->setCourseId(self::COURSE);
        $this->notice->setPublishedAt(self::START);
        $this->notice->setTimezone(self::TZ);
        $this->current = [7 => $this->version(7, 1)];
    }

    private function version(int $documentId, int $no): NoticeVersion {
        return NoticeVersion::fromRow(['id' => $documentId * 10 + $no, 'course_id' => self::COURSE, 'document_id' => $documentId, 'version_no' => $no, 'published_at' => self::START]);
    }

    private function assign(string $uid, ?int $leftAt = null, int $assignedAt = self::START): void {
        $row = new NoticeAssignment();
        $row->setCourseId(self::COURSE);
        $row->setUserId($uid);
        $row->setAssignedAt($assignedAt);
        $row->setLeftAt($leftAt);
        $this->ledger[$uid] = $row;
    }

    private function round(string $uid, int $documentId = 7, int $versionNo = 1, int $dueAt = self::DUE, int $startsAt = self::START, int $periodStart = self::START): NoticeDue {
        $due = NoticeDue::fromRow([
            'id' => 900 + count($this->rounds), 'course_id' => self::COURSE, 'user_id' => $uid, 'document_id' => $documentId,
            'version_no' => $versionNo, 'period_start' => $periodStart, 'starts_at' => $startsAt, 'due_at' => $dueAt,
            'deadline_days' => 10, 'timezone' => self::TZ,
        ]);
        $this->rounds[] = $due;
        return $due;
    }

    /** One person with one round of document 7 version 1, assigned since START. */
    private function person(string $uid): NoticeDue {
        $this->assign($uid);
        return $this->round($uid);
    }

    private function service(): NoticeReminderService {
        $courses = $this->createMock(CourseService::class);
        $courses->method('assertInstructorOfCourse')->willReturnCallback(function (int $courseId, string $actor): Course {
            if ($actor !== 'owner') {
                throw new ForbiddenException('not an instructor');
            }
            $course = new Course();
            $course->setId($courseId);
            $course->setCourseType('notice');
            $course->setStatus($this->courseStatus);
            return $course;
        });
        $notices = $this->createMock(NoticeMapper::class);
        $notices->method('findByCourse')->willReturnCallback(fn (int $id): Notice => $id === self::COURSE ? $this->notice : throw new DoesNotExistException('none'));
        $notices->method('claimManualRemind')->willReturnCallback(function (int $courseId, int $now, int $cooldown): int {
            $last = $this->notice->getLastManualRemindAt();
            if ($last !== null && $last >= $now - $cooldown) {
                return 0;
            }
            $this->notice->setLastManualRemindAt($now);
            $this->cooldownClaims++;
            return 1;
        });
        $assignments = $this->createMock(NoticeAssignmentMapper::class);
        $assignments->method('findByCourse')->willReturnCallback(fn (): array => array_values($this->ledger));
        $dues = $this->createMock(NoticeDueMapper::class);
        $dues->method('findDueBetween')->willReturnCallback(fn (int $from, int $to): array => array_values(array_filter(
            $this->rounds,
            fn (NoticeDue $d): bool => $d->getDueAt() >= $from && $d->getDueAt() <= $to && $this->notice->getPublishedAt() !== null && $this->courseStatus !== 'archived',
        )));
        $dues->method('findByCourseAndUsers')->willReturnCallback(fn (int $c, array $uids): array => $this->roundsFail
            ? throw new \RuntimeException('database gone') : array_values(array_filter(
            $this->rounds,
            static fn (NoticeDue $d): bool => in_array($d->getUserId(), $uids, true),
        )));
        $reminders = $this->createMock(NoticeReminderMapper::class);
        $reminders->method('insertOnce')->willReturnCallback(function (int $dueId, int $courseId, string $uid, string $slot, int $at): bool {
            if (in_array($uid, $this->insertFailsFor, true)) {
                throw new \RuntimeException('insert failed');
            }
            $key = $dueId . "\0" . $slot;
            if (isset($this->outbox[$key])) {
                return false; // the UNIQUE index
            }
            $this->outbox[$key] = NoticeReminder::fromRow(['id' => count($this->outbox) + 1, 'due_id' => $dueId, 'course_id' => $courseId, 'user_id' => $uid, 'slot' => $slot, 'sent_at' => $at, 'delivered_at' => null]);
            return true;
        });
        $reminders->method('reclaimStale')->willReturnCallback(function (int $dueId, string $slot, int $now, int $staleBefore): bool {
            $row = $this->outbox[$dueId . "\0" . $slot] ?? null;
            if ($row === null || $row->getDeliveredAt() !== null || $row->getSentAt() > $staleBefore) {
                return false;
            }
            $row->setSentAt($now);
            return true;
        });
        $reminders->method('markDelivered')->willReturnCallback(function (int $dueId, string $slot, int $at): void {
            $row = $this->outbox[$dueId . "\0" . $slot] ?? null;
            if ($row !== null && in_array($row->getUserId(), $this->markFailsFor, true)) {
                throw new \RuntimeException('update failed');
            }
            if ($row !== null && $row->getDeliveredAt() === null) {
                $row->setDeliveredAt($at);
            }
        });
        $reminders->method('findByDueIds')->willReturnCallback(fn (array $ids): array => array_values(array_filter(
            $this->outbox,
            static fn (NoticeReminder $r): bool => in_array($r->getDueId(), $ids, true),
        )));
        $dueService = $this->createMock(NoticeDueService::class);
        $dueService->method('currentVersions')->willReturnCallback(fn (): array => $this->current);
        $noticeService = $this->createMock(NoticeService::class);
        $noticeService->method('effectiveReminderOffsets')->willReturn([3, 0]);
        $reports = $this->createMock(NoticeReportService::class);
        $reports->method('openDues')->willReturnCallback(fn (int $courseId, array $rows): array => $this->openDues($rows));
        $reports->method('remindTargets')->willReturnCallback(fn (int $courseId, array $rows): array => $this->remindTargets($rows));
        $queue = $this->createMock(NoticeNotificationQueue::class);
        $queue->method('remind')->willReturnCallback(function (int $courseId, string $uid, int $dueAt): bool {
            $this->reminded[] = [$courseId, $uid, $dueAt];
            return !$this->bellFails;
        });
        $audit = $this->createMock(AuditService::class);
        $audit->method('logComplianceEvent')->willReturnCallback(function (string $key, string $actor, array $context): void {
            $this->events[] = [$key, $actor, $context];
        });
        $users = $this->createMock(IUserManager::class);
        $users->method('get')->willReturnCallback(function (string $uid): IUser {
            $user = $this->createMock(NoticeReminderTestUser::class);
            $user->method('isEnabled')->willReturn(!in_array($uid, $this->disabled, true));
            return $user;
        });
        $appConfig = $this->createMock(IAppConfig::class);
        $appConfig->method('getValueString')->willReturnCallback(static fn (string $app, string $key, string $default): string => $default);
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturnCallback(fn (): int => $this->now);
        return new NoticeReminderService($courses, $notices, $assignments, $dues, $reminders, $dueService, $noticeService, $reports, $queue, $audit, $users, $appConfig, $time, $this->createMock(LoggerInterface::class));
    }

    /**
     * NoticeReportService::openDues() here: per person the current rounds that are not
     * confirmed (the confirmation rule itself is the report's, NoticeReportServiceTest).
     *
     * @param list<NoticeAssignment> $rows
     * @return array<string, array{due_at: int, document_ids: list<int>}>
     */
    private function openDues(array $rows): array {
        $out = [];
        foreach ($rows as $row) {
            $uid = (string)$row->getUserId();
            if (in_array($uid, $this->confirmed, true)) {
                continue;
            }
            foreach ($this->rounds as $due) {
                $current = $this->current[(int)$due->getDocumentId()] ?? null;
                if ($due->getUserId() !== $uid || (int)$due->getPeriodStart() !== (int)$row->getAssignedAt()
                    || $current === null || (int)$current->getVersionNo() !== (int)$due->getVersionNo()
                    || in_array((int)$due->getDocumentId(), $this->confirmedDocs[$uid] ?? [], true)) {
                    continue;
                }
                $out[$uid]['due_at'] = min($out[$uid]['due_at'] ?? PHP_INT_MAX, (int)$due->getDueAt());
                $out[$uid]['document_ids'][] = (int)$due->getDocumentId();
            }
        }
        return $out;
    }

    /**
     * NoticeReportService::remindTargets() here: open (openDues() above) and enabled (the rule
     * itself is the report's, NoticeReportServiceTest).
     *
     * @param list<NoticeAssignment> $rows
     * @return array{recipients: array<string, array{due_at: int, document_ids: list<int>}>, skipped_confirmed: int, skipped_disabled: int}
     */
    private function remindTargets(array $rows): array {
        $open = $this->openDues($rows);
        $out = ['recipients' => [], 'skipped_confirmed' => 0, 'skipped_disabled' => 0];
        foreach ($rows as $row) {
            $uid = (string)$row->getUserId();
            if (!isset($open[$uid])) {
                $out['skipped_confirmed']++;
            } elseif (in_array($uid, $this->disabled, true)) {
                $out['skipped_disabled']++;
            } else {
                $out['recipients'][$uid] = $open[$uid];
            }
        }
        return $out;
    }

    /** @return list<string> the slots claimed, as "uid slot delivered|pending" */
    private function claims(): array {
        $out = [];
        foreach ($this->outbox as $row) {
            $out[] = $row->getUserId() . ' ' . $row->getSlot() . ' ' . ($row->getDeliveredAt() !== null ? 'delivered' : 'pending');
        }
        sort($out);
        return $out;
    }

    // ---- automatic -------------------------------------------------------------------------

    public function testThreeDaysBeforeFiresAt0900LocalWinterTime(): void {
        $this->person('lea');
        $this->now = self::FIRE_3 - 1;
        $this->assertSame(0, $this->service()->sendDue(), 'one second before 09:00 CET');
        $this->assertSame([], $this->reminded);

        $this->now = self::FIRE_3;
        $this->assertSame(1, $this->service()->sendDue());
        $this->assertSame([[self::COURSE, 'lea', self::DUE]], $this->reminded);
        $this->assertSame(['lea auto:3 delivered'], $this->claims());
    }

    public function testOnTheDueDayFiresAt0900LocalSummerTime(): void {
        $this->person('lea');
        $this->now = self::FIRE_3;
        $this->service()->sendDue();
        $this->reminded = [];

        // 09:00 CEST is 07:00 UTC; 08:59 CEST fires nothing (a fixed UTC hour would be off by one)
        $this->now = self::FIRE_0 - 1;
        $this->assertSame(0, $this->service()->sendDue());
        $this->now = self::FIRE_0;
        $this->assertSame(1, $this->service()->sendDue());
        $this->assertSame(['lea auto:0 delivered', 'lea auto:3 delivered'], $this->claims());
    }

    public function testARerunSendsNothing(): void {
        $this->person('lea');
        $this->now = self::FIRE_0;
        $this->assertSame(1, $this->service()->sendDue());
        $this->now = self::FIRE_0 + 3600;
        $this->assertSame(0, $this->service()->sendDue());
        $this->assertCount(1, $this->reminded);
    }

    public function testAThresholdBeforeTheAssignmentIsSkippedNotSentAtOnce(): void {
        // assigned two days before the due day: the three-day threshold lay before the round
        $start = self::DUE - 2 * 86400;
        $this->assign('lea', null, $start);
        $this->round('lea', 7, 1, self::DUE, $start, $start);
        $this->now = $start + 3600;
        $this->assertSame(0, $this->service()->sendDue());
        $this->assertSame([], $this->claims(), 'nothing claimed either');

        $this->now = self::FIRE_0;
        $this->assertSame(1, $this->service()->sendDue());
        $this->assertSame(['lea auto:0 delivered'], $this->claims());
    }

    public function testCronDownFourDaysGivesOneReminder(): void {
        $this->person('lea');
        // the last run was four days before the due day; the next one comes on the due day
        $this->now = self::FIRE_0 + 2 * 3600;
        $this->assertSame(1, $this->service()->sendDue());
        $this->assertCount(1, $this->reminded, 'one reminder');
        $this->assertSame(['lea auto:0 delivered', 'lea auto:3 delivered'], $this->claims(), 'both thresholds are claimed and delivered');
    }

    public function testNothingFiresADayAfterTheDueDate(): void {
        $this->person('lea');
        $this->now = self::DUE + 86400;
        $this->assertSame(0, $this->service()->sendDue());
        $this->assertSame([], $this->claims());
    }

    public function testAStaleClaimIsTakenOverAfterAnHourNotBefore(): void {
        $this->person('lea');
        $this->now = self::FIRE_3;
        $this->bellFails = true;
        $this->assertSame(0, $this->service()->sendDue());
        $this->assertSame(['lea auto:3 pending'], $this->claims(), 'claimed, not delivered');

        $this->bellFails = false;
        $this->now = self::FIRE_3 + 3599;
        $this->assertSame(0, $this->service()->sendDue(), 'a fresh claim of another run is left alone');
        $this->assertCount(1, $this->reminded);

        $this->now = self::FIRE_3 + 3600;
        $this->assertSame(1, $this->service()->sendDue());
        $this->assertSame(['lea auto:3 delivered'], $this->claims());
    }

    public function testANewVersionArmsNewSlots(): void {
        $this->person('lea');
        $this->now = self::FIRE_3;
        $this->service()->sendDue();

        // version 2 of the document: a new round with the same due day
        $this->current = [7 => $this->version(7, 2)];
        $this->round('lea', 7, 2, self::DUE, self::START + 3600);
        $this->now = self::FIRE_3 + 7200;
        $this->assertSame(1, $this->service()->sendDue());
        $this->assertCount(2, $this->reminded);
        $this->assertSame(['lea auto:3 delivered', 'lea auto:3 delivered'], $this->claims());
        $dueIds = array_map(static fn (NoticeReminder $r): int => $r->getDueId(), array_values($this->outbox));
        $this->assertSame([900, 901], $dueIds, 'the slot of the old round and of the new one');
    }

    public function testConfirmedLeftAndDisabledPeopleGetNothing(): void {
        $this->person('done');
        $this->confirmed = ['done'];
        $this->assign('gone', self::START + 60);
        $this->round('gone');
        $this->person('off');
        $this->disabled = ['off'];
        $this->person('lea');
        $this->now = self::FIRE_3;
        $this->assertSame(1, $this->service()->sendDue());
        $this->assertSame([[self::COURSE, 'lea', self::DUE]], $this->reminded);
        $this->assertSame(['lea auto:3 delivered'], $this->claims(), 'nothing claimed for the others');
    }

    public function testAnArchivedOrDraftNoticeRemindsNobody(): void {
        $this->person('lea');
        $this->now = self::FIRE_3;
        $this->courseStatus = 'archived';
        $this->assertSame(0, $this->service()->sendDue());
        $this->courseStatus = 'active';
        $this->notice->setPublishedAt(null);
        $this->assertSame(0, $this->service()->sendDue());
        $this->assertSame([], $this->reminded);
    }

    public function testOneBellPerPersonForSeveralDocuments(): void {
        $this->current = [7 => $this->version(7, 1), 8 => $this->version(8, 1)];
        $this->assign('lea');
        $this->round('lea', 7, 1, self::DUE);
        $this->round('lea', 8, 1, self::DUE - 86400); // due a day earlier
        $this->now = self::FIRE_0;
        $this->assertSame(1, $this->service()->sendDue());
        $this->assertSame([[self::COURSE, 'lea', self::DUE - 86400]], $this->reminded, 'one reminder naming the earliest open date');
        $this->assertCount(4, $this->claims(), 'both thresholds of both documents (the earlier one is overdue but within a day)');
    }

    public function testAConfirmedDocumentClaimsNoSlot(): void {
        $this->current = [7 => $this->version(7, 1), 8 => $this->version(8, 1)];
        $this->assign('lea');
        $this->round('lea', 7);
        $this->round('lea', 8);
        $this->confirmedDocs = ['lea' => [8]];
        $this->now = self::FIRE_3;
        $this->assertSame(1, $this->service()->sendDue());
        $this->assertSame(['lea auto:3 delivered'], $this->claims());
        $this->assertSame([900], array_map(static fn (NoticeReminder $r): int => $r->getDueId(), array_values($this->outbox)));
    }

    public function testARoundOfAnEarlierPeriodDoesNotFire(): void {
        // re-joined: the open period started later than the old round
        $this->assign('lea', null, self::START + 86400);
        $this->round('lea', 7, 1, self::DUE, self::START, self::START);
        $this->now = self::FIRE_3;
        $this->assertSame(0, $this->service()->sendDue());
    }

    // ---- manual ----------------------------------------------------------------------------

    public function testManualRemindersCountTheClaims(): void {
        $this->person('lea');
        $this->person('max');
        $this->person('done');
        $this->confirmed = ['done'];
        $this->person('off');
        $this->disabled = ['off'];
        $this->now = self::START + 86400;

        $result = $this->service()->remindManually(self::COURSE, 'owner');

        $this->assertSame([
            'sent' => 2, 'failed' => 0, 'skipped_confirmed' => 1, 'skipped_disabled' => 1,
            'next_possible_at' => $this->now + 3600 + 1,
        ], $result);
        $slot = 'manual:' . $this->now;
        $this->assertSame(['lea ' . $slot . ' delivered', 'max ' . $slot . ' delivered'], $this->claims(), 'sent = the people with a delivered claim');
        $this->assertSame(['lea', 'max'], array_column($this->reminded, 1));
        $this->assertSame([[ComplianceEventTypes::NOTICE_REMINDED, 'owner', ['course_id' => self::COURSE, 'count' => 2]]], $this->events, 'one audit event, ids and numbers only');
    }

    public function testTheCooldownAnswers429WithTheNextPossibleTime(): void {
        $this->person('lea');
        $this->now = self::START + 86400;
        $first = $this->now;
        $this->service()->remindManually(self::COURSE, 'owner');

        $this->now = $first + 1800;
        try {
            $this->service()->remindManually(self::COURSE, 'owner');
            $this->fail('a second reminder within the cooldown');
        } catch (NoticeException $e) {
            $this->assertSame([429, 'cooldown', ['next_possible_at' => $first + 3601]], [$e->status(), $e->errorCode(), $e->details()]);
        }
        $this->assertCount(1, $this->reminded, 'nobody reminded twice');
        $this->assertCount(1, $this->events);

        $this->now = $first + 3601;
        $this->assertSame(1, $this->service()->remindManually(self::COURSE, 'owner')['sent']);
    }

    public function testNobodyToRemindUsesNoCooldown(): void {
        $this->person('done');
        $this->confirmed = ['done'];
        $this->now = self::START + 86400;
        $result = $this->service()->remindManually(self::COURSE, 'owner');
        $this->assertSame(['sent' => 0, 'failed' => 0, 'skipped_confirmed' => 1, 'skipped_disabled' => 0, 'next_possible_at' => null], $result);
        $this->assertSame(0, $this->cooldownClaims);
        $this->assertSame([], $this->events);
    }

    public function testAFailedBellIsCountedAsFailedAndStaysPending(): void {
        $this->person('lea');
        $this->bellFails = true;
        $this->now = self::START + 86400;
        $result = $this->service()->remindManually(self::COURSE, 'owner');
        $this->assertSame([0, 1], [$result['sent'], $result['failed']]);
        $this->assertSame(['lea manual:' . $this->now . ' pending'], $this->claims());
    }

    /** A read that fails comes before the cooldown: nobody reminded, nothing used up. */
    public function testAFailingReadUsesNoCooldown(): void {
        $this->person('lea');
        $this->now = self::START + 86400;
        $this->roundsFail = true;
        try {
            $this->service()->remindManually(self::COURSE, 'owner');
            $this->fail('the read error reaches the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('database gone', $e->getMessage());
        }
        $this->assertSame(0, $this->cooldownClaims, 'no cooldown without a reminder');
        $this->assertSame([], $this->reminded);

        $this->roundsFail = false;
        $this->assertSame(1, $this->service()->remindManually(self::COURSE, 'owner')['sent'], 'the next click works');
    }

    /**
     * After the cooldown is claimed nothing throws: a person whose claim cannot be written is
     * failed, one whose delivery cannot be recorded did get the bell and counts as sent, and the
     * audit event carries what went out.
     */
    public function testAFailingWriteCostsOnePersonAndTheAuditEventStillCountsWhatWentOut(): void {
        $this->person('ada');
        $this->person('ben');
        $this->person('cem');
        $this->insertFailsFor = ['ada'];
        $this->markFailsFor = ['ben'];
        $this->now = self::START + 86400;

        $result = $this->service()->remindManually(self::COURSE, 'owner');

        $this->assertSame([2, 1], [$result['sent'], $result['failed']]);
        $this->assertSame(['ben', 'cem'], array_column($this->reminded, 1), 'ada got no bell, the others did');
        $this->assertSame([[ComplianceEventTypes::NOTICE_REMINDED, 'owner', ['course_id' => self::COURSE, 'count' => 2]]], $this->events);
        $slot = 'manual:' . $this->now;
        $this->assertSame(['ben ' . $slot . ' pending', 'cem ' . $slot . ' delivered'], $this->claims());
    }

    public function testRefusedRequestsUseNoCooldown(): void {
        $this->person('lea');
        $this->now = self::START + 86400;
        $cases = [
            ['lea', 'active', self::START, ForbiddenException::class, null],
            ['owner', 'archived', self::START, NoticeException::class, 'archived'],
            ['owner', 'active', null, NoticeException::class, 'not_published'],
        ];
        foreach ($cases as [$actor, $status, $published, $class, $code]) {
            $this->courseStatus = $status;
            $this->notice->setPublishedAt($published);
            try {
                $this->service()->remindManually(self::COURSE, $actor);
                $this->fail('refused: ' . ($code ?? $class));
            } catch (\Throwable $e) {
                $this->assertInstanceOf($class, $e);
                if ($code !== null) {
                    $this->assertSame([$code, 409], [$e->errorCode(), $e->status()]);
                }
            }
        }
        $this->assertSame(0, $this->cooldownClaims);
        $this->assertSame([], $this->reminded);
    }

    public function testTheNextPossibleTime(): void {
        $this->assertNull(NoticeReminderService::nextPossibleAt(null, 3600, 1000));
        $this->assertSame(5601, NoticeReminderService::nextPossibleAt(2000, 3600, 3000));
        $this->assertNull(NoticeReminderService::nextPossibleAt(2000, 3600, 5601));
    }

    public function testTheCooldownComesFromTheAppValue(): void {
        $values = ['30' => 1800, '0' => 0, 'x' => 3600, '99999' => 86400];
        foreach ($values as $stored => $seconds) {
            $config = $this->createMock(IAppConfig::class);
            $config->method('getValueString')->willReturn((string)$stored);
            $this->assertSame($seconds, NoticeReminderService::cooldownSeconds($config), 'stored ' . $stored);
        }
    }
}

/**
 * The minimal IUser stub of the unit tests (tests/Support/PhpUnitStubs.php) has no isEnabled()
 * (see TechnicalTicketsAdminTestUser); on a real Nextcloud IUser has it.
 */
interface NoticeReminderTestUser extends IUser {
    public function isEnabled();
}
