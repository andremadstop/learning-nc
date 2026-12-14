import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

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
