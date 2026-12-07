<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Support;

use OCA\Learning\Db\RagChunk;
use OCA\Learning\Db\RagChunkMapper;
use OCA\Learning\Service\RagImportService;

/** The rag chunk table in memory, with the folder deletes of the real mapper. See InMemoryKnowledgeFolderMapper. */
final class InMemoryRagChunkMapper extends RagChunkMapper {
    /** @var list<RagChunk> */
    public array $rows = [];
    private int $nextId = 1;

    public function __construct() {
    }

    public function insert($entity) {
        $entity->setId($this->nextId++);
        $this->rows[] = $entity;
        return $entity;
    }

    /** @return list<RagChunk> */
    public function ofFolder(int $folderId): array {
        return array_values(array_filter($this->rows, static fn(RagChunk $c): bool => $c->getKnowledgeFolderId() === $folderId));
    }

    public function deleteByKnowledgeFolder(int $folderId, int $courseId): int {
        $before = count($this->rows);
        $this->rows = array_values(array_filter($this->rows, static fn(RagChunk $c): bool => !($c->getKnowledgeFolderId() === $folderId && $c->getCourseId() === $courseId)));
        return $before - count($this->rows);
    }

    public function deleteByKnowledgeFolderIds(array $folderIds): int {
        $before = count($this->rows);
        $this->rows = array_values(array_filter($this->rows, static fn(RagChunk $c): bool => !in_array($c->getKnowledgeFolderId(), $folderIds, true)));
        return $before - count($this->rows);
    }

    public int $orphanSweeps = 0;
    /** @var list<int> folder ids that exist, for the sweep */
    public array $knownFolderIds = [];

    public ?int $lastSweepBefore = null;

    public function deleteOrphanKnowledgeChunks(?int $createdBefore = null): int {
        $this->orphanSweeps++;
        $this->lastSweepBefore = $createdBefore;
        $before = count($this->rows);
        $this->rows = array_values(array_filter($this->rows, fn(RagChunk $c): bool => $c->getSourceType() !== RagImportService::SOURCE_TYPE_KNOWLEDGE_FOLDER
            || in_array($c->getKnowledgeFolderId(), $this->knownFolderIds, true)
            // Grace period, as in the SQL: a chunk newer than the cut-off is not swept.
            || ($createdBefore !== null && ($c->getCreatedAt() ?? PHP_INT_MAX) >= $createdBefore)));
        return $before - count($this->rows);
    }
}
