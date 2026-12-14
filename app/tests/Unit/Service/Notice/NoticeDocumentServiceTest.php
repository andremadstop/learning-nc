<?php
declare(strict_types=1);

namespace OCA\Learning\Tests\Unit\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMapper;
use OCA\Learning\Service\Notice\NoticeDocumentService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The document folder of a notice: /Learning notices/<course id> in the owner's files, created
 * on demand and recorded as the course's material folder.
 */
#[AllowMockObjectsWithoutExpectations]
class NoticeDocumentServiceTest extends TestCase {
    private function course(?string $folder = null): Course {
        $course = new Course();
        $course->setId(42);
        $course->setInstructorId('owner');
        $course->setMaterialFolder($folder);
        return $course;
    }

    public function testCreatesBothLevelsAndRecordsThePath(): void {
        $leaf = $this->createMock(Folder::class);
        $base = $this->createMock(Folder::class);
        $base->method('get')->with('42')->willThrowException(new NotFoundException());
        $base->expects($this->once())->method('newFolder')->with('42')->willReturn($leaf);
        $home = $this->createMock(Folder::class);
        $home->method('get')->with('Learning notices')->willThrowException(new NotFoundException());
        $home->expects($this->once())->method('newFolder')->with('Learning notices')->willReturn($base);
        $root = $this->createMock(IRootFolder::class);
        $root->expects($this->once())->method('getUserFolder')->with('owner')->willReturn($home);
        $mapper = $this->createMock(CourseMapper::class);
        $course = $this->course();
        $mapper->expects($this->once())->method('update')->with($course);

        $this->assertSame($leaf, (new NoticeDocumentService($mapper, $root))->ensureFolder($course));
        $this->assertSame('/Learning notices/42', $course->getMaterialFolder());
    }

    public function testReusesExistingFoldersWithoutWritingTheCourseAgain(): void {
        $leaf = $this->createMock(Folder::class);
        $base = $this->createMock(Folder::class);
        $base->method('get')->willReturn($leaf);
        $base->expects($this->never())->method('newFolder');
        $home = $this->createMock(Folder::class);
        $home->method('get')->willReturn($base);
        $home->expects($this->never())->method('newFolder');
        $root = $this->createMock(IRootFolder::class);
        $root->method('getUserFolder')->willReturn($home);
        $mapper = $this->createMock(CourseMapper::class);
        $mapper->expects($this->never())->method('update');

        $this->assertSame($leaf, (new NoticeDocumentService($mapper, $root))->ensureFolder($this->course('/Learning notices/42')));
    }

    public function testAFileInTheWayIsAnError(): void {
        $home = $this->createMock(Folder::class);
        $home->method('get')->willReturn($this->createMock(File::class));
        $root = $this->createMock(IRootFolder::class);
        $root->method('getUserFolder')->willReturn($home);
        $mapper = $this->createMock(CourseMapper::class);
        $mapper->expects($this->never())->method('update');

        $this->expectException(\RuntimeException::class);
        (new NoticeDocumentService($mapper, $root))->ensureFolder($this->course());
    }
}
