<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Tutor;

use OCA\Learning\Db\TutorEvent;
use OCA\Learning\Db\TutorEventMapper;
use OCA\Learning\Db\TutorSession;
use OCA\Learning\Db\TutorSessionMapper;
use OCA\Learning\Service\Llm\ConsentService;
use OCA\Learning\Service\Tutor\TutorGuard;
use OCA\Learning\Service\Tutor\TutorMasteryService;
use OCA\Learning\Service\Tutor\TutorScope;
use OCA\Learning\Service\Tutor\TutorSessionService;
use OCA\Learning\Tests\Support\FakeDbConnection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The pending answer of "How sure are you?" is stored as option IDs only, never as learner text. */
#[AllowMockObjectsWithoutExpectations]
final class TutorPendingAnswerEventTest extends TestCase {
    private function service(TutorEventMapper $events): TutorSessionService {
        return new TutorSessionService(new FakeDbConnection([]), $this->createMock(TutorSessionMapper::class), $events,
            $this->createMock(TutorScope::class), $this->createMock(TutorMasteryService::class),
            $this->createMock(ConsentService::class), $this->createMock(TutorGuard::class));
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

    public function testOptionIdsAreAccepted(): void {
        $events = $this->createMock(TutorEventMapper::class);
        $events->method('findBySessionAndCallId')->willReturn(null);
        $events->method('getNextSeq')->willReturn(3);
        $events->expects(self::once())->method('insert')->willReturnCallback(static function (TutorEvent $event): TutorEvent {
            self::assertSame('answer_pending', $event->getType());
            self::assertSame(['chosen_ids' => [101, 102]], json_decode((string)$event->getPayloadJson(), true));
            return $event;
        });
        self::assertSame(3, $this->service($events)->appendEvent($this->session(), 'answer_pending', 10, 'msg-c1',
            ['chosen_ids' => [101, 102]], null));
    }

    public static function learnerText(): array {
        return [[['chosen_ids' => ['B']]], [['answer' => 'B']], [['chosen_ids' => [101], 'confidence' => 'sure']]];
    }

    #[DataProvider('learnerText')]
    public function testAnythingButOptionIdsIsRejected(array $payload): void {
        $events = $this->createMock(TutorEventMapper::class);
        $events->expects(self::never())->method('insert');
        $this->expectException(\InvalidArgumentException::class);
        $this->service($events)->appendEvent($this->session(), 'answer_pending', 10, 'msg-c1', $payload, null);
    }
}
