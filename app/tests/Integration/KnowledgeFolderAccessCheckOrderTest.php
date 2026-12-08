<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Db\KnowledgeFolder;
use OCA\Learning\Db\KnowledgeFolderMapper;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * findDueForAccessCheck puts never-checked folders first on every engine (PostgreSQL sorts NULL
 * last in an ascending order, MariaDB first), so a backlog of overdue folders cannot hold them back.
 * Runs on PostgreSQL and MariaDB (scripts/nc-integration.sh).
 */
final class KnowledgeFolderAccessCheckOrderTest extends TestCase {
	private const COURSE_ID = 990582;

	private KnowledgeFolderMapper $folders;

	protected function setUp(): void {
		$this->folders = Server::get(KnowledgeFolderMapper::class);
		$this->cleanUp();
	}

	protected function tearDown(): void {
		$this->cleanUp();
	}

	public function testANeverCheckedFolderComesBeforeOverdueOnes(): void {
		$overdue = $this->folder(910201, 1000);
		$never = $this->folder(910202, null);

		$due = $this->folders->findDueForAccessCheck(time(), 1);

		$this->assertCount(1, $due);
		$this->assertSame((int)$never->getId(), (int)$due[0]->getId());
		$this->assertNotSame((int)$overdue->getId(), (int)$due[0]->getId());
	}

	private function folder(int $fileId, ?int $checked): KnowledgeFolder {
		$f = new KnowledgeFolder();
		$f->setCourseId(self::COURSE_ID);
		$f->setOwnerUid('kf_order');
		$f->setFileId($fileId);
		$f->setFolderName('Integration');
		$f->setStatus('ok');
		$f->setChunkCount(0);
		$f->setFileCount(0);
		$f->setSkippedCount(0);
		$f->setLastCheckedAt($checked);
		$f->setCreatedAt(time());
		$f->setUpdatedAt(time());
		return $this->folders->insert($f);
	}

	private function cleanUp(): void {
		foreach ($this->folders->findByCourse(self::COURSE_ID) as $f) {
			$this->folders->delete($f);
		}
	}
}
