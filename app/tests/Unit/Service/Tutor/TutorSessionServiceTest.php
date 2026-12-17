<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Db\TutorEvent;
use OCA\Learning\Db\TutorEventMapper;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Db\TutorSessionMapper;
use OCA\Learning\Service\Llm\ConsentService;
use OCA\Learning\Service\Tutor\TutorDeniedException;
use OCA\Learning\Service\Tutor\TutorGuard;
use OCA\Learning\Service\Tutor\TutorMasteryService;
use OCA\Learning\Service\Tutor\TutorScope;
use OCA\Learning\Service\Tutor\TutorSessionService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCP\DB\Exception as DbException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class TutorSessionServiceTest extends TestCase {
    private function fixture(array $queries = []): array {
        $db = new FakeDbConnection($queries);
        $sessions = $this->createMock(TutorSessionMapper::class);
        $events = $this->createMock(TutorEventMapper::class);
        $scope = $this->createMock(TutorScope::class);
        $mastery = $this->createMock(TutorMasteryService::class);
        $consent = $this->createMock(ConsentService::class);
        $consent->method('epoch')->with('alice')->willReturn(3);
        $guard = $this->createMock(TutorGuard::class);
        return [new TutorSessionService($db, $sessions, $events, $scope, $mastery, $consent, $guard),
            $db, $sessions, $events, $scope, $mastery, $guard];
    }

    private function session(): TutorSession {
        $s = new TutorSession();
        $s->setId(9);
        $s->setUserId('alice');
        $s->setStatus('open');
        $s->setPhase('awaiting_answer');
        $s->setAttemptsOnItem(0);
        return $s;
    }

    private function snapshot(int $due = 20, int $newAvailable = 7, int $cards = 1): array {
        return ['due' => $due, 'due_tomorrow' => 23, 'new_available' => $newAvailable, 'mastery' => [
            '2.4' => ['value' => 0.3, 'known' => true, 'n' => 2],
            '3.2' => ['value' => 0.1, 'known' => false, 'n' => 0],
        ], 'misconceptions' => [], 'all_misconceptions' => [], 'objectives' => array_fill(11, $cards, '2.4')];
    }

    public function testStartSetsGoalEpochAndClosesOnlyOwnedOpenSessionsAtomically(): void {
        $close = new FakeQueryBuilder(null, 1);
        [$service, $db, $sessions, $events, $scope, $mastery, $guard] = $this->fixture([$close]);
        $guard->expects($this->once())->method('assert')->with('alice', $this->callback(function (TutorSession $s): bool {
            $this->assertSame(3, $s->getConsentEpoch());
            $this->assertSame('open', $s->getStatus());
            $this->assertNull($s->getId());
            return true;
        }), true);
        $scope->method('resolve')->with('alice', 7, null)->willReturn(['poolIds' => [2], 'questionFilter' => [11]]);
        $mastery->method('snapshot')->with('alice', [2], [11])->willReturn($this->snapshot());
        $sessions->expects($this->once())->method('insert')->willReturnCallback(static function (TutorSession $s): TutorSession {
            $s->setId(9);
            return $s;
        });
        $events->method('getNextSeq')->with(9)->willReturn(1);
        $events->expects($this->once())->method('insert')->willReturnCallback(function (TutorEvent $e): TutorEvent {
            $this->assertSame('session_started', $e->getType());
            $this->assertSame(['mode' => 'walk', 'target_cards' => 15], json_decode($e->getPayloadJson(), true));
            return $e;
        });
        $s = $service->start('alice', 7, null, 'walk', null);
        $goal = json_decode($s->getGoalJson(), true);
        $this->assertSame(15, $goal['target_cards']);
        $this->assertSame(30, $goal['minutes']);
        $this->assertSame(['2.4'], $goal['weak_objectives']);
        $this->assertSame('idle', $s->getPhase());
        $this->assertSame('[]', $s->getRecentJson());
        $this->assertSame(0, $s->getAttemptsOnItem());
        $this->assertSame('alice', $close->whereCalls[0]['right']['value']);
        $this->assertSame('open', $close->andWhereCalls[0]['right']['value']);
        $this->assertSame(1, $db->beginTransactionCalls, 'no nested transactions');
        $this->assertSame(1, $db->commitCalls);
    }

    public static function goalCases(): iterable {
        yield 'new learner, many new cards' => [0, 40, 5, 10];
        yield 'new learner, 2 new cards' => [0, 2, 2, 5];
        yield 'due 20 capped at 15' => [20, 7, 15, 30];
        yield 'due 4 plus 5 new' => [4, 9, 9, 20];
        yield 'all seen, nothing due: short practice round' => [0, 0, 5, 10, 30];
        yield 'all seen, 2 cards in scope' => [0, 0, 2, 5, 2];
        yield 'empty scope' => [0, 0, 0, 0, 0];
    }

    #[DataProvider('goalCases')]
    public function testGoalTargetFollowsDueAndAvailableNewCards(int $due, int $new, int $target, int $minutes, int $cards = 40): void {
        [$service, , $sessions, $events, $scope, $mastery] = $this->fixture([new FakeQueryBuilder(null, 0)]);
        $scope->method('resolve')->willReturn(['poolIds' => [2], 'questionFilter' => [11]]);
        $mastery->method('snapshot')->willReturn($this->snapshot($due, $new, $cards));
        $sessions->method('insert')->willReturnCallback(static function (TutorSession $s): TutorSession {
            $s->setId(9);
            return $s;
        });
        $events->method('getNextSeq')->willReturn(1);
        $events->method('insert')->willReturnArgument(0);
        $goal = json_decode($service->start('alice', 7, null, 'walk', null)->getGoalJson(), true);
        $this->assertSame($target, $goal['target_cards']);
        $this->assertSame($minutes, $goal['minutes']);
    }

    public function testDeniedStartDoesNotCloseOldSessionOrReadMastery(): void {
        [$service, $db, $sessions, , $scope, $mastery, $guard] = $this->fixture();
        $guard->method('assert')->willThrowException(new TutorDeniedException('exam_active', 423));
        $sessions->expects($this->never())->method('insert');
        $scope->method('resolve')->willReturn(['poolIds' => [2], 'questionFilter' => null]);
        $mastery->expects($this->never())->method('snapshot');
        try {
            $service->start('alice', null, null, 'walk', null);
            $this->fail('denied start');
        } catch (TutorDeniedException $e) {
            $this->assertSame(423, $e->http);
        }
        $this->assertSame([], $db->issuedBuilders);
        $this->assertSame(0, $db->beginTransactionCalls);
    }

    public function testGetRejectsMissingAndForeignSession(): void {
        $foreign = $this->session();
        $foreign->setUserId('bob');
        foreach ([null, $foreign] as $s) {
            [$service, , $sessions] = $this->fixture();
            $sessions->method('findById')->with(9)->willReturn($s);
            try {
                $service->get('alice', 9);
                $this->fail('session exposed');
            } catch (TutorDeniedException $e) {
                $this->assertSame(['not_found', 404], [$e->error, $e->http]);
            }
        }
    }

    public function testEndComputesCalibrationAndOnlyTouchedMastery(): void {
        [$service, $db, $sessions, $events, $scope, $mastery, $guard] = $this->fixture([new FakeQueryBuilder(null, 1)]);
        $s = $this->session();
        $s->setCardsDone(3);
        $s->setCardsFirstTry(2);
        $s->setSureTotal(2);
        $s->setSureCorrect(1);
        $s->setStartedAt(100);
        $before = ['value' => 0.2, 'known' => true, 'n' => 2];
        $s->setGoalJson(json_encode(['mastery_before' => ['2.4' => $before], 'misconceptions_before' => [5]]));
        $sessions->method('findById')->willReturn($s);
        $guard->expects($this->once())->method('assert')->with('alice', $s, false);
        $scope->method('resolve')->willReturn(['poolIds' => [2], 'questionFilter' => [11]]);
        $after = $this->snapshot();
        $after['all_misconceptions'] = [['id' => 5, 'resolved_at' => 150], ['id' => 6, 'resolved_at' => null]];
        $mastery->method('snapshot')->with('alice', [2], [11])->willReturn($after);
        $event = new TutorEvent();
        $event->setQuestionId(11);
        $event->setType('answer_checked');
        $events->method('findBySession')->with(9)->willReturn([$event]);
        $events->method('getNextSeq')->willReturn(5);
        $events->expects($this->once())->method('insert')->willReturnArgument(0);
        $summary = $service->end('alice', 9);
        $this->assertSame(0.5, $summary['calibration']);
        $this->assertSame(3, $summary['cards']);
        $this->assertSame(1, $summary['new_misconceptions']);
        $this->assertSame(1, $summary['resolved_misconceptions']);
        $this->assertSame(['2.4' => ['before' => $before, 'after' => $after['mastery']['2.4']]], $summary['mastery']);
        $this->assertSame(23, $summary['due_tomorrow']);
        $this->assertSame(1, $db->commitCalls);
    }

    /** @return list<array{string}> */
    public static function refusedForGood(): array {
        return [['consent_required'], ['course_closed']];
    }

    #[DataProvider('refusedForGood')]
    public function testEndClosesASessionTheGuardRefusesForGood(string $error): void {
        // Stale consent epoch or closed course: every action is refused, so ending must still close
        // the session (counters only, no scope or mastery read) instead of throwing.
        $close = new FakeQueryBuilder(null, 1);
        [$service, $db, $sessions, $events, $scope, $mastery, $guard] = $this->fixture([$close]);
        $s = $this->session();
        $s->setCardsDone(4);
        $s->setCardsFirstTry(3);
        $s->setSureTotal(0);
        $s->setSureCorrect(0);
        $s->setStartedAt(100);
        $s->setGoalJson(json_encode(['mastery_before' => [], 'misconceptions_before' => []]));
        $sessions->method('findById')->willReturn($s);
        $guard->method('assert')->willThrowException(new TutorDeniedException($error, 403));
        $scope->expects($this->never())->method('resolve');
        $mastery->expects($this->never())->method('snapshot');
        $events->method('findBySession')->willReturn([]);
        $events->method('getNextSeq')->willReturn(2);
        $events->expects($this->once())->method('insert')->willReturnArgument(0);
        $summary = $service->end('alice', 9);
        $this->assertSame(4, $summary['cards']);
        $this->assertSame(3, $summary['first_try']);
        $this->assertNull($summary['calibration']);
        $this->assertSame([], $summary['mastery']);
        $this->assertSame(0, $summary['new_misconceptions']);
        $this->assertNull($summary['due_tomorrow']);
        $conditions = [];
        foreach ($close->andWhereCalls as $condition) {
            $conditions[$condition['left']] = $condition['right']['value'];
        }
        $this->assertSame('open', $conditions['status']);
        $this->assertSame(1, $db->commitCalls);
    }

    public function testEndClosesASessionWhoseScopeIsGone(): void {
        // The guard passes, but the pool is now locked behind required pools (or the course is
        // gone): resolve() refuses with 404. Before 2026-12-17 End session threw that 404 forever.
        $close = new FakeQueryBuilder(null, 1);
        [$service, $db, $sessions, $events, $scope, $mastery] = $this->fixture([$close]);
        $s = $this->session();
        $s->setCardsDone(2);
        $s->setCardsFirstTry(1);
        $s->setSureTotal(0);
        $s->setSureCorrect(0);
        $s->setStartedAt(100);
        $s->setGoalJson(json_encode(['mastery_before' => [], 'misconceptions_before' => []]));
        $sessions->method('findById')->willReturn($s);
        $scope->expects($this->once())->method('resolve')->willThrowException(new TutorDeniedException('not_found', 404));
        $mastery->expects($this->never())->method('snapshot');
        $events->method('findBySession')->willReturn([]);
        $events->method('getNextSeq')->willReturn(2);
        $events->expects($this->once())->method('insert')->willReturnArgument(0);
        $summary = $service->end('alice', 9);
        $this->assertSame(2, $summary['cards']);
        $this->assertNull($summary['due_tomorrow']);
        $this->assertSame(1, $db->commitCalls);
    }

    public function testEndStillThrowsForOtherDenials(): void {
        [$service, $db, $sessions, , $scope, , $guard] = $this->fixture();
        $sessions->method('findById')->willReturn($this->session());
        $guard->method('assert')->willThrowException(new TutorDeniedException('exam_active', 423));
        $scope->expects($this->never())->method('resolve');
        try {
            $service->end('alice', 9);
            $this->fail('expected a denial');
        } catch (TutorDeniedException $e) {
            $this->assertSame('exam_active', $e->error);
        }
        $this->assertSame(0, $db->commitCalls);
    }

    public function testCasClaimsFirstAttemptAndDoesNotMutateLoser(): void {
        foreach ([0, 1] as $affected) {
            $qb = new FakeQueryBuilder(null, $affected);
            [$service] = $this->fixture([$qb]);
            $s = $this->session();
            $this->assertSame($affected === 1, $service->casPhase($s, ['awaiting_answer'], 'checked', ['attempts_on_item' => 1]));
            $conditions = [];
            foreach ($qb->andWhereCalls as $condition) {
                $conditions[$condition['left']] = $condition['right']['value'];
            }
            $this->assertSame(0, $conditions['attempts_on_item']);
            $this->assertSame(['awaiting_answer'], $conditions['phase']);
            $this->assertSame('open', $conditions['status']);
            $this->assertSame('alice', $conditions['user_id']);
            $this->assertSame($affected, $s->getAttemptsOnItem());
            $this->assertSame($affected === 1 ? 'checked' : 'awaiting_answer', $s->getPhase());
        }
    }

    public function testAppendRollsBackBeforeRetryingUniqueAndReturnsSequence(): void {
        [$service, $db, , $events] = $this->fixture();
        $events->method('findBySessionAndCallId')->willReturn(null);
        $events->method('getNextSeq')->willReturnOnConsecutiveCalls(1, 2);
        $calls = 0;
        $events->expects($this->exactly(2))->method('insert')->willReturnCallback(function (TutorEvent $event) use (&$calls, $db): TutorEvent {
            if ($calls++ === 0) {
                throw new DbException(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION);
            }
            $this->assertSame(1, $db->rollBackCalls);
            $this->assertSame(2, $event->getSeq());
            $this->assertSame(['len' => 17], json_decode($event->getPayloadJson(), true));
            return $event;
        });
        $this->assertSame(2, $service->appendEvent($this->session(), 'recall_given', 11, 'call-1', ['len' => 17], null));
        $this->assertSame(2, $db->beginTransactionCalls);
        $this->assertSame(1, $db->commitCalls);
    }

    public function testDuplicateCallDoesNotAppendOrReplaceResult(): void {
        [$service, $db, , $events] = $this->fixture();
        $existing = new TutorEvent();
        $existing->setSeq(4);
        $existing->setResultJson('{"correct":false}');
        $events->method('findBySessionAndCallId')->with(9, 'same-call')->willReturn($existing);
        $events->expects($this->never())->method('insert');
        $this->assertSame(4, $service->appendEvent($this->session(), 'answer_checked', 11, 'same-call', [], ['correct' => true]));
        $this->assertSame('{"correct":false}', $existing->getResultJson());
        $this->assertSame(1, $db->commitCalls);
    }

    public static function invalidEvents(): iterable {
        yield ['recall_given', ['text' => 'private text'], null];
        yield ['recall_given', ['len' => 'private text'], null];
        yield ['unknown', [], null];
        yield ['answer_checked', [], ['nested' => ['answer_text' => 'private text']]];
        yield ['material_ref', ['ref' => 'm' . '0123456789abcdef0123456789abcdef', 'kind' => 'chunk', 'src' => 'Some prose about the topic', 'id' => 5], null];
        yield ['material_ref', ['ref' => 'm0123456789abcdef0123456789abcdef', 'kind' => 'chunk', 'src' => 'course_material', 'id' => -1], null];
        yield ['material_ref', ['ref' => 'm0123456789abcdef0123456789abcdef', 'kind' => 'chunk', 'src' => 'course_material', 'id' => 5, 'title' => 'x'], null];
        yield ['material_ref', ['ref' => 'm0123456789abcdef0123456789abcdef', 'kind' => 'chunk', 'src' => 'course_material', 'id' => 'five'], null];
        yield ['navigated', ['view' => 'a view with spaces'], null];
    }

    #[DataProvider('invalidEvents')]
    public function testLearnerContentIsRejectedBeforeStartingATransaction(string $type, array $payload, ?array $result): void {
        [$service, $db, , $events] = $this->fixture();
        $events->expects($this->never())->method('insert');
        try {
            $service->appendEvent($this->session(), $type, 11, null, $payload, $result);
            $this->fail('content accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(0, $db->beginTransactionCalls);
        }
    }

    public function testCasCannotChangeOwnerOrPersistLearnerAnswer(): void {
        foreach ([['user_id' => 'bob'], ['last_check_json' => '{"answer":"private text"}'],
            ['last_check_json' => '{"text":"private text"}'], ['last_check_json' => '{"chosen":["private text"]}']] as $set) {
            [$service, $db] = $this->fixture();
            try {
                $service->casPhase($this->session(), ['awaiting_answer'], 'checked', $set);
                $this->fail('unsafe update accepted');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame([], $db->issuedBuilders);
            }
        }
    }

    public function testEventRetryIsBoundedAndOtherDatabaseErrorsAreNotRetried(): void {
        foreach ([DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION => 2, DbException::REASON_DEADLOCK => 1] as $reason => $attempts) {
            [$service, $db, , $events] = $this->fixture();
            $events->method('getNextSeq')->willReturn(1);
            $error = new DbException($reason);
            $events->expects($this->exactly($attempts))->method('insert')->willThrowException($error);
            try {
                $service->appendEvent($this->session(), 'recall_given', 11, null, ['len' => 3], null);
                $this->fail('database failure was swallowed');
            } catch (DbException $e) {
                $this->assertSame($error, $e);
            }
            $this->assertSame($attempts, $db->rollBackCalls);
            $this->assertSame(0, $db->commitCalls);
        }
    }

    public function testStartFailureRollsBackClosingTheOldSession(): void {
        [$service, $db, $sessions, $events, $scope, $mastery] = $this->fixture([new FakeQueryBuilder(null, 1)]);
        $scope->method('resolve')->willReturn(['poolIds' => [2], 'questionFilter' => null]);
        $mastery->method('snapshot')->willReturn($this->snapshot());
        $sessions->method('insert')->willThrowException(new \RuntimeException('storage failed'));
        $events->expects($this->never())->method('insert');
        try {
            $service->start('alice', null, null, 'walk', null);
            $this->fail('failure was swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('storage failed', $e->getMessage());
        }
        $this->assertSame(1, $db->rollBackCalls);
        $this->assertSame(0, $db->commitCalls);
    }
}
