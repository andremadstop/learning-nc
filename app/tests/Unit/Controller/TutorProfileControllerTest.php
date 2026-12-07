<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Controller;

use OCA\Learning\Controller\TutorProfileController;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\Tutor\LearnerProfileService;
use OCA\Learning\Tests\Support\InMemoryTutorMisconceptionMapper;
use OCA\Learning\Tests\Support\InMemoryTutorPreferenceMapper;
use OCP\IDBConnection;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The profile endpoints run on the session user only and are NOT behind TutorGuard: nothing here
 * knows the AI switch, consent or an exam, so they cannot be switched off by them.
 */
#[AllowMockObjectsWithoutExpectations]
final class TutorProfileControllerTest extends TestCase {
    private InMemoryTutorPreferenceMapper $prefs;
    private InMemoryTutorMisconceptionMapper $miscon;
    private LearnerProfileService $service;

    protected function setUp(): void {
        $this->prefs = new InMemoryTutorPreferenceMapper();
        $this->miscon = new InMemoryTutorMisconceptionMapper();
        $courses = $this->createMock(CourseService::class);
        $courses->method('findAll')->willReturn(['own' => [['id' => 5, 'title' => 'Mine']], 'enrolled' => []]);
        $this->service = new LearnerProfileService($this->prefs, $this->miscon, $courses, $this->createMock(IDBConnection::class));
    }

    private function asUser(?string $uid): TutorProfileController {
        return new TutorProfileController('learning', $this->createMock(IRequest::class), $uid, $this->service);
    }

    private function suggestion(string $uid, string $key = 'pace', string $value = 'slow'): int {
        $s = new TutorSession();
        $s->setId(1);
        $this->service->noteFromTutor($uid, $s, $key, $value, 'Bitte langsamer');
        foreach ($this->prefs->rows as $row) {
            if ($row->getUserId() === $uid && $row->getPrefKey() === $key) {
                return $row->getId();
            }
        }
        self::fail('no row');
    }

    public function testNoUserIs403ForEveryEndpoint(): void {
        $c = $this->asUser(null);
        foreach ([$c->index(), $c->setPreference('pace', 'slow'), $c->confirm(1), $c->reject(1), $c->destroy(1), $c->destroyMisconception(1), $c->destroyAll()] as $response) {
            self::assertSame(403, $response->getStatus());
        }
        $c = $this->asUser('');
        self::assertSame(403, $c->index()->getStatus());
    }

    public function testAForeignProfileIsNotReadable(): void {
        $this->suggestion('ann');
        $this->miscon->add('ann', 'c1');
        $mine = $this->asUser('bob')->index();
        self::assertSame(200, $mine->getStatus());
        self::assertSame([], $mine->getData()['preferences']);
        self::assertSame([], $mine->getData()['misconceptions']);
        $own = $this->asUser('ann')->index()->getData();
        self::assertCount(1, $own['preferences']);
        self::assertCount(1, $own['misconceptions']);
        self::assertSame(\OCA\Learning\Service\Tutor\LearnerPreferencePolicy::VALUES, $own['values']);
        // no user id anywhere in the learner-facing shape
        self::assertStringNotContainsString('"user', json_encode($own));
    }

    public function testConfirmRejectAndDeleteWithAForeignIdAre404AndLeaveTheRowAlone(): void {
        $id = $this->suggestion('ann');
        $m = $this->miscon->add('ann', 'c1');
        $bob = $this->asUser('bob');
        foreach ([$bob->confirm($id), $bob->reject($id), $bob->destroy($id), $bob->destroyMisconception($m->getId())] as $response) {
            self::assertSame(404, $response->getStatus());
        }
        self::assertSame('suggested', $this->prefs->rows[$id]->getStatus());
        self::assertCount(1, $this->miscon->rows);
    }

    public function testConfirmThenRejectThenDeleteOnOwnRows(): void {
        $id = $this->suggestion('ann');
        $ann = $this->asUser('ann');
        $confirmed = $ann->confirm($id);
        self::assertSame(200, $confirmed->getStatus());
        self::assertSame(['applied', 'learner'], [$confirmed->getData()['preference']['status'], $confirmed->getData()['preference']['source']]);
        self::assertSame(409, $ann->confirm($id)->getStatus());
        self::assertSame(409, $ann->reject($id)->getStatus(), 'a learner-set value is deleted, not rejected');
        self::assertSame(['deleted' => true], $ann->destroy($id)->getData());
        self::assertSame([], $this->prefs->rows);
    }

    public function testSetPreferenceAppliesAndAForbiddenValueIs422(): void {
        $ann = $this->asUser('ann');
        $ok = $ann->setPreference('brevity', 'short');
        self::assertSame(200, $ok->getStatus());
        self::assertSame('applied', $ok->getData()['preference']['status']);
        $bad = $ann->setPreference('goal_hint', 'Ich habe ADHS');
        self::assertSame(422, $bad->getStatus());
        self::assertSame('value_not_allowed', $bad->getData()['error']);
        self::assertSame(400, $ann->setPreference('mood', 'x')->getStatus());
        self::assertSame(404, $ann->setPreference('pace', 'slow', 99)->getStatus());
        self::assertSame(200, $ann->setPreference('pace', 'slow', 5)->getStatus());
        self::assertCount(2, $this->prefs->rows);
    }

    public function testDestroyAllDeletesOnlyTheCallersRows(): void {
        $this->suggestion('ann');
        $this->suggestion('bob');
        $this->miscon->add('ann', 'c1');
        $this->miscon->add('bob', 'c1');
        $r = $this->asUser('ann')->destroyAll();
        self::assertSame(['deleted' => ['preferences' => 1, 'misconceptions' => 1]], $r->getData());
        self::assertCount(1, $this->prefs->rows);
        self::assertCount(1, $this->miscon->rows);
    }
}
