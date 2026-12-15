<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Service\Notice\NoticeEvidenceStore;
use OCA\Learning\Service\Notice\NoticeLock;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Course type "notice": the evidence copies (E2). A copy is written once under the sha256 of its
 * bytes in notices-<courseId>; a complete copy is never overwritten (two versions with the same
 * bytes share it), only one of another size (an interrupted write). The name must be a sha256, so
 * no path can be smuggled in. The sweep runs per course under the course's lock and skips a course
 * whose lock is taken: an upload writes its copy before the row that names it, under that lock.
 * The sweep against a real database runs in the integration test (NoticeDocumentTest).
 */
#[AllowMockObjectsWithoutExpectations]
final class NoticeEvidenceStoreTest extends TestCase {
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    /** sha256('abc'): put() checks the bytes it stores */
    private const ABC = 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad';

    private IAppData $appData;
    private ISimpleFolder $folder;

    protected function setUp(): void {
        $this->appData = $this->createMock(IAppData::class);
        $this->folder = $this->createMock(ISimpleFolder::class);
    }

    private function store(?IDBConnection $db = null, ?ILockingProvider $locking = null): NoticeEvidenceStore {
        return new NoticeEvidenceStore(
            $this->appData,
            $db ?? $this->createStub(IDBConnection::class),
            $this->createStub(LoggerInterface::class),
            new NoticeLock($locking ?? $this->createStub(ILockingProvider::class)),
        );
    }

    /** @return resource */
    private function stream(string $bytes) {
        $handle = fopen('php://memory', 'r+');
        $this->assertIsResource($handle);
        fwrite($handle, $bytes);
        rewind($handle);
        return $handle;
    }

    public function testTheFirstCopyCreatesTheCourseFolderAndTheFile(): void {
        $this->appData->expects($this->once())->method('getFolder')->with('notices-42')->willThrowException(new NotFoundException());
        $this->appData->expects($this->once())->method('newFolder')->with('notices-42')->willReturn($this->folder);
        $this->folder->method('fileExists')->willReturn(false);
        $written = null;
        $this->folder->expects($this->once())->method('newFile')->willReturnCallback(function (string $name, $data) use (&$written): ISimpleFile {
            $written = [$name, stream_get_contents($data)];
            return $this->createMock(ISimpleFile::class);
        });
        $this->store()->put(42, self::ABC, $this->stream('abc'), 3);
        $this->assertSame([self::ABC, 'abc'], $written);
    }

    /**
     * Codex review: the caller hashed the file, then opened it again for the copy, and the file
     * was saved in between. Bytes that are not the named ones are never stored under that name.
     *
     * @return array<string, array{string, int}>
     */
    public static function otherBytes(): array {
        return [
            'other bytes, same length' => ['abd', 3],
            'other length' => ['abcd', 3],
            'shorter' => ['ab', 3],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('otherBytes')]
    public function testOtherBytesThanTheNamedOnesAreRefused(string $bytes, int $size): void {
        $this->appData->method('getFolder')->willReturn($this->folder);
        $this->folder->method('fileExists')->willReturn(false);
        $this->folder->expects($this->never())->method('newFile');
        $this->expectException(\RuntimeException::class);
        $this->store()->put(42, self::ABC, $this->stream($bytes), $size);
    }

    public function testACompleteCopyIsNeverOverwritten(): void {
        $this->appData->method('getFolder')->willReturn($this->folder);
        $this->folder->method('fileExists')->willReturn(true);
        $existing = $this->createMock(ISimpleFile::class);
        $existing->method('getSize')->willReturn(3);
        $existing->expects($this->never())->method('putContent');
        $this->folder->method('getFile')->willReturn($existing);
        $this->folder->expects($this->never())->method('newFile');
        $this->store()->put(42, self::ABC, $this->stream('abc'), 3);
    }

    public function testAnIncompleteCopyIsReplaced(): void {
        $this->appData->method('getFolder')->willReturn($this->folder);
        $this->folder->method('fileExists')->willReturn(true);
        $existing = $this->createMock(ISimpleFile::class);
        $existing->method('getSize')->willReturn(1);
        $written = null;
        $existing->expects($this->once())->method('putContent')->willReturnCallback(function ($data) use (&$written): void {
            $written = stream_get_contents($data);
        });
        $this->folder->method('getFile')->willReturn($existing);
        $this->store()->put(42, self::ABC, $this->stream('abc'), 3);
        $this->assertSame('abc', $written);
    }

    /** @return array<string, array{string}> */
    public static function notASha(): array {
        return [
            'path' => ['../../secret'],
            'upper case' => [strtoupper(self::SHA)],
            'too short' => [substr(self::SHA, 1)],
            'trailing newline' => [self::SHA . "\n"],
            'empty' => [''],
        ];
    }

    #[DataProvider('notASha')]
    public function testOnlyASha256NamesACopy(string $name): void {
        $this->appData->expects($this->never())->method('getFolder');
        $this->appData->expects($this->never())->method('newFolder');
        try {
            $this->store()->put(42, $name, $this->stream('abc'), 3);
            $this->fail('put accepted ' . json_encode($name));
        } catch (\InvalidArgumentException $e) {
            $this->addToAssertionCount(1);
        }
        $this->assertFalse($this->store()->has(42, $name, 3));
        $this->expectException(\InvalidArgumentException::class);
        $this->store()->read(42, $name);
    }

    public function testHasNeedsTheCompleteSize(): void {
        $this->appData->method('getFolder')->willReturn($this->folder);
        $this->folder->method('fileExists')->willReturn(true);
        $file = $this->createMock(ISimpleFile::class);
        $file->method('getSize')->willReturn(3);
        $this->folder->method('getFile')->willReturn($file);
        $this->assertTrue($this->store()->has(42, self::SHA, 3));
        $this->assertFalse($this->store()->has(42, self::SHA, 4));
    }

    public function testHasAndReadDoNotCreateAFolder(): void {
        $this->appData->method('getFolder')->willThrowException(new NotFoundException());
        $this->appData->expects($this->never())->method('newFolder');
        $this->assertFalse($this->store()->has(42, self::SHA, 3));
        $this->expectException(NotFoundException::class);
        $this->store()->read(42, self::SHA);
    }

    public function testReadReturnsTheStoredStream(): void {
        $this->appData->method('getFolder')->willReturn($this->folder);
        $file = $this->createMock(ISimpleFile::class);
        $stream = $this->stream('abc');
        $file->method('read')->willReturn($stream);
        $this->folder->expects($this->once())->method('getFile')->with(self::SHA)->willReturn($file);
        $this->assertSame('abc', stream_get_contents($this->store()->read(42, self::SHA)));
    }
    // ---- sweepOrphans under the course's lock ----

    /** A course folder notices-42 whose course is gone, with one old copy. */
    private function courseFolderWithAnOldCopy(): ISimpleFolder {
        $copy = $this->createMock(ISimpleFile::class);
        $copy->method('getName')->willReturn(self::SHA);
        $copy->method('getMTime')->willReturn(time() - 86400);
        $folder = $this->createMock(ISimpleFolder::class);
        $folder->method('getName')->willReturn('notices-42');
        $folder->method('getDirectoryListing')->willReturn([$copy]);
        $this->appData->method('getDirectoryListing')->willReturn([$folder]);
        return $folder;
    }

    /**
     * While an upload holds the course's lock its copy may exist without the row that will name
     * it (also an old copy it reuses): the sweep leaves the course alone and asks nothing.
     */
    public function testTheSweepSkipsACourseWhoseLockIsTaken(): void {
        $folder = $this->courseFolderWithAnOldCopy();
        $folder->expects($this->never())->method('delete');
        $locking = $this->createMock(ILockingProvider::class);
        $locking->expects($this->once())->method('acquireLock')->with('learning/notice/42', ILockingProvider::LOCK_EXCLUSIVE)
            ->willThrowException(new LockedException('learning/notice/42'));
        $locking->expects($this->never())->method('releaseLock');
        $db = new FakeDbConnection();

        $this->assertSame(['folders' => 0, 'files' => 0], $this->store($db, $locking)->sweepOrphans());
        $this->assertSame([], $db->issuedBuilders, 'no query while the course is locked');
    }

    public function testTheSweepRemovesUnnamedOldCopiesUnderTheLock(): void {
        $folder = $this->courseFolderWithAnOldCopy();
        $folder->expects($this->never())->method('delete');
        $held = false;
        $locking = $this->createMock(ILockingProvider::class);
        $locking->expects($this->once())->method('acquireLock')->willReturnCallback(static function () use (&$held): void {
            $held = true;
        });
        $locking->expects($this->once())->method('releaseLock')->willReturnCallback(static function () use (&$held): void {
            $held = false;
        });
        $copy = $folder->getDirectoryListing()[0];
        $copy->expects($this->once())->method('delete')->willReturnCallback(function () use (&$held): void {
            $this->assertTrue($held, 'deleted under the lock');
        });
        // the notice exists; no version row names the copy
        $db = new FakeDbConnection([new FakeQueryBuilder(FakeResult::fromFetch(['id' => 1])), new FakeQueryBuilder(new FakeResult())]);

        $this->assertSame(['folders' => 0, 'files' => 1], $this->store($db, $locking)->sweepOrphans());
        $this->assertFalse($held, 'released');
    }
}
