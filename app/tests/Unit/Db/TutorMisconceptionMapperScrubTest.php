<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Db;

use OCA\Learning\Db\TutorMisconceptionMapper;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use PHPUnit\Framework\TestCase;

/** "Delete" must remove the copies of a concept key outside learning_tutor_miscon (S20). */
final class TutorMisconceptionMapperScrubTest extends TestCase {
    private const GOAL = ['due' => 3, 'target_cards' => 5,
        'open_misconceptions' => [['concept' => 'subnetting.cidr', 'objective' => 'net'], ['concept' => 'dns.ttl', 'objective' => 'dns']],
        'misconceptions_before' => [4, 7, 9]];

    public function testGoalLosesOneConceptAndItsId(): void {
        $goal = TutorMisconceptionMapper::scrubGoal(self::GOAL, 'subnetting.cidr', 7);
        self::assertSame([['concept' => 'dns.ttl', 'objective' => 'dns']], $goal['open_misconceptions']);
        self::assertSame([4, 9], $goal['misconceptions_before']);
        self::assertSame(3, $goal['due']);
    }

    public function testGoalLosesEveryMisconceptionOnDeleteAll(): void {
        $goal = TutorMisconceptionMapper::scrubGoal(self::GOAL, null, null);
        self::assertSame([], $goal['open_misconceptions']);
        self::assertSame([], $goal['misconceptions_before']);
        self::assertSame(5, $goal['target_cards']);
    }

    public function testAGoalWithoutTheKeysIsLeftAlone(): void {
        self::assertSame(['target_cards' => 3], TutorMisconceptionMapper::scrubGoal(['target_cards' => 3], null, null));
    }

    public function testEventPayloadKeepsSourceAndCountButNotTheConcept(): void {
        $payload = ['concept' => 'dns.ttl', 'source' => 'model', 'count' => 2];
        self::assertSame(['source' => 'model', 'count' => 2], TutorMisconceptionMapper::scrubPayload($payload, null));
        self::assertSame(['source' => 'model', 'count' => 2], TutorMisconceptionMapper::scrubPayload($payload, 'dns.ttl'));
        self::assertSame($payload, TutorMisconceptionMapper::scrubPayload($payload, 'other'));
    }

    public function testStoredLearnerStateLosesTheConceptAtBothPlaces(): void {
        $stored = ['due' => 1, 'open_misconceptions' => [['concept' => 'a', 'objective' => 'x'], ['concept' => 'b', 'objective' => 'y']],
            'goal' => ['open_misconceptions' => [['concept' => 'a', 'objective' => 'x'], ['concept' => 'b', 'objective' => 'y']]]];
        $one = TutorMisconceptionMapper::scrubResult($stored, 'a', 5);
        self::assertSame([['concept' => 'b', 'objective' => 'y']], $one['open_misconceptions']);
        self::assertSame([['concept' => 'b', 'objective' => 'y']], $one['goal']['open_misconceptions']);
        $all = TutorMisconceptionMapper::scrubResult($stored, null, null);
        self::assertSame([], $all['open_misconceptions']);
        self::assertSame([], $all['goal']['open_misconceptions']);
        self::assertSame(1, $all['due']);
    }

    public function testScrubCopiesWritesBackOnlyChangedRowsOfThisUser(): void {
        $sessions = new FakeQueryBuilder(FakeResult::fromFetchAll([
            ['id' => '1', 'goal_json' => json_encode(self::GOAL)],
            ['id' => '2', 'goal_json' => '{"target_cards":3}'],
        ]));
        $update = new FakeQueryBuilder(null, 1);
        $events = new FakeQueryBuilder(FakeResult::fromFetchAll([
            ['id' => '10', 'payload_json' => '{"concept":"dns.ttl","source":"model","count":1}'],
            ['id' => '11', 'payload_json' => '{"source":"option_feedback","count":1}'],
        ]));
        $eventUpdate = new FakeQueryBuilder(null, 1);
        $learnerState = ['due' => 1, 'open_misconceptions' => [['concept' => 'dns.ttl', 'objective' => 'dns']],
            'goal' => ['target_cards' => 5, 'open_misconceptions' => [['concept' => 'dns.ttl', 'objective' => 'dns']]]];
        $receipts = new FakeQueryBuilder(FakeResult::fromFetchAll([
            ['id' => '20', 'result_json' => json_encode($learnerState)],
            ['id' => '21', 'result_json' => '{"due":1,"open_misconceptions":[]}'],
        ]));
        $receiptUpdate = new FakeQueryBuilder(null, 1);
        $db = new FakeDbConnection([$sessions, $update, $events, $eventUpdate, $receipts, $receiptUpdate]);
        (new TutorMisconceptionMapper($db))->scrubCopies('ann');
        self::assertCount(6, $db->issuedBuilders, 'one write per changed session, event and receipt, none for the rest');
        self::assertSame('ann', $receipts->namedParameters[0]['value']);
        self::assertSame('%open\\_misconceptions%', $receipts->namedParameters[1]['value']);
        self::assertStringNotContainsString('dns.ttl', json_encode($receiptUpdate->setCalls), 'a stored get_learner_state result loses the concept');
        self::assertStringContainsString('target_cards\\":5', json_encode($receiptUpdate->setCalls), 'the rest of the stored result stays');
        self::assertSame('ann', $sessions->namedParameters[0]['value']);
        self::assertStringNotContainsString('dns.ttl', json_encode($update->setCalls));
        self::assertStringNotContainsString('dns.ttl', json_encode($eventUpdate->setCalls));
    }
}
