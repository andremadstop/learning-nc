import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { fileNameFromDisposition } from './CertificateService.js'

/**
 * Course type "notice" (Aushang): one function per route of NoticeController. No logic here;
 * errors come back as axios errors with {error: code} in response.data (e.g. 409 'identical').
 *
 * Multipart field names (the controller reads exactly these): `file`, `title` for a new document;
 * `file`, `note`, `reason` for a new version.
 */

/**
 * The notice as its instructors edit it (text, deadline, reminder days, state, documents).
 *
 * @param {number} courseId - the notice course
 * @return {Promise<object>} the manager view
 */
export async function fetchNotice(courseId) {
	const response = await axios.get(generateUrl('/apps/learning/api/notices/{courseId}', { courseId }))
	return response.data
}

/**
 * Changes text, deadline or reminder days; only the keys given are sent.
 *
 * @param {number} courseId - the notice course
 * @param {{body_md?: string|null, deadline_days?: number, reminder_offsets?: string|null}} changes - the fields to change
 * @return {Promise<object>} the manager view afterwards
 */
export async function updateNotice(courseId, changes) {
	const body = {}
	if ('body_md' in changes) body.body_md = changes.body_md
	if ('deadline_days' in changes) body.deadline_days = changes.deadline_days
	if ('reminder_offsets' in changes) body.reminder_offsets = changes.reminder_offsets
	const response = await axios.put(generateUrl('/apps/learning/api/notices/{courseId}', { courseId }), body)
	return response.data
}

/**
 * Publishes the draft (needs at least one document).
 *
 * @param {number} courseId - the notice course
 * @return {Promise<object>} the manager view afterwards
 */
export async function publishNotice(courseId) {
	const response = await axios.post(generateUrl('/apps/learning/api/notices/{courseId}/publish', { courseId }))
	return response.data
}

/**
 * Uploads a new document (PDF or Markdown) as version 1.
 *
 * @param {number} courseId - the notice course
 * @param {File|Blob} file - the file
 * @param {string} [title] - shown instead of the file name
 * @return {Promise<object>} the document with its version
 */
export async function uploadNoticeDocument(courseId, file, title = '') {
	const form = new FormData()
	form.append('file', file)
	if (title) form.append('title', title)
	const response = await axios.post(generateUrl('/apps/learning/api/notices/{courseId}/documents', { courseId }), form)
	return response.data
}

/**
 * A new version of a document: new bytes (reason new_file, with file) or the same bytes once
 * more so that everyone confirms again (reason reconfirm, no file).
 *
 * @param {number} courseId - the notice course
 * @param {number} documentId - the document
 * @param {{file?: File|Blob|null, note?: string, reason?: 'new_file'|'reconfirm'}} version - what to publish
 * @return {Promise<object>} the document with its new version
 */
export async function publishNoticeVersion(courseId, documentId, { file = null, note = '', reason = 'new_file' } = {}) {
	const form = new FormData()
	form.append('reason', reason)
	if (reason === 'new_file' && file) form.append('file', file)
	if (note) form.append('note', note)
	const response = await axios.post(generateUrl('/apps/learning/api/notices/{courseId}/documents/{documentId}/versions', { courseId, documentId }), form)
	return response.data
}

/**
 * The version history of a document, newest first.
 *
 * @param {number} courseId - the notice course
 * @param {number} documentId - the document
 * @return {Promise<object[]>} the versions
 */
export async function fetchNoticeVersions(courseId, documentId) {
	const response = await axios.get(generateUrl('/apps/learning/api/notices/{courseId}/documents/{documentId}/versions', { courseId, documentId }))
	return response.data
}

/**
 * The notice as the person assigned to it sees it (text, and per document version, due date,
 * state, opened). 404 for a draft, for someone not assigned now and for the instructors.
 *
 * @param {number} courseId - the notice course
 * @return {Promise<object>} the learner's view
 */
export async function fetchMyNotice(courseId) {
	const response = await axios.get(generateUrl('/apps/learning/api/notices/{courseId}/me', { courseId }))
	return response.data
}

/**
 * The people of the notice (open and closed assignment periods).
 *
 * @param {number} courseId - the notice course
 * @return {Promise<{published: boolean, sync_error: string|null, groups: object[], assignees: object[]}>} the people
 */
export async function fetchNoticeAssignees(courseId) {
	const response = await axios.get(generateUrl('/apps/learning/api/notices/{courseId}/assignees', { courseId }))
	return response.data
}

/**
 * Assigns people directly and links groups (ids from the member search). A linked group is
 * followed from then on: who joins it is assigned, who leaves it leaves the notice.
 *
 * @param {number} courseId - the notice course
 * @param {string[]} userIds - account ids
 * @param {string[]} [groupIds] - group ids
 * @return {Promise<{result: object, assignees: object}>} what happened and the people afterwards
 */
export async function addNoticeAssignees(courseId, userIds, groupIds = []) {
	const response = await axios.post(generateUrl('/apps/learning/api/notices/{courseId}/assignees', { courseId }), { userIds, groupIds })
	return response.data
}

/**
 * Unlinks a group: its members leave unless assigned directly or through another group.
 *
 * @param {number} courseId - the notice course
 * @param {string} groupId - the linked group
 * @return {Promise<object>} the people afterwards
 */
export async function unlinkNoticeGroup(courseId, groupId) {
	const response = await axios.delete(generateUrl('/apps/learning/api/notices/{courseId}/groups/{groupId}', { courseId, groupId }))
	return response.data
}

/**
 * Syncs the notice now: the linked groups' members and changes made to its documents in Files.
 *
 * @param {number} courseId - the notice course
 * @return {Promise<{result: {opened: number, closed: number, versions: number}, assignees: object}>} what changed and the people afterwards
 */
export async function syncNotice(courseId) {
	const response = await axios.post(generateUrl('/apps/learning/api/notices/{courseId}/sync', { courseId }))
	return response.data
}

/**
 * Ends a person's direct assignment (member_ref from the list or the report).
 *
 * @param {number} courseId - the notice course
 * @param {string} memberRef - the person's handle
 * @return {Promise<object>} the people afterwards
 */
export async function removeNoticeAssignee(courseId, memberRef) {
	const response = await axios.delete(generateUrl('/apps/learning/api/notices/{courseId}/assignees/{memberRef}', { courseId, memberRef }))
	return response.data
}

/**
 * The report: counts per document and the state of every person. Filters are optional.
 *
 * @param {number} courseId - the notice course
 * @param {{status?: string, documentId?: number|null}} [filters] - on_time, late, open, overdue, disabled, left (several: comma separated); one document
 * @return {Promise<object>} the report
 */
export async function fetchNoticeReport(courseId, { status = '', documentId = null } = {}) {
	const params = {}
	if (status) params.status = status
	if (documentId) params.document_id = documentId
	const response = await axios.get(generateUrl('/apps/learning/api/notices/{courseId}/report', { courseId }), { params })
	return response.data
}

/**
 * The address of the report as CSV, with the same filters (and query keys) as fetchNoticeReport.
 * The browser downloads it by navigation; the route needs no request token.
 *
 * @param {number} courseId - the notice course
 * @param {{status?: string, documentId?: number|null}} [filters] - on_time, late, open, overdue, disabled, left (several: comma separated); one document
 * @return {string} the download URL
 */
export function noticeReportCsvUrl(courseId, { status = '', documentId = null } = {}) {
	const query = new URLSearchParams()
	if (status) query.set('status', status)
	if (documentId) query.set('document_id', String(documentId))
	const url = generateUrl('/apps/learning/api/notices/{courseId}/report/export/csv', { courseId })
	const qs = query.toString()
	return qs ? url + '?' + qs : url
}

/**
 * The address of the report as PDF, with the same filters (and query keys) as the CSV. Only
 * offered when the report says pdf_available (the server has the PDF library); without it the
 * route answers 503 pdf_unavailable. Fetched by downloadNoticeReportPdf().
 *
 * @param {number} courseId - the notice course
 * @param {{status?: string, documentId?: number|null}} [filters] - on_time, late, open, overdue, disabled, left (several: comma separated); one document
 * @return {string} the download URL
 */
export function noticeReportPdfUrl(courseId, { status = '', documentId = null } = {}) {
	const query = new URLSearchParams()
	if (status) query.set('status', status)
	if (documentId) query.set('document_id', String(documentId))
	const url = generateUrl('/apps/learning/api/notices/{courseId}/report/export/pdf', { courseId })
	const qs = query.toString()
	return qs ? url + '?' + qs : url
}

/**
 * The report as PDF, fetched (not opened by navigation), so an error answer stays in the app:
 * 413 too_many_rows (with max_rows), 503 pdf_unavailable and 500 reach the caller as an axios
 * error whose response.data is the parsed JSON body, ready for noticeErrorText(). The PDF route
 * is CSRF-exempt like the CSV; the request token axios sends does no harm.
 *
 * @param {number} courseId - the notice course
 * @param {{status?: string, documentId?: number|null}} [filters] - the filters of the shown report
 * @return {Promise<{blob: Blob, name: string}>} the file and its name from Content-Disposition
 */
export async function downloadNoticeReportPdf(courseId, filters = {}) {
	let response
	try {
		response = await axios.get(noticeReportPdfUrl(courseId, filters), { responseType: 'blob' })
	} catch (e) {
		// with responseType blob the error body is a Blob too: give the caller the JSON
		const data = e?.response?.data
		if (data && typeof data.text === 'function') {
			try {
				e.response.data = JSON.parse(await data.text())
			} catch (parseError) {
				e.response.data = {}
			}
		}
		throw e
	}
	const headers = response.headers || {}
	const disposition = typeof headers.get === 'function' ? headers.get('content-disposition') : headers['content-disposition']
	const blob = response.data instanceof Blob ? response.data : new Blob([response.data], { type: 'application/pdf' })
	return { blob, name: fileNameFromDisposition(disposition) || `learning-notice-${courseId}.pdf` }
}

/**
 * Reminds everyone assigned now who has a document open or overdue (once per cooldown; 429 with
 * next_possible_at during it).
 *
 * @param {number} courseId - the notice course
 * @return {Promise<{sent: number, failed: number, skipped_confirmed: number, skipped_disabled: number, next_possible_at: number|null}>} what the server did
 */
export async function remindNotice(courseId) {
	const response = await axios.post(generateUrl('/apps/learning/api/notices/{courseId}/remind', { courseId }))
	return response.data
}
