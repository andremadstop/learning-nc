<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Db;

use OCA\Learning\Db\QuestionTag;
use OCA\Learning\Db\QuestionTagMapper;
use OCA\Learning\Db\TutorEvent;
use OCA\Learning\Db\TutorEventMapper;
use OCA\Learning\Db\TutorMisconception;
use OCA\Learning\Db\TutorMisconceptionMapper;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Db\TutorSessionMapper;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use PHPUnit\Framework\TestCase;

class TutorMappersTest extends TestCase {

    public function testTutorSessionEntityAndMapper(): void {
        $session = new TutorSession();
        $session->setUserId('learner1');
        $session->setCourseId(10);
        $session->setPoolId(5);
        $session->setMode('walk');
        $session->setFocusKey(null);
        $session->setChannel('text');
        $session->setStatus('open');
        $session->setPhase('recall');
        $session->setCurrentQuestionId(101);
        $session->setCurrentItemId(201);
        $session->setCurrentFormat('recall');
        $session->setOptionOrder('["1","2"]');
        $session->setItemIssuedAt(1700000000);
        $session->setAttemptsOnItem(1);
        $session->setHintsUsed(0);
        $session->setConfidence('sure');
        $session->setLastCheckJson('{"correct":true}');
        $session->setCardsDone(2);
        $session->setCardsFirstTry(2);
        $session->setSureTotal(2);
        $session->setSureCorrect(2);
        $session->setNewInSession(1);
        $session->setRecentJson('[]');
        $session->setConsentEpoch(1);
        $session->setGoalJson('{"target":10}');
        $session->setSummaryJson(null);
        $session->setLockedReason(null);
        $session->setStartedAt(1700000000);
        $session->setLastActivityAt(1700000100);
        $session->setEndedAt(null);

        $this->assertSame('learner1', $session->getUserId());
        $this->assertSame(10, $session->getCourseId());
        $this->assertSame(5, $session->getPoolId());
        $this->assertSame('walk', $session->getMode());
        $this->assertNull($session->getFocusKey());
        $this->assertSame('text', $session->getChannel());
        $this->assertSame('open', $session->getStatus());
        $this->assertSame('recall', $session->getPhase());
        $this->assertSame(101, $session->getCurrentQuestionId());
        $this->assertSame(201, $session->getCurrentItemId());
        $this->assertSame('recall', $session->getCurrentFormat());
        $this->assertSame('["1","2"]', $session->getOptionOrder());
        $this->assertSame(1700000000, $session->getItemIssuedAt());
        $this->assertSame(1, $session->getAttemptsOnItem());
        $this->assertSame(0, $session->getHintsUsed());
        $this->assertSame('sure', $session->getConfidence());
        $this->assertSame('{"correct":true}', $session->getLastCheckJson());
        $this->assertSame(2, $session->getCardsDone());
        $this->assertSame(2, $session->getCardsFirstTry());
        $this->assertSame(2, $session->getSureTotal());
        $this->assertSame(2, $session->getSureCorrect());
        $this->assertSame(1, $session->getNewInSession());
        $this->assertSame('[]', $session->getRecentJson());
        $this->assertSame(1, $session->getConsentEpoch());
        $this->assertSame('{"target":10}', $session->getGoalJson());
        $this->assertNull($session->getSummaryJson());
        $this->assertNull($session->getLockedReason());
        $this->assertSame(1700000000, $session->getStartedAt());
        $this->assertSame(1700000100, $session->getLastActivityAt());
        $this->assertNull($session->getEndedAt());

        $row = [
            'id' => 1, 'user_id' => 'learner1', 'course_id' => 10, 'pool_id' => 5,
            'mode' => 'walk', 'focus_key' => null, 'channel' => 'text', 'status' => 'open',
            'phase' => 'recall', 'current_question_id' => 101, 'current_item_id' => 201,
            'current_format' => 'recall', 'option_order' => '["1","2"]', 'item_issued_at' => 1700000000,
            'attempts_on_item' => 1, 'hints_used' => 0, 'confidence' => 'sure',
            'last_check_json' => '{"correct":true}', 'cards_done' => 2, 'cards_first_try' => 2,
            'sure_total' => 2, 'sure_correct' => 2, 'new_in_session' => 1, 'recent_json' => '[]',
            'consent_epoch' => 1, 'goal_json' => '{"target":10}', 'summary_json' => null,
            'locked_reason' => null, 'started_at' => 1700000000, 'last_activity_at' => 1700000100, 'ended_at' => null,
        ];

        $qbFind = new FakeQueryBuilder(FakeResult::fromFetch($row));
        $qbOpen = new FakeQueryBuilder(FakeResult::fromFetch($row));
        $qbRecent = new FakeQueryBuilder(FakeResult::fromFetchAll([$row]));

        $db = new FakeDbConnection([$qbFind, $qbOpen, $qbRecent]);
        $mapper = new TutorSessionMapper($db);

        $found = $mapper->findById(1);
        $this->assertNotNull($found);
        $this->assertSame(1, $found->getId());
        $this->assertSame('learner1', $found->getUserId());

        $open = $mapper->findOpenSessionByUser('learner1');
        $this->assertNotNull($open);
        $this->assertSame('open', $open->getStatus());

        $recent = $mapper->findRecentByUser('learner1', 5);
        $this->assertCount(1, $recent);
        $this->assertSame(1, $recent[0]->getId());
    }

    public function testTutorEventEntityAndMapper(): void {
        $event = new TutorEvent();
        $event->setSessionId(1);
        $event->setUserId('learner1');
        $event->setSeq(1);
        $event->setType('session_started');
        $event->setQuestionId(null);
        $event->setCallId('call-123');
        $event->setPayloadJson('{"mode":"walk"}');
        $event->setResultJson(null);
        $event->setCreatedAt(1700000000);

        $this->assertSame(1, $event->getSessionId());
        $this->assertSame('learner1', $event->getUserId());
        $this->assertSame(1, $event->getSeq());
        $this->assertSame('session_started', $event->getType());
        $this->assertNull($event->getQuestionId());
        $this->assertSame('call-123', $event->getCallId());
        $this->assertSame('{"mode":"walk"}', $event->getPayloadJson());
        $this->assertNull($event->getResultJson());
        $this->assertSame(1700000000, $event->getCreatedAt());

        $row = [
            'id' => 1, 'session_id' => 1, 'user_id' => 'learner1', 'seq' => 1,
            'type' => 'session_started', 'question_id' => null, 'call_id' => 'call-123',
            'payload_json' => '{"mode":"walk"}', 'result_json' => null, 'created_at' => 1700000000,
        ];

        $qbList = new FakeQueryBuilder(FakeResult::fromFetchAll([$row]));
        $qbCall = new FakeQueryBuilder(FakeResult::fromFetch($row));
        $qbSeq = new FakeQueryBuilder(FakeResult::fromFetchOne(5));

        $db = new FakeDbConnection([$qbList, $qbCall, $qbSeq]);
        $mapper = new TutorEventMapper($db);

        $events = $mapper->findBySession(1);
        $this->assertCount(1, $events);
        $this->assertSame('session_started', $events[0]->getType());

        $byCall = $mapper->findBySessionAndCallId(1, 'call-123');
        $this->assertNotNull($byCall);
        $this->assertSame('call-123', $byCall->getCallId());

        $nextSeq = $mapper->getNextSeq(1);
        $this->assertSame(6, $nextSeq);
    }

    public function testTutorMisconceptionEntityAndMapper(): void {
        $miscon = new TutorMisconception();
        $miscon->setUserId('learner1');
        $miscon->setCourseId(10);
        $miscon->setConceptKey('dns_tcp');
        $miscon->setConceptHash(sha1('dns_tcp'));
        $miscon->setQuestionId(101);
        $miscon->setOptionPosition(2);
        $miscon->setSource('option_feedback');
        $miscon->setNote('TCP for zone transfers');
        $miscon->setSeenCount(1);
        $miscon->setFirstSeen(1700000000);
        $miscon->setLastSeen(1700000050);
        $miscon->setResolvedAt(null);
        $miscon->setCorrectStreak(0);

        $this->assertSame('learner1', $miscon->getUserId());
        $this->assertSame(10, $miscon->getCourseId());
        $this->assertSame('dns_tcp', $miscon->getConceptKey());
        $this->assertSame(sha1('dns_tcp'), $miscon->getConceptHash());
        $this->assertSame(101, $miscon->getQuestionId());
        $this->assertSame(2, $miscon->getOptionPosition());
        $this->assertSame('option_feedback', $miscon->getSource());
        $this->assertSame('TCP for zone transfers', $miscon->getNote());
        $this->assertSame(1, $miscon->getSeenCount());
        $this->assertSame(1700000000, $miscon->getFirstSeen());
        $this->assertSame(1700000050, $miscon->getLastSeen());
        $this->assertNull($miscon->getResolvedAt());
        $this->assertSame(0, $miscon->getCorrectStreak());

        $row = [
            'id' => 1, 'user_id' => 'learner1', 'course_id' => 10, 'concept_key' => 'dns_tcp',
            'concept_hash' => sha1('dns_tcp'), 'question_id' => 101, 'option_position' => 2,
            'source' => 'option_feedback', 'note' => 'TCP for zone transfers', 'seen_count' => 1,
            'first_seen' => 1700000000, 'last_seen' => 1700000050, 'resolved_at' => null, 'correct_streak' => 0,
        ];

        $qbConcept = new FakeQueryBuilder(FakeResult::fromFetch($row));
        $qbUser = new FakeQueryBuilder(FakeResult::fromFetchAll([$row]));
        $qbActive = new FakeQueryBuilder(FakeResult::fromFetchAll([$row]));

        $db = new FakeDbConnection([$qbConcept, $qbUser, $qbActive]);
        $mapper = new TutorMisconceptionMapper($db);

        $found = $mapper->findByUserQuestionAndConcept('learner1', 101, sha1('dns_tcp'));
        $this->assertNotNull($found);
        $this->assertSame('dns_tcp', $found->getConceptKey());

        $allUser = $mapper->findByUser('learner1');
        $this->assertCount(1, $allUser);

        $active = $mapper->findActiveByUser('learner1');
        $this->assertCount(1, $active);
    }

    public function testQuestionTagEntityAndMapper(): void {
        $tag = new QuestionTag();
        $tag->setQuestionId(101);
        $tag->setKind('objective');
        $tag->setTagKey('2.4');

        $this->assertSame(101, $tag->getQuestionId());
        $this->assertSame('objective', $tag->getKind());
        $this->assertSame('2.4', $tag->getTagKey());

        $row = ['id' => 1, 'question_id' => 101, 'kind' => 'objective', 'tag_key' => '2.4'];

        $qbQ = new FakeQueryBuilder(FakeResult::fromFetchAll([$row]));
        $qbQs = new FakeQueryBuilder(FakeResult::fromFetchAll([$row]));
        $qbTag = new FakeQueryBuilder(FakeResult::fromFetchAll([$row]));
        $qbKind = new FakeQueryBuilder(FakeResult::fromFetchAll([$row]));
        $qbDelQ = new FakeQueryBuilder(null, 1);
        $qbDelQs = new FakeQueryBuilder(null, 1);
        // deleteByPool needs select questions then delete tags
        $qbPoolQuestions = new FakeQueryBuilder(FakeResult::fromFetchAll([['id' => 101]]));
        $qbPoolTagsDel = new FakeQueryBuilder(null, 1);

        $db = new FakeDbConnection([$qbQ, $qbQs, $qbTag, $qbKind, $qbDelQ, $qbDelQs, $qbPoolQuestions, $qbPoolTagsDel]);
        $mapper = new QuestionTagMapper($db);

        $byQ = $mapper->findByQuestion(101);
        $this->assertCount(1, $byQ);
        $this->assertSame('2.4', $byQ[0]->getTagKey());

        $byQs = $mapper->findByQuestions([101]);
        $this->assertCount(1, $byQs);

        $byTag = $mapper->findByTagKey('2.4');
        $this->assertCount(1, $byTag);

        $byKind = $mapper->findByKind('objective');
        $this->assertCount(1, $byKind);

        $mapper->deleteByQuestion(101);
        $this->assertSame('delete', $qbDelQ->operation);

        $mapper->deleteByQuestions([101]);
        $this->assertSame('delete', $qbDelQs->operation);

        $mapper->deleteByPool(5);
        $this->assertSame('delete', $qbPoolTagsDel->operation);
    }
}
