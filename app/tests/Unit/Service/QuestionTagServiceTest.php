<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\QuestionTag;
use OCA\Learning\Db\QuestionTagMapper;
use OCA\Learning\Service\QuestionTagService;
use PHPUnit\Framework\TestCase;

class QuestionTagServiceTest extends TestCase {

    public function testReplaceTagsWithTagEntryList(): void {
        $mapper = $this->createMock(QuestionTagMapper::class);
        $deleted = null;
        $mapper->method('deleteByQuestion')->willReturnCallback(function (int $qid) use (&$deleted): void {
            $deleted = $qid;
        });

        /** @var list<QuestionTag> $inserted */
        $inserted = [];
        $mapper->method('insert')->willReturnCallback(function (QuestionTag $tag) use (&$inserted): QuestionTag {
            $inserted[] = $tag;
            return $tag;
        });

        $service = new QuestionTagService($mapper);
        $service->replaceTags(42, [
            ['kind' => 'objective', 'tag_key' => '2.4'],
            ['kind' => 'concept', 'tag_key' => 'Routing Protocols'],
            ['kind' => 'concept', 'tag_key' => 'ospf'],
        ]);

        $this->assertSame(42, $deleted);
        $this->assertCount(3, $inserted);
        $this->assertSame(42, $inserted[0]->getQuestionId());
        $this->assertSame('objective', $inserted[0]->getKind());
        $this->assertSame('2.4', $inserted[0]->getTagKey());
        $this->assertSame('concept', $inserted[1]->getKind());
        $this->assertSame('routing-protocols', $inserted[1]->getTagKey());
        $this->assertSame('concept', $inserted[2]->getKind());
        $this->assertSame('ospf', $inserted[2]->getTagKey());
    }

    public function testReplaceTagsWithAssociativeArray(): void {
        $mapper = $this->createMock(QuestionTagMapper::class);
        $deleted = null;
        $mapper->method('deleteByQuestion')->willReturnCallback(function (int $qid) use (&$deleted): void {
            $deleted = $qid;
        });

        /** @var list<QuestionTag> $inserted */
        $inserted = [];
        $mapper->method('insert')->willReturnCallback(function (QuestionTag $tag) use (&$inserted): QuestionTag {
            $inserted[] = $tag;
            return $tag;
        });

        $service = new QuestionTagService($mapper);
        $service->replaceTags(99, [
            'objective' => '3.2',
            'concepts' => ['tcp', 'udp'],
        ]);

        $this->assertSame(99, $deleted);
        $this->assertCount(3, $inserted);
        $this->assertSame('objective', $inserted[0]->getKind());
        $this->assertSame('3.2', $inserted[0]->getTagKey());
        $this->assertSame('concept', $inserted[1]->getKind());
        $this->assertSame('tcp', $inserted[1]->getTagKey());
        $this->assertSame('concept', $inserted[2]->getKind());
        $this->assertSame('udp', $inserted[2]->getTagKey());
    }

    public function testReplaceTagsClearsWhenEmpty(): void {
        $mapper = $this->createMock(QuestionTagMapper::class);
        $deleted = null;
        $mapper->method('deleteByQuestion')->willReturnCallback(function (int $qid) use (&$deleted): void {
            $deleted = $qid;
        });
        $mapper->expects($this->never())->method('insert');

        $service = new QuestionTagService($mapper);
        $service->replaceTags(77, []);

        $this->assertSame(77, $deleted);
    }

    public function testReImportReplacesTags(): void {
        $mapper = $this->createMock(QuestionTagMapper::class);
        $deleteCalls = [];
        $mapper->method('deleteByQuestion')->willReturnCallback(function (int $qid) use (&$deleteCalls): void {
            $deleteCalls[] = $qid;
        });

        $inserted = [];
        $mapper->method('insert')->willReturnCallback(function (QuestionTag $tag) use (&$inserted): QuestionTag {
            $inserted[] = $tag->getTagKey();
            return $tag;
        });

        $service = new QuestionTagService($mapper);

        // Initial import
        $service->replaceTags(10, [
            ['kind' => 'objective', 'tag_key' => '1.1'],
            ['kind' => 'concept', 'tag_key' => 'old-concept'],
        ]);

        // Re-import with new tags
        $service->replaceTags(10, [
            ['kind' => 'objective', 'tag_key' => '1.2'],
            ['kind' => 'concept', 'tag_key' => 'new-concept'],
        ]);

        $this->assertSame([10, 10], $deleteCalls);
        $this->assertSame(['1.1', 'old-concept', '1.2', 'new-concept'], $inserted);
    }

    public function testTagsForQuestions(): void {
        $mapper = $this->createMock(QuestionTagMapper::class);

        $tag1 = new QuestionTag();
        $tag1->setQuestionId(101);
        $tag1->setKind('objective');
        $tag1->setTagKey('2.4');

        $tag2 = new QuestionTag();
        $tag2->setQuestionId(101);
        $tag2->setKind('concept');
        $tag2->setTagKey('ospf');

        $tag3 = new QuestionTag();
        $tag3->setQuestionId(101);
        $tag3->setKind('concept');
        $tag3->setTagKey('routing');

        $tag4 = new QuestionTag();
        $tag4->setQuestionId(102);
        $tag4->setKind('concept');
        $tag4->setTagKey('dns');

        $mapper->method('findByQuestions')->with([101, 102, 103])->willReturn([$tag1, $tag2, $tag3, $tag4]);

        $service = new QuestionTagService($mapper);
        $result = $service->tagsForQuestions([101, 102, 103]);

        $this->assertSame([
            101 => [
                'objective' => '2.4',
                'concepts' => ['ospf', 'routing'],
            ],
            102 => [
                'objective' => null,
                'concepts' => ['dns'],
            ],
            103 => [
                'objective' => null,
                'concepts' => [],
            ],
        ], $result);
    }

    public function testTagsForQuestionsEmptyList(): void {
        $mapper = $this->createMock(QuestionTagMapper::class);
        $mapper->expects($this->never())->method('findByQuestions');

        $service = new QuestionTagService($mapper);
        $this->assertSame([], $service->tagsForQuestions([]));
    }

    public function testDeleteForQuestions(): void {
        $mapper = $this->createMock(QuestionTagMapper::class);
        $deleted = null;
        $mapper->method('deleteByQuestions')->willReturnCallback(function (array $ids) use (&$deleted): void {
            $deleted = $ids;
        });

        $service = new QuestionTagService($mapper);
        $service->deleteForQuestions([5, 6, 7]);
        $this->assertSame([5, 6, 7], $deleted);

        // Empty list does nothing
        $service->deleteForQuestions([]);
    }
}
