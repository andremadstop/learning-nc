<?php
declare(strict_types=1);
namespace OCA\Learning\Service;

/**
 * A refusal with a stable machine-readable code (the API error body) and the HTTP status the
 * controller answers with. Also the error_code an index run stores on the folder row.
 */
class KnowledgeFolderException extends \RuntimeException {
    public function __construct(public readonly string $errorCode, public readonly int $httpStatus = 400) {
        parent::__construct($errorCode);
    }
}
