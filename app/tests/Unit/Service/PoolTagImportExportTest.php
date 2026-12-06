<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Db\Answer;
use OCA\Learning\Db\AnswerMapper;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Db\CourseMemberMapper;
use OCA\Learning\Db\CoursePoolMapper;
use OCA\Learning\Db\Pool;
use OCA\Learning\Db\PoolMapper;
use OCA\Learning\Db\PoolShareMapper;
use OCA\Learning\Db\Question;
use OCA\Learning\Db\QuestionMapper;
use OCA\Learning\Db\QuestionTag;
use OCA\Learning\Db\QuestionTagMapper;
use OCA\Learning\Service\DataMobilityService;
use OCA\Learning\Service\PoolBulkImportService;
use OCA\Learning\Service\PoolService;
use OCA\Learning\Service\QuestionService;
use OCA\Learning\Service\QuestionTagService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCP\IL10N;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
class PoolTagImportExportTest extends TestCase {

    private function createEnglishL10n(): IL10N {
        $l10n = $this->createMock(IL10N::class);
        $l10n->method('t')->willReturnCallback(
            static fn (string $text, $parameters = []): string => vsprintf($text, is_array($parameters) ? $parameters : [$parameters])
        );
        return $l10n;
    }

    public function testRoundTripImportExportIdenticalTags(): void {
        $storedTags = [];
        $tagMapper = $this->createMock(QuestionTagMapper::class);
        $tagMapper->method('deleteByQuestion')->willReturnCallback(function (int $qid) use (&$storedTags): void {
            unset($storedTags[$qid]);
        });
        $tagMapper->method('insert')->willReturnCallback(function (QuestionTag $tag) use (&$storedTags): QuestionTag {
            $qid = (int)$tag->getQuestionId();
            $storedTags[$qid][] = $tag;
            return $tag;
        });
        $tagMapper->method('findByQuestions')->willReturnCallback(function (array $qids) use (&$storedTags): array {
            $result = [];
            foreach ($qids as $qid) {
                if (isset($storedTags[$qid])) {
                    array_push($result, ...$storedTags[$qid]);
                }
            }
            return $result;
        });

        $tagService = new QuestionTagService($tagMapper);

        $poolService = $this->createMock(PoolService::class);
        $pool = new Pool();
        $pool->setId(50);
        $poolService->method('create')->willReturn($pool);

        $questionService = $this->createMock(QuestionService::class);
        $createdQid = 101;
        $questionService->method('create')->willReturnCallback(function () use (&$createdQid): array {
            $id = $createdQid++;
            return ['id' => $id, 'answers' => []];
        });

        $importer = new PoolBulkImportService(
            $poolService,
            $questionService,
            new FakeDbConnection(),
            $this->createMock(LoggerInterface::class),
            null,
            $tagService
        );

        $document = [
            'pools' => [
                [
                    'name' => 'Tag Test Pool',
                    'questions' => [
                        [
                            'text' => 'What is BGP?',
                            'type' => 'single',
                            'objective' => '2.4',
                            'concepts' => ['routing', 'bgp'],
                            'answers' => [
                                ['text' => 'An exterior gateway protocol', 'is_correct' => true],
                                ['text' => 'An interior gateway protocol', 'is_correct' => false],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $report = $importer->import($document, 'alice', false, $this->createEnglishL10n());
        $this->assertSame(1, $report[0]['imported']);
        $this->assertSame([], $report[0]['warnings']);

        // Now export the pool
        $q = new Question();
        $q->setId(101);
        $q->setPoolId(50);
        $q->setText('What is BGP?');
        $q->setQuestionType('single');

        $a1 = new Answer();
        $a1->setQuestionId(101);
        $a1->setText('An exterior gateway protocol');
        $a1->setIsCorrect(true);
        $a1->setPosition(0);

        $a2 = new Answer();
        $a2->setQuestionId(101);
        $a2->setText('An interior gateway protocol');
        $a2->setIsCorrect(false);
        $a2->setPosition(1);

        $poolMapper = $this->createMock(PoolMapper::class);
        $poolMapper->method('findById')->willReturn($pool);

        $questionMapper = $this->createMock(QuestionMapper::class);
        $questionMapper->method('findByPoolId')->willReturn([$q]);

        $answerMapper = $this->createMock(AnswerMapper::class);
        $answerMapper->method('findByQuestions')->willReturn([101 => [$a1, $a2]]);

        $exporter = new DataMobilityService(
            $poolMapper,
            $questionMapper,
            $answerMapper,
            $this->createMock(CourseMapper::class),
            $this->createMock(CoursePoolMapper::class),
            $this->createMock(CourseMemberMapper::class),
            new FakeDbConnection(),
            $this->createMock(IUserManager::class),
            null,
            null,
            $tagService
        );

        $exportedQuestions = $exporter->exportPoolJson(50);
        $this->assertCount(1, $exportedQuestions);
        $this->assertSame('2.4', $exportedQuestions[0]['objective']);
        $this->assertSame(['routing', 'bgp'], $exportedQuestions[0]['concepts']);
    }

    public function testInvalidKeyDiscardedWithWarningInImportReport(): void {
        $tagService = $this->createMock(QuestionTagService::class);
        $poolService = $this->createMock(PoolService::class);
        $pool = new Pool();
        $pool->setId(51);
        $poolService->method('create')->willReturn($pool);

        $questionService = $this->createMock(QuestionService::class);
        $questionService->method('create')->willReturn(['id' => 102, 'answers' => []]);

        $importer = new PoolBulkImportService(
            $poolService,
            $questionService,
            new FakeDbConnection(),
            $this->createMock(LoggerInterface::class),
            null,
            $tagService
        );

        $document = [
            'pools' => [
                [
                    'name' => 'Invalid Tag Pool',
                    'questions' => [
                        [
                            'text' => 'Question with bad tags',
                            'type' => 'single',
                            'objective' => 'bad_objective!',
                            'concepts' => ['valid-concept', '-bad-concept'],
                            'answers' => [
                                ['text' => 'A', 'is_correct' => true],
                                ['text' => 'B', 'is_correct' => false],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $report = $importer->import($document, 'alice', false, $this->createEnglishL10n());
        $this->assertSame(1, $report[0]['imported']);
        $this->assertCount(1, $report[0]['warnings']);
        $this->assertStringContainsString('2 invalid tag(s) discarded', $report[0]['warnings'][0]);
    }

    public function testEnrichedObjectiveAndConceptsRead(): void {
        /** @var list<array{kind: string, tag_key: string}> $savedTags */
        $savedTags = [];
        $tagService = $this->createMock(QuestionTagService::class);
        $tagService->method('replaceTags')->willReturnCallback(function (int $qid, array $tags) use (&$savedTags): void {
            $savedTags = $tags;
        });

        $poolService = $this->createMock(PoolService::class);
        $pool = new Pool();
        $pool->setId(52);
        $poolService->method('create')->willReturn($pool);

        $questionService = $this->createMock(QuestionService::class);
        $questionService->method('create')->willReturn(['id' => 103, 'answers' => []]);

        $importer = new PoolBulkImportService(
            $poolService,
            $questionService,
            new FakeDbConnection(),
            $this->createMock(LoggerInterface::class),
            null,
            $tagService
        );

        $document = [
            'pools' => [
                [
                    'name' => 'Enriched Pool',
                    'questions' => [
                        [
                            'text' => 'Question from enriched data',
                            'type' => 'open',
                            'enriched' => [
                                'objective' => '3.2',
                                'concepts' => ['tcp', 'three-way-handshake'],
                            ],
                            'answers' => [
                                ['text' => 'SYN, SYN-ACK, ACK', 'is_correct' => true],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $report = $importer->import($document, 'alice', false, $this->createEnglishL10n());
        $this->assertSame(1, $report[0]['imported']);
        $this->assertSame([], $report[0]['warnings']);

        $this->assertSame([
            ['kind' => 'objective', 'tag_key' => '3.2'],
            ['kind' => 'concept', 'tag_key' => 'tcp'],
            ['kind' => 'concept', 'tag_key' => 'three-way-handshake'],
        ], $savedTags);
    }
}
