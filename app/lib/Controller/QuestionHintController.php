<?php
declare(strict_types=1);

namespace OCA\Learning\Controller;

use OCA\Learning\Service\ForbiddenException;
use OCA\Learning\Service\QuestionHintService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
class QuestionHintController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private ?string $userId,
        private QuestionHintService $hints,
        private LoggerInterface $logger,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Questions of a course whose wrong answers a clear share of learners chose (course leads only).
     * @param int $courseId Course ID
     * @return DataResponse<Http::STATUS_OK|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function index(int $courseId): DataResponse {
        try {
            if ($this->userId === null || $this->userId === '') {
                return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
            }
            return new DataResponse($this->hints->forCourse($courseId, $this->userId));
        } catch (ForbiddenException) {
            return new DataResponse(['error' => 'No permission'], Http::STATUS_FORBIDDEN);
        } catch (DoesNotExistException) {
            return new DataResponse(['error' => 'Course not found'], Http::STATUS_NOT_FOUND);
        } catch (\Exception $e) {
            $this->logger->error('questionHints error: ' . $e->getMessage(), ['app' => 'learning']);
            return new DataResponse(['error' => 'Internal error'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
    }
}
