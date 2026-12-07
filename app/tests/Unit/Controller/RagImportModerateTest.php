<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Controller;

use OCA\Learning\Controller\RagImportController;
use OCA\Learning\Db\RagChunk;
use OCA\Learning\Db\RagChunkMapper;
use OCA\Learning\Service\AuditService;
use OCA\Learning\Service\BadgeService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\RagImportService;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Pre-existing gap: moderate() changed the status of ANY chunk of the course, not only student ones. */
#[AllowMockObjectsWithoutExpectations]
class RagImportModerateTest extends TestCase {
    private function controller(RagChunk $chunk, RagChunkMapper $mapper): RagImportController {
        $mapper->method('findById')->willReturn($chunk);
        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->willReturn('reject');
        $courses = $this->createMock(CourseService::class);
        $courses->method('canManageCourse')->willReturn(true);
        return new RagImportController(
            'learning', $request, $this->createMock(RagImportService::class), $mapper,
            $this->createMock(AuditService::class), $this->createMock(BadgeService::class),
            $this->createMock(LoggerInterface::class), 'lead', $courses
        );
    }

    private function chunk(string $sourceType): RagChunk {
        $c = new RagChunk();
        $c->setId(9);
        $c->setCourseId(5);
        $c->setStatus('approved');
        $c->setSourceType($sourceType);
        $c->setSourceFile('a.md');
        return $c;
    }

    /** @return array<string, array{0: string}> */
    public static function nonStudentTypes(): array {
        return ['web' => ['web'], 'document' => ['document'], 'vault' => ['vault'], 'knowledge folder' => ['knowledge_folder']];
    }

    #[DataProvider('nonStudentTypes')]
    public function testOnlyStudentChunksCanBeModerated(string $type): void {
        $mapper = $this->createMock(RagChunkMapper::class);
        $mapper->expects($this->never())->method('update');
        $chunk = $this->chunk($type);

        $response = $this->controller($chunk, $mapper)->moderate(5, 9);

        $this->assertSame(404, $response->getStatus());
        $this->assertSame('approved', $chunk->getStatus());
    }

    public function testAStudentChunkIsModerated(): void {
        $mapper = $this->createMock(RagChunkMapper::class);
        $mapper->expects($this->once())->method('update');

        $response = $this->controller($this->chunk('student'), $mapper)->moderate(5, 9);

        $this->assertSame(200, $response->getStatus());
        $this->assertSame(['status' => 'rejected'], $response->getData());
    }
}
