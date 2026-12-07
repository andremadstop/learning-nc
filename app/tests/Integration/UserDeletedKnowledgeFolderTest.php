<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Integration;

use OCA\Learning\Db\KnowledgeFolder;
use OCA\Learning\Db\KnowledgeFolderMapper;
use OCA\Learning\Db\RagChunk;
use OCA\Learning\Db\RagChunkMapper;
use OCA\Learning\Listener\UserDeletedListener;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\Server;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;

/**
 * Deleting an account removes the knowledge folders that user assigned to the tutor and the chunks
 * indexed from them (the chunks have no user_id, so the user_id nulling does not reach them).
 * Folders of other leads stay. Runs on PostgreSQL and MariaDB (scripts/nc-integration.sh).
 */
final class UserDeletedKnowledgeFolderTest extends TestCase {
	private const COURSE_ID = 990581;
	private const GONE = 'kf_gone';
	private const OTHER = 'kf_other';

	private KnowledgeFolderMapper $folders;
	private RagChunkMapper $chunks;

	protected function setUp(): void {
		$this->folders = Server::get(KnowledgeFolderMapper::class);
		$this->chunks = Server::get(RagChunkMapper::class);
		$this->cleanUp();
	}

	protected function tearDown(): void {
		$this->cleanUp();
	}

	public function testTheOwnersFoldersAndTheirChunksGoOthersStay(): void {
		$gone = $this->folder(self::GONE, 910101);
		$other = $this->folder(self::OTHER, 910102);
		$this->chunk((int)$gone->getId());
		$this->chunk((int)$gone->getId());
		$this->chunk((int)$other->getId());

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn(self::GONE);
		(new UserDeletedListener(Server::get(IDBConnection::class)))->handle(new UserDeletedEvent($user));

		$this->assertSame([], $this->folders->findByOwner(self::GONE));
		$this->assertCount(1, $this->folders->findByOwner(self::OTHER));
		$left = $this->chunks->findByCourseId(self::COURSE_ID);
		$this->assertCount(1, $left);
		$this->assertSame((int)$other->getId(), $left[0]->getKnowledgeFolderId());
	}

	private function folder(string $owner, int $fileId): KnowledgeFolder {
		$f = new KnowledgeFolder();
		$f->setCourseId(self::COURSE_ID);
		$f->setOwnerUid($owner);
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

	private function chunk(int $folderId): void {
		$c = new RagChunk();
		$c->setDocumentId(-2);
		$c->setCourseId(self::COURSE_ID);
		$c->setText('excerpt');
		$c->setSourceFile('wiki.md');
		$c->setChunkIndex(0);
		$c->setTokenCount(2);
		$c->setCreatedAt(time());
		$c->setStatus('approved');
		$c->setSourceType('knowledge_folder');
		$c->setKnowledgeFolderId($folderId);
		$this->chunks->insert($c);
	}

	private function cleanUp(): void {
		foreach ($this->folders->findByCourse(self::COURSE_ID) as $f) {
			$this->folders->delete($f);
		}
		foreach ($this->chunks->findByCourseId(self::COURSE_ID) as $c) {
			$this->chunks->delete($c);
		}
	}
}
