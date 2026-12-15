<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\BackgroundJob\NoticeSyncJob;
use OCA\Learning\Db\Course;
use OCA\Learning\Db\Notice;
use OCA\Learning\Db\NoticeMapper;
use OCA\Learning\Service\Notice\NoticeAssignmentService;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCA\Learning\Service\Notice\NoticeException;
use OCA\Learning\Service\Notice\NoticeLock;
use OCA\Learning\Service\Notice\NoticeSyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The notice sync job: every published notice of a course that is not archived is reconciled
 * (counting a missing group's runs: detectedBy 'job') and checked for changes made in Files, under
 * its lock, which is only tried (a busy notice waits for the next run). One failing notice never
 * stops the others; after 60 seconds the run stops and the next one goes on where it stopped.
 * "Sync now" waits for the lock and never counts a missing group's runs.
 */
#[AllowMockObjectsWithoutExpectations]
class NoticeSyncServiceTest extends TestCase {
    /** @var list<int> */
    private array $courseIds = [];
    /** @var list<array{string, int, string}> calls: what, course, detectedBy */
    private array $calls = [];
    /** @var array<int, true> */
    private array $failing = [];
    /** @var array<int, true> */
    private array $busy = [];
    private int $cursor = 0;
    private int $now = 1_000;
    /** seconds each notice takes */
    private int $cost = 0;
    private ?string $held = null;

    private function service(): NoticeSyncService {
        $assignments = $this->createMock(NoticeAssignmentService::class);
        $assignments->method('syncableCourse')->willReturnCallback(static fn (int $id): Course => Course::fromRow(['id' => $id, 'instructor_id' => 'owner', 'course_type' => 'notice']));
        $assignments->method('noticeOf')->willReturnCallback(static fn (Course $c): Notice => Notice::fromRow(['id' => 1, 'course_id' => $c->getId(), 'published_at' => 5]));
        $assignments->method('reconcileLocked')->willReturnCallback(function (Course $c, Notice $n, string $by): array {
            $this->assertNotNull($this->held, 'under the lock');
            $this->calls[] = ['reconcile', (int)$c->getId(), $by];
            $this->now += $this->cost;
            if (isset($this->failing[(int)$c->getId()])) {
                throw new \RuntimeException('directory down');
            }
            return ['opened' => 0, 'closed' => 0];
        });
        $assignments->method('linkedGroups')->willReturn([[], []]);
        $documents = $this->createMock(NoticeDocumentService::class);
        $documents->method('detectExternalChangesLocked')->willReturnCallback(function (Course $c): int {
            $this->assertNotNull($this->held, 'under the same lock');
            $this->calls[] = ['detect', (int)$c->getId(), ''];
            return 0;
        });
        $documents->method('managedNotice')->willReturnCallback(static fn (int $id): Course => Course::fromRow(['id' => $id, 'instructor_id' => 'owner', 'course_type' => 'notice', 'status' => $id === 13 ? 'archived' : 'active']));

        $notices = $this->createMock(NoticeMapper::class);
        $notices->method('findSyncableCourseIds')->willReturnCallback(fn (int $after, int $limit): array => array_values(array_filter($this->courseIds, static fn (int $id): bool => $id > $after)));

        $provider = $this->createMock(ILockingProvider::class);
        $provider->method('acquireLock')->willReturnCallback(function (string $key): void {
            $id = (int)substr($key, strlen('learning/notice/'));
            if ($this->held !== null || isset($this->busy[$id])) {
                throw new LockedException($key);
            }
            $this->held = $key;
        });
        $provider->method('releaseLock')->willReturnCallback(function (): void {
            $this->held = null;
        });
        $lock = new class($provider) extends NoticeLock {
            protected function waitMs(): int {
                return 0;
            }
        };

        $config = $this->createMock(IAppConfig::class);
        $config->method('getValueInt')->willReturnCallback(fn (): int => $this->cursor);
        $config->method('setValueInt')->willReturnCallback(function (string $app, string $key, int $value): bool {
            $this->assertSame([NoticeSyncService::CURSOR_KEY], [$key]);
            $this->cursor = $value;
            return true;
        });
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturnCallback(fn (): int => $this->now);

        return new NoticeSyncService($assignments, $documents, $notices, $lock, $config, $time, $this->createMock(LoggerInterface::class));
    }

    public function testEveryNoticeIsReconciledAsTheJobAndCheckedForChanges(): void {
        $this->courseIds = [3, 8];
        $stats = $this->service()->runBatch();
        $this->assertSame([['reconcile', 3, 'job'], ['detect', 3, ''], ['reconcile', 8, 'job'], ['detect', 8, '']], $this->calls);
        $this->assertSame(['courses' => 2, 'skipped' => 0, 'failed' => 0, 'done' => true], $stats);
        $this->assertSame(0, $this->cursor, 'all reached: the next run starts from the beginning');
    }

    public function testAFailingNoticeDoesNotStopTheOthers(): void {
        $this->courseIds = [3, 8, 9];
        $this->failing = [8 => true];
        $stats = $this->service()->runBatch();
        $this->assertSame([3, 8, 9], array_values(array_unique(array_column($this->calls, 1))));
        $this->assertSame(['courses' => 2, 'skipped' => 0, 'failed' => 1, 'done' => true], $stats);
        $this->assertNull($this->held, 'the lock is released after the failure');
    }

    public function testABusyNoticeIsLeftForTheNextRun(): void {
        $this->courseIds = [3, 8];
        $this->busy = [3 => true];
        $stats = $this->service()->runBatch();
        $this->assertSame([['reconcile', 8, 'job'], ['detect', 8, '']], $this->calls);
        $this->assertSame(1, $stats['skipped']);
    }

    public function testTheRunStopsAfterItsBudgetAndTheNextGoesOnFromThere(): void {
        $this->courseIds = [3, 8, 9];
        $this->cost = 40; // two notices exceed the 60 seconds
        $stats = $this->service()->runBatch();
        $this->assertSame([3, 8], array_values(array_unique(array_column($this->calls, 1))));
        $this->assertFalse($stats['done']);
        $this->assertSame(8, $this->cursor);

        $this->calls = [];
        $this->service()->runBatch();
        $this->assertSame([9], array_values(array_unique(array_column($this->calls, 1))));
        $this->assertSame(0, $this->cursor);
    }

    public function testSyncNowWaitsForTheLockAndNeverCountsMissingGroups(): void {
        $result = $this->service()->syncNow(5, 'owner');
        $this->assertSame([['reconcile', 5, 'action'], ['detect', 5, '']], $this->calls);
        $this->assertSame(['opened' => 0, 'closed' => 0, 'versions' => 0], $result);
    }

    public function testAnArchivedNoticeIsNotSynced(): void {
        try {
            $this->service()->syncNow(13, 'owner');
            $this->fail('expected archived');
        } catch (NoticeException $e) {
            $this->assertSame(['archived', 409], [$e->errorCode(), $e->status()]);
        }
        $this->assertSame([], $this->calls);
    }

    public function testTheJobRunsEveryFifteenMinutesAndNeverThrows(): void {
        $sync = $this->createMock(NoticeSyncService::class);
        $sync->method('runBatch')->willThrowException(new \RuntimeException('database gone'));
        $job = new NoticeSyncJob($this->createMock(ITimeFactory::class), $sync, $this->createMock(LoggerInterface::class));
        $this->assertSame(900, $job->getInterval());
        $run = new \ReflectionMethod($job, 'run');
        $run->invoke($job, null);
        $this->addToAssertionCount(1); // reached: the exception was logged, not thrown
    }
}
