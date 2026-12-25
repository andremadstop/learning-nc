<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

/**
 * NcFilesVideoAdapter — the FIRST-CLASS, fully-built video source (Phase 162, VIDEO-01). It declares
 * the nc-files source type.
 *
 * The security-critical byte path (instructor-namespace resolution, registry-only path, enrollment
 * gate, Range-206/416 hardening) lives ENTIRELY in VideoStreamController so the whole IDOR/traversal
 * surface is one reviewable file. This adapter therefore holds NO file handle and reads NO request
 * parameter.
 */
class NcFilesVideoAdapter implements VideoSourceAdapter {
    public const SOURCE_TYPE = 'nc-files';

    public function supports(string $sourceType): bool {
        return $sourceType === self::SOURCE_TYPE;
    }

    /**
     * Only videos are registered and streamed from the owner's home (audit #15): the registry
     * check and the stream endpoint share this rule.
     */
    public static function isVideoMime(?string $mime): bool {
        return is_string($mime) && str_starts_with(strtolower($mime), 'video/');
    }
}
