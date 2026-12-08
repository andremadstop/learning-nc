<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service;

use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\QuestionHintService;
use OCA\Learning\Service\QuestionTagService;
use OCA\Learning\Tests\Support\FakeCacheFactory;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The PHP half of the question hints: shares, texts, concept filter, cache and output shape. The
 * thresholds that live in SQL (20 answers, 5 distinct learners, students only, single choice) are
 * proven against both databases in tests/Integration/QuestionHintsTest.php.
 */
#[AllowMockObjectsWithoutExpectations]
final class QuestionHintServiceTest extends TestCase {
    private CourseService $courses;
    private QuestionTagService $tags;
    private FakeCacheFactory $cache;

    protected function setUp(): void {
        $this->courses = $this->createMock(CourseService::class);
        $this->tags = $this->createMock(QuestionTagService::class);
        $this->cache = new FakeCacheFactory();
    }

    private function service(array $builders): QuestionHintService {
        return new QuestionHintService(new FakeDbConnection($builders), $this->courses, $this->tags, $this->cache);
    }

    private function rows(array $rows): FakeQueryBuilder {
        return new FakeQueryBuilder(FakeResult::fromFetchAll($rows));
    }

    /** Candidate question 11 with 40 answers; its wrong option 7 was picked $picks times. */
    private function flagged(int $picks, array $concepts = [], int $answers = 40, int $learners = 8, int $pickers = 6): array {
        $builders = [
            $this->rows([['question_id' => '11', 'answers' => (string)$answers, 'learners' => (string)$learners]]),
            $this->rows([['question_id' => '11', 'answer_id' => '7', 'picks' => (string)$picks, 'pickers' => (string)$pickers]]),
        ];
        if ($picks * 2 >= $answers && $pickers < $learners) {
            $builders[] = $this->rows([['id' => '11', 'pool_id' => '3', 'text' => 'Which control limits lateral movement?']]);
            $builders[] = $this->rows([['id' => '7', 'text' => 'Compression']]);
            $builders[] = $this->rows($concepts);
        }
        return $builders;
    }

    public function testAWrongOptionAtHalfOfTheAnswersBecomesAHint(): void {
        $this->tags->method('tagsForQuestions')->willReturn([11 => ['objective' => 'obj', 'concepts' => ['segmentation', 'isolation']]]);
        $result = $this->service($this->flagged(20, [
            ['question_id' => '11', 'concept_key' => 'segmentation', 'learners' => '9'],
            ['question_id' => '11', 'concept_key' => 'not-a-tag-of-this-question', 'learners' => '30'],
            ['question_id' => '11', 'concept_key' => 'isolation', 'learners' => '6'],
        ]))->forCourse(5, 'lead');
        self::assertSame([['question_id' => 11, 'pool_id' => 3, 'question_text' => 'Which control limits lateral movement?',
            'option_text' => 'Compression', 'option_share' => 50, 'answers' => 40, 'concepts' => ['segmentation', 'isolation']]], $result['hints']);
        self::assertSame(['min_answers' => 20, 'min_share' => 50, 'min_group' => 5], $result['thresholds']);
    }

    public function testTheFiguresAreBucketedSoOneStudentDoesNotShow(): void {
        $this->tags->method('tagsForQuestions')->willReturn([]);
        // 24 answers, 13 on the option = 54 %: shown as 20 answers and 50 %
        $hint = $this->service($this->flagged(13, [], 24))->forCourse(5, 'lead')['hints'][0];
        self::assertSame(20, $hint['answers']);
        self::assertSame(50, $hint['option_share']);
        // one student fewer (22 answers, 12 picks = 54 %): the same figures
        $this->cache = new FakeCacheFactory();
        $hint = $this->service($this->flagged(12, [], 22))->forCourse(5, 'lead')['hints'][0];
        self::assertSame([20, 50], [$hint['answers'], $hint['option_share']]);
    }

    public function testAnOptionEveryLearnerChoseIsNoHint(): void {
        $result = $this->service($this->flagged(30, [], 40, 6, 6))->forCourse(5, 'lead');
        self::assertSame([], $result['hints']);
    }

    public function testBelowFiftyPercentThereIsNoHint(): void {
        $result = $this->service($this->flagged(19))->forCourse(5, 'lead');
        self::assertSame([], $result['hints']);
    }

    public function testNoCandidatesOrNoWrongOptionAboveTheGroupThresholdIsEmpty(): void {
        self::assertSame([], $this->service([$this->rows([])])->forCourse(5, 'lead')['hints']);
        $this->cache = new FakeCacheFactory();
        self::assertSame([], $this->service([$this->rows([['question_id' => '11', 'answers' => '40', 'learners' => '8']]), $this->rows([])])->forCourse(5, 'lead')['hints']);
    }

    public function testConceptsAloneNeverMakeAHint(): void {
        $this->tags->method('tagsForQuestions')->willReturn([11 => ['objective' => null, 'concepts' => ['segmentation']]]);
        $result = $this->service($this->flagged(10, [['question_id' => '11', 'concept_key' => 'segmentation', 'learners' => '12']]))->forCourse(5, 'lead');
        self::assertSame([], $result['hints']);
    }

    public function testConceptsCountOnlyOpenObservationsOfThisCourse(): void {
        $this->tags->method('tagsForQuestions')->willReturn([11 => ['objective' => 'obj', 'concepts' => ['segmentation']]]);
        $builders = $this->flagged(30, [['question_id' => '11', 'concept_key' => 'segmentation', 'learners' => '9']]);
        $this->service($builders)->forCourse(5, 'lead');
        $conditions = $builders[4]->andWhereCalls;
        $byType = [];
        foreach ($conditions as $c) {
            $byType[$c['type'] . ':' . ($c['left'] ?? $c['field'])] = $c['right']['value'] ?? true;
        }
        self::assertSame(5, $byType['eq:m.course_id'], 'a pool shared with another course must not feed this lead');
        self::assertArrayHasKey('isNull:m.resolved_at', $byType, 'a resolved misconception is no longer an observation');
    }

    public function testTopThreeConceptsOnly(): void {
        $this->tags->method('tagsForQuestions')->willReturn([11 => ['objective' => 'obj', 'concepts' => ['a', 'b', 'c', 'd']]]);
        $result = $this->service($this->flagged(30, [
            ['question_id' => '11', 'concept_key' => 'a', 'learners' => '5'], ['question_id' => '11', 'concept_key' => 'b', 'learners' => '9'],
            ['question_id' => '11', 'concept_key' => 'c', 'learners' => '7'], ['question_id' => '11', 'concept_key' => 'd', 'learners' => '6'],
        ]))->forCourse(5, 'lead');
        self::assertSame(['b', 'c', 'd'], $result['hints'][0]['concepts']);
    }

    public function testOutputKeysAreAnAllowlistWithoutAnythingPersonal(): void {
        $this->tags->method('tagsForQuestions')->willReturn([11 => ['objective' => 'obj', 'concepts' => ['x']]]);
        $result = $this->service($this->flagged(25, [['question_id' => '11', 'concept_key' => 'x', 'learners' => '8']]))->forCourse(5, 'lead');
        $keys = [];
        array_walk_recursive($result, static function ($v, $k) use (&$keys): void { $keys[] = (string)$k; });
        self::assertSame([], array_values(array_filter($keys, static fn(string $k): bool => preg_match('/user|uid|learner|note|name|session|member/i', $k) === 1)));
        self::assertSame(['question_id', 'pool_id', 'question_text', 'option_text', 'option_share', 'answers', 'concepts'], array_keys($result['hints'][0]));
    }

    public function testLongTextsAreShortened(): void {
        $builders = $this->flagged(30);
        $builders[2] = $this->rows([['id' => '11', 'pool_id' => '3', 'text' => str_repeat('q', 300)]]);
        $builders[3] = $this->rows([['id' => '7', 'text' => str_repeat('o', 300)]]);
        $this->tags->method('tagsForQuestions')->willReturn([]);
        $hint = $this->service($builders)->forCourse(5, 'lead')['hints'][0];
        self::assertSame(120, mb_strlen($hint['question_text']));
        self::assertSame(80, mb_strlen($hint['option_text']));
    }

    public function testNonInstructorNeverReachesTheDatabaseOrTheCache(): void {
        $this->courses->method('assertInstructorOfCourse')->willThrowException(new ForbiddenException('No permission'));
        $db = new FakeDbConnection();
        $service = new QuestionHintService($db, $this->courses, $this->tags, $this->cache);
        $this->cache->cache->values['qhints_5'] = json_encode(['hints' => [['question_id' => 1]]]);
        try {
            $service->forCourse(5, 'student');
            self::fail('Expected ForbiddenException');
        } catch (ForbiddenException) {
            self::assertSame([], $db->issuedBuilders);
        }
    }

    public function testTheResultIsCachedPerCourseForTenMinutes(): void {
        $this->tags->method('tagsForQuestions')->willReturn([]);
        $service = $this->service($this->flagged(30));
        $first = $service->forCourse(5, 'lead');
        self::assertArrayHasKey('qhints_5', $this->cache->cache->values);
        // a second call needs no query at all: the builders are used up
        self::assertSame($first, $service->forCourse(5, 'lead'));
        self::assertSame(600, QuestionHintService::CACHE_TTL);
    }
}
