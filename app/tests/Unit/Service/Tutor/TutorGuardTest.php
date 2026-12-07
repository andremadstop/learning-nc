<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\TutorEvent;
use OCA\Learning\Db\TutorEventMapper;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\GeminiService;
use OCA\Learning\Service\Llm\ConsentService;
use OCA\Learning\Service\TelosService;
use OCA\Learning\Service\Tutor\TutorDeniedException;
use OCA\Learning\Service\Tutor\TutorGuard;
use OCA\Learning\Tests\Support\FakeDbConnection;
use OCA\Learning\Tests\Support\FakeQueryBuilder;
use OCA\Learning\Tests\Support\FakeResult;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class TutorGuardTest extends TestCase {
    private function fixture(array $options = [], array $exams = []): array {
        $s = new TutorSession();
        $s->setId(1);
        $s->setUserId($options['user'] ?? 'alice');
        $s->setPoolId(10);
        $s->setCourseId(7);
        $s->setStatus($options['status'] ?? 'open');
        $s->setLastActivityAt($options['activity'] ?? time());
        $s->setConsentEpoch(3);
        $query = new FakeQueryBuilder(FakeResult::fromFetchAll($exams));
        $update = new FakeQueryBuilder(null, 1);
        $db = new FakeDbConnection(($options['expired'] ?? false) ? [$update] : [$query, $update]);
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->with('learning', 'tutor_enabled', 'yes')->willReturn($options['enabled'] ?? 'yes');
        $ai = $this->createMock(GeminiService::class);
        $ai->method('isAvailable')->willReturn($options['ai'] ?? true);
        $telos = $this->createMock(TelosService::class);
        $telos->method('hasAiConsent')->with('alice')->willReturn($options['consent'] ?? true);
        $consent = $this->createMock(ConsentService::class);
        $consent->method('epoch')->with('alice')->willReturn($options['epoch'] ?? 3);
        $courses = $this->createMock(CourseService::class);
        $course = new Course();
        $course->setModeConfig(json_encode(['tutor' => $options['course_open'] ?? true]));
        if ($options['foreign_course'] ?? false) {
            $courses->method('assertEnrolledInCourse')->willThrowException(new ForbiddenException());
        } else {
            $courses->method('assertEnrolledInCourse')->with(7, 'alice')->willReturn($course);
        }
        $courses->method('getPoolIdsClosedForMode')->willReturn([]);
        $events = $this->createMock(TutorEventMapper::class);
        return [new TutorGuard($config, $ai, $telos, $consent, $db, $courses, $events), $s, $db, $query, $update, $events];
    }

    public static function denied(): iterable {
        yield 'ownership precedes status and config' => [['user' => 'bob', 'status' => 'closed', 'enabled' => 'no'], 'not_found', 404];
        yield 'closed' => [['status' => 'closed', 'enabled' => 'no'], 'session_closed', 409];
        yield 'expired' => [['expired' => true, 'activity' => time() - 7201], 'session_closed', 409];
        yield 'disabled before ai' => [['enabled' => 'no', 'ai' => false], 'disabled', 404];
        yield 'ai unavailable' => [['ai' => false, 'consent' => false], 'ai_unavailable', 503];
        yield 'no consent' => [['consent' => false], 'consent_required', 403];
        yield 'epoch changed' => [['epoch' => 4], 'consent_required', 403];
        yield 'course closed' => [['course_open' => false], 'course_closed', 403];
        yield 'course access revoked' => [['foreign_course' => true], 'course_closed', 403];
    }

    #[DataProvider('denied')]
    public function testOrderedDenials(array $options, string $error, int $http): void {
        [$guard, $session, $db, , , $events] = $this->fixture($options);
        $events->expects($this->never())->method('insert');
        try {
            $guard->assert('alice', $session, false);
            $this->fail('expected denial');
        } catch (TutorDeniedException $e) {
            $this->assertSame([$error, $http], [$e->error, $e->http]);
        }
        if ($options['expired'] ?? false) {
            $this->assertSame('expired', $session->getStatus());
            $this->assertSame(1, $db->commitCalls);
        } elseif (!isset($options['course_open']) && !isset($options['foreign_course'])) {
            $this->assertSame([], $db->issuedBuilders, 'early denial must not query or write exam/session state');
        }
    }

    public function testExamOnAnotherPoolLocksTheSessionAndWritesOnlyMetadata(): void {
        [$guard, $session, $db, $query, $update, $events] = $this->fixture([], [
            ['pool_id' => 99, 'started_at' => time() - 60, 'time_limit_seconds' => 1800],
        ]);
        $events->method('getNextSeq')->with(1)->willReturn(4);
        $events->expects($this->once())->method('insert')->willReturnCallback(function (TutorEvent $e): TutorEvent {
            $this->assertSame('locked', $e->getType());
            $this->assertSame(4, $e->getSeq());
            $this->assertSame(['reason' => 'exam_active'], json_decode($e->getPayloadJson(), true));
            $this->assertNull($e->getResultJson());
            return $e;
        });
        try {
            $guard->assert('alice', $session, true);
            $this->fail('another pool must lock the tutor');
        } catch (TutorDeniedException $e) {
            $this->assertSame(['exam_active', 423], [$e->error, $e->http]);
        }
        $this->assertSame('locked', $session->getStatus());
        $this->assertSame('exam_active', $session->getLockedReason());
        $this->assertContains('pool_id', $query->selects, 'must use the set form, not isActiveOnPool');
        $this->assertStringNotContainsString('pool_id', json_encode([$query->whereCalls, $query->andWhereCalls]));
        $this->assertSame('locked', $update->setCalls['status']['value']);
        $this->assertSame(1, $db->commitCalls);
    }

    public function testPracticeAndExpiredExamsDoNotLockAndDoNotWrite(): void {
        foreach ([[], [['pool_id' => 99, 'started_at' => time() - 7200, 'time_limit_seconds' => 60]]] as $rows) {
            [$guard, $session, $db, $query, , $events] = $this->fixture([], $rows);
            $events->expects($this->never())->method('insert');
            $guard->assert('alice', $session, false);
            $this->assertSame('open', $session->getStatus());
            $this->assertContains(['type' => 'isNull', 'field' => 'exam_kind'], $query->andWhereCalls);
            $this->assertContains(['type' => 'isNull', 'field' => 'completed_at'], $query->andWhereCalls);
            $this->assertCount(1, $db->issuedBuilders);
            $this->assertSame(0, $db->beginTransactionCalls);
        }
    }
}
