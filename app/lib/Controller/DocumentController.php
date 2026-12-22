<?php
declare(strict_types=1);
namespace OCA\Learning\Controller;

use OCA\Learning\Db\CourseDocument;
use OCA\Learning\Db\NoticeVersion;
use OCA\Learning\Db\NoticeVersionMapper;
use OCA\Learning\Service\DocumentService;
use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\Notice\CourseTypeException;
use OCA\Learning\Service\Notice\NoticeEvidenceStore;
use OCA\Learning\Service\Notice\NoticePolicy;
use OCA\Learning\Service\RequiredDocumentService;
use OCA\Learning\Service\RoleService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\Files\NotFoundException;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;

#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
class DocumentController extends Controller {
    private DocumentService $documentService;
    private CourseService $courseService;
    private RoleService $roleService;
    private LoggerInterface $logger;
    private ?string $userId;

    public function __construct(
        string $appName,
        IRequest $request,
        DocumentService $documentService,
        CourseService $courseService,
        RoleService $roleService,
        LoggerInterface $logger,
        ?string $userId,
        private ?RequiredDocumentService $requiredDocuments = null,
        private ?NoticeVersionMapper $noticeVersions = null,
        private ?NoticeEvidenceStore $noticeEvidence = null,
    ) {
        parent::__construct($appName, $request);
        $this->documentService = $documentService;
        $this->courseService = $courseService;
        $this->roleService = $roleService;
        $this->logger = $logger;
        $this->userId = $userId;
    }

    /**
     * Set the material folder for a course.
     */
    #[NoAdminRequired]
    public function setFolder(int $courseId): DataResponse {
        try {
            if (!$this->roleService->isInstructor($this->userId)) {
                return new DataResponse(['error' => 'Forbidden'], Http::STATUS_FORBIDDEN);
            }
            // A notice course keeps the folder the server made for it.
            $conflict = $this->noticeConflict($courseId);
            if ($conflict !== null) {
                return $conflict;
            }

            $folder = $this->request->getParam('folder');
            if ($folder === null || $folder === '') {
                return new DataResponse(['error' => 'Missing folder parameter'], Http::STATUS_BAD_REQUEST);
            }

            if (!is_string($folder)) {
                return new DataResponse(['error' => 'Missing folder parameter'], Http::STATUS_BAD_REQUEST);
            }

            // the stored, normalized spelling (GitHub #35: picker and text field agree)
            $stored = $this->documentService->setMaterialFolder($courseId, $folder, $this->userId);

            return new DataResponse(['status' => 'ok', 'folder' => $stored]);
        } catch (\InvalidArgumentException $e) {
            return new DataResponse(['error' => 'The home folder cannot be the material folder'], Http::STATUS_BAD_REQUEST);
        } catch (NotFoundException $e) {
            return new DataResponse(['error' => 'Folder not found'], Http::STATUS_NOT_FOUND);
        } catch (\RuntimeException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
        } catch (\Exception $e) {
            $this->logger->error('DocumentController::setFolder failed: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * 409 when the caller manages this course and it is a notice course. Anything else (not an
     * instructor of it, no such course) is left to the existing checks of the action, so the
     * answer to a stranger does not change.
     */
    private function noticeConflict(int $courseId): ?DataResponse {
        if ($this->userId === null) {
            return null;
        }
        try {
            $course = $this->courseService->assertInstructorOfCourse($courseId, $this->userId);
        } catch (\Throwable $e) {
            return null;
        }
        return NoticePolicy::isNotice($course)
            ? new DataResponse(['error' => CourseTypeException::CODE], Http::STATUS_CONFLICT)
            : null;
    }

    /**
     * Get the material folder for a course.
     *
     * GitHub #90 (U2): the path lies in the course owner's home. Only the instructors of the
     * course and admins receive it; a learner learns whether a folder is linked (folder null).
     *
     * @param int $courseId the course
     * @return DataResponse<Http::STATUS_OK, array{folder: string|null, linked: bool}, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{error: string}, array{}>
     */
    #[NoAdminRequired]
    public function getFolder(int $courseId): DataResponse {
        try {
            if ($this->userId === null) {
                throw new \RuntimeException('Not authenticated');
            }
            $this->courseService->findById($courseId, $this->userId);
            $folder = $this->documentService->getMaterialFolder($courseId);
            $linked = $folder !== null && $folder !== '';
            $full = $this->courseService->canManageCourse($courseId, $this->userId)
                || $this->roleService->isAdmin($this->userId);
            return new DataResponse(['folder' => $full && $linked ? $folder : null, 'linked' => $linked]);
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        }
    }

    /**
     * Scan the material folder for new documents.
     */
    #[NoAdminRequired]
    public function scan(int $courseId): DataResponse {
        try {
            if (!$this->roleService->isInstructor($this->userId)) {
                return new DataResponse(['error' => 'Forbidden'], Http::STATUS_FORBIDDEN);
            }
            // A notice registers its documents on upload, never by scanning a folder.
            $conflict = $this->noticeConflict($courseId);
            if ($conflict !== null) {
                return $conflict;
            }

            $documents = $this->documentService->scanFolder($courseId, $this->userId);
            return new DataResponse($this->documentService->projectDocuments($courseId, $documents, true));
        } catch (\RuntimeException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (\Exception $e) {
            $this->logger->error('DocumentController::scan failed: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * List all documents for a course.
     *
     * GitHub #35: the processing details (status, error, path) are for the instructors of THIS
     * course, not for everyone with the global instructor role, and the extracted text is in no
     * list at all (DocumentService::projectDocuments). The envelope carries what the page needs
     * to stay honest: whether the viewer can manage the files (they live in the owner's home)
     * and whether this server can extract text from PDFs at all.
     */
    #[NoAdminRequired]
    public function index(int $courseId): DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }
        try {
            $course = $this->courseService->assertEnrolledInCourse($courseId, $this->userId);
        } catch (\Exception $e) {
            return new DataResponse(['error' => 'Course not found or no access'], Http::STATUS_FORBIDDEN);
        }
        try {
            $forInstructor = $this->courseService->canManageCourse($courseId, $this->userId);
            return new DataResponse([
                'documents' => $this->documentService->listDocuments($courseId, $forInstructor),
                // The owner's files, and the actions on them also ask for the instructor role.
                'can_manage_files' => $course->getInstructorId() === $this->userId && $this->roleService->isInstructor($this->userId),
                'pdf_text_extraction' => $this->documentService->isPdfTextExtractionAvailable(),
            ]);
        } catch (\Exception $e) {
            $this->logger->error('DocumentController::index failed: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * GitHub #90: the instructor's × on an entry of the learning materials whose file is not in
     * the linked material folder (deleted, from an earlier folder, or the folder is gone). The
     * entry leaves the list for everyone; the row and its read confirmations stay as evidence and
     * count again when a scan finds the same file in the folder. An entry whose file is still in
     * the folder is refused (409): the next scan would only bring it back.
     *
     * Any instructor of THIS course (owner or co-instructor; the files are not touched), not in
     * the student view of the frontend. CSRF-protected.
     *
     * @param int $courseId the course
     * @param int $documentId the entry of its learning materials
     * @return DataResponse<Http::STATUS_OK, list<array<string, mixed>>, array{}>|DataResponse<Http::STATUS_UNAUTHORIZED|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
     */
    #[NoAdminRequired]
    public function remove(int $courseId, int $documentId): DataResponse {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }
        try {
            $course = $this->courseService->assertInstructorOfCourse($courseId, $this->userId);
        } catch (ForbiddenException $e) {
            return new DataResponse(['error' => 'Forbidden'], Http::STATUS_FORBIDDEN);
        } catch (DoesNotExistException $e) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        }
        // A notice document is evidence of what people confirmed; it is replaced by a new
        // version, never removed from the list.
        if (NoticePolicy::isNotice($course)) {
            return new DataResponse(['error' => CourseTypeException::CODE], Http::STATUS_CONFLICT);
        }
        try {
            $this->documentService->removeEntry($course, $documentId, $this->userId);
            return new DataResponse($this->documentService->listDocuments($courseId, true));
        } catch (DoesNotExistException $e) {
            return new DataResponse(['error' => 'Document not found'], Http::STATUS_NOT_FOUND);
        } catch (\DomainException $e) {
            return new DataResponse(['error' => 'The file is still in the material folder'], Http::STATUS_CONFLICT);
        } catch (\Throwable $e) {
            $this->logger->error('DocumentController::remove failed: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Open a material file (GitHub #35): learners could see the file names but not open them.
     *
     * Security, in this order: logged in; member or instructor of THIS course (403 otherwise);
     * the document belongs to this course; the file is a direct child of the course's current
     * material folder, resolved by its plain name in the owner's home — never a path from the
     * request (DocumentService::resolveMaterialFile; 404 otherwise). The Content-Type comes from
     * the registered file type, not from the file: PDF is shown inline, Markdown as plain text,
     * with nosniff, so an uploaded file cannot become an HTML page of this origin.
     *
     * #[NoCSRFRequired] is needed because the browser opens the file through a plain link, which
     * carries no request token. The endpoint reads the file; the only write is GitHub #86: in a
     * course with open_before_confirm, a learner's open of a required document is stored
     * (RequiredDocumentService::recordOpen()) so he can confirm it afterwards. A cross-site link
     * can at most mark a document as opened that the victim could open anyway.
     *
     * Course type "notice": the same checks, then the evidence copy of the document's latest
     * registered version is served instead of the file in Files (NoticeEvidenceStore), and the
     * open names that version. A change in Files reaches learners once the sync made it a version.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[UserRateLimit(limit: 600, period: 60)]
    public function download(int $courseId, int $documentId): Response {
        if ($this->userId === null) {
            return new JSONResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }
        try {
            $course = $this->courseService->assertEnrolledInCourse($courseId, $this->userId);
        } catch (ForbiddenException $e) {
            return new JSONResponse(['error' => 'Forbidden'], Http::STATUS_FORBIDDEN);
        } catch (DoesNotExistException $e) {
            return new JSONResponse(['error' => 'Not found'], Http::STATUS_NOT_FOUND);
        }

        $noticeVersion = null;
        try {
            [$doc, $file] = $this->documentService->resolveMaterialFile($course, $documentId);
            if (NoticePolicy::isNotice($course)) {
                [$noticeVersion, $stream] = $this->noticeCopy((int)$course->getId(), $documentId);
                $size = $noticeVersion->getFileSize();
            } else {
                $stream = $file->fopen('r');
                $size = $file->getSize();
            }
        } catch (NotFoundException $e) {
            return new JSONResponse(['error' => 'Not found'], Http::STATUS_NOT_FOUND);
        } catch (\Throwable $e) {
            $this->logger->error('DocumentController::download failed: ' . $e->getMessage(), ['app' => 'learning']);
            return new JSONResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
        if (!is_resource($stream)) {
            return new JSONResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
        if ($noticeVersion !== null && $size === null) {
            $stat = fstat($stream); // a version without its size: the copy's own
            $size = is_array($stat) ? $stat['size'] : null;
        }
        $this->recordOpen($course, $documentId, $file, $noticeVersion);

        $headers = [
            'Content-Type' => self::contentTypeFor($doc),
            'Content-Disposition' => self::inlineDisposition($doc->getFileName()),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];
        if (is_int($size) || is_float($size)) {
            $headers['Content-Length'] = (string)(int)$size;
        }
        return self::streamResponse($stream, $headers);
    }

    /**
     * GitHub #86: store a learner's open of a required document (version of the served file).
     * Instructors of the course record nothing, also in the student view (the same rule as the
     * confirmation, VideoProgressController). A failure costs the record, never the file: the
     * learner then sees the confirmation still waiting and can open the file again. A notice
     * open names the served version (its number, and its sha256 as the version of the bytes).
     */
    private function recordOpen(\OCA\Learning\Db\Course $course, int $documentId, \OCP\Files\File $file, ?NoticeVersion $noticeVersion): void {
        if ($this->requiredDocuments === null || $this->userId === null || !RequiredDocumentService::openRequired($course)) {
            return;
        }
        try {
            if ($this->courseService->canManageCourse((int)$course->getId(), $this->userId)) {
                return;
            }
            if ($noticeVersion !== null) {
                $this->requiredDocuments->recordOpen($course, $documentId, (string)$noticeVersion->getContentSha256(), $this->userId, (int)$noticeVersion->getVersionNo());
            } else {
                $this->requiredDocuments->recordOpen($course, $documentId, DocumentService::fileVersion($file), $this->userId);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('DocumentController::download could not record the open: ' . $e->getMessage(), ['app' => 'learning']);
        }
    }

    /**
     * The latest registered version of a notice document and its evidence copy, read once, so the
     * open names exactly the version whose bytes are served (a publish in between changes neither).
     *
     * @return array{0: NoticeVersion, 1: resource}
     * @throws NotFoundException the document has no version
     * @throws \RuntimeException the versions cannot be read here, or the evidence copy is missing
     */
    private function noticeCopy(int $courseId, int $documentId): array {
        if ($this->noticeVersions === null || $this->noticeEvidence === null) {
            // never the file in Files instead: it may hold a change that is no version yet
            throw new \RuntimeException('The notice versions are not available');
        }
        $version = $this->noticeVersions->findLatest($courseId, $documentId);
        if ($version === null) {
            throw new NotFoundException('The notice document has no version');
        }
        try {
            $stream = $this->noticeEvidence->read($courseId, (string)($version->getBlobRef() ?? $version->getContentSha256()));
        } catch (NotFoundException $e) {
            // every version keeps its copy; a missing one is damage, not an unknown document
            throw new \RuntimeException('The evidence copy of notice ' . $courseId . ' document ' . $documentId . ' is missing', 0, $e);
        }
        return [$version, $stream];
    }

    /** Whitelist by the registered type; the file's own mime type is not trusted. */
    private static function contentTypeFor(CourseDocument $doc): string {
        return $doc->getFileType() === 'pdf' ? 'application/pdf' : 'text/plain; charset=utf-8';
    }

    /** RFC 6266: an ASCII fallback name plus the exact name as filename*. */
    public static function inlineDisposition(string $fileName): string {
        $fallback = preg_replace('/[^A-Za-z0-9._ -]/u', '_', $fileName) ?? 'file';
        if ($fallback === '') {
            $fallback = 'file';
        }
        return 'inline; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($fileName);
    }

    /**
     * The whole file through the in-repo ICallbackResponse idiom (there is no OCP StreamResponse
     * for a resource here; see VideoStreamController).
     *
     * @param resource             $stream
     * @param array<string,string> $headers
     */
    private static function streamResponse($stream, array $headers): Response {
        return new class($stream, $headers) extends Response implements ICallbackResponse {
            /**
             * @param resource             $stream
             * @param array<string,string> $headers
             */
            public function __construct(private $stream, array $headers) {
                parent::__construct(Http::STATUS_OK, $headers);
            }

            public function callback(IOutput $output): void {
                while (!feof($this->stream)) {
                    $chunk = fread($this->stream, 8192);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $output->setOutput($chunk);
                }
                fclose($this->stream);
            }
        };
    }

    /**
     * Extract text from a single document.
     */
    #[NoAdminRequired]
    public function extract(int $courseId, int $documentId): DataResponse {
        try {
            if (!$this->roleService->isInstructor($this->userId)) {
                return new DataResponse(['error' => 'Forbidden'], Http::STATUS_FORBIDDEN);
            }

            $doc = $this->documentService->extractText($documentId, $this->userId);
            $rows = $this->documentService->projectDocuments($doc->getCourseId(), [$doc], true);
            return new DataResponse($rows[0]);
        } catch (DoesNotExistException $e) {
            return new DataResponse(['error' => 'Document not found'], Http::STATUS_NOT_FOUND);
        } catch (\RuntimeException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (\Exception $e) {
            $this->logger->error('DocumentController::extract failed: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Extract text from all uploaded documents in a course.
     */
    #[NoAdminRequired]
    public function extractAll(int $courseId): DataResponse {
        try {
            if (!$this->roleService->isInstructor($this->userId)) {
                return new DataResponse(['error' => 'Forbidden'], Http::STATUS_FORBIDDEN);
            }
            // extractAll() scans the folder first; a notice registers its documents on upload,
            // and a scan would take a document whose file was deleted in Files out of the list.
            $conflict = $this->noticeConflict($courseId);
            if ($conflict !== null) {
                return $conflict;
            }

            $documents = $this->documentService->extractAll($courseId, $this->userId);
            return new DataResponse($this->documentService->projectDocuments($courseId, $documents, true));
        } catch (\RuntimeException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (\Exception $e) {
            $this->logger->error('DocumentController::extractAll failed: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }
}
