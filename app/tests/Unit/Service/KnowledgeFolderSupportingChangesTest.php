<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\BackgroundJob\KnowledgeFolderIndexJob;
use OCA\Learning\Command\UninstallCommand;
use OCA\Learning\Db\CourseDocumentMapper;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\RagChunk;
use OCA\Learning\Db\RagChunkMapper;
use OCA\Learning\Service\ChunkingService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\RagImportService;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** The reuse refactors and the places a new table has to be listed (knowledge folders). */
#[AllowMockObjectsWithoutExpectations]
final class KnowledgeFolderSupportingChangesTest extends TestCase {
    private function documents(bool $pdf = true): DocumentService {
        return new class($this->createMock(CourseDocumentMapper::class), $this->createMock(CourseMapper::class),
            $this->createMock(IRootFolder::class), $this->createMock(LoggerInterface::class), $pdf) extends DocumentService {
            public function __construct(CourseDocumentMapper $d, CourseMapper $c, IRootFolder $r, LoggerInterface $l, private bool $pdf) {
                parent::__construct($d, $c, $r, $l);
            }

            public function isPdfTextExtractionAvailable(): bool {
                return $this->pdf;
            }
        };
    }

    public function testFileTypeForKnowsTheMaterialFolderTypesOnly(): void {
        $this->assertSame('pdf', DocumentService::fileTypeForName('Skript.PDF'));
        $this->assertSame('markdown', DocumentService::fileTypeForName('notes.md'));
        $this->assertSame('markdown', DocumentService::fileTypeForName('notes.markdown'));
        $this->assertNull(DocumentService::fileTypeForName('notes.txt'), '.txt is deliberately not read from Nextcloud');
        $this->assertNull(DocumentService::fileTypeForName('README'));
        $this->assertNull(DocumentService::fileTypeForName('archive.md.zip'));
    }

    public function testExtractTextFromContentStripsFrontmatterAndThrowsLikeExtractText(): void {
        $this->assertSame("Body text\n", $this->documents()->extractTextFromContent('markdown', "---\ntitle: x\n---\nBody text\n"));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('pdftotext is not installed or not in PATH');
        $this->documents(false)->extractTextFromContent('pdf', '%PDF-1.4');
    }

    public function testSplitTextGivesTheChunksChunkDocumentStores(): void {
        $stored = [];
        $mapper = $this->createMock(RagChunkMapper::class);
        $mapper->method('insert')->willReturnCallback(function (RagChunk $c) use (&$stored) {
            $stored[] = [$c->getText(), $c->getChapter(), $c->getTokenCount()];
            return $c;
        });
        $service = new ChunkingService($mapper, $this->createMock(LoggerInterface::class));
        $text = "# Zones\n\n" . str_repeat('Zones isolate traffic by design. ', 120) . "\n\n## Rules\n\nFirewalls enforce them.";

        $split = $service->splitText($text);
        $doc = new \OCA\Learning\Db\CourseDocument();
        $doc->setId(1);
        $doc->setCourseId(2);
        $doc->setFileName('a.md');
        $doc->setExtractedText($text);
        $service->chunkDocument($doc);

        $this->assertGreaterThan(1, count($split));
        $this->assertSame(
            array_map(static fn(array $c): array => [$c['text'], $c['chapter'], $c['tokens']], $split),
            $stored,
            'one chunker for the material folder and the knowledge folders'
        );
    }

    public function testTheSharedLimitsAndTheSourceTypeFitTheirColumns(): void {
        $this->assertSame(5 * 1024 * 1024, RagImportService::MAX_FILE_BYTES);
        $this->assertSame(RagImportService::MAX_FILE_BYTES, \OCA\Learning\Service\KnowledgeFolderService::MAX_FILE_BYTES);
        $this->assertLessThanOrEqual(16, strlen(RagImportService::SOURCE_TYPE_KNOWLEDGE_FOLDER));
        $this->assertSame(-2, RagImportService::KNOWLEDGE_FOLDER_DOCUMENT_ID);
    }

    public function testTheNewTableAndJobAreInTheUninstallLists(): void {
        $this->assertContains('learning_knowledge_folders', UninstallCommand::APP_TABLES);
        $this->assertContains(KnowledgeFolderIndexJob::class, UninstallCommand::APP_JOBS);
        $sorted = array_values(array_filter(UninstallCommand::APP_TABLES, static fn(string $t): bool => str_starts_with($t, 'learning_k')));
        $this->assertSame(['learning_knowledge_folders', 'learning_kudos'], $sorted);
    }

    public function testDeletingACourseClearsTheKnowledgeFolderRows(): void {
        $tables = (new \ReflectionClassConstant(CourseService::class, 'COURSE_SCOPED_TABLES'))->getValue();
        $this->assertContains('learning_knowledge_folders', $tables);
        $this->assertContains('learning_rag_chunks', $tables, 'the chunks go with their course');
    }

    public function testTheJobIsRegisteredInInfoXml(): void {
        $xml = (string)file_get_contents(__DIR__ . '/../../../appinfo/info.xml');
        $this->assertStringContainsString('<job>OCA\Learning\BackgroundJob\KnowledgeFolderIndexJob</job>', $xml);
    }
}
