<?php
declare(strict_types=1);

namespace OCA\Learning\Controller;

use OCA\Learning\Service\Tutor\LearnerProfileService;
use OCA\Learning\Service\Tutor\TutorDeniedException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * What the tutor knows about the learner (S20). Deliberately NOT behind TutorGuard: looking at,
 * changing and deleting one's own profile must work with the AI off, consent revoked, the tutor
 * disabled or an exam running. Every call is scoped to the session user; no endpoint takes a user.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
class TutorProfileController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private ?string $userId,
        private LearnerProfileService $profile,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Preferences and observed misconceptions of the signed-in learner.
     * @return DataResponse<Http::STATUS_OK|Http::STATUS_FORBIDDEN, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 120, period: 60)]
    public function index(): DataResponse {
        return $this->respond(fn(string $uid): array => $this->profile->profile($uid));
    }

    /**
     * Set a preference as the learner (applies at once).
     * @param string $key explain_style, pace, language, brevity or goal_hint
     * @param string $value Value from the allowed list, or a short goal hint
     * @param int $courseId Course the preference is for; 0 means all courses
     * @return DataResponse<Http::STATUS_OK|Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_UNPROCESSABLE_ENTITY, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function setPreference(string $key, string $value, int $courseId = 0): DataResponse {
        return $this->respond(fn(string $uid): array => ['preference' => $this->profile->setByLearner($uid, $key, $value, $courseId)]);
    }

    /**
     * Confirm a suggestion the tutor noted.
     * @param int $id Preference ID
     * @return DataResponse<Http::STATUS_OK|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function confirm(int $id): DataResponse {
        return $this->respond(fn(string $uid): array => ['preference' => $this->profile->confirm($uid, $id)]);
    }

    /**
     * Reject a suggestion or a value the tutor applied; it is not suggested again.
     * @param int $id Preference ID
     * @return DataResponse<Http::STATUS_OK|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    public function reject(int $id): DataResponse {
        return $this->respond(fn(string $uid): array => ['preference' => $this->profile->reject($uid, $id)]);
    }

    /**
     * Delete one preference completely.
     * @param int $id Preference ID
     * @return DataResponse<Http::STATUS_OK|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 60)]
    public function destroy(int $id): DataResponse {
        return $this->respond(function (string $uid) use ($id): array {
            $this->profile->delete($uid, $id);
            return ['deleted' => true];
        });
    }

    /**
     * Delete one observed misconception.
     * @param int $id Misconception ID
     * @return DataResponse<Http::STATUS_OK|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 60)]
    public function destroyMisconception(int $id): DataResponse {
        return $this->respond(function (string $uid) use ($id): array {
            $this->profile->deleteMisconception($uid, $id);
            return ['deleted' => true];
        });
    }

    /**
     * Delete everything the tutor stored about the learner's profile.
     * @return DataResponse<Http::STATUS_OK|Http::STATUS_FORBIDDEN, array<string, mixed>, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 5, period: 60)]
    public function destroyAll(): DataResponse {
        return $this->respond(fn(string $uid): array => ['deleted' => $this->profile->deleteAll($uid)]);
    }

    private function respond(callable $action): DataResponse {
        try {
            if ($this->userId === null || $this->userId === '') {
                throw new TutorDeniedException('forbidden', 403);
            }
            return new DataResponse($action($this->userId));
        } catch (TutorDeniedException $e) {
            return new DataResponse(['ok' => false, 'error' => $e->error], $e->http);
        }
    }
}
