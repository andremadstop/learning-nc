<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Db\TutorEvent;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\Tutor\LearnerPreferencePolicy;
use OCA\Learning\Service\Tutor\LearnerProfileService;
use OCA\Learning\Service\Tutor\TutorDeniedException;
use OCA\Learning\Tests\Support\FakeCacheFactory;
use OCA\Learning\Tests\Support\InMemoryTutorMisconceptionMapper;
use OCA\Learning\Tests\Support\InMemoryTutorPreferenceMapper;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class LearnerProfileServiceTest extends TestCase {
    private InMemoryTutorPreferenceMapper $prefs;
    private InMemoryTutorMisconceptionMapper $miscon;
    private LearnerProfileService $service;
    private FakeCacheFactory $cache;

    protected function setUp(): void {
        $this->prefs = new InMemoryTutorPreferenceMapper();
        $this->miscon = new InMemoryTutorMisconceptionMapper();
        $courses = $this->createMock(CourseService::class);
        $courses->method('findAll')->willReturnCallback(static fn(string $uid): array => $uid === 'ann'
            ? ['own' => [['id' => 5, 'title' => 'Mine']], 'enrolled' => [['id' => 6, 'title' => 'Joined']]]
            : ['own' => [], 'enrolled' => []]);
        $this->cache = new FakeCacheFactory();
        $this->service = new LearnerProfileService($this->prefs, $this->miscon, $courses, $this->createMock(IDBConnection::class), $this->cache);
    }

    private function session(int $id): TutorSession {
        $s = new TutorSession();
        $s->setId($id);
        $s->setUserId('ann');
        return $s;
    }

    /** @return list<TutorEvent> */
    private function noted(int $n): array {
        $events = [];
        for ($i = 0; $i < $n; $i++) {
            $e = new TutorEvent();
            $e->setType('preference_noted');
            $events[] = $e;
        }
        return $events;
    }

    private function note(int $session, string $key = 'explain_style', string $value = 'analogy', string $evidence = 'Erklär das mit einem Vergleich', string $uid = 'ann'): array {
        return $this->service->noteFromTutor($uid, $this->session($session), $key, $value, $evidence);
    }

    public function testASuggestionIsNotAppliedWithoutConfirmation(): void {
        $r = $this->note(1);
        self::assertSame(['noted' => true, 'key' => 'explain_style', 'status' => 'suggested'], $r);
        self::assertSame([], $this->service->appliedFor('ann', null));
    }

    public function testTheResultCarriesNeitherValueNorEvidence(): void {
        $r = $this->note(1, 'goal_hint', 'Security+ im Mai', 'Ich will im Mai die Prüfung machen');
        self::assertSame(['noted', 'key', 'status'], array_keys($r));
        self::assertStringNotContainsString('Mai', json_encode($r));
    }

    public function testTheSameSessionThreeTimesCountsOnce(): void {
        $this->note(1);
        $this->note(1);
        $r = $this->note(1);
        self::assertSame('suggested', $r['status']);
        $row = array_values($this->prefs->rows)[0];
        self::assertSame(1, $row->getSessionCount());
        self::assertCount(1, json_decode($row->getEvidenceJson(), true));
        self::assertSame([], $this->service->appliedFor('ann', null));
    }

    public function testThreeDistinctSessionsApplyTheValueAsTutorSource(): void {
        $this->note(1);
        $this->note(2);
        self::assertSame('suggested', $this->note(2)['status']);
        $r = $this->note(3);
        self::assertSame('applied', $r['status']);
        self::assertSame(['explain_style' => 'analogy'], $this->service->appliedFor('ann', null));
        $row = array_values($this->prefs->rows)[0];
        self::assertSame('tutor', $row->getSource());
        self::assertNotNull($row->getAppliedAt());
        self::assertSame(3, $row->getSessionCount());
    }

    public function testEvidenceKeepsTheNewestThreeOnePerSession(): void {
        foreach ([1, 2, 3, 4] as $session) {
            $this->note($session, 'pace', 'slow', 'Bitte langsamer ' . $session);
        }
        $row = array_values($this->prefs->rows)[0];
        $sessions = array_column(json_decode($row->getEvidenceJson(), true), 'session');
        self::assertCount(3, $sessions);
        self::assertSame(3, count(array_unique($sessions)));
    }

    public function testEvidenceOlderThan90DaysDoesNotCount(): void {
        $this->note(1);
        $row = array_values($this->prefs->rows)[0];
        $row->setEvidenceJson(json_encode([['session' => 1, 'text' => 'old', 'at' => time() - 91 * 86400]]));
        $this->note(2);
        $r = $this->note(3);
        self::assertSame('suggested', $r['status'], 'only two sessions within 90 days');
        self::assertSame(2, $row->getSessionCount());
    }

    public function testGoalHintNeverAutoApplies(): void {
        foreach ([1, 2, 3, 4] as $session) {
            $r = $this->note($session, 'goal_hint', 'Security+ im Mai', 'Ich will im Mai die Prüfung machen');
            self::assertSame('suggested', $r['status']);
        }
        self::assertSame([], $this->service->appliedFor('ann', null));
    }

    public function testARejectedTombstoneBlocksTheNoteAndStoresNoEvidence(): void {
        $this->note(1);
        $id = array_values($this->prefs->rows)[0]->getId();
        $this->service->reject('ann', $id);
        $r = $this->note(2);
        self::assertSame(['noted' => false, 'key' => 'explain_style', 'status' => 'declined_before'], $r);
        $row = $this->prefs->rows[$id];
        self::assertSame('rejected', $row->getStatus());
        self::assertNull($row->getEvidenceJson());
        for ($s = 3; $s < 8; $s++) {
            $this->note($s);
        }
        self::assertSame([], $this->service->appliedFor('ann', null));
    }

    public function testDeletingATombstoneAllowsTheValueAgain(): void {
        $this->note(1);
        $id = array_values($this->prefs->rows)[0]->getId();
        $this->service->reject('ann', $id);
        $this->service->delete('ann', $id);
        self::assertSame('suggested', $this->note(2)['status']);
    }

    public function testAutoApplyNeverReplacesALearnerSetValue(): void {
        $this->service->setByLearner('ann', 'explain_style', 'steps');
        foreach ([1, 2, 3, 4] as $session) {
            $r = $this->note($session);
            self::assertSame('suggested', $r['status']);
        }
        self::assertSame(['explain_style' => 'steps'], $this->service->appliedFor('ann', null));
    }

    public function testNotingTheAlreadyAppliedValueChangesNothing(): void {
        $this->service->setByLearner('ann', 'pace', 'slow');
        self::assertSame('already_applied', $this->note(1, 'pace', 'slow', 'langsamer bitte')['status']);
        self::assertCount(1, $this->prefs->rows);
    }

    public function testAutoApplyReplacesAnEarlierTutorAppliedValueOfTheSameKey(): void {
        foreach ([1, 2, 3] as $s) {
            $this->note($s, 'pace', 'slow', 'langsamer bitte');
        }
        foreach ([4, 5, 6] as $s) {
            $this->note($s, 'pace', 'fast', 'schneller bitte');
        }
        self::assertSame(['pace' => 'fast'], $this->service->appliedFor('ann', null));
        $applied = array_filter($this->prefs->rows, static fn($r): bool => $r->getStatus() === 'applied');
        self::assertCount(1, $applied, 'at most one applied row per user, course and key');
    }

    public function testConfirmAppliesAsLearnerAndReplacesTheOtherAppliedRow(): void {
        foreach ([1, 2, 3] as $s) {
            $this->note($s, 'pace', 'slow', 'langsamer bitte');
        }
        $this->note(4, 'pace', 'fast', 'schneller bitte');
        $fast = array_values(array_filter($this->prefs->rows, static fn($r): bool => $r->getPrefValue() === 'fast'))[0];
        $result = $this->service->confirm('ann', $fast->getId());
        self::assertSame('applied', $result['status']);
        self::assertSame('learner', $result['source']);
        self::assertSame(['pace' => 'fast'], $this->service->appliedFor('ann', null));
        self::assertCount(1, array_filter($this->prefs->rows, static fn($r): bool => $r->getStatus() === 'applied'));
    }

    public function testConfirmOnlyFromSuggested(): void {
        $row = $this->service->setByLearner('ann', 'pace', 'slow');
        $this->expectException(TutorDeniedException::class);
        try {
            $this->service->confirm('ann', $row['id']);
        } catch (TutorDeniedException $e) {
            self::assertSame(409, $e->http);
            self::assertSame('not_suggested', $e->error);
            throw $e;
        }
    }

    public function testSetByLearnerRemovesTheSuggestionsOfThatKeyAndKeepsOtherKeys(): void {
        $this->note(1, 'pace', 'fast', 'schneller bitte');
        $this->note(1, 'brevity', 'short', 'kürzer bitte');
        $this->service->setByLearner('ann', 'pace', 'slow');
        $values = array_map(static fn($r): string => $r->getPrefKey() . '=' . $r->getPrefValue() . ':' . $r->getStatus(), $this->prefs->rows);
        sort($values);
        self::assertSame(['brevity=short:suggested', 'pace=slow:applied'], $values);
    }

    public function testSetByLearnerValidation(): void {
        foreach ([['mood', 'x', 400, 'invalid_key'], ['explain_style', 'poetry', 422, 'value_not_allowed'],
            ['goal_hint', 'I have ADHD', 422, 'value_not_allowed']] as [$key, $value, $http, $error]) {
            try {
                $this->service->setByLearner('ann', $key, $value);
                self::fail('Expected denial for ' . $key);
            } catch (TutorDeniedException $e) {
                self::assertSame([$http, $error], [$e->http, $e->error]);
            }
        }
        self::assertSame([], $this->prefs->rows);
    }

    public function testSetByLearnerOnAForeignCourseIs404(): void {
        try {
            $this->service->setByLearner('ann', 'pace', 'slow', 99);
            self::fail('Expected 404');
        } catch (TutorDeniedException $e) {
            self::assertSame(404, $e->http);
        }
        // a course the learner is not in is also unknown to another user
        try {
            $this->service->setByLearner('bob', 'pace', 'slow', 5);
            self::fail('Expected 404');
        } catch (TutorDeniedException $e) {
            self::assertSame(404, $e->http);
        }
        self::assertSame([], $this->prefs->rows);
    }

    public function testACourseRowWinsOverTheGlobalRow(): void {
        $this->service->setByLearner('ann', 'pace', 'slow');
        $this->service->setByLearner('ann', 'pace', 'fast', 5);
        $this->service->setByLearner('ann', 'brevity', 'short');
        self::assertSame(['pace' => 'fast', 'brevity' => 'short'], $this->service->appliedFor('ann', 5));
        self::assertSame(['pace' => 'slow', 'brevity' => 'short'], $this->service->appliedFor('ann', 6));
        self::assertSame(['pace' => 'slow', 'brevity' => 'short'], $this->service->appliedFor('ann', null));
    }

    public function testRejectingAnAppliedTutorValueKeepsATombstone(): void {
        foreach ([1, 2, 3] as $s) {
            $this->note($s);
        }
        $id = array_values($this->prefs->rows)[0]->getId();
        $this->service->reject('ann', $id);
        self::assertSame([], $this->service->appliedFor('ann', null));
        self::assertSame('rejected', $this->prefs->rows[$id]->getStatus());
    }

    public function testALearnerSetValueCannotBeRejectedOnlyDeleted(): void {
        $row = $this->service->setByLearner('ann', 'pace', 'slow');
        try {
            $this->service->reject('ann', $row['id']);
            self::fail('Expected 409');
        } catch (TutorDeniedException $e) {
            self::assertSame(409, $e->http);
        }
        $this->service->delete('ann', $row['id']);
        self::assertSame([], $this->prefs->rows);
    }

    public function testActionsOnAForeignRowAre404AndChangeNothing(): void {
        $this->note(1);
        $id = array_values($this->prefs->rows)[0]->getId();
        foreach (['confirm', 'reject', 'delete'] as $action) {
            try {
                $this->service->$action('bob', $id);
                self::fail('Expected 404 for ' . $action);
            } catch (TutorDeniedException $e) {
                self::assertSame(404, $e->http);
            }
        }
        self::assertSame('suggested', $this->prefs->rows[$id]->getStatus());
    }

    public function testDeleteAllRemovesPrefsTombstonesAndMisconceptionsOfThatUserOnly(): void {
        $this->note(1);
        $this->note(1, 'pace', 'slow', 'langsamer bitte');
        $tomb = array_values($this->prefs->rows)[0]->getId();
        $this->service->reject('ann', $tomb);
        $this->note(1, 'pace', 'fast', 'schnell', 'bob');
        $this->miscon->add('ann', 'c1');
        $this->miscon->add('ann', 'c2');
        $this->miscon->add('bob', 'c1');
        $result = $this->service->deleteAll('ann');
        self::assertSame(['preferences' => 2, 'misconceptions' => 2], $result);
        self::assertCount(1, $this->prefs->rows);
        self::assertSame('bob', array_values($this->prefs->rows)[0]->getUserId());
        self::assertCount(1, $this->miscon->rows);
    }

    public function testDeleteAllAlsoScrubsTheCopiesInEventsAndSessionGoalsAndTheCourseHintCache(): void {
        $a = $this->miscon->add('ann', 'c1');
        $a->setCourseId(5);
        $b = $this->miscon->add('ann', 'c2');
        $b->setCourseId(5);
        $c = $this->miscon->add('ann', 'c3');
        $c->setCourseId(6);
        $this->miscon->add('ann', 'c4')->setCourseId(null);
        $this->service->deleteAll('ann');
        self::assertSame([['ann', null, null]], $this->miscon->scrubbed);
        self::assertEqualsCanonicalizing(['qhints_5', 'qhints_6'], $this->cache->cache->removedKeys);
    }

    public function testDeleteMisconceptionScrubsItsConceptAndDropsTheCourseHintCache(): void {
        $m = $this->miscon->add('ann', 'subnetting.cidr');
        $m->setCourseId(5);
        $this->service->deleteMisconception('ann', $m->getId());
        self::assertSame([['ann', 'subnetting.cidr', $m->getId()]], $this->miscon->scrubbed);
        self::assertSame(['qhints_5'], $this->cache->cache->removedKeys);
    }

    public function testDeleteMisconceptionIsOwnRowOnly(): void {
        $m = $this->miscon->add('ann', 'c1');
        try {
            $this->service->deleteMisconception('bob', $m->getId());
            self::fail('Expected 404');
        } catch (TutorDeniedException $e) {
            self::assertSame(404, $e->http);
        }
        $this->service->deleteMisconception('ann', $m->getId());
        self::assertSame([], $this->miscon->rows);
    }

    public function testPerSessionCapOfFiveNotes(): void {
        try {
            $this->service->noteFromTutor('ann', $this->session(1), 'pace', 'slow', 'langsamer bitte', $this->noted(5));
            self::fail('Expected 429');
        } catch (TutorDeniedException $e) {
            self::assertSame([429, 'rate_limited'], [$e->http, $e->error]);
        }
        $r = $this->service->noteFromTutor('ann', $this->session(1), 'pace', 'slow', 'langsamer bitte', $this->noted(4));
        self::assertTrue($r['noted']);
    }

    public function testInvalidValueAndForbiddenEvidenceGiveTheSameAnswer(): void {
        $answers = [];
        foreach ([['explain_style', 'poetry', 'ok quote'], ['goal_hint', 'has ADHD', 'ok quote'], ['pace', 'slow', 'seems frustrated']] as [$k, $v, $e]) {
            try {
                $this->note(1, $k, $v, $e);
                self::fail('Expected 400');
            } catch (TutorDeniedException $ex) {
                $answers[] = [$ex->http, $ex->error];
            }
        }
        self::assertSame([[400, 'invalid_args'], [400, 'invalid_args'], [400, 'invalid_args']], $answers);
        self::assertSame([], $this->prefs->rows);
    }

    public function testPrunesTheOldestSuggestionAtFortyRows(): void {
        for ($i = 0; $i < LearnerProfileService::MAX_ROWS; $i++) {
            $this->note(1, 'goal_hint', 'goal number ' . $i, 'quote ' . $i);
        }
        self::assertCount(LearnerProfileService::MAX_ROWS, $this->prefs->rows);
        $oldest = array_values($this->prefs->rows)[0];
        $oldest->setUpdatedAt(1);
        $this->note(1, 'goal_hint', 'one more goal', 'quote more');
        self::assertCount(LearnerProfileService::MAX_ROWS, $this->prefs->rows);
        self::assertArrayNotHasKey($oldest->getId(), $this->prefs->rows);
    }

    public function testProfileHasTheLearnerShapeWithoutSessionIds(): void {
        $this->note(7, 'pace', 'slow', 'Bitte langsamer');
        $this->service->setByLearner('ann', 'brevity', 'short', 5);
        $this->miscon->add('ann', 'c1');
        $profile = $this->service->profile('ann');
        self::assertSame(LearnerPreferencePolicy::VALUES, $profile['values']);
        self::assertCount(2, $profile['preferences']);
        $byKey = array_column($profile['preferences'], null, 'key');
        self::assertSame([['text' => 'Bitte langsamer', 'at' => $byKey['pace']['evidence'][0]['at']]], $byKey['pace']['evidence']);
        self::assertArrayNotHasKey('session', $byKey['pace']['evidence'][0]);
        self::assertSame('Mine', $byKey['brevity']['course_name']);
        self::assertNull($byKey['pace']['course_name']);
        self::assertSame(0, $byKey['pace']['course_id']);
        self::assertSame(['id', 'concept', 'seen_count', 'last_seen', 'resolved_at', 'note'], array_keys($profile['misconceptions'][0]));
        self::assertSame([], $this->service->profile('bob')['preferences']);
    }
}
