<?php
declare(strict_types=1);

namespace OCA\Learning\Service;

/**
 * String constants for compliance-critical audit event types.
 *
 * These are the event types written via AuditService::logComplianceEvent()
 * and therefore part of the tamper-evident hash chain. Non-compliance events
 * (game sessions, moderation actions, etc.) use AuditService::logEvent() and
 * are NOT in this class.
 *
 * Phase 162 (VideoProgressService) emits VIDEO_COMPLETED — the constant is
 * defined here so Phase 162 can reference it without schema changes.
 */
final class ComplianceEventTypes {
    public const COURSE_PASSED   = 'course.passed';
    public const CERT_ISSUED     = 'cert.issued';
    public const CERT_REVOKED    = 'cert.revoked';
    // Phase 164 (AssignmentService::closePeriod emits this event)
    public const PERIOD_CLOSED   = 'cert.period.closed';
    // GitHub #84 / #87: an instructor opened a new certification cycle for one learner
    // (AssignmentService::reopenPeriod); context {course_id, subject_type, reason, opened_at, verification_id?}
    public const PERIOD_REOPENED = 'cert.period.reopened';
    // Defined here for Phase 162 (VideoProgressService emits this event). For a required document
    // (RequiredDocumentService::confirm) context {course_id, content_id, document_id?,
    // document_version?, notice_version_no? (course type "notice" only)}
    public const VIDEO_COMPLETED = 'course.video.completed';
    // GitHub #75: an instructor asked every learner to confirm a required document again
    // (RequiredDocumentService::requestReconfirm); context {course_id, content_id, document_id}
    public const CONTENT_RECONFIRM_REQUESTED = 'course.content.reconfirm_requested';
    // GitHub #75: an instructor made material documents required or optional
    // (RequiredDocumentService::changeRequired); context {course_id, required, document_ids, content_ids}.
    // Making a document optional takes its confirmations out of the count until it is ticked again
    // (they belong to the document).
    // GitHub #90: also written by DocumentService when a required document leaves the learning
    // materials (scan or ×) or comes back with its file; the context then carries
    // reason 'document_removed' / 'document_back', the actor is the instructor who scanned or clicked.
    public const CONTENT_REQUIRED_CHANGED = 'course.content.required_changed';
    // GitHub #77: a course manager changed the organisation name signed into new certificates as
    // their issuer (CourseController::updateCertConfig); context {course_id, issuer_name, previous},
    // '' = the fallback chain (operator details, then the Theming name).
    public const CERT_ISSUER_CHANGED = 'cert.issuer_name.changed';

    // Course type "notice". Contexts carry ids, hashes and numbers only, never text or user ids.
    // NoticeService::publish; context {course_id, document_count}
    public const NOTICE_PUBLISHED = 'notice.published';
    // NoticeDocumentService::upload/publishVersion; context {course_id, document_id, content_id?,
    // version_no, reason, content_sha256, doc_version}
    public const NOTICE_VERSION_PUBLISHED = 'notice.version.published';
    // NoticeDocumentService::detectExternalChangesLocked, a document changed in Files (actor
    // 'system'); context as notice.version.published with reason 'detected'
    public const NOTICE_VERSION_DETECTED = 'notice.version.detected';
    // NoticeService::update, only when the text changed; context {course_id, body_sha256, previous_sha256}
    public const NOTICE_TEXT_CHANGED = 'notice.text.changed';
    // NoticeService::update, only when the deadline changed (applies to rounds created afterwards);
    // context {course_id, old, new}
    public const NOTICE_DEADLINE_CHANGED = 'notice.deadline.changed';
    // NoticeAssignmentService, when a person's assignment period opens (also again after leaving);
    // the actor is the person assigned; context {course_id, via, detected_by}
    public const NOTICE_ASSIGNED = 'notice.assigned';
    // NoticeAssignmentService, when a person's assignment period closes; the actor is the person;
    // context {course_id, reason, detected_by}
    public const NOTICE_UNASSIGNED = 'notice.unassigned';
    // NoticeReminderService::remindManually, an instructor reminded everyone with something open;
    // the actor is the instructor; context {course_id, count} (count = people reminded)
    public const NOTICE_REMINDED = 'notice.reminded';

    private function __construct() {} // static-only class
}
