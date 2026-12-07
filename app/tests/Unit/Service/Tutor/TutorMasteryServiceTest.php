<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Db\TutorMisconception;
use OCA\Learning\Db\TutorMisconceptionMapper;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Db\TutorSessionMapper;
use OCA\Learning\Service\Tutor\MasteryCalculator;
use OCA\Learning\Service\Tutor\TutorCandidateRepository;
use OCA\Learning\Service\Tutor\TutorMasteryService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class TutorMasteryServiceTest extends TestCase {
    public function testKnownWeakObjectivesScopedMisconceptionsAndSafeLastSession(): void {
        $repo = $this->createMock(TutorCandidateRepository::class);
        $repo->method('rows')->with('alice', [2], [11, 12])->willReturn([
            ['question_id' => 11, 'objective' => '2.4', 'item_id' => 1, 'next_review' => time() - 10,
                'last_reviewed' => time() - 86400, 'correct_count' => 1, 'incorrect_count' => 3],
            ['question_id' => 12, 'objective' => '3.2', 'item_id' => 2, 'next_review' => time() + 86400,
                'last_reviewed' => null, 'correct_count' => 0, 'incorrect_count' => 0],
        ]);
        $repo->method('retrievability')->willReturn(0.9);
        $misconceptions = $this->createMock(TutorMisconceptionMapper::class);
        $entries = [];
        foreach (range(1, 8) as $id) {
            $m = new TutorMisconception();
            $m->setId($id);
            $m->setQuestionId($id === 8 ? 99 : 11);
            $m->setConceptKey('concept-' . $id);
            $m->setNote('PRIVATE_NOTE');
            $m->setFirstSeen(1);
            $m->setSeenCount($id);
            $m->setResolvedAt($id === 7 ? time() : null);
            $entries[] = $m;
        }
        $misconceptions->method('findByUser')->with('alice')->willReturn($entries);
        $sessions = $this->createMock(TutorSessionMapper::class);
        $last = new TutorSession();
        $last->setId(4);
        $last->setStatus('closed');
        $last->setPoolId(2);
        $last->setCardsDone(3);
        $last->setCardsFirstTry(2);
        $last->setEndedAt(100);
        $last->setSummaryJson('{"text":"PRIVATE_SUMMARY"}');
        $sessions->method('findRecentByUser')->willReturn([$last]);
        $service = new TutorMasteryService($repo, new MasteryCalculator(), $misconceptions, $sessions);
        $state = $service->learnerState('alice', [2], [11, 12]);
        $this->assertSame(1, $state['due']);
        $this->assertCount(1, $state['weak_objectives'], 'unknown is not weak');
        $this->assertSame('2.4', $state['weak_objectives'][0]['key']);
        $this->assertEqualsWithDelta(0.5 / 3 + 0.45, $state['weak_objectives'][0]['value'], 0.00001);
        $this->assertCount(5, $state['open_misconceptions']);
        $this->assertSame(['concept' => 'concept-6', 'objective' => '2.4'], $state['open_misconceptions'][0]);
        $this->assertSame(['id' => 4, 'cards' => 3, 'first_try' => 2, 'ended_at' => 100], $state['last_session']);
        $this->assertStringNotContainsString('PRIVATE', json_encode($state));
        $snapshot = $service->snapshot('alice', [2], [11, 12]);
        $this->assertSame(2, $snapshot['due_tomorrow']);
        $this->assertSame(0, $snapshot['new_available'], 'both cards already have a Leitner item');
        $this->assertFalse($snapshot['mastery']['3.2']['known']);
        $this->assertCount(7, $snapshot['all_misconceptions'], 'foreign question excluded');
    }

    public function testSnapshotCountsCardsWithoutLeitnerItemAsNewAvailable(): void {
        $repo = $this->createMock(TutorCandidateRepository::class);
        $repo->method('rows')->willReturn([
            ['question_id' => 11, 'objective' => '2.4', 'item_id' => null, 'next_review' => null, 'last_reviewed' => null],
            ['question_id' => 12, 'objective' => '2.4', 'item_id' => null, 'next_review' => null, 'last_reviewed' => null],
            // same question again via a second objective tag: must not count twice
            ['question_id' => 12, 'objective' => '2.5', 'item_id' => null, 'next_review' => null, 'last_reviewed' => null],
            ['question_id' => 13, 'objective' => '3.2', 'item_id' => 5, 'next_review' => time() + 86400,
                'last_reviewed' => null, 'correct_count' => 0, 'incorrect_count' => 0],
        ]);
        $misconceptions = $this->createMock(TutorMisconceptionMapper::class);
        $misconceptions->method('findByUser')->willReturn([]);
        $service = new TutorMasteryService($repo, new MasteryCalculator(), $misconceptions, $this->createMock(TutorSessionMapper::class));
        $snapshot = $service->snapshot('alice', [2], null);
        $this->assertSame(2, $snapshot['new_available']);
        $this->assertSame(0, $snapshot['due']);
    }

    public function testSnapshotCountsDueOncePerQuestionDespiteSeveralObjectiveRows(): void {
        $repo = $this->createMock(TutorCandidateRepository::class);
        $repo->method('rows')->willReturn([
            ['question_id' => 11, 'objective' => '2.4', 'item_id' => 1, 'next_review' => time() - 10,
                'last_reviewed' => null, 'correct_count' => 0, 'incorrect_count' => 0],
            // same question via a second objective tag: must not count twice
            ['question_id' => 11, 'objective' => '2.5', 'item_id' => 1, 'next_review' => time() - 10,
                'last_reviewed' => null, 'correct_count' => 0, 'incorrect_count' => 0],
        ]);
        $misconceptions = $this->createMock(TutorMisconceptionMapper::class);
        $misconceptions->method('findByUser')->willReturn([]);
        $service = new TutorMasteryService($repo, new MasteryCalculator(), $misconceptions, $this->createMock(TutorSessionMapper::class));
        $snapshot = $service->snapshot('alice', [2], null);
        $this->assertSame(1, $snapshot['due']);
        $this->assertSame(1, $snapshot['due_tomorrow']);
    }

    public function testEmptyScopeRevealsNoSessionOrMisconception(): void {
        $repo = $this->createMock(TutorCandidateRepository::class);
        $repo->method('rows')->willReturn([]);
        $misconceptions = $this->createMock(TutorMisconceptionMapper::class);
        $misconceptions->expects($this->never())->method('findByUser');
        $sessions = $this->createMock(TutorSessionMapper::class);
        $sessions->expects($this->never())->method('findRecentByUser');
        $this->assertSame(['due' => 0, 'weak_objectives' => [], 'open_misconceptions' => [], 'last_session' => null],
            (new TutorMasteryService($repo, new MasteryCalculator(), $misconceptions, $sessions))->learnerState('alice', []));
    }
}
