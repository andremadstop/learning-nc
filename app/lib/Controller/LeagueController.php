<?php
declare(strict_types=1);

namespace OCA\Learning\Controller;

use OCA\Learning\Service\CourseModeClosedException;
use OCA\Learning\Service\LeagueService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;

#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
class LeagueController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private LeagueService $service,
        private ?string $userId,
        private LoggerInterface $logger
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 60)]
    public function create(int $courseId, int $poolId, int $clPoolId, ?string $name = null): DataResponse {
        try {
            return new DataResponse(
                $this->service->createSeason($courseId, (string)$this->userId, $poolId, $clPoolId, $name),
                Http::STATUS_CREATED
            );
        } catch (\Throwable $e) {
            return $this->errorResponse($e, 'create');
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function active(int $courseId): DataResponse {
        try {
            return new DataResponse($this->service->getOverview($courseId, (string)$this->userId));
        } catch (\Throwable $e) {
            return $this->errorResponse($e, 'active');
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 60)]
    public function start(int $courseId, int $id): DataResponse {
        try {
            return new DataResponse($this->service->startSeason($courseId, $id, (string)$this->userId));
        } catch (\Throwable $e) {
            return $this->errorResponse($e, 'start');
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 10, period: 60)]
    public function finish(int $courseId, int $id): DataResponse {
        try {
            return new DataResponse($this->service->finishSeason($courseId, $id, (string)$this->userId));
        } catch (\Throwable $e) {
            return $this->errorResponse($e, 'finish');
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 60)]
    public function challenge(int $courseId, int $id, string $opponentUid): DataResponse {
        // $opponentUid is only the name of the route placeholder: it carries the participant_ref
        // of a standings row, a login id is refused.
        try {
            return new DataResponse($this->service->challengeOpponent($courseId, $id, $opponentUid, (string)$this->userId));
        } catch (\Throwable $e) {
            return $this->errorResponse($e, 'challenge');
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 60)]
    public function accept(int $courseId, int $id, int $challengeId): DataResponse {
        try {
            return new DataResponse($this->service->acceptChallenge($courseId, $id, $challengeId, (string)$this->userId));
        } catch (\Throwable $e) {
            return $this->errorResponse($e, 'accept');
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function table(int $courseId, int $id): DataResponse {
        try {
            return new DataResponse($this->service->getTable($courseId, $id, (string)$this->userId));
        } catch (\Throwable $e) {
            return $this->errorResponse($e, 'table');
        }
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function cl(int $courseId, int $id): DataResponse {
        try {
            return new DataResponse($this->service->getChampionsLeague($courseId, $id, (string)$this->userId));
        } catch (\Throwable $e) {
            return $this->errorResponse($e, 'cl');
        }
    }

    /** A league switched off in the course answers like the other switched-off modes (403, gate "mode"). */
    private function errorResponse(\Throwable $e, string $action): DataResponse {
        if ($e instanceof CourseModeClosedException) {
            return new DataResponse(['error' => 'This learning mode is switched off for your course', 'gate' => 'mode'], Http::STATUS_FORBIDDEN);
        }
        return GameErrorResponse::fromThrowable($e, $this->logger, 'Request failed', $action);
    }
}
