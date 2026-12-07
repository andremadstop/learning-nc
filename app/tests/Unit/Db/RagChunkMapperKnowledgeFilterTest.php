<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Db;

use OCA\Learning\Db\RagChunkMapper;
use OCA\Learning\Service\ChunkSearchService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Knowledge-folder chunks are for the tutor only. Every reader that does not ask for them
 * (VirtuProf chat and its rag_sources, TutorMaterialService is the one that asks) gets the
 * source_type exclusion; a reader that asks gets them only while their folder row exists in the
 * course. The real SQL runs in tests/Integration/RagChunkMapperKnowledgeTest.php (both engines).
 */
#[AllowMockObjectsWithoutExpectations]
final class RagChunkMapperKnowledgeFilterTest extends TestCase {
    /** @return array{0: list<mixed>, 1: FakeQueryBuilder} where-conditions of the search and the builder */
    private function search(bool $include, array $folderIds = []): array {
        $main = new FakeQueryBuilder(FakeResult::fromFetchAll([]));
        $builders = [$main];
        if ($include) {
            $builders[] = new FakeQueryBuilder(FakeResult::fromFetchAll(array_map(static fn(int $id): array => ['id' => (string)$id], $folderIds)));
        }
        $db = new FakeDbConnection($builders);
        (new RagChunkMapper($db))->searchByKeywords(8, ['zones'], 4, $include);
        return [array_merge($main->whereCalls, $main->andWhereCalls), $main];
    }

    private function json(array $conditions): string {
        return (string)json_encode($conditions);
    }

    public function testTheDefaultExcludesKnowledgeFolderChunks(): void {
        [$conditions] = $this->search(false);

        $json = $this->json($conditions);
        $this->assertStringContainsString('{"type":"neq","left":"source_type","right":{"value":"knowledge_folder"', $json);
        $this->assertStringNotContainsString('knowledge_folder_id', $json, 'no allow-list without the flag');
    }

    public function testAskingForThemKeepsOnlyChunksWhoseFolderRowExistsInThisCourse(): void {
        [$conditions] = $this->search(true, [3, 5]);

        $json = $this->json($conditions);
        $this->assertStringContainsString('"type":"orX"', $json);
        $this->assertStringContainsString('{"type":"neq","left":"source_type","right":{"value":"knowledge_folder"', $json);
        $this->assertStringContainsString('{"type":"in","left":"knowledge_folder_id","right":{"value":[3,5]', $json);
    }

    public function testAskingForThemWithoutAnyFolderStillExcludesThem(): void {
        [$conditions] = $this->search(true, []);

        $json = $this->json($conditions);
        $this->assertStringContainsString('{"type":"neq","left":"source_type"', $json);
        $this->assertStringNotContainsString('knowledge_folder_id', $json, 'no folder rows: plain exclusion');
    }

    /** The overview of imported sources lists document_id -1 and source_type web: knowledge chunks (-2) never. */
    public function testTheImportedSourcesListCannotContainKnowledgeChunks(): void {
        $qb = new FakeQueryBuilder(FakeResult::fromFetchAll([]));
        (new RagChunkMapper(new FakeDbConnection([$qb])))->findWebImportsByCourseId(8);

        $json = $this->json(array_merge($qb->whereCalls, $qb->andWhereCalls));
        $this->assertStringContainsString('"left":"document_id","right":{"value":-1', $json);
        $this->assertStringContainsString('"left":"source_type","right":{"value":"web"', $json);
    }

    public function testTheSearchServiceDefaultsToExcludingAndPassesTheFlagOn(): void {
        $flags = [];
        $mapper = $this->createMock(RagChunkMapper::class);
        $mapper->method('searchByKeywords')->willReturnCallback(function (int $c, array $k, int $l, bool $include) use (&$flags): array {
            $flags[] = $include;
            return [];
        });
        $service = new ChunkSearchService($mapper, $this->createMock(LoggerInterface::class));

        $service->search(8, 'zones isolate traffic');
        $service->search(8, 'zones isolate traffic', 5, true);

        $this->assertSame([false, true], $flags);
    }
}
