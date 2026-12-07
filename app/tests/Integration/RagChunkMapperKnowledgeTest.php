<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Db\KnowledgeFolder;
use OCA\Learning\Db\KnowledgeFolderMapper;
use OCA\Learning\Db\RagChunk;
use OCA\Learning\Db\RagChunkMapper;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * The knowledge-folder search filter and the folder deletes on the real database (PostgreSQL and
 * MariaDB, scripts/nc-integration.sh): the default search never returns knowledge chunks, the
 * tutor's search returns them only while their folder row exists in the course.
 */
final class RagChunkMapperKnowledgeTest extends TestCase {
	private const COURSE_ID = 990571;
	private const OTHER_COURSE_ID = 990572;

	private RagChunkMapper $chunks;
	private KnowledgeFolderMapper $folders;
	private KnowledgeFolder $folder;
	private KnowledgeFolder $otherCourseFolder;

	protected function setUp(): void {
		$this->chunks = Server::get(RagChunkMapper::class);
		$this->folders = Server::get(KnowledgeFolderMapper::class);
		$this->cleanUp();
		$this->folder = $this->insertFolder(self::COURSE_ID, 910001);
		$this->otherCourseFolder = $this->insertFolder(self::OTHER_COURSE_ID, 910002);
		$this->insertChunk(self::COURSE_ID, 'document', 'zones course material', null);
		$this->insertChunk(self::COURSE_ID, 'knowledge_folder', 'zones knowledge excerpt', (int)$this->folder->getId());
		// A knowledge chunk whose folder row does not exist (a removal that raced the index run) or is of another course.
		$this->insertChunk(self::COURSE_ID, 'knowledge_folder', 'zones orphan excerpt', 999999999);
		$this->insertChunk(self::COURSE_ID, 'knowledge_folder', 'zones foreign folder excerpt', (int)$this->otherCourseFolder->getId());
	}

	protected function tearDown(): void {
		$this->cleanUp();
	}

	/** @return list<string> */
	private function texts(bool $include): array {
		$texts = array_map(
			static fn (array $row): string => (string)$row['chunk']->getText(),
			$this->chunks->searchByKeywords(self::COURSE_ID, ['zones'], 10, $include)
		);
		sort($texts);
		return $texts;
	}

	public function testTheDefaultSearchNeverReturnsKnowledgeChunks(): void {
		$this->assertSame(['zones course material'], $this->texts(false));
	}

	public function testTheTutorSearchReturnsOnlyChunksOfAFolderOfThisCourse(): void {
		$this->assertSame(['zones course material', 'zones knowledge excerpt'], $this->texts(true));
	}

	public function testWithoutAnyFolderRowTheTutorSearchExcludesThemToo(): void {
		$this->folders->delete($this->folder);
		$this->assertSame(['zones course material'], $this->texts(true));
	}

	public function testDeleteByKnowledgeFolderIsScopedToTheCourse(): void {
		$this->assertSame(0, $this->chunks->deleteByKnowledgeFolder((int)$this->folder->getId(), self::OTHER_COURSE_ID));
		$this->assertSame(1, $this->chunks->deleteByKnowledgeFolder((int)$this->folder->getId(), self::COURSE_ID));
		$this->assertSame(['zones course material'], $this->texts(true));
	}

	public function testTheOrphanSweepRemovesOnlyChunksWithoutAFolderRow(): void {
		$this->chunks->deleteOrphanKnowledgeChunks();
		$left = array_map(
			static fn (array $row): string => (string)$row['chunk']->getText(),
			$this->chunks->searchByKeywords(self::COURSE_ID, ['zones'], 10, true)
		);
		sort($left);
		$this->assertSame(['zones course material', 'zones knowledge excerpt'], $left);
		$this->assertSame(0, $this->chunks->deleteByKnowledgeFolderIds([999999999]), 'the orphan is already gone');
	}

	private function insertFolder(int $courseId, int $fileId): KnowledgeFolder {
		$f = new KnowledgeFolder();
		$f->setCourseId($courseId);
		$f->setOwnerUid('kf-integration');
		$f->setFileId($fileId);
		$f->setFolderName('Integration');
		$f->setStatus('ok');
		$f->setChunkCount(0);
		$f->setFileCount(0);
		$f->setSkippedCount(0);
		$f->setCreatedAt(time());
		$f->setUpdatedAt(time());
		return $this->folders->insert($f);
	}

	private function insertChunk(int $courseId, string $sourceType, string $text, ?int $folderId): void {
		$chunk = new RagChunk();
		$chunk->setDocumentId($folderId === null ? 1 : -2);
		$chunk->setCourseId($courseId);
		$chunk->setChapter('Integration');
		$chunk->setText($text);
		$chunk->setSourceFile('integration-test.md');
		$chunk->setChunkIndex(0);
		$chunk->setTokenCount(5);
		$chunk->setCreatedAt(time());
		$chunk->setStatus('approved');
		$chunk->setSourceType($sourceType);
		$chunk->setKnowledgeFolderId($folderId);
		$this->chunks->insert($chunk);
	}

	private function cleanUp(): void {
		foreach ([self::COURSE_ID, self::OTHER_COURSE_ID] as $courseId) {
			foreach ($this->folders->findByCourse($courseId) as $folder) {
				$this->folders->delete($folder);
			}
			foreach ($this->chunks->findByCourseId($courseId) as $chunk) {
				$this->chunks->delete($chunk);
			}
		}
	}
}
