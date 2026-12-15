<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Service\Notice\NoticeDeadline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Deadlines are calendar days of the notice's zone: the round ends at 23:59:59 local time on the
 * n-th day after the local start day, across both daylight saving changes. The expected values
 * are written as UTC wall times (gmmktime), independent of the code under test, and the PHP
 * process zone is set to something far away so that a dependency on it shows.
 */
class NoticeDeadlineTest extends TestCase {
    private string $phpDefault;

    protected function setUp(): void {
        $this->phpDefault = date_default_timezone_get();
        // UTC+14: any use of the process zone instead of the notice zone moves the day.
        date_default_timezone_set('Pacific/Kiritimati');
    }

    protected function tearDown(): void {
        date_default_timezone_set($this->phpDefault);
    }

    /** @return array<string, array{int, int, string, int}> start, days, zone, expected due (all UTC epochs) */
    public static function dueDates(): array {
        return [
            // 2026-07-01 00:30 in Berlin is still 30 June in UTC: the local day counts.
            '0 days = end of the local start day' => [gmmktime(22, 30, 0, 6, 30, 2026), 0, 'Europe/Berlin', gmmktime(21, 59, 59, 7, 1, 2026)],
            // 20 March 12:00 CET + 10 days = 30 March 23:59:59 CEST (spring change on 29 March)
            '10 days across the spring change' => [gmmktime(11, 0, 0, 3, 20, 2026), 10, 'Europe/Berlin', gmmktime(21, 59, 59, 3, 30, 2026)],
            // 20 October 08:00 CEST + 10 days = 30 October 23:59:59 CET (autumn change on 25 October)
            '10 days across the autumn change' => [gmmktime(6, 0, 0, 10, 20, 2026), 10, 'Europe/Berlin', gmmktime(22, 59, 59, 10, 30, 2026)],
            // 28 March 23:30 CET + 1 day = 29 March, the 23-hour day, ends 23:59:59 CEST
            '1 day onto the short day' => [gmmktime(22, 30, 0, 3, 28, 2026), 1, 'Europe/Berlin', gmmktime(21, 59, 59, 3, 29, 2026)],
            '365 days' => [gmmktime(10, 0, 0, 1, 15, 2026), 365, 'Europe/Berlin', gmmktime(22, 59, 59, 1, 15, 2027)],
            'UTC' => [gmmktime(10, 0, 0, 1, 15, 2026), 10, 'UTC', gmmktime(23, 59, 59, 1, 25, 2026)],
            'invalid zone counts as UTC' => [gmmktime(0, 30, 0, 7, 1, 2026), 0, 'Mars/Olympus', gmmktime(23, 59, 59, 7, 1, 2026)],
            'empty zone counts as UTC' => [gmmktime(0, 30, 0, 7, 1, 2026), 2, '', gmmktime(23, 59, 59, 7, 3, 2026)],
        ];
    }

    #[DataProvider('dueDates')]
    public function testDueAt(int $start, int $days, string $zone, int $expected): void {
        $this->assertSame($expected, NoticeDeadline::dueAt($start, $days, $zone));
    }

    public function testTheDueTimeIsAlways235959LocalAcrossAYear(): void {
        $zone = new \DateTimeZone('Europe/Berlin');
        $start = gmmktime(9, 0, 0, 1, 1, 2026);
        for ($days = 0; $days <= 365; $days++) {
            $due = (new \DateTimeImmutable('@' . NoticeDeadline::dueAt($start, $days, 'Europe/Berlin')))->setTimezone($zone);
            $this->assertSame('23:59:59', $due->format('H:i:s'), "day $days");
            $expectedDay = (new \DateTimeImmutable('2026-01-01', $zone))->modify("+$days days")->format('Y-m-d');
            $this->assertSame($expectedDay, $due->format('Y-m-d'), "day $days");
        }
    }

    public function testTheProcessZoneDoesNotMatter(): void {
        $start = gmmktime(11, 0, 0, 3, 20, 2026);
        $first = NoticeDeadline::dueAt($start, 10, 'Europe/Berlin');
        date_default_timezone_set('America/Los_Angeles');
        $this->assertSame($first, NoticeDeadline::dueAt($start, 10, 'Europe/Berlin'));
        $this->assertSame('UTC', NoticeDeadline::timezone(), 'no candidate: UTC, not the process zone');
    }

    public function testReminderAtIsNineLocalOnTheDayBefore(): void {
        $due = gmmktime(21, 59, 59, 3, 30, 2026); // 30 March 23:59:59 CEST
        // 3 days before = 27 March, still winter time: 09:00 CET = 08:00 UTC
        $this->assertSame(gmmktime(8, 0, 0, 3, 27, 2026), NoticeDeadline::reminderAt($due, 3, 'Europe/Berlin'));
        // the due day itself: 09:00 CEST = 07:00 UTC
        $this->assertSame(gmmktime(7, 0, 0, 3, 30, 2026), NoticeDeadline::reminderAt($due, 0, 'Europe/Berlin'));
        $this->assertSame(gmmktime(9, 0, 0, 3, 30, 2026), NoticeDeadline::reminderAt(gmmktime(23, 59, 59, 3, 30, 2026), 0, 'nonsense'));
    }
}
