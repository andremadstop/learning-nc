# ADR: notice routes without a request token (CSRF-exempt GETs)

Status: accepted (decision E5, 2026-12-14). Written for WP9 of the notices feature, 2026-12-15.

## Context

Nextcloud checks a request token (CSRF) on every controller route unless the route carries
`#[NoCSRFRequired]`. A browser that downloads a file through a plain link or `window.location`
sends no token, so routes that answer with a file need the exemption. A notice uses three such
routes. Everything else a notice does (publish, assign, upload, new version, **confirm**,
remind, sync) is a POST, PUT or DELETE with the token.

## Decision

### 1. "Opened" through the document download (existing route)

`GET /api/courses/{courseId}/documents/{documentId}/download` (`DocumentController::download`)
is `#[NoCSRFRequired]`, `#[UserRateLimit(limit: 600, period: 60)]`. A notice has
`open_before_confirm` on, so a learner's download stores the open of the current version
(`learning_doc_opens`), and only then may they confirm.

**Risk, accepted:** a link on another site that the learner follows while logged in can store
an open of a document they were allowed to open anyway. It cannot confirm: confirming is the
token-protected `POST /api/video-progress/document-read`. An "opened" therefore proves the
download of that version by the person's session, not that they meant to open it. The report and
the manual treat it that way: the open is a precondition for confirming, the confirmation is the
evidence.

**Revisit when** an organisation treats `opened_at` as evidence of its own. Then notices get a
token-protected "open ticket" (a POST that returns a one-time download URL), and the download
stores the open only with a valid ticket.

### 2. Report exports (new routes)

`GET /api/notices/{courseId}/report/export/csv` and `…/export/pdf`
(`NoticeController::exportReportCsv/exportReportPdf`):

- `#[NoCSRFRequired]`, because the browser downloads the file by navigation.
- Read-only for the report. Access is the same as for the report itself: owner, co-instructors
  and admins (`NoticeReportService::build()` checks it before anything else, so a learner gets
  403, never a file).
- **Each export writes one audit row**: `notice.report.exported` with `course_id`, `format`
  (`csv`/`pdf`) and the number of rows. It is written with `AuditService::logEvent`, which
  stores no chain hash and never blocks the export.
- `#[UserRateLimit(limit: 10, period: 60)]` per user and route.

**Risk, accepted:** a link on another site that an instructor follows can start an export. The
other site cannot read the file (same-origin policy). The only side effect is the audit row, and
the rate limit caps it at 10 rows per minute and route for that instructor. A flood of forged
links therefore cannot fill the audit log, and every forged export still shows up in it as an
export by that instructor at that time.

## Consequences

- No route that changes a notice, a confirmation or an assignment is CSRF-exempt.
  `tests/Support/route-security.json` lists the attributes of every route, and the route
  security test fails if one of the three routes above loses its rate limit or another notice
  route becomes CSRF-exempt without an update there.
- The manual (section 4.1, data protection) describes "opened" as a precondition, not as
  evidence.
