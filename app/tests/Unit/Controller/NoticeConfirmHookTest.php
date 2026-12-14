<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Controller;

use OCA\Learning\Controller\VideoProgressController;
use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseDocumentMapper;
use OCA\Learning\Db\CourseVideo;
use OCA\Learning\Db\CourseVideoMapper;
use OCA\Learning\Db\VideoProgressMapper;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\DocumentNotOpenedException;
use OCA\Learning\Service\Notice\NoticeService;
use OCA\Learning\Service\RequiredDocumentService;
use OCA\Learning\Service\VideoProgressService;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * A learner confirms a notice document through the existing route (document-read): after a
 * recorded confirmation the notice's bells are done (afterConfirm); a refused confirmation
 * (not opened) and an instructor's attempt change nothing; a failing hook never turns the
 * recorded confirmation into an error.
 */
#[AllowMockObjectsWithoutExpectations]
class NoticeConfirmHookTest extends TestCase {
    private function controller(RequiredDocumentService $required, NoticeService $notices, bool $instructor = false): VideoProgressController {
        $document = new CourseVideo();
        $document->setId(31);
        $document->setCourseId(7);
        $document->setSourceType('document');
        $document->setDocumentId(12);
        $videos = $this->createMock(CourseVideoMapper::class);
        $videos->method('findById')->willReturn($document);
        $course = Course::fromRow(['id' => 7, 'course_type' => 'notice', 'open_before_confirm' => true]);
        $courses = $this->createMock(CourseService::class);
        $courses->method('assertEnrolledInCourse')->willReturn($course);
        $courses->method('canManageCourse')->with(7, 'lea')->willReturn($instructor);
        return new VideoProgressController(
            'learning', $this->createMock(IRequest::class), $this->createMock(VideoProgressService::class),
            $this->createMock(VideoProgressMapper::class), $videos, $courses, 'lea',
            $this->createMock(CourseDocumentMapper::class), $required, $notices,
        );
    }

    public function testAConfirmationMarksTheNoticeBellsDone(): void {
        $required = $this->createMock(RequiredDocumentService::class);
        $required->method('confirm')->willReturn(['confirmed' => true, 'updated' => false, 'again' => false, 'confirmed_at' => 100]);
        $notices = $this->createMock(NoticeService::class);
        $notices->expects($this->once())->method('afterConfirm')->with(7, 'lea');

        $this->assertSame(200, $this->controller($required, $notices)->documentRead(31)->getStatus());
    }

    public function testNotOpenedYetIsAConflictAndNothingIsDone(): void {
        $required = $this->createMock(RequiredDocumentService::class);
        $required->method('confirm')->willThrowException(new DocumentNotOpenedException('x'));
        $notices = $this->createMock(NoticeService::class);
        $notices->expects($this->never())->method('afterConfirm');

        $response = $this->controller($required, $notices)->documentRead(31);
        $this->assertSame([409, 'document_not_opened'], [$response->getStatus(), $response->getData()['code']]);
    }

    public function testAnInstructorCannotConfirm(): void {
        $required = $this->createMock(RequiredDocumentService::class);
        $required->expects($this->never())->method('confirm');
        $notices = $this->createMock(NoticeService::class);
        $notices->expects($this->never())->method('afterConfirm');

        $this->assertSame(403, $this->controller($required, $notices, true)->documentRead(31)->getStatus());
    }

    public function testAFailingHookKeepsTheConfirmation(): void {
        $required = $this->createMock(RequiredDocumentService::class);
        $required->method('confirm')->willReturn(['confirmed' => true, 'updated' => false, 'again' => false, 'confirmed_at' => 100]);
        $notices = $this->createMock(NoticeService::class);
        $notices->method('afterConfirm')->willThrowException(new \RuntimeException('notifications down'));

        $response = $this->controller($required, $notices)->documentRead(31);
        $this->assertSame([200, true], [$response->getStatus(), $response->getData()['completed']]);
    }

    public function testAConfirmationThatDoesNotCountMarksNothing(): void {
        $required = $this->createMock(RequiredDocumentService::class);
        $required->method('confirm')->willReturn(['confirmed' => false, 'updated' => true, 'again' => false, 'confirmed_at' => 100]);
        $notices = $this->createMock(NoticeService::class);
        $notices->expects($this->never())->method('afterConfirm');

        $this->assertSame(200, $this->controller($required, $notices)->documentRead(31)->getStatus());
    }
}
