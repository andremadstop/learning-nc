<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

/**
 * A refused notice action with a stable error code for the API ({error: code}) and the HTTP
 * status the controller answers with. The code is what the frontend reacts to (409 'identical'
 * offers "ask everyone to confirm again"), so it is never a translated text.
 */
class NoticeException extends \RuntimeException {
    /**
     * @param 400|404|409|413|429 $status
     * @param array<string, int|list<string>> $details
     */
    public function __construct(
        private string $errorCode,
        private int $status = 400,
        private array $details = [],
    ) {
        parent::__construct($errorCode);
    }

    public function errorCode(): string {
        return $this->errorCode;
    }

    /** @return 400|404|409|413|429 */
    public function status(): int {
        return $this->status;
    }

    /** @return array<string, int|list<string>> extra fields of the error response (numbers, or ids such as the groups of assigned_via_group) */
    public function details(): array {
        return $this->details;
    }
}
