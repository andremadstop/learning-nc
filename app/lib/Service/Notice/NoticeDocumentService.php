<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

use OCA\Learning\Db\Course;
use OCA\Learning\Db\CourseMapper;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;

/**
 * The documents of a notice course. A notice has no material folder of the instructor's
 * choosing: the server keeps one per course in the owner's home, and the existing download,
 * open and confirm routes work on it unchanged.
 */
class NoticeDocumentService {
    public const BASE_FOLDER = 'Learning notices';

    public function __construct(
        private CourseMapper $courseMapper,
        private IRootFolder $rootFolder,
    ) {
    }

    /**
     * The course's folder /Learning notices/<courseId> in the owner's home, created when missing,
     * and stored as the course's material folder (in DocumentService's spelling: leading slash,
     * no trailing slash). The owner-only setMaterialFolder() is bypassed on purpose: the server
     * chose the folder, not a user. Get-or-create, so it can be called again at any time.
     */
    public function ensureFolder(Course $course): Folder {
        $home = $this->rootFolder->getUserFolder((string)$course->getInstructorId());
        $base = $this->folderIn($home, self::BASE_FOLDER);
        $folder = $this->folderIn($base, (string)(int)$course->getId());

        $path = '/' . self::BASE_FOLDER . '/' . (int)$course->getId();
        if ($course->getMaterialFolder() !== $path) {
            $course->setMaterialFolder($path);
            $this->courseMapper->update($course);
        }
        return $folder;
    }

    private function folderIn(Folder $parent, string $name): Folder {
        try {
            $node = $parent->get($name);
        } catch (NotFoundException $e) {
            return $parent->newFolder($name);
        }
        if (!$node instanceof Folder) {
            throw new \RuntimeException('A file is in the way of the notice folder');
        }
        return $node;
    }
}
