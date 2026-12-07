<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Controller;

use OCA\Learning\Controller\QuestionHintController;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\QuestionHintService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[AllowMockObjectsWithoutExpectations]
final class QuestionHintControllerTest extends TestCase {
    private function controller(QuestionHintService $service, ?string $uid = 'lead'): QuestionHintController {
        return new QuestionHintController('learning', $this->createMock(IRequest::class), $uid, $service, $this->createMock(LoggerInterface::class));
    }

    public function testAStudentIs403(): void {
        $service = $this->createMock(QuestionHintService::class);
        $service->method('forCourse')->willThrowException(new ForbiddenException('No permission'));
        self::assertSame(403, $this->controller($service, 'student')->index(5)->getStatus());
    }

    public function testNoUserIs403WithoutTouchingTheService(): void {
        $service = $this->createMock(QuestionHintService::class);
        $service->expects(self::never())->method('forCourse');
        self::assertSame(403, $this->controller($service, null)->index(5)->getStatus());
    }

    public function testAMissingCourseIs404(): void {
        $service = $this->createMock(QuestionHintService::class);
        $service->method('forCourse')->willThrowException(new DoesNotExistException('x'));
        self::assertSame(404, $this->controller($service)->index(5)->getStatus());
    }

    public function testAnInstructorGetsTheAggregates(): void {
        $payload = ['hints' => [['question_id' => 1, 'pool_id' => 2, 'question_text' => 'Q', 'option_text' => 'A', 'option_share' => 60, 'answers' => 25, 'concepts' => []]],
            'thresholds' => ['min_answers' => 20, 'min_share' => 50, 'min_group' => 5]];
        $service = $this->createMock(QuestionHintService::class);
        $service->expects(self::once())->method('forCourse')->with(5, 'lead')->willReturn($payload);
        $r = $this->controller($service)->index(5);
        self::assertSame(200, $r->getStatus());
        self::assertSame($payload, $r->getData());
    }

    public function testAnUnexpectedFailureIsAnOpaque500(): void {
        $service = $this->createMock(QuestionHintService::class);
        $service->method('forCourse')->willThrowException(new \RuntimeException('SELECT secret FROM x'));
        $r = $this->controller($service)->index(5);
        self::assertSame(500, $r->getStatus());
        self::assertStringNotContainsString('secret', json_encode($r->getData()));
    }
}
