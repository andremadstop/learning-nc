<?php
declare(strict_types=1);

namespace OCA\Learning\Service\Notice;

/**
 * One uploaded file as the controller received it: the name the browser sent and the temporary
 * file PHP wrote. The size and the content are read from the temporary file, never taken from
 * the request.
 */
final class NoticeUpload {
    public function __construct(
        public readonly string $name,
        public readonly string $tmpPath,
    ) {
    }
}
