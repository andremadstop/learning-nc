<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\BackgroundJob;

use OCA\Learning\BackgroundJob\KnowledgeFolderIndexJob;
use OCA\Learning\Db\KnowledgeFolder;
use OCA\Learning\Service\KnowledgeFolderService;
use OCA\Learning\Tests\Support\InMemoryKnowledgeFolderMapper;
use OCA\Learning\Tests\Support\InMemoryRagChunkMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** The job around KnowledgeFolderService: order, claims, per-run limits and isolation of failures. */
#[AllowMockObjectsWithoutExpectations]
final class KnowledgeFolderIndexJobTest extends TestCase {
    private const NOW = 1_760_000_000;

    private InMemoryKnowledgeFolderMapper $folders;
    private InMemoryRagChunkMapper $chunks;
    private KnowledgeFolderService&MockObject $service;
    private KnowledgeFolderIndexJob $job;
    /** @var list<string> "index:<id>:<force>" / "check:<id>" in call order */
    private array $calls = [];

    protected function setUp(): void {
        $this->folders = new InMemoryKnowledgeFolderMapper();
        $this->chunks = new InMemoryRagChunkMapper();
        $this->service = $this->createMock(KnowledgeFolderService::class);
        $this->service->method('index')->willReturnCallback(function (KnowledgeFolder $f, bool $force): void {
            $this->calls[] = 'index:' . $f->getId() . ':' . ($force ? 'force' : 'diff');
        });
        $this->service->method('accessCheck')->willReturnCallback(function (KnowledgeFolder $f): void {
            $this->calls[] = 'check:' . $f->getId();
            $f->setLastCheckedAt(self::NOW); // as the real accessCheck does
        });
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $this->job = new KnowledgeFolderIndexJob($time, $this->folders, $this->chunks, $this->service, $this->createMock(LoggerInterface::class));
    }

    private function runJob(): void {
        $run = new \ReflectionMethod($this->job, 'run');
        $run->invoke($this->job, null);
    }

    private function folder(string $status, int $fileId = 1, ?int $requested = null, ?int $checked = null, ?int $indexed = null, ?int $claimed = null): KnowledgeFolder {
        $f = $this->folders->add(8, 'lead', $fileId, $status);
        $f->setRequestedAt($requested);
        $f->setLastCheckedAt($checked);
        $f->setLastIndexedAt($indexed);
        $f->setClaimedAt($claimed);
        return $f;
    }

    public function testQueuedFoldersGoFirstOldestRequestFirstAndAtMostTwoPerRun(): void {
        $newest = $this->folder('queued', 1, self::NOW - 10, self::NOW - 60);
        $oldest = $this->folder('queued', 2, self::NOW - 300, self::NOW - 60);
        $middle = $this->folder('queued', 3, self::NOW - 100, self::NOW - 60);
        $due = $this->folder('ok', 4, null, self::NOW - 7200, self::NOW - 60);

        $this->runJob();

        $this->assertSame([
            'index:' . $oldest->getId() . ':force',
            'index:' . $middle->getId() . ':force',
            'check:' . $due->getId(),
        ], $this->calls, 'queued first, two per run, then the access check');
        $this->assertSame('queued', $newest->getStatus(), 'the third waits for the next run');
        $this->assertSame('indexing', $oldest->getStatus());
        $this->assertSame(self::NOW, $oldest->getClaimedAt());
    }

    public function testAFolderWithAFingerprintIsIndexedByDifferenceOnly(): void {
        $f = $this->folder('queued', 1, self::NOW - 10);
        $f->setFingerprint('abc');

        $this->runJob();

        $this->assertSame(['index:' . $f->getId() . ':diff'], $this->calls);
    }

    public function testADeadRunIsReclaimedAfterAnHourButARunningOneIsLeftAlone(): void {
        $dead = $this->folder('indexing', 1, null, null, null, self::NOW - KnowledgeFolderService::STALE_CLAIM_SECONDS - 1);
        $running = $this->folder('indexing', 2, null, null, null, self::NOW - 600);

        $this->runJob();

        $this->assertSame(['index:' . $dead->getId() . ':force'], $this->calls);
        $this->assertSame(self::NOW, $dead->getClaimedAt(), 'reclaimed: claim time renewed');
        $this->assertSame(self::NOW - 600, $running->getClaimedAt());
    }

    public function testAccessChecksRunInBatchesUntilNobodyIsDueSoTheRevocationWindowDoesNotGrow(): void {
        $fresh = $this->folder('ok', 1, null, self::NOW - 600, self::NOW - 600);
        for ($i = 0; $i < 45; $i++) {
            $this->folder('ok', 100 + $i, null, self::NOW - 4000 - $i, self::NOW - 4000);
        }

        $this->runJob();

        $checked = array_values(array_filter($this->calls, static fn(string $c): bool => str_starts_with($c, 'check:')));
        $this->assertCount(45, $checked, 'more than one batch of ' . KnowledgeFolderIndexJob::ACCESS_CHECKS_PER_RUN);
        $this->assertSame($checked, array_values(array_unique($checked)), 'each folder once per run');
        $this->assertNotContains('check:' . $fresh->getId(), $checked, 'checked ten minutes ago: not yet due');
    }

    public function testAFolderThatCannotBeStampedDoesNotLoopTheAccessChecksForever(): void {
        $service = $this->createMock(KnowledgeFolderService::class);
        $n = 0;
        $service->method('accessCheck')->willReturnCallback(function () use (&$n): void {
            $n++; // never stamps last_checked_at (storage down)
        });
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $job = new KnowledgeFolderIndexJob($time, $this->folders, $this->chunks, $service, $this->createMock(LoggerInterface::class));
        for ($i = 0; $i < 3; $i++) {
            $this->folder('ok', 200 + $i, null, null, self::NOW - 600);
        }

        $run = new \ReflectionMethod($job, 'run');
        $run->invoke($job, null);

        $this->assertSame(3, $n);
    }

    public function testManyUnstampableFoldersAtTheHeadDoNotStarveTheDueOnesBehindThem(): void {
        $service = $this->createMock(KnowledgeFolderService::class);
        $checked = [];
        $service->method('accessCheck')->willReturnCallback(function (KnowledgeFolder $f) use (&$checked): void {
            $checked[] = $f->getFileId();
            if ($f->getFileId() >= 300) {
                $f->setLastCheckedAt(self::NOW); // only these can be stamped; 200..224 have storage down
            }
        });
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $job = new KnowledgeFolderIndexJob($time, $this->folders, $this->chunks, $service, $this->createMock(LoggerInterface::class));
        for ($i = 0; $i < 25; $i++) {
            $this->folder('ok', 200 + $i, null, null, self::NOW - 600);
        }
        for ($i = 0; $i < 5; $i++) {
            $this->folder('ok', 300 + $i, null, self::NOW - 4000, self::NOW - 600);
        }

        $run = new \ReflectionMethod($job, 'run');
        $run->invoke($job, null);

        $this->assertSame(30, count($checked));
        $this->assertSame(30, count(array_unique($checked)), 'each folder once');
        foreach ([300, 301, 302, 303, 304] as $fileId) {
            $this->assertContains($fileId, $checked);
        }
    }

    public function testAgeBasedReindexTakesTwoFoldersIndexedMoreThanADayAgo(): void {
        $stale = [];
        for ($i = 0; $i < 3; $i++) {
            $stale[] = $this->folder('ok', 10 + $i, null, self::NOW - 60, self::NOW - 90000 - $i);
        }
        $recent = $this->folder('ok', 99, null, self::NOW - 60, self::NOW - 3600);

        $this->runJob();

        $indexed = array_values(array_filter($this->calls, static fn(string $c): bool => str_starts_with($c, 'index:')));
        $this->assertCount(KnowledgeFolderIndexJob::REINDEX_PER_RUN, $indexed);
        foreach ($indexed as $call) {
            $this->assertStringEndsWith(':diff', $call);
            $this->assertStringNotContainsString('index:' . $recent->getId() . ':', $call);
        }
    }

    public function testTheOrphanSweepRunsEveryTime(): void {
        $this->runJob();
        $this->runJob();

        $this->assertSame(2, $this->chunks->orphanSweeps);
    }

    public function testTheOrphanSweepSparesChunksYoungerThanTheClaimWindow(): void {
        $fresh = new \OCA\Learning\Db\RagChunk();
        $fresh->setSourceType(\OCA\Learning\Service\RagImportService::SOURCE_TYPE_KNOWLEDGE_FOLDER);
        $fresh->setKnowledgeFolderId(999); // folder created by another worker after the id read
        $fresh->setCreatedAt(self::NOW - 60);
        $old = new \OCA\Learning\Db\RagChunk();
        $old->setSourceType(\OCA\Learning\Service\RagImportService::SOURCE_TYPE_KNOWLEDGE_FOLDER);
        $old->setKnowledgeFolderId(998);
        $old->setCreatedAt(self::NOW - KnowledgeFolderService::STALE_CLAIM_SECONDS - 1);
        $this->chunks->insert($fresh);
        $this->chunks->insert($old);

        $this->runJob();

        $this->assertSame(self::NOW - KnowledgeFolderService::STALE_CLAIM_SECONDS, $this->chunks->lastSweepBefore);
        $this->assertCount(1, $this->chunks->rows);
        $this->assertSame(999, $this->chunks->rows[0]->getKnowledgeFolderId());
    }

    public function testAQueuedFolderBehindABacklogStillGetsItsAccessCheck(): void {
        // Three queued: two get the index slots, the third waits. Its old chunks keep being served,
        // so the hourly access check has to reach it too.
        $this->folder('queued', 1, self::NOW - 300, self::NOW - 60);
        $this->folder('queued', 2, self::NOW - 200, self::NOW - 60);
        $waiting = $this->folder('queued', 3, self::NOW - 100, self::NOW - 7200);

        $this->runJob();

        $this->assertContains('check:' . $waiting->getId(), $this->calls);
        $this->assertSame('queued', $waiting->getStatus());
    }

    public function testOneFailingFolderDoesNotStopTheOthers(): void {
        $this->service = $this->createMock(KnowledgeFolderService::class);
        $this->service->method('index')->willReturnCallback(function (KnowledgeFolder $f): void {
            $this->calls[] = 'index:' . $f->getId();
            if ($f->getFileId() === 1) {
                throw new \RuntimeException('boom');
            }
        });
        $this->service->method('accessCheck')->willReturnCallback(function (KnowledgeFolder $f): void {
            $this->calls[] = 'check:' . $f->getId();
            $f->setLastCheckedAt(self::NOW); // as the real accessCheck does
        });
        $time = $this->createMock(ITimeFactory::class);
        $time->method('getTime')->willReturn(self::NOW);
        $this->job = new KnowledgeFolderIndexJob($time, $this->folders, $this->chunks, $this->service, $this->createMock(LoggerInterface::class));
        $failing = $this->folder('queued', 1, self::NOW - 300);
        $healthy = $this->folder('queued', 2, self::NOW - 200);
        $due = $this->folder('ok', 3, null, self::NOW - 7200, self::NOW - 60);

        $this->runJob();

        $this->assertSame(['index:' . $failing->getId(), 'index:' . $healthy->getId(), 'check:' . $due->getId()], $this->calls);
        $this->assertSame('error', $failing->getStatus());
        $this->assertSame('index_failed', $failing->getErrorCode());
        $this->assertNull($failing->getClaimedAt());
    }
}
