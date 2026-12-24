<?php
declare(strict_types=1);

namespace OCA\Learning\Controller;

use OCA\Learning\Service\DataExportService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use Psr\Log\LoggerInterface;

#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]
class DataExportController extends Controller {
    private DataExportService $dataExportService;
    private ?string $userId;

    public function __construct(
        string $appName,
        IRequest $request,
        DataExportService $dataExportService,
        ?string $userId,
        private LoggerInterface $logger,
        private IL10N $l10n,
    ) {
        parent::__construct($appName, $request);
        $this->dataExportService = $dataExportService;
        $this->userId = $userId;
    }

    /**
     * Opened by browser navigation (window.location.href), which carries no request token: without
     * the exemption "Download my data" answered 412 "CSRF check failed" (persona sweep, #36).
     * Read-only GET of the caller's own data.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    #[UserRateLimit(limit: 3, period: 60)]
    public function myData(): Http\Response {
        if ($this->userId === null) {
            return new DataResponse(['error' => 'Not authenticated'], Http::STATUS_UNAUTHORIZED);
        }

        try {
            $payload = $this->dataExportService->exportForUser($this->userId);
        } catch (\Throwable $e) {
            // No file at all rather than one with silent gaps. A page, not JSON: the browser
            // navigates here.
            $this->logger->error('Personal data export failed: ' . $e->getMessage(), ['app' => 'learning', 'exception' => $e]);
            return new TemplateResponse('core', 'error', ['errors' => [[
                'error' => $this->l10n->t('Dein Datenexport konnte nicht erstellt werden, weil nicht alle Daten gelesen werden konnten.'),
                'hint' => $this->l10n->t('Es wurde keine Datei erstellt. Bitte versuche es später erneut. Bleibt der Fehler bestehen, wende dich an die Administration.'),
            ]]], TemplateResponse::RENDER_AS_ERROR, Http::STATUS_INTERNAL_SERVER_ERROR);
        }
        // invalid UTF-8 in stored text becomes U+FFFD instead of failing the whole export; anything
        // json_encode still refuses is a 500 with a message, not a TypeError (audit #199)
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return new DataResponse(['error' => 'Export could not be encoded: ' . json_last_error_msg()], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
        $filename = 'learning-export-' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $this->userId) . '.json';

        return new DataDownloadResponse($json, $filename, 'application/json');
    }
}
