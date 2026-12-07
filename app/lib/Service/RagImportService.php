<?php
declare(strict_types=1);
namespace OCA\Learning\Service;

use OCA\Learning\Db\RagChunk;
use OCA\Learning\Db\RagChunkMapper;
use Psr\Log\LoggerInterface;

/**
 * Service for importing raw text/markdown as RAG chunks via the web UI.
 *
 * Uses document_id = -1 to distinguish web-imported chunks from
 * vault-imported (0) and document-extracted (positive IDs).
 */
class RagImportService {
    public const SOURCE_TYPE_WEB = 'web';
    public const SOURCE_TYPE_STUDENT = 'student';
    /** Chunks of a Nextcloud folder a course lead assigned to the tutor (exactly 16 characters, the column length). */
    public const SOURCE_TYPE_KNOWLEDGE_FOLDER = 'knowledge_folder';

    /** Largest file taken in as knowledge, from an upload or from a Nextcloud folder. */
    public const MAX_FILE_BYTES = 5 * 1024 * 1024;

    private RagChunkMapper $chunkMapper;
    private LoggerInterface $logger;

    /** Target tokens per chunk (~4 chars per token heuristic) */
    private const TARGET_TOKENS = 500;
    private const CHARS_PER_TOKEN = 4;

    /** Minimum text length to accept for import */
    private const MIN_TEXT_LENGTH = 50;

    /** Document ID for web-imported chunks */
    public const WEB_IMPORT_DOCUMENT_ID = -1;

    /** Document ID for chunks of a knowledge folder (0 = vault import, -1 = web import) */
    public const KNOWLEDGE_FOLDER_DOCUMENT_ID = -2;

    public function __construct(
        RagChunkMapper $chunkMapper,
        LoggerInterface $logger
    ) {
        $this->chunkMapper = $chunkMapper;
        $this->logger = $logger;
    }

    /**
     * Import raw text/markdown as RAG chunks for a course.
     *
     * Idempotent: re-importing with the same title replaces previous chunks.
     *
     * @return array{chunks: int, tokens: int, title: string}
     * @throws \InvalidArgumentException If text is too short
     */
    public function importText(int $courseId, string $title, string $text, ?string $userId = null, string $sourceType = self::SOURCE_TYPE_WEB): array {
        if (mb_strlen(trim($text)) < self::MIN_TEXT_LENGTH) {
            throw new \InvalidArgumentException(
                'Text must be at least ' . self::MIN_TEXT_LENGTH . ' characters long'
            );
        }

        $cleaned = $this->cleanMarkdown($text);

        // Idempotent: delete existing chunks for this title
        $this->chunkMapper->deleteBySourceFileAndDocumentIdAndCourseId(
            $title,
            self::WEB_IMPORT_DOCUMENT_ID,
            $courseId,
            $sourceType,
            $sourceType === self::SOURCE_TYPE_STUDENT ? $userId : null
        );

        $chunks = $this->splitIntoChunks($cleaned, null);
        $now = time();
        $totalTokens = 0;
        $count = 0;

        foreach ($chunks as $index => $chunkData) {
            $tokenCount = $this->estimateTokens($chunkData['text']);

            $chunk = new RagChunk();
            $chunk->setDocumentId(self::WEB_IMPORT_DOCUMENT_ID);
            $chunk->setCourseId($courseId);
            $chunk->setChapter($chunkData['chapter']);
            $chunk->setText($chunkData['text']);
            $chunk->setSourceFile($title);
            $chunk->setChunkIndex($index);
            $chunk->setTokenCount($tokenCount);
            $chunk->setCreatedAt($now);
            $chunk->setUserId($userId);
            $chunk->setSourceType($sourceType);
            $chunk->setStatus($sourceType === self::SOURCE_TYPE_STUDENT ? 'pending' : 'approved');

            $this->chunkMapper->insert($chunk);
            $totalTokens += $tokenCount;
            $count++;
        }

        $this->logger->info('RagImportService: imported {count} chunks ({tokens} tokens) for course {courseId}, title "{title}"', [
            'count' => $count,
            'tokens' => $totalTokens,
            'courseId' => $courseId,
            'title' => $title,
            'sourceType' => $sourceType,
            'userId' => $userId,
            'app' => 'learning',
        ]);

        return [
            'chunks' => $count,
            'tokens' => $totalTokens,
            'title' => $title,
        ];
    }

    /**
     * List web-imported knowledge sources for a course.
     *
     * @return array<int, array{source_file: string, chunk_count: int, token_count: int, created_at: int}>
     */
    public function listImported(int $courseId): array {
        return $this->chunkMapper->findWebImportsByCourseId($courseId);
    }

    /**
     * Delete web-imported chunks for a specific title.
     *
     * @return int Number of deleted chunks
     */
    public function deleteImported(int $courseId, string $title): int {
        return $this->chunkMapper->deleteBySourceFileAndDocumentIdAndCourseId(
            $title,
            self::WEB_IMPORT_DOCUMENT_ID,
            $courseId,
            self::SOURCE_TYPE_WEB
        );
    }

    /**
     * Detect likely PII without blocking the contribution flow.
     *
     * @return array<int, array{type: string, offset: int, length: int}>
     */
    public function detectPii(string $text): array {
        $warnings = [];

        $patterns = [
            'email' => '/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/u',
            'phone' => '/(?:\+?\d[\d\s().\/-]{6,}\d)/u',
        ];

        foreach ($patterns as $type => $pattern) {
            if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as $match) {
                    $warnings[] = [
                        'type' => $type,
                        'offset' => (int)$match[1],
                        'length' => mb_strlen((string)$match[0]),
                    ];
                }
            }
        }

        // Two or three capitalised words in any cased script after a name cue. [A-ZÄÖÜ][a-zäöüß]+
        // missed every Cyrillic name (ru/uk are interface languages), and under the /i of the second
        // pattern it also took lower-case words for a name (2026-11 audit #80). \p{Lu} ignores /i, so
        // both patterns can match the cue in any case ("Kontakt:", "Name:").
        // Arabic has no capital letters, so this heuristic cannot see Arabic names at all.
        $name = '(\p{Lu}\p{Ll}+(?:\s+\p{Lu}\p{Ll}+){1,2})';
        $namePatterns = [
            '/(?:\b(?:name|kontakt|ansprechpartner|имя|ім[\'ʼ’]я|контакт)\s*[:\-]?\s*)' . $name . '/iu',
            '/(?:\b(?:mein name ist|ich bin|i am|my name is|меня зовут|мене звати|я)\s+)' . $name . '/iu',
        ];

        foreach ($namePatterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[1] as $match) {
                    $warnings[] = [
                        'type' => 'name',
                        'offset' => (int)$match[1],
                        'length' => mb_strlen((string)$match[0]),
                    ];
                }
            }
        }

        usort($warnings, static fn(array $left, array $right): int => $left['offset'] <=> $right['offset']);

        $unique = [];
        foreach ($warnings as $warning) {
            $key = $warning['type'] . ':' . $warning['offset'] . ':' . $warning['length'];
            $unique[$key] = $warning;
        }

        return array_values($unique);
    }

    /**
     * Clean Obsidian/Markdown: strip frontmatter, image embeds, wikilinks, callouts.
     *
     * Copied from ImportVaultCommand for consistency.
     */
    private function cleanMarkdown(string $content): string {
        // Strip YAML frontmatter
        $content = preg_replace('/\A---\s*\n.*?\n---\s*\n/s', '', $content) ?? $content;

        // Remove image embeds: ![[...]]
        $content = preg_replace('/!\[\[.*?\]\]/', '', $content) ?? $content;

        // Resolve wikilinks with optional alias: [[target|alias]] -> alias, [[target]] -> target
        $content = preg_replace('/\[\[(?:[^|\]]*\|)?([^\]]+)\]\]/', '$1', $content) ?? $content;

        // Convert callouts: > [!type] text -> type: text
        $content = preg_replace('/^>\s*\[!(\w+)\]\s*(.*)$/m', '$1: $2', $content) ?? $content;

        // Collapse 3+ newlines to 2
        $content = preg_replace('/\n{3,}/', "\n\n", $content) ?? $content;

        return trim($content);
    }

    /**
     * Split text into ~500-token chunks with chapter/heading detection.
     *
     * @param string $text Cleaned text
     * @param string|null $fallbackChapter Fallback chapter name
     * @return array<int, array{text: string, chapter: string|null}>
     */
    private function splitIntoChunks(string $text, ?string $fallbackChapter): array {
        // CRLF/CR uploads would otherwise stay one paragraph (2026-11 audit)
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $paragraphs = preg_split('/\n{2,}/', $text);
        if ($paragraphs === false) {
            return [['text' => $text, 'chapter' => $fallbackChapter]];
        }

        $chunks = [];
        $currentBuffer = '';
        $chapter = $fallbackChapter;

        foreach ($paragraphs as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }

            // Detect headings and use as chapter tags
            $heading = $this->detectHeading($paragraph);
            if ($heading !== null) {
                if (trim($currentBuffer) !== '') {
                    $chunks[] = ['text' => trim($currentBuffer), 'chapter' => $chapter];
                    $currentBuffer = '';
                }
                $chapter = $heading['heading'];
                $paragraph = $heading['body'];
                if ($paragraph === '') {
                    continue;
                }
            }

            $paragraphTokens = $this->estimateTokens($paragraph);
            $bufferTokens = $this->estimateTokens($currentBuffer);

            // If single paragraph exceeds target, split by sentences
            if ($paragraphTokens > self::TARGET_TOKENS) {
                if (trim($currentBuffer) !== '') {
                    $chunks[] = ['text' => trim($currentBuffer), 'chapter' => $chapter];
                    $currentBuffer = '';
                }

                $sentenceChunks = $this->splitBySentences($paragraph, $chapter);
                foreach ($sentenceChunks as $sc) {
                    $chunks[] = $sc;
                }
                continue;
            }

            // If adding this paragraph would exceed target, flush buffer
            if ($bufferTokens + $paragraphTokens > self::TARGET_TOKENS && trim($currentBuffer) !== '') {
                $chunks[] = ['text' => trim($currentBuffer), 'chapter' => $chapter];
                $currentBuffer = '';
            }

            $currentBuffer .= ($currentBuffer !== '' ? "\n\n" : '') . $paragraph;
        }

        // Flush remaining buffer
        if (trim($currentBuffer) !== '') {
            $chunks[] = ['text' => trim($currentBuffer), 'chapter' => $chapter];
        }

        return $chunks;
    }

    /**
     * Split a long paragraph into chunks by sentence boundaries.
     *
     * @return array<int, array{text: string, chapter: string|null}>
     */
    private function splitBySentences(string $paragraph, ?string $chapter): array {
        $sentences = preg_split('/(?<=[.!?])\s+/', $paragraph);
        if ($sentences === false || count($sentences) <= 1) {
            return [['text' => $paragraph, 'chapter' => $chapter]];
        }

        $chunks = [];
        $buffer = '';

        foreach ($sentences as $sentence) {
            $sentence = trim($sentence);
            if ($sentence === '') {
                continue;
            }

            $bufferTokens = $this->estimateTokens($buffer);
            $sentenceTokens = $this->estimateTokens($sentence);

            if ($bufferTokens + $sentenceTokens > self::TARGET_TOKENS && trim($buffer) !== '') {
                $chunks[] = ['text' => trim($buffer), 'chapter' => $chapter];
                $buffer = '';
            }

            $buffer .= ($buffer !== '' ? ' ' : '') . $sentence;
        }

        if (trim($buffer) !== '') {
            $chunks[] = ['text' => trim($buffer), 'chapter' => $chapter];
        }

        return $chunks;
    }

    /**
     * A sub-heading directly under a heading ('# A\n## B\ntext') names the text below it, so the
     * innermost ATX heading wins and its line is not left in the body (2026-11 audit, recheck D4).
     *
     * @param array{heading: string, body: string} $found
     * @return array{heading: string, body: string}
     */
    private function innermostHeading(array $found): array {
        while ($found['body'] !== '') {
            $lines = explode("\n", $found['body']);
            if (!preg_match('/^#{1,6}\s+(.+)$/', trim($lines[0]), $m)) {
                break;
            }
            $found = ['heading' => trim($m[1]), 'body' => trim(implode("\n", array_slice($lines, 1)))];
        }
        return $found;
    }

    /**
     * Detect a heading in the first line(s) of a paragraph.
     *
     * Only the first line counts (ATX '# Title', or setext 'Title' over '===' / '---'): a
     * '# comment' line further down is body text. The lines after the heading are returned as
     * the paragraph body, so text written directly under a heading is not lost (2026-11 audit).
     *
     * @return array{heading: string, body: string}|null
     */
    private function detectHeading(string $paragraph): ?array {
        $lines = explode("\n", $paragraph);
        $first = trim($lines[0]);

        // Markdown ATX: # Heading
        if (preg_match('/^#{1,6}\s+(.+)$/', $first, $matches)) {
            return $this->innermostHeading(['heading' => trim($matches[1]), 'body' => trim(implode("\n", array_slice($lines, 1)))]);
        }

        // Markdown setext: Heading\n===== or Heading\n-----
        if ($first !== '' && isset($lines[1]) && preg_match('/^[=\-]{3,}$/', trim($lines[1]))) {
            return $this->innermostHeading(['heading' => $first, 'body' => trim(implode("\n", array_slice($lines, 2)))]);
        }

        return null;
    }

    /**
     * Estimate token count using ~4 chars per token heuristic.
     */
    private function estimateTokens(string $text): int {
        return (int) ceil(mb_strlen($text) / self::CHARS_PER_TOKEN);
    }
}
