<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Service\FsrsService;
use OCA\Learning\Service\QuestionTagService;
use OCA\Learning\Service\Tutor\TutorCandidateRepository;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class TutorCandidateRepositoryTest extends TestCase {
    public function testLoadScopesBeforeLimitExcludesPbqAndJoinsOnlyThisUsersItem(): void {
        $now = time();
        $rows = [
            ['question_id' => 11, 'pool_id' => 2, 'type' => 'single', 'text' => 'Which of the following controls?',
                'chapter_key' => 'chapter', 'objective' => '2.4', 'item_id' => 5, 'box' => 2,
                'next_review' => $now - 100, 'last_reviewed' => $now - 86400, 'stability' => 1],
            ['question_id' => 12, 'pool_id' => 2, 'type' => 'open', 'text' => 'Explain VLANs',
                'chapter_key' => null, 'objective' => null, 'item_id' => null],
        ];
        $qb = new FakeQueryBuilder(FakeResult::fromFetchAll($rows));
        $db = new FakeDbConnection([$qb]);
        $tags = $this->createMock(QuestionTagService::class);
        $tags->expects($this->once())->method('tagsForQuestions')->with([11, 12])->willReturn([11 => ['concepts' => ['vlan']]]);
        $cards = (new TutorCandidateRepository($db, new FsrsService(), $tags))->load('alice', [2], [11, 12], [13]);
        $this->assertCount(2, $cards);
        $this->assertSame(400, $qb->maxResults);
        $this->assertSame('2.4', $cards[0]->objective);
        $this->assertSame(['vlan'], $cards[0]->concepts);
        $this->assertTrue($cards[0]->optionsListStyle);
        $this->assertTrue($cards[0]->due);
        $this->assertEqualsWithDelta(0.9, $cards[0]->retrievability, 0.0001);
        $this->assertSame('pool:2', $cards[1]->objective);
        $this->assertNull($cards[1]->retrievability);
        $this->assertFalse($cards[1]->due);
        $this->assertSame(['field' => 'li.next_review', 'direction' => 'ASC'], $qb->orderBys[1]);
        $this->assertSame(['field' => 'q.id', 'direction' => 'ASC'], $qb->orderBys[2]);
        $conditions = array_merge($qb->whereCalls, $qb->andWhereCalls);
        $byField = [];
        foreach ($conditions as $c) {
            $byField[$c['type'] . ':' . $c['left']] = $c['right']['value'];
        }
        $this->assertSame([2], $byField['in:q.pool_id']);
        $this->assertSame('pbq', $byField['neq:q.question_type']);
        $this->assertSame([11, 12], $byField['in:q.id']);
        $this->assertSame([13], $byField['notIn:q.id']);
        $join = json_encode($qb->joins[0]);
        $this->assertStringContainsString('li.user_id', $join);
        $this->assertStringContainsString('alice', $join);
        $this->assertSame('left', $qb->joins[0]['type']);
        $this->assertSame('learning_question_tags', $qb->joins[1]['join']);
    }

    public function testEmptyScopesNeverReadAndNullQuestionFilterIsDistinctFromEmpty(): void {
        $db = new FakeDbConnection();
        $tags = $this->createMock(QuestionTagService::class);
        $tags->method('tagsForQuestions')->willReturn([]);
        $repo = new TutorCandidateRepository($db, new FsrsService(), $tags);
        $this->assertSame([], $repo->load('alice', [], null, []));
        $this->assertSame([], $repo->load('alice', [2], [], []));
        $this->assertSame([], $db->issuedBuilders);
        $repo->rows('alice', [2], null);
        $this->assertCount(1, $db->issuedBuilders);
        $this->assertNull($db->issuedBuilders[0]->maxResults, 'mastery must not be capped at 400');
        $this->assertSame('chapter', TutorCandidateRepository::objective(['chapter_key' => 'chapter', 'pool_id' => 2]));
    }

    public function testAFreeTextChapterKeyBecomesAKeySafeObjectiveThatEventsAccept(): void {
        foreach (['Kapitel 1', 'Grundlagen/IT', 'Übung 3', str_repeat('k', 65)] as $chapter) {
            $objective = TutorCandidateRepository::objective(['objective' => null, 'chapter_key' => $chapter, 'pool_id' => 2]);
            // The pattern appendEvent() enforces on every string value of a payload.
            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_.:\-]{1,64}$/D', $objective, $chapter);
            $this->assertSame($objective, TutorCandidateRepository::fallbackObjective($chapter, 2), 'stable');
        }
        $this->assertNotSame(
            TutorCandidateRepository::fallbackObjective('Kapitel 1', 2),
            TutorCandidateRepository::fallbackObjective('Kapitel 2', 2),
        );
        $this->assertSame('kapitel-1', TutorCandidateRepository::fallbackObjective('Kapitel 1', 2), 'readable: the learner sees and types it');
        $this->assertMatchesRegularExpression('/^ch:[0-9a-f]{16}$/D', TutorCandidateRepository::fallbackObjective('Übung 3', 2), 'hash only as a last resort');
        $this->assertSame('net-1.2', TutorCandidateRepository::fallbackObjective('net-1.2', 2), 'a safe key is kept');
        $this->assertSame('pool:2', TutorCandidateRepository::fallbackObjective('', 2));
        $this->assertSame('pool:2', TutorCandidateRepository::fallbackObjective(null, 2));
        $this->assertSame('2.4', TutorCandidateRepository::objective(['objective' => '2.4', 'chapter_key' => 'Kapitel 1', 'pool_id' => 2]));
    }
}
