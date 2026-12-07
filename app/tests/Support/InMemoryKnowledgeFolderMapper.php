<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Support;

use OCA\Learning\Db\KnowledgeFolder;
use OCA\Learning\Db\KnowledgeFolderMapper;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Tables of the knowledge-folder tests, in memory. The mappers skip their constructors (no
 * database) and implement only what the code under test calls, with the same semantics as the SQL.
 */
final class InMemoryKnowledgeFolderMapper extends KnowledgeFolderMapper {
    /** @var array<int, KnowledgeFolder> */
    public array $rows = [];
    private int $nextId = 1;
    public int $inserts = 0;
    public int $updates = 0;
    public int $deletes = 0;

    public function __construct() {
    }

    public function add(int $courseId, string $owner, int $fileId, string $status = 'ok'): KnowledgeFolder {
        $f = new KnowledgeFolder();
        $f->setCourseId($courseId);
        $f->setOwnerUid($owner);
        $f->setFileId($fileId);
        $f->setFolderName('Folder ' . $fileId);
        $f->setStatus($status);
        $f->setChunkCount(0);
        $f->setFileCount(0);
        $f->setSkippedCount(0);
        $f->setCreatedAt(1_000);
        $f->setUpdatedAt(1_000);
        $f->setId($this->nextId++);
        $this->rows[(int)$f->getId()] = $f;
        return $f;
    }

    public function insert($entity) {
        $this->inserts++;
        $entity->setId($this->nextId++);
        $this->rows[(int)$entity->getId()] = $entity;
        return $entity;
    }

    public function update($entity) {
        $this->updates++;
        if (isset($this->rows[(int)$entity->getId()])) {
            $this->rows[(int)$entity->getId()] = $entity;
        }
        return $entity;
    }

    public function delete($entity) {
        $this->deletes++;
        unset($this->rows[(int)$entity->getId()]);
        return $entity;
    }

    public function findById(int $id): KnowledgeFolder {
        return $this->rows[$id] ?? throw new DoesNotExistException('gone');
    }

    public function findByCourse(int $courseId): array {
        return array_values(array_filter($this->rows, static fn(KnowledgeFolder $f): bool => $f->getCourseId() === $courseId));
    }

    public function findByOwner(string $ownerUid): array {
        return array_values(array_filter($this->rows, static fn(KnowledgeFolder $f): bool => $f->getOwnerUid() === $ownerUid));
    }

    public function countByCourse(int $courseId): int {
        return count($this->findByCourse($courseId));
    }

    public function findByCourseAndFileId(int $courseId, int $fileId): ?KnowledgeFolder {
        foreach ($this->rows as $f) {
            if ($f->getCourseId() === $courseId && $f->getFileId() === $fileId) {
                return $f;
            }
        }
        return null;
    }

    public function findQueued(int $limit): array {
        $rows = array_filter($this->rows, static fn(KnowledgeFolder $f): bool => $f->getStatus() === 'queued');
        usort($rows, static fn(KnowledgeFolder $a, KnowledgeFolder $b): int => [$a->getRequestedAt(), $a->getId()] <=> [$b->getRequestedAt(), $b->getId()]);
        return array_slice(array_values($rows), 0, $limit);
    }

    public function findStaleClaims(int $before, int $limit): array {
        $rows = array_filter($this->rows, static fn(KnowledgeFolder $f): bool => $f->getStatus() === 'indexing'
            && ($f->getClaimedAt() === null || $f->getClaimedAt() < $before));
        return array_slice(array_values($rows), 0, $limit);
    }

    public function findDueForAccessCheck(int $before, int $limit): array {
        $rows = array_filter($this->rows, static fn(KnowledgeFolder $f): bool => in_array($f->getStatus(), ['queued', 'ok', 'error'], true)
            && ($f->getLastCheckedAt() === null || $f->getLastCheckedAt() < $before));
        return array_slice(array_values($rows), 0, $limit);
    }

    public function findDueForReindex(int $before, int $limit): array {
        $rows = array_filter($this->rows, static fn(KnowledgeFolder $f): bool => $f->getStatus() === 'ok'
            && $f->getLastIndexedAt() !== null && $f->getLastIndexedAt() < $before);
        return array_slice(array_values($rows), 0, $limit);
    }

    public function claim(int $id, string $expectedStatus, int $now, ?int $staleBefore = null): bool {
        $f = $this->rows[$id] ?? null;
        if ($f === null || $f->getStatus() !== $expectedStatus) {
            return false;
        }
        if ($staleBefore !== null && $f->getClaimedAt() !== null && $f->getClaimedAt() >= $staleBefore) {
            return false;
        }
        $f->setStatus('indexing');
        $f->setClaimedAt($now);
        return true;
    }
}
