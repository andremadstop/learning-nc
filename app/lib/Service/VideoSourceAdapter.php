<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

/**
 * VideoSourceAdapter — the single contract every gated video source implements (Phase 162,
 * VIDEO-01/05). Three source types share this interface so the gate, the registry CRUD, and the
 * player front-end never branch on a hard-coded provider list:
 *
 *   - `nc-files`          — FIRST-CLASS, fully built this phase. Server-side Range-206 streaming
 *                           from the INSTRUCTOR's Nextcloud namespace (NcFilesVideoAdapter +
 *                           VideoStreamController). No third-party byte ever leaves the instance.
 *   - `vimeo`             — declared slot. Consent-gated CDN embed (DSGVO Art.13, dnt=1).
 *   - `youtube-nocookie`  — declared slot. youtube-nocookie.com + dnt=1 after explicit consent.
 */
interface VideoSourceAdapter {
    /**
     * Whether this adapter handles the given registry source_type.
     */
    public function supports(string $sourceType): bool;
}
