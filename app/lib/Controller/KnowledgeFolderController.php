<?php
declare(strict_types=1);

namespace OCA\Learning\Controller;

use OCA\Learning\Service\CourseService;
use OCA\Learning\Service\KnowledgeFolderException;
use OCA\Learning\Service\KnowledgeFolderService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Nextcloud folders a course lead assigns to the voice tutor. Every method starts with the lead
 * check (creator or co-instructor of THIS course); nothing is read or written before it.
 *
 * The folder is named by its Nextcloud file id only: no path parameter exists, so a request cannot
 * point the indexer at a location the lead's own file picker would not have offered.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
class KnowledgeFolderController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private ?string $userId,
        private CourseService $courses,
        private KnowledgeFolderService $service,
        private LoggerInterface $logger,
    ) {
        parent::__construct($appName, $request);
    }

    private function lead(int $courseId): bool {
        return $this->userId !== null && $this->courses->canManageCourse($courseId, $this->userId);
    }

    /** @return DataResponse<Http::STATUS_FORBIDDEN, array{error: string}, array{}> */
    private function forbidden(): DataResponse {
        return new DataResponse(['error' => 'forbidden'], Http::STATUS_FORBIDDEN);
    }

    /**
     * List the knowledge folders of a course.
     * @param int $courseId Course ID
     * @return DataResponse<Http::STATUS_OK, array{folders: list<array<string, mixed>>}, array{}>|DataResponse<Http::STATUS_FORBIDDEN, array{error: string}, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    public function index(int $courseId): DataResponse {
        if (!$this->lead($courseId)) {
            return $this->forbidden();
        }
        return new DataResponse(['folders' => $this->service->list($courseId, (string)$this->userId)]);
    }

    /**
     * Assign one of the caller's Nextcloud folders to the tutor of a course.
     * @param int $courseId Course ID
     * @param int $fileId Nextcloud file id of the folder
     * @return DataResponse<Http::STATUS_CREATED, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function create(int $courseId, int $fileId = 0): DataResponse {
        if (!$this->lead($courseId)) {
            return $this->forbidden();
        }
        // The dispatcher turns anything that is not an integer into 0 (missing too): 400 below.
        if ($fileId <= 0) {
            return new DataResponse(['error' => 'invalid_file_id'], Http::STATUS_BAD_REQUEST);
        }
        try {
            return new DataResponse($this->service->create($courseId, (string)$this->userId, $fileId), Http::STATUS_CREATED);
        } catch (KnowledgeFolderException $e) {
            return $this->refusal($e);
        } catch (\Throwable $e) {
            return $this->failed('create', $e);
        }
    }

    /**
     * Remove a knowledge folder and the excerpts indexed from it.
     * @param int $courseId Course ID
     * @param int $folderId Knowledge folder ID
     * @return DataResponse<Http::STATUS_OK, array{deleted_chunks: int}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 60)]
    public function destroy(int $courseId, int $folderId): DataResponse {
        if (!$this->lead($courseId)) {
            return $this->forbidden();
        }
        try {
            return new DataResponse(['deleted_chunks' => $this->service->remove($courseId, $folderId)]);
        } catch (KnowledgeFolderException $e) {
            return $this->refusal($e);
        } catch (\Throwable $e) {
            return $this->failed('destroy', $e);
        }
    }

    /**
     * Queue a rebuild of a knowledge folder's index (runs with the owner's file access).
     * @param int $courseId Course ID
     * @param int $folderId Knowledge folder ID
     * @return DataResponse<Http::STATUS_ACCEPTED, array<string, mixed>, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 5, period: 60)]
    public function reindex(int $courseId, int $folderId): DataResponse {
        if (!$this->lead($courseId)) {
            return $this->forbidden();
        }
        try {
            return new DataResponse($this->service->requestReindex($courseId, $folderId, (string)$this->userId), Http::STATUS_ACCEPTED);
        } catch (KnowledgeFolderException $e) {
            return $this->refusal($e);
        } catch (\Throwable $e) {
            return $this->failed('reindex', $e);
        }
    }

    /** @return DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, array{error: string}, array{}> */
    private function refusal(KnowledgeFolderException $e): DataResponse {
        /** @var Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT $status */
        $status = $e->httpStatus;
        return new DataResponse(['error' => $e->errorCode], $status);
    }

    /** @return DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR, array{error: string}, array{}> */
    private function failed(string $what, \Throwable $e): DataResponse {
        $this->logger->error('KnowledgeFolderController::' . $what . ' failed: ' . $e->getMessage(), ['app' => 'learning']);
        return new DataResponse(['error' => 'internal_error'], Http::STATUS_INTERNAL_SERVER_ERROR);
    }
}
