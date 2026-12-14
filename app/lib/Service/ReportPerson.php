<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

/**
 * How a person appears in a report (the coverage report of a certifying course and the report of
 * a notice): an opaque handle instead of the account id, and a display name that never leaks the
 * account id or an e-mail address. Extracted from CertificateReportService unchanged.
 */
final class ReportPerson {
    /**
     * Neutral DSGVO fallback recipient name. Mirrors IssuanceService::FALLBACK_RECIPIENT so the
     * report and the signed credential agree on the pseudonym (a backend constant, not a t() key —
     * locale-independent).
     */
    public const FALLBACK_NAME = 'Teilnehmer:in';

    private function __construct() {
    }

    /**
     * Opaque, deterministic handle for a person, used in a report and echoed back by a request
     * about that person (reminder, removal). Replaces the raw uid so a member whose NC uid IS an
     * email (e.g. "alice@example.com") can never leak a plaintext email into the report.
     *
     * A keyless domain-separated hash is deliberate: the ref only ever reaches people already
     * entitled to know who is in the report, and the receiving endpoint resolves it back to a uid
     * only among the people of that report, so it is a capability scoped to them, not a global
     * identifier. The distinct label keeps it uncorrelated with the audit chain.
     */
    public static function memberRef(string $uid): string {
        return substr(hash('sha256', 'learning:group_member_ref:v1:' . $uid), 0, 24);
    }

    /**
     * A human display name that never leaks a raw account identifier. Falls back to the neutral
     * label when the candidate is missing, email-shaped, or exactly equals the uid — the last
     * case matters because NC's getDisplayName() returns the uid itself when no display name is
     * set (common for bulk-provisioned accounts).
     */
    public static function safeDisplayName(?string $candidate, string $memberUid): string {
        // Normalise first so a padded/cased variant of the uid (e.g. "jane.doe ") can't slip the
        // equality check. Case-insensitive compare against the uid. We deliberately do NOT block
        // mere containment ("Jane Doe (jane.doe)"): that is an admin-authored display name, not the
        // system leaking an identifier, and containment-blocking would neutralise legitimate names.
        $trimmed = $candidate === null ? '' : trim($candidate);
        if ($trimmed === ''
            || strcasecmp($trimmed, $memberUid) === 0
            || self::looksLikeEmail($trimmed)) {
            return self::FALLBACK_NAME;
        }
        return $trimmed;
    }

    /**
     * True when the candidate CONTAINS an email-shaped token anywhere (mirrors IssuanceService).
     */
    public static function looksLikeEmail(string $candidate): bool {
        return preg_match('/[^@\s]+@[^@\s]+\.[^@\s]+/', trim($candidate)) === 1;
    }
}
